<?php
namespace Aio\Services;

use Aio\DB;
use PDO;

/**
 * RetailFiscal — V231. FBR for supermarket bills (RETAIL ONLY).
 *
 * Same setup and safeguards as the restaurant (FiscalService):
 *  - runs only on the shop PC (offline version) and only when Super Admin
 *    has FBR on for the business; settings from Settings -> Tax (fiscal);
 *  - 2-second timeout + 60-second breaker: the bill NEVER waits;
 *  - FBR total must equal the bill total, else PENDING (not a wrong filing);
 *  - PENDING bills retry automatically (next bill / duplicate print / Retry).
 *
 * What is different from the restaurant:
 *  - tax per ITEM (T 18%, R 3rd Schedule on MRP, E 0%, X other), so every
 *    line goes with its own TaxRate and PCTCode;
 *  - USIN = the full bill number (C1-261213-1/0041) — the printed Bill #
 *    restarts at 0001 in every account;
 *  - a RETURN goes as a credit note (InvoiceType 3) with RefUSIN = the bill
 *    the item came from. A bill with a sale AND a return sends both.
 */
final class RetailFiscal
{
    public static function enabled(): bool
    {
        try { $c = FiscalService::settings(); return !empty($c['enabled']) && ($c['provider'] ?? '') === 'FBR'; } catch (\Throwable $e) { return false; }
    }

    /** Called right after a bill is saved. Never throws. */
    public static function afterSale(string $saleId): array
    {
        if (!self::enabled()) return ['status' => 'NONE'];
        $r = self::submit($saleId);
        /* service is answering — clear a few old pending bills too */
        if (($r['status'] ?? '') === 'SENT') { try { self::retryPending(3, $saleId); } catch (\Throwable $e) {} }
        return $r;
    }

    /** @return array{status:string,invoice_no:string,credit_no:string,message:string,qr:?array,credit_qr:?array} */
    public static function submit(string $saleId): array
    {
        $none = ['status' => 'NONE', 'invoice_no' => '', 'credit_no' => '', 'message' => '', 'qr' => null, 'credit_qr' => null];
        if (!self::enabled()) return $none;
        $p = DB::pdo();
        try {
            $q = $p->prepare("SELECT s.*, c.phone cphone FROM rtl_sales s LEFT JOIN customers c ON c.id=s.customer_id
                               WHERE s.id=? AND s.tenant_id=? LIMIT 1");
            $q->execute([$saleId, tenant_id()]);
            $s = $q->fetch(PDO::FETCH_ASSOC);
            if (!$s) return ['status' => 'FAILED', 'message' => 'Bill not found'] + $none;
            if ($s['status'] === 'Void') return $none;
            if ((string)$s['fbr_status'] === 'SENT') return self::shape($s, 'SENT', '');

            $cfg = FiscalService::settings();
            if (FiscalService::breakerOpen()) {
                return self::record($s, 'PENDING', (string)$s['fbr_invoice_no'], (string)$s['fbr_credit_no'],
                    'Fiscal service is not responding — bill queued, it will retry automatically.');
            }
            $iq = $p->prepare("SELECT * FROM rtl_sale_items WHERE sale_id=? AND tenant_id=? AND line_kind IN ('SALE','RETURN') ORDER BY created_at");
            $iq->execute([$saleId, tenant_id()]);
            $items = $iq->fetchAll(PDO::FETCH_ASSOC);
            $sale = \array_values(\array_filter($items, fn($i) => $i['line_kind'] === 'SALE'));
            $rets = \array_values(\array_filter($items, fn($i) => $i['line_kind'] === 'RETURN'));

            $inv = (string)$s['fbr_invoice_no']; $cr = (string)$s['fbr_credit_no'];
            if ($sale && $inv === '') {
                $pl = self::payload($cfg, $s, $sale, 1, (string)$s['bill_no'], '');
                $bad = self::mismatch($pl, (float)$s['sale_total'], \count($sale));
                if ($bad !== '') { try { ErrorLog::op('fbr/retail-mismatch', $bad, 'ERROR'); } catch (\Throwable $e) {} return self::record($s, 'PENDING', '', $cr, $bad); }
                $r = self::send($cfg, $pl);
                if ($r['no'] === '') return self::record($s, 'PENDING', '', $cr, $r['msg']);
                $inv = $r['no'];
            }
            if ($rets && $cr === '') {
                /* RefUSIN = the bill the (first) returned item came from */
                $ref = (string)($rets[0]['ref_bill_no'] ?? '');
                $pl = self::payload($cfg, $s, $rets, 3, (string)$s['bill_no'] . '-CR', $ref);
                $bad = self::mismatch($pl, (float)$s['return_total'], \count($rets));
                if ($bad !== '') return self::record($s, 'PENDING', $inv, '', $bad);
                $r = self::send($cfg, $pl);
                if ($r['no'] === '') return self::record($s, 'PENDING', $inv, '', $r['msg']);
                $cr = $r['no'];
            }
            return self::record($s, 'SENT', $inv, $cr, '');
        } catch (\Throwable $e) {
            try { ErrorLog::op('fbr/retail-submit', \substr($e->getMessage(), 0, 200), 'ERROR'); } catch (\Throwable $e2) {}
            return ['status' => 'FAILED', 'message' => \substr($e->getMessage(), 0, 200)] + $none;
        }
    }

    private static function payload(array $cfg, array $s, array $lines, int $type, string $usin, string $refUsin): array
    {
        $items = []; $tv = 0.0; $tt = 0.0; $ta = 0.0; $tq = 0.0; $td = 0.0;
        foreach ($lines as $l) {
            $paid = \round((float)$l['line_total'], 2);
            $tax  = \round((float)$l['tax_amount'], 2);
            $val  = \round($paid - $tax, 2);
            $disc = $type === 1 ? \round((float)$l['discount'], 2) : 0.0;
            $items[] = [
                'ItemCode'    => (string)($l['item_code'] ?: $l['product_id']),
                'ItemName'    => (string)$l['product_name'],
                'Quantity'    => \round((float)$l['qty'], 3),
                'PCTCode'     => (string)($l['pct_code'] ?: $cfg['default_pct']),
                'TaxRate'     => \round((float)$l['tax_rate'], 2),
                'SaleValue'   => $val,
                'TotalAmount' => $paid,
                'TaxCharged'  => $tax,
                'Discount'    => $disc,
                'FurtherTax'  => 0,
                'InvoiceType' => $type,
                'RefUSIN'     => $type === 3 ? (string)($l['ref_bill_no'] ?: $refUsin) : null,
            ];
            $tv += $val; $tt += $tax; $ta += $paid; $tq += (float)$l['qty']; $td += $disc;
        }
        $pm = \strtoupper((string)$s['payment_method']);
        return [
            'POSID'            => (int)$cfg['pos_id'],
            'USIN'             => $usin,
            'DateTime'         => \date('Y-m-d H:i:s', \strtotime((string)$s['sold_at'])),
            'BuyerNTN'         => '', 'BuyerCNIC' => '',
            'BuyerName'        => (string)($s['customer_name'] ?? ''),
            'BuyerPhoneNumber' => (string)($s['cphone'] ?? ''),
            'TotalBillAmount'  => \round($ta, 2),
            'TotalQuantity'    => \round($tq, 3),
            'TotalSaleValue'   => \round($tv, 2),
            'TotalTaxCharged'  => \round($tt, 2),
            'Discount'         => \round($td, 2),
            'FurtherTax'       => 0,
            'PaymentMode'      => $pm === 'CARD' ? 2 : ($pm === 'MIXED' ? 5 : 1),
            'InvoiceType'      => $type,
            'RefUSIN'          => $type === 3 ? $refUsin : null,
            'Items'            => $items,
        ];
    }

    private static function mismatch(array $pl, float $bill, int $n): string
    {
        $sent = (float)$pl['TotalBillAmount'];
        if (\abs($sent - \round($bill, 2)) <= 0.02 + 0.01 * $n) return '';
        return \sprintf('Bill %s not sent: FBR total %.2f does not match the bill %.2f.', $pl['USIN'], $sent, $bill);
    }

    private static function send(array $cfg, array $pl): array
    {
        $r = FiscalService::post((string)$cfg['service_url'], $pl);
        if (!$r['ok']) return ['no' => '', 'msg' => $r['error']];
        $j = \json_decode($r['body'], true);
        if (\is_array($j)) {
            foreach (['InvoiceNumber', 'FBRInvoiceNumber', 'invoiceNumber', 'Invoice_Number'] as $k) {
                if (!empty($j[$k])) return ['no' => (string)$j[$k], 'msg' => ''];
            }
        }
        return ['no' => '', 'msg' => 'FBR did not return an invoice number. Reply: ' . \substr($r['body'], 0, 160)];
    }

    private static function record(array $s, string $status, string $inv, string $cr, string $msg): array
    {
        try {
            DB::pdo()->prepare("UPDATE rtl_sales SET fbr_status=?, fbr_invoice_no=?, fbr_credit_no=?, fbr_msg=?, fbr_tries=fbr_tries+1,
                                       row_version=row_version+1 WHERE id=? AND tenant_id=?")
               ->execute([$status, $inv ?: null, $cr ?: null, \substr($msg, 0, 300) ?: null, $s['id'], tenant_id()]);
        } catch (\Throwable $e) {}
        $s['fbr_invoice_no'] = $inv; $s['fbr_credit_no'] = $cr;
        return self::shape($s, $status, $msg);
    }

    private static function shape(array $s, string $status, string $msg): array
    {
        $inv = (string)($s['fbr_invoice_no'] ?? ''); $cr = (string)($s['fbr_credit_no'] ?? '');
        return ['status' => $status, 'invoice_no' => $inv, 'credit_no' => $cr, 'message' => $msg,
                'qr' => $inv !== '' ? Qr::matrix($inv) : null, 'credit_qr' => $cr !== '' ? Qr::matrix($cr) : null];
    }

    public static function pending(int $limit = 50): array
    {
        try {
            $q = DB::pdo()->prepare("SELECT id, bill_no, fbr_status status, fbr_msg message, fbr_tries attempts, sold_at
                                       FROM rtl_sales WHERE tenant_id=? AND site_id=? AND fbr_status IN ('PENDING','FAILED')
                                      ORDER BY sold_at LIMIT " . (int)$limit);
            $q->execute([tenant_id(), site_id()]);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) { return []; }
    }

    public static function retryPending(int $max = 20, string $skip = ''): array
    {
        $done = 0; $still = 0;
        foreach (self::pending($max) as $row) {
            if ($row['id'] === $skip) continue;
            $r = self::submit((string)$row['id']);
            if ($r['status'] === 'SENT') $done++; else { $still++; if (FiscalService::breakerOpen()) break; }
        }
        return ['sent' => $done, 'pending' => $still];
    }
}

// build: V232 build 2026-12-13
