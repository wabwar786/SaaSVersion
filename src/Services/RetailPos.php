<?php
namespace Aio\Services;

use Aio\Auth;
use Aio\DB;
use PDO;

/**
 * RetailPos — supermarket counter ka server side.
 *
 * TEEN USOOL:
 *
 * 1. PAISE KA HISAAB SIRF SERVER PAR.
 *    Client jo total bheje us par bharosa nahi kiya jata. Lines aa kar
 *    dobara RegionProfile::billTotals() se guzarti hain. Warna browser
 *    ka console khol kar koi bhi total badal sakta hai.
 *
 * 2. EK BILL = EK TRANSACTION.
 *    Sale, lines, stock decrement aur khata entry — sab ek DB::tx() mein.
 *    Beech mein bijli jaye to ya poora bill banta hai ya kuch bhi nahi;
 *    aisa kabhi nahi hota ke stock kat jaye aur bill na bane.
 *
 * 3. DUPLICATE BILL GINTI MEIN AATA HAI.
 *    Reprint cash chori ka aam raasta hai. Har copy ka apna record
 *    (`rtl_bill_reprints`) banta hai: kis ne, kab, kaunse counter se.
 *
 * V191 — RETAIL AUDIT KE FIXES (sab yahin, restaurant ko haath nahi):
 *  - Card par zyada raqam se CASH change banta tha (200 ke bill par card
 *    10,000 -> change 9,800). Ab card bill se zyada ho hi nahi sakta;
 *    change sirf cash se.
 *  - Cashier server par 100% discount de sakta tha. Ab manager ke ilawa
 *    discount ki had hai (Settings: retail / cashier_max_discount_pct,
 *    default 10%).
 *  - 6 counter ek saath bill banayein to 4 ko kachi SQL "Duplicate entry"
 *    milti thi. Ab bill number takraye to khud dobara koshish hoti hai.
 *  - Pack barcode ka rate: pehle screen 24 x pack rate dikhati thi aur
 *    server 24 x piece rate leta tha. Ab dono jagah ek qanoon:
 *    qty base unit mein, rate = pack rate / factor.
 *  - Inactive item nahi bikta; ginti wala item (PCS) aadha nahi bikta.
 *  - Har bill khuli shift se jurta hai (RetailShift) — shift na ho to
 *    khud khul jati hai, bill kabhi nahi rukta.
 *  - `quote()` — payment se pehle server ka total screen par aata hai,
 *    is liye screen aur parchi ka total kabhi alag nahi hota.
 *
 * V231 — SALE COUNTER RULES:
 *  - No bill without the cashier's OWN open account (no auto-open).
 *  - Bill numbers start at 0001 in every account; full no. C1-261213-1/0001.
 *  - One bill can carry SALE, RETURN (F12) and VOID (F11) lines. Returns
 *    take the rate the customer paid on the last bill that sold the item.
 *  - Discount / Void / Return passwords are checked on the server.
 *  - Tax per item: T standard, R 3rd Schedule (on MRP), E exempt, X other.
 *  - A closed bill is locked — no edit anywhere.
 */
final class RetailPos
{
    /** Manager ke ilawa discount ki had (bill ka %) — Settings se badalti hai. */
    private const DEFAULT_CASHIER_MAX_DISC = 10.0;

    /* ================= bill number ================= */

    /**
     * V231 — bill numbers start at 1 in EVERY account.
     * Shown big as "Bill # 0001"; the full number (never repeated) is
     * <account no>/<bill>, e.g. C1-261213-1/0001.
     */
    public static function billNo(string $account, int $seq): string
    {
        return $account . '/' . \sprintf('%04d', $seq);
    }

    /** Next bill for the screen (only to show — the real one is made on save). */
    public static function peekBillNo(): string
    {
        try {
            $s = RetailShift::current();
            if (!$s || empty($s['account_no'])) return '';
            return \sprintf('%04d', (int)$s['bill_seq'] + 1);
        } catch (\Throwable $e) { return ''; }
    }

    /* ================= tax ================= */

    /**
     * Item tax type (V231):
     *   T  standard — tax inside the price (or added, in EXCLUSIVE mode)
     *   R  3rd Schedule — tax on the PRINTED RETAIL PRICE (MRP): it does
     *      not go down when a discount is given
     *   E  exempt / 0%
     *   X  another rate (the item's own rate, worked out like T)
     * Empty type = old item: T when it has a rate, else E.
     */
    public static function taxType(array $prod): array
    {
        $t = \strtoupper((string)($prod['tax_type'] ?? ''));
        $rate = (float)($prod['tax_rate'] ?? 0);
        $pct = (string)($prod['pct_code'] ?? '');
        if (($t === '' || $rate <= 0 || $pct === '') && !empty($prod['department_id'])) {
            static $dept = [];
            $d = (string)$prod['department_id'];
            if (!\array_key_exists($d, $dept)) {
                try {
                    $q = DB::pdo()->prepare("SELECT tax_type, tax_rate, pct_code FROM rtl_departments WHERE id=? AND tenant_id=?");
                    $q->execute([$d, tenant_id()]);
                    $dept[$d] = $q->fetch(PDO::FETCH_ASSOC) ?: null;
                } catch (\Throwable $e) { $dept[$d] = null; }
            }
            if ($dept[$d]) {
                if ($t === '') $t = \strtoupper((string)($dept[$d]['tax_type'] ?? ''));
                if ($rate <= 0 && $t !== 'E') $rate = (float)($dept[$d]['tax_rate'] ?? 0);
                if ($pct === '') $pct = (string)($dept[$d]['pct_code'] ?? '');
            }
        }
        if (!\in_array($t, ['T', 'R', 'E', 'X'], true)) $t = $rate > 0 ? 'T' : 'E';
        if ($t === 'E') $rate = 0.0;
        return ['type' => $t, 'rate' => $rate, 'pct' => $pct, 'mrp' => (float)($prod['mrp'] ?? 0)];
    }

    /**
     * One line: what the customer pays and the tax inside it.
     * $base = qty x price - line discount - share of the bill discount.
     */
    public static function lineTax(string $type, float $rate, float $base, float $qty, float $mrp, float $unitPrice, bool $exclusive): array
    {
        $base = \max(0.0, $base);
        if ($type === 'E' || $rate <= 0) return ['paid' => $base, 'tax' => 0.0];
        if ($type === 'R') {
            /* 18% of the printed retail price, discount or not. */
            $m = $mrp > 0 ? $mrp : $unitPrice;
            return ['paid' => $base, 'tax' => $qty * $m * $rate / (100 + $rate)];
        }
        if ($exclusive) { $tax = $base * $rate / 100; return ['paid' => $base + $tax, 'tax' => $tax]; }
        return ['paid' => $base, 'tax' => $base * $rate / (100 + $rate)];
    }

    /* ================= lines ================= */

    /** Base unit ka type (COUNT / WEIGHT / VOLUME / PACK) — ginti ki shart ke liye. */
    private static function unitType(?string $unitId): string
    {
        if (!$unitId) return 'COUNT';
        static $cache = [];
        if (isset($cache[$unitId])) return $cache[$unitId];
        $q = DB::pdo()->prepare("SELECT unit_type FROM units WHERE id=? AND (tenant_id=? OR tenant_id IS NULL) LIMIT 1");
        $q->execute([$unitId, tenant_id()]);
        return $cache[$unitId] = \strtoupper((string)($q->fetchColumn() ?: 'COUNT'));
    }

    private static function prodFull(string $pid): ?array
    {
        $q = DB::pdo()->prepare(
            "SELECT id,name,sku,tax_rate,tax_type,mrp,pct_code,cost_price,retail_price,wholesale_price,stock_qty,
                    base_unit_id,status,department_id,category_id
               FROM rtl_products WHERE id=? AND tenant_id=? AND deleted_at IS NULL");
        $q->execute([$pid, tenant_id()]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        foreach (['tax_rate','cost_price','retail_price','wholesale_price','stock_qty','mrp'] as $n) $r[$n] = (float)$r[$n];
        return $r;
    }

    /**
     * Client lines -> clean SALE / VOID lines. Rate always from the DB.
     * RETURN lines are resolved separately (resolveReturns).
     */
    private static function cleanLines(array $lines, string $priceLevel): array
    {
        $clean = [];
        foreach ($lines as $l) {
            $kind = \strtoupper((string)($l['kind'] ?? 'SALE'));
            if ($kind === 'RETURN') continue;
            if ($kind !== 'VOID') $kind = 'SALE';
            $pid = (string)($l['product_id'] ?? '');
            $qty = (float)($l['qty'] ?? 0);
            if ($pid === '' || $qty <= 0) continue;
            $prod = self::prodFull($pid);
            if (!$prod) throw new \RuntimeException('Product not found: ' . $pid);
            if ($kind === 'SALE' && \strcasecmp((string)$prod['status'], 'Inactive') === 0) {
                throw new \RuntimeException($prod['name'] . ' is inactive and cannot be sold');
            }
            $unitPrice = $priceLevel === 'Wholesale'
                ? ((float)$prod['wholesale_price'] ?: (float)$prod['retail_price'])
                : (float)$prod['retail_price'];
            $uomId = '';
            /* Pack scan: qty in BASE units, rate = pack rate / factor. */
            if (!empty($l['uom_id'])) {
                $uq = DB::pdo()->prepare("SELECT retail_price, factor FROM rtl_product_uom
                                           WHERE id=? AND product_id=? AND tenant_id=? AND deleted_at IS NULL");
                $uq->execute([$l['uom_id'], $pid, tenant_id()]);
                $u = $uq->fetch(PDO::FETCH_ASSOC);
                if ($u && (float)$u['factor'] > 0 && (float)$u['retail_price'] > 0) {
                    $unitPrice = \round((float)$u['retail_price'] / (float)$u['factor'], 4);
                    $uomId = (string)$l['uom_id'];
                }
            }
            if (self::unitType($prod['base_unit_id'] ?? null) === 'COUNT' && \abs($qty - \round($qty)) > 0.0001) {
                throw new \RuntimeException($prod['name'] . ' is sold in whole units only');
            }
            $gross = $qty * $unitPrice;
            $promo = 0.0; $promoName = '';
            if ($kind === 'SALE' && $priceLevel === 'Retail') {
                $rule = RetailItems::ruleFor($prod['department_id'] ?? null, $prod['category_id'] ?? null);
                if ($rule) { $promo = \round($gross * (float)$rule['pct'] / 100, 2); $promoName = (string)$rule['name']; }
            }
            $manual = $kind === 'SALE' ? \max(0.0, (float)($l['discount'] ?? 0)) : 0.0;
            $tx = self::taxType($prod);
            $clean[] = [
                'kind'       => $kind,
                'product_id' => $pid,
                'name'       => (string)$prod['name'],
                'code'       => \substr(\trim((string)($l['code'] ?? '')) ?: (string)$prod['sku'], 0, 60),
                'unit_code'  => (string)($l['unit_code'] ?? ''),
                'uom_id'     => $uomId,
                'qty'        => $qty,
                'unit_price' => $unitPrice,
                'manual'     => \min($gross, $manual),
                'discount'   => \min($gross, $manual + $promo),
                'promo'      => \min($gross, $promo),
                'promo_name' => $promoName,
                'tax_type'   => $tx['type'],
                'tax_rate'   => $tx['rate'],
                'pct_code'   => $tx['pct'],
                'mrp'        => $tx['mrp'],
                'stock'      => (float)$prod['stock_qty'],
                'approval'   => (string)($l['approval'] ?? ''),
            ];
        }
        return $clean;
    }

    /**
     * RETURN lines: find the last bills that sold the item and still have
     * qty left to return; the refund rate is what the customer paid there.
     * An item never sold cannot be returned.
     */
    private static function resolveReturns(PDO $pdo, array $lines, bool $lock): array
    {
        $out = [];
        $ex = RegionProfile::isExclusive();
        foreach ($lines as $l) {
            if (\strtoupper((string)($l['kind'] ?? '')) !== 'RETURN') continue;
            $pid = (string)($l['product_id'] ?? '');
            $want = (float)($l['qty'] ?? 0);
            if ($pid === '' || $want <= 0) continue;
            $prod = self::prodFull($pid);
            if (!$prod) throw new \RuntimeException('Product not found: ' . $pid);
            $q = $pdo->prepare(
                "SELECT i.id, i.sale_id, i.qty, i.unit_price, i.discount, i.line_total, i.tax_rate, i.tax_type, i.tax_amount,
                        i.mrp, i.pct_code, i.unit_code, s.bill_no, s.account_no, s.subtotal ssub, s.discount sdisc,
                        s.customer_id, s.payment_method
                   FROM rtl_sale_items i
                   JOIN rtl_sales s ON s.id=i.sale_id AND s.tenant_id=i.tenant_id
                  WHERE i.tenant_id=? AND i.product_id=? AND i.line_kind='SALE' AND i.deleted_at IS NULL
                    AND s.deleted_at IS NULL AND s.status<>'Void'
                  ORDER BY i.created_at DESC LIMIT 40" . ($lock ? " FOR UPDATE" : ""));
            $q->execute([tenant_id(), $pid]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) throw new \RuntimeException($prod['name'] . ' was never sold here — it cannot be returned');
            $left = $want;
            $legacyRet = [];
            foreach ($rows as $r) {
                if ($left <= 0.0001) break;
                /* already returned against this line */
                $rq = $pdo->prepare("SELECT COALESCE(SUM(qty),0) FROM rtl_sale_items WHERE tenant_id=? AND ref_item_id=? AND line_kind='RETURN' AND deleted_at IS NULL");
                $rq->execute([tenant_id(), $r['id']]);
                $done = (float)$rq->fetchColumn();
                /* returns made before V231 (back-office RET documents) */
                $k = $r['sale_id'];
                if (!isset($legacyRet[$k])) {
                    $lq = $pdo->prepare("SELECT COALESCE(SUM(l.qty),0) FROM rtl_doc_lines l JOIN rtl_docs d ON d.id=l.doc_id
                                          WHERE d.tenant_id=? AND d.doc_type='RET' AND d.status='POSTED' AND d.source_sale_id=? AND l.product_id=?");
                    $lq->execute([tenant_id(), $k, $pid]);
                    $legacyRet[$k] = (float)$lq->fetchColumn();
                }
                $use = \min($legacyRet[$k], (float)$r['qty'] - $done);
                if ($use > 0) { $done += $use; $legacyRet[$k] -= $use; }
                $avail = (float)$r['qty'] - $done;
                if ($avail <= 0.0001) continue;
                $take = \min($avail, $left);
                $sq = (float)$r['qty'];
                if (!empty($r['account_no'])) {
                    /* V231 bill: line_total is what was paid for the line */
                    $unit = (float)$r['line_total'] / $sq;
                    $taxUnit = (float)$r['tax_amount'] / $sq;
                    $tt = (string)($r['tax_type'] ?: 'T');
                } else {
                    /* older bill: line total minus its share of the bill discount */
                    $sum = $pdo->prepare("SELECT COALESCE(SUM(line_total),0) FROM rtl_sale_items WHERE sale_id=? AND tenant_id=?");
                    $sum->execute([$r['sale_id'], tenant_id()]);
                    $ls = (float)$sum->fetchColumn();
                    $f = $ls > 0 ? \max(0.0, ($ls - \min((float)$r['sdisc'], $ls)) / $ls) : 1.0;
                    $unit = (float)$r['line_total'] * $f / $sq;
                    if ($ex) $unit = $unit * (1 + (float)$r['tax_rate'] / 100);
                    $rate = (float)$r['tax_rate'];
                    $taxUnit = $rate > 0 ? $unit * $rate / (100 + $rate) : 0.0;
                    $tt = $rate > 0 ? 'T' : 'E';
                }
                $out[] = [
                    'kind' => 'RETURN', 'product_id' => $pid, 'name' => (string)$prod['name'],
                    'code' => \substr(\trim((string)($l['code'] ?? '')) ?: (string)$prod['sku'], 0, 60),
                    'unit_code' => (string)($r['unit_code'] ?: ($l['unit_code'] ?? '')), 'uom_id' => '',
                    'qty' => $take, 'unit_price' => \round($unit, 4), 'manual' => 0.0, 'discount' => 0.0, 'promo' => 0.0, 'promo_name' => '',
                    'tax_type' => $tt, 'tax_rate' => (float)$r['tax_rate'], 'pct_code' => (string)($r['pct_code'] ?? ''),
                    'mrp' => (float)($r['mrp'] ?? 0),
                    'paid' => \round($unit * $take, 2), 'tax' => \round($taxUnit * $take, 2),
                    'ref_item_id' => (string)$r['id'], 'ref_sale_id' => (string)$r['sale_id'], 'ref_bill_no' => (string)$r['bill_no'],
                    'ref_customer' => (string)($r['customer_id'] ?? ''), 'ref_method' => (string)$r['payment_method'],
                    'approval' => (string)($l['approval'] ?? ''), 'stock' => (float)$prod['stock_qty'],
                ];
                $left -= $take;
            }
            if ($left > 0.0001) {
                $got = $want - $left;
                throw new \RuntimeException($prod['name'] . ': only ' . \rtrim(\rtrim(\number_format($got, 3, '.', ''), '0'), '.') .
                    ' can be returned (the rest was never sold or is already returned)');
            }
        }
        return $out;
    }

    /** Bill totals: sale lines (with bill discount shared out), returns, voids. */
    private static function totals(array &$sale, array &$voids, array &$rets, float $billDisc, float $posFee): array
    {
        $ex = RegionProfile::isExclusive();
        $afterLine = 0.0; $gross = 0.0; $lineDisc = 0.0; $manual = 0.0;
        foreach ($sale as $l) { $g = $l['qty'] * $l['unit_price']; $gross += $g; $lineDisc += $l['discount']; $manual += $l['manual']; $afterLine += \max(0.0, $g - $l['discount']); }
        $billDisc = \max(0.0, \min($billDisc, $afterLine));
        $left = $billDisc; $n = \count($sale);
        $saleTot = 0.0; $saleTax = 0.0;
        foreach ($sale as $i => &$l) {
            $base = \max(0.0, $l['qty'] * $l['unit_price'] - $l['discount']);
            $share = $i === $n - 1 ? $left : ($afterLine > 0 ? \round($billDisc * $base / $afterLine, 2) : 0.0);
            $share = \min($share, $base, $left); $left -= $share;
            $l['bill_share'] = $share;
            $t = self::lineTax($l['tax_type'], $l['tax_rate'], $base - $share, $l['qty'], $l['mrp'], $l['unit_price'], $ex);
            $l['paid'] = \round($t['paid'], 2); $l['tax'] = \round($t['tax'], 2);
            $saleTot += $l['paid']; $saleTax += $l['tax'];
        }
        unset($l);
        $retTot = 0.0; $retTax = 0.0;
        foreach ($rets as $r) { $retTot += $r['paid']; $retTax += $r['tax']; }
        $voidTot = 0.0;
        foreach ($voids as &$v) { $v['paid'] = \round($v['qty'] * $v['unit_price'], 2); $v['tax'] = 0.0; $voidTot += $v['paid']; }
        unset($v);
        $fee = $saleTot > 0 ? $posFee : 0.0;
        return [
            'subtotal'     => \round($gross, 2),
            'line_disc'    => \round($lineDisc, 2),
            'manual_disc'  => \round($manual + $billDisc, 2),
            'bill_disc'    => \round($billDisc, 2),
            'discount'     => \round($lineDisc + $billDisc, 2),
            'sale_total'   => \round($saleTot, 2),
            'return_total' => \round($retTot, 2),
            'void_total'   => \round($voidTot, 2),
            'tax'          => \round($saleTax - $retTax, 2),
            'sale_tax'     => \round($saleTax, 2),
            'return_tax'   => \round($retTax, 2),
            'pos_fee'      => \round($fee, 2),
            'total'        => \round($saleTot - $retTot + $fee, 2),
            'units'        => \array_sum(\array_map(fn($l) => $l['qty'], $sale)),
        ];
    }

    private static function cashierMaxDiscPct(): float
    {
        try {
            $v = SiteSetting::one('retail', 'cashier_max_discount_pct', null);
            if ($v !== null && $v !== '' && \is_numeric($v)) return \max(0.0, \min(100.0, (float)$v));
        } catch (\Throwable $e) {}
        return self::DEFAULT_CASHIER_MAX_DISC;
    }

    /**
     * Discount rule. Discount password ON: above the free limit the bill
     * must carry a discount approval. OFF: the old cashier limit.
     * Department promotions are automatic and never count.
     */
    private static function discountNeedsPin(array $tot): bool
    {
        if ($tot['manual_disc'] <= 0.0001 || $tot['subtotal'] <= 0) return false;
        $pct = $tot['manual_disc'] / $tot['subtotal'] * 100;
        if (RetailCounter::needs('disc')) {
            $free = (float)(RetailCounter::security()['disc']['free_pct'] ?? 0);
            return $pct > $free + 0.0001;
        }
        if (Auth::isManager()) return false;
        $max = self::cashierMaxDiscPct();
        if ($pct > $max + 0.0001) {
            throw new \RuntimeException('Discount ' . \number_format($pct, 1) . '% is above the cashier limit of '
                . \number_format($max, 0) . '%. Ask the owner to set a discount password in Settings.');
        }
        return false;
    }

    private static function posFee(): float
    {
        try {
            $c = FiscalService::settings();
            return (!empty($c['enabled']) && \strcasecmp((string)($c['pos_fee'] ?? 'Off'), 'On') === 0) ? 1.0 : 0.0;
        } catch (\Throwable $e) { return 0.0; }
    }

    private static function shapeLine(array $l): array
    {
        return [
            'kind' => $l['kind'], 'product_id' => $l['product_id'], 'name' => $l['name'], 'code' => $l['code'],
            'unit_code' => $l['unit_code'], 'uom_id' => $l['uom_id'] ?? '', 'qty' => $l['qty'],
            'unit_price' => $l['unit_price'], 'discount' => \round((float)$l['discount'] + (float)($l['bill_share'] ?? 0), 2),
            'line_disc' => \round((float)$l['discount'], 2), 'promo' => $l['promo'] ?? 0, 'promo_name' => $l['promo_name'] ?? '',
            'tax_type' => $l['tax_type'], 'tax_rate' => $l['tax_rate'], 'tax' => $l['tax'] ?? 0, 'paid' => $l['paid'] ?? 0,
            'pct_code' => $l['pct_code'] ?? '', 'mrp' => $l['mrp'] ?? 0, 'ref_bill_no' => $l['ref_bill_no'] ?? '',
            'stock' => $l['stock'] ?? 0, 'approved_by' => $l['approved_by'] ?? '',
        ];
    }

    /**
     * Payment se pehle server ka hisaab — kuch save nahi hota.
     * Screen isi se apni keemat aur total durust karti hai.
     */
    public static function quote(array $d): array
    {
        RetailCounter::ensureSchema();
        $priceLevel = ($d['price_level'] ?? 'Retail') === 'Wholesale' ? 'Wholesale' : 'Retail';
        $all = \array_values((array)($d['lines'] ?? []));
        $clean = self::cleanLines($all, $priceLevel);
        $sale = \array_values(\array_filter($clean, fn($l) => $l['kind'] === 'SALE'));
        $voids = \array_values(\array_filter($clean, fn($l) => $l['kind'] === 'VOID'));
        $rets = self::resolveReturns(DB::pdo(), $all, false);
        $tot = self::totals($sale, $voids, $rets, (float)($d['bill_discount'] ?? 0), self::posFee());
        $needDisc = self::discountNeedsPin($tot);
        return ['lines' => \array_map([self::class, 'shapeLine'], $sale), 'returns' => \array_map([self::class, 'shapeLine'], $rets),
                'subtotal' => $tot['subtotal'], 'discount' => $tot['discount'], 'bill_discount' => $tot['bill_disc'],
                'tax' => $tot['tax'], 'sale_total' => $tot['sale_total'], 'return_total' => $tot['return_total'],
                'void_total' => $tot['void_total'], 'pos_fee' => $tot['pos_fee'], 'total' => $tot['total'],
                'disc_needs_pin' => $needDisc];
    }

    /* ================= sale ================= */

    /**
     * Close a bill (sale, return, void — or a mix).
     *
     * @param array $d  lines[{product_id,qty,uom_id,discount,kind,code,approval}], customer_id,
     *                  price_level, bill_discount, disc_approval, payment_method, paid_cash,
     *                  paid_card, exact_cash, refund_to (CASH|KHATA)
     */
    public static function saveSale(array $d): array
    {
        RetailCounter::ensureSchema();
        $all = \array_values((array)($d['lines'] ?? []));
        if (!$all) throw new \RuntimeException('Bill is empty');

        $shift = RetailShift::current();
        if (!$shift || empty($shift['account_no'])) {
            throw new \RuntimeException(RetailCounter::isCashier()
                ? 'Open your account first (Opening & Closing Shift).'
                : 'POS is for cashiers. Log in as a cashier.');
        }

        $method = \strtoupper((string)($d['payment_method'] ?? 'CASH'));
        if (!\in_array($method, ['CASH','CARD','MIXED','CREDIT'], true)) $method = 'CASH';
        $customerId = ($d['customer_id'] ?? '') ?: null;

        $priceLevel = ($d['price_level'] ?? 'Retail') === 'Wholesale' ? 'Wholesale' : 'Retail';
        $clean = self::cleanLines($all, $priceLevel);
        $user = Auth::user() ?: [];

        for ($try = 1; ; $try++) {
            try {
                $res = self::writeSale($clean, $all, $d, $method, $customerId, $priceLevel, $user);
                break;
            } catch (\PDOException $e) {
                $code = (int)($e->errorInfo[1] ?? 0);
                $dup = $code == 1062 && \stripos($e->getMessage(), 'uq_rs_bill') !== false;
                /* 1213 deadlock / 1205 lock wait: the whole bill is rolled back by
                   the database — simply run it again (nothing was half-saved). */
                if (!($dup || $code == 1213 || $code == 1205) || $try >= 6) throw $e;
                \usleep(\random_int(5000, 40000) * $try);
            }
        }
        /* FBR — AFTER the bill is saved. Never stops the bill. */
        if (!empty($res['repeat'])) { $res['fbr'] = $res['fbr_saved']; unset($res['fbr_saved']); return $res; }
        $res['fbr'] = RetailFiscal::afterSale((string)$res['id']);
        return $res;
    }

    private static function writeSale(array $clean, array $all, array $d, string $method, ?string $customerId,
                                      string $priceLevel, array $user): array
    {
        return DB::tx(function (PDO $pdo) use ($clean, $all, $d, $method, $customerId, $priceLevel, $user) {
            /* The account row is the bill-number queue: one counter at a
               time per ACCOUNT (not per shop any more), so 6 counters never
               wait for each other. */
            $shift = RetailShift::current($pdo, (string)($user['id'] ?? ''), true);
            if (!$shift || empty($shift['account_no'])) throw new \RuntimeException('Open your account first (Opening & Closing Shift).');
            /* The counter is fixed to its PC: bills only from that PC. */
            if (!empty($shift['counter_id'])) {
                $cq = $pdo->prepare("SELECT name, device_key FROM rtl_counters WHERE id=? AND tenant_id=?");
                $cq->execute([$shift['counter_id'], tenant_id()]);
                $ctr = $cq->fetch(PDO::FETCH_ASSOC);
                if ($ctr && (string)$ctr['device_key'] !== '' && (string)($d['device_key'] ?? '') !== (string)$ctr['device_key']) {
                    throw new \RuntimeException('Your account is open on ' . $ctr['name'] . ' — bills can be made only on that PC.');
                }
            }

            /* Same bill sent twice (F5 pressed again after a network hiccup, or the
               answer was lost): the screen sends the same client_ref, and the bill
               already saved is returned — never a second bill. */
            $cref = \substr(\preg_replace('/[^A-Za-z0-9\-]/', '', (string)($d['client_ref'] ?? '')), 0, 40);
            if ($cref !== '') {
                $dq = $pdo->prepare("SELECT id FROM rtl_sales WHERE shift_id=? AND client_ref=? LIMIT 1");
                $dq->execute([$shift['id'], $cref]);
                if ($sid0 = $dq->fetchColumn()) return self::savedShape((string)$sid0, true);
            }
            $sale  = \array_values(\array_filter($clean, fn($l) => $l['kind'] === 'SALE'));
            $voids = \array_values(\array_filter($clean, fn($l) => $l['kind'] === 'VOID'));
            $rets  = self::resolveReturns($pdo, $all, true);
            if (!$sale && !$voids && !$rets) throw new \RuntimeException('Bill is empty');

            $tot = self::totals($sale, $voids, $rets, (float)($d['bill_discount'] ?? 0), self::posFee());
            $needDisc = self::discountNeedsPin($tot);
            $total = $tot['total'];

            /* ---------- payment ---------- */
            $cash = \max(0.0, (float)($d['paid_cash'] ?? 0));
            $card = \max(0.0, (float)($d['paid_card'] ?? 0));
            $status = 'Completed';
            if (!$sale && !$rets) {                       /* whole bill voided */
                $method = 'CASH'; $cash = 0; $card = 0; $status = 'Void'; $change = 0.0;
            } elseif ($total < -0.004) {                  /* refund */
                $to = \strtoupper((string)($d['refund_to'] ?? 'CASH'));
                if ($to === 'KHATA' || $method === 'CREDIT') {
                    if (!$customerId) throw new \RuntimeException('Choose the customer (F4) to put the refund on khata');
                    $method = 'CREDIT'; $cash = 0;
                } else { $method = 'CASH'; $cash = $total; }
                $card = 0; $change = 0.0; $status = 'Refund';
            } else {
                if ($method === 'CREDIT' && !$customerId) throw new \RuntimeException('A customer is required for a credit sale');
                if ($method === 'CREDIT') { $cash = 0; $card = 0; }
                elseif ($method === 'CARD') { $cash = 0; }
                elseif ($method === 'CASH') { $card = 0; }
                if ($method === 'CASH' && !empty($d['exact_cash'])) $cash = $total;
                if ($method === 'CARD' && $card <= 0) $card = $total;
                if (($method === 'CARD' || $method === 'MIXED') && $card > $total + 0.009) {
                    throw new \RuntimeException('Card amount (' . \number_format($card, 2) . ') is more than the bill (' . \number_format($total, 2) . ')');
                }
                $paid = $method === 'CREDIT' ? $total : ($cash + $card);
                if ($method !== 'CREDIT' && $paid + 0.009 < $total) {
                    throw new \RuntimeException('Payment is short by ' . \number_format($total - $paid, 2));
                }
                $change = $method === 'CREDIT' ? 0.0 : \max(0.0, \min($cash, $paid - $total));
                if ($method === 'CREDIT') $status = 'Credit';
            }

            /* ---------- customer / credit limit ---------- */
            $custName = 'Walk-in Customer';
            if ($customerId) {
                $cq = $pdo->prepare("SELECT full_name, credit_limit, balance FROM customers WHERE id=? AND tenant_id=? FOR UPDATE");
                $cq->execute([$customerId, tenant_id()]);
                $cust = $cq->fetch(PDO::FETCH_ASSOC);
                if (!$cust) throw new \RuntimeException('Customer not found');
                $custName = (string)$cust['full_name'];
                if ($method === 'CREDIT' && $total > 0) {
                    $lim = (float)$cust['credit_limit']; $bal = (float)$cust['balance'];
                    if ($lim > 0 && ($bal + $total) > $lim + 0.009) {
                        throw new \RuntimeException('Credit limit exceeded — limit ' . \number_format($lim, 2) . ', already ' . \number_format($bal, 2));
                    }
                }
            }

            /* ---------- number ---------- */
            $seq = (int)$shift['bill_seq'] + 1;
            $acct = (string)$shift['account_no'];
            $billNo = self::billNo($acct, $seq);
            $saleId = \uuid();
            $pdo->prepare("UPDATE cashier_shifts SET bill_seq=?, row_version=row_version+1 WHERE id=?")->execute([$seq, $shift['id']]);

            /* ---------- approvals (PIN) ---------- */
            if ($needDisc) {
                $ap = (string)($d['disc_approval'] ?? '');
                if ($ap === '') throw new \RuntimeException('This discount needs the manager password (F7)');
                RetailCounter::useApproval($pdo, $ap, 'disc', $saleId, $billNo);
            }
            $needVoid = RetailCounter::needs('void'); $needRet = RetailCounter::needs('ret');
            foreach ($voids as &$v) {
                if ($needVoid) $v['approved_by'] = RetailCounter::useApproval($pdo, (string)$v['approval'], 'void', $saleId, $billNo);
            }
            unset($v);
            foreach ($rets as &$r) {
                if ($needRet) $r['approved_by'] = RetailCounter::useApproval($pdo, (string)$r['approval'], 'ret', $saleId, $billNo);
            }
            unset($r);

            $counter = (string)$shift['counter_name'];
            $pdo->prepare(
                "INSERT INTO rtl_sales(id,tenant_id,site_id,bill_no,counter_name,cashier_user_id,cashier_name,
                    customer_id,customer_name,price_level,line_count,subtotal,discount,tax_amount,total,
                    paid_cash,paid_card,change_amount,payment_method,status,sold_at,
                    shift_id,account_no,bill_seq,sale_total,return_total,void_count,void_total,pos_fee,client_ref)
                 VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(6),?,?,?,?,?,?,?,?,?)")
                ->execute([$saleId, tenant_id(), site_id(), $billNo, $counter,
                    ($user['id'] ?? null), (string)($user['full_name'] ?? 'Cashier') . (RetailCounter::superBy() !== '' ? ' (SA)' : ''),
                    $customerId, $custName, $priceLevel, \count($sale) + \count($rets),
                    $tot['subtotal'], $tot['discount'], $tot['tax'], $total,
                    $cash, $card, $change, $method, $status,
                    $shift['id'], $acct, $seq, $tot['sale_total'], $tot['return_total'],
                    \count($voids), $tot['void_total'], $tot['pos_fee'], $cref !== '' ? $cref : null]);

            $ins = $pdo->prepare(
                "INSERT INTO rtl_sale_items(id,tenant_id,sale_id,product_id,product_name,unit_code,
                    qty,unit_price,discount,tax_rate,line_total,line_kind,ref_item_id,ref_sale_id,ref_bill_no,
                    tax_type,tax_amount,mrp,pct_code,item_code,approved_by)
                 VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $put = function (array $l) use ($ins, $saleId) {
                $ins->execute([\uuid(), tenant_id(), $saleId, $l['product_id'], $l['name'], $l['unit_code'],
                    $l['qty'], $l['unit_price'], \round((float)$l['discount'] + (float)($l['bill_share'] ?? 0), 4),
                    $l['tax_rate'], $l['paid'], $l['kind'], $l['ref_item_id'] ?? null, $l['ref_sale_id'] ?? null,
                    $l['ref_bill_no'] ?? null, $l['tax_type'], $l['tax'], $l['mrp'] ?: null, $l['pct_code'] ?: null,
                    $l['code'] ?: null, $l['approved_by'] ?? null]);
            };
            foreach ($sale as $l) $put($l);
            foreach ($rets as $l) $put($l);
            foreach ($voids as $l) $put($l);   /* kept for the void report — no stock, no money */
            /* Stock rows are locked in ONE order (product id) on every counter.
               Without the old shop-wide lock, two bills with the same items in
               a different order could otherwise wait for each other (deadlock). */
            $moves = [];
            foreach ($sale as $l) $moves[] = [$l['product_id'], -$l['qty'], RetailStock::SALE];
            foreach ($rets as $l) $moves[] = [$l['product_id'], $l['qty'], RetailStock::SALE_RETURN];
            \usort($moves, fn($a, $b) => \strcmp($a[0], $b[0]));
            foreach ($moves as [$pid, $dq, $why]) {
                RetailStock::move($pdo, $pid, $dq, $why, ['table' => 'rtl_sales', 'id' => $saleId, 'no' => $billNo]);
                if ($dq < 0) self::consumeBatches($pdo, $pid, -$dq);
            }

            /* ---------- khata ---------- */
            if ($method === 'CREDIT' && $customerId && \abs($total) > 0.004) {
                $pdo->prepare("UPDATE customers SET balance = balance + ?, updated_at=NOW(6) WHERE id=? AND tenant_id=?")
                    ->execute([$total, $customerId, tenant_id()]);
                $bq = $pdo->prepare("SELECT balance FROM customers WHERE id=? AND tenant_id=?");
                $bq->execute([$customerId, tenant_id()]);
                $pdo->prepare(
                    "INSERT INTO rtl_customer_ledger(id,tenant_id,site_id,customer_id,entry_type,
                        ref_table,ref_id,ref_no,debit,credit,balance_after,note,entry_at,shift_id)
                     VALUES(?,?,?,?,?,'rtl_sales',?,?,?,?,?,?,NOW(6),?)")
                    ->execute([\uuid(), tenant_id(), site_id(), $customerId, $total > 0 ? 'SALE' : 'RETURN', $saleId, $billNo,
                               $total > 0 ? $total : 0, $total < 0 ? -$total : 0, (float)$bq->fetchColumn(),
                               $total > 0 ? 'Credit sale' : 'Return to khata', $shift['id']]);
            }

            try { Audit::log('CREATE', 'rpos', ['record_id' => $saleId, 'bill_no' => $billNo, 'total' => $total,
                    'discount' => $tot['discount'], 'returns' => $tot['return_total'], 'voids' => \count($voids)]); }
            catch (\Throwable $e) {}

            $lines = \array_merge(\array_map([self::class, 'shapeLine'], $sale), \array_map([self::class, 'shapeLine'], $rets),
                                  \array_map([self::class, 'shapeLine'], $voids));
            return [
                'id' => $saleId, 'bill_no' => $billNo, 'bill_seq' => $seq, 'bill_label' => \sprintf('%04d', $seq),
                'account_no' => $acct, 'next_bill' => \sprintf('%04d', $seq + 1),
                'subtotal' => $tot['subtotal'], 'discount' => $tot['discount'], 'tax' => $tot['tax'],
                'sale_total' => $tot['sale_total'], 'return_total' => $tot['return_total'], 'void_total' => $tot['void_total'],
                'void_count' => \count($voids), 'pos_fee' => $tot['pos_fee'], 'total' => $total,
                'paid_cash' => $cash, 'paid_card' => $card, 'change' => $change,
                'payment_method' => $method, 'status' => $status,
                'customer_name' => $custName, 'price_level' => $priceLevel,
                'counter_name' => $counter, 'cashier_name' => (string)($user['full_name'] ?? 'Cashier') . (RetailCounter::superBy() !== '' ? ' (SA)' : ''),
                'sold_at' => (string)$pdo->query("SELECT DATE_FORMAT(NOW(),'%d-%m-%Y %H:%i')")->fetchColumn(),
                'items' => $lines,
            ];
        });
    }

    /** A saved bill in the same shape saveSale() returns (for a repeated F5). */
    private static function savedShape(string $id, bool $repeat): array
    {
        $q = DB::pdo()->prepare("SELECT * FROM rtl_sales WHERE id=? AND tenant_id=?");
        $q->execute([$id, tenant_id()]);
        $s = $q->fetch(PDO::FETCH_ASSOC);
        $i = DB::pdo()->prepare("SELECT * FROM rtl_sale_items WHERE sale_id=? AND tenant_id=? ORDER BY FIELD(line_kind,'SALE','RETURN','VOID'), created_at");
        $i->execute([$id, tenant_id()]);
        $items = [];
        foreach ($i->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $items[] = ['kind' => $l['line_kind'], 'product_id' => $l['product_id'], 'name' => $l['product_name'], 'code' => (string)$l['item_code'],
                'unit_code' => (string)$l['unit_code'], 'qty' => (float)$l['qty'], 'unit_price' => (float)$l['unit_price'], 'discount' => (float)$l['discount'],
                'tax_type' => (string)$l['tax_type'], 'tax_rate' => (float)$l['tax_rate'], 'tax' => (float)$l['tax_amount'], 'paid' => (float)$l['line_total'],
                'ref_bill_no' => (string)$l['ref_bill_no'], 'approved_by' => (string)$l['approved_by']];
        }
        $seq = (int)$s['bill_seq'];
        $fbr = ['status' => (string)($s['fbr_status'] ?: 'NONE'), 'invoice_no' => (string)$s['fbr_invoice_no'], 'credit_no' => (string)$s['fbr_credit_no'],
                'qr' => $s['fbr_invoice_no'] ? Qr::matrix((string)$s['fbr_invoice_no']) : null, 'credit_qr' => $s['fbr_credit_no'] ? Qr::matrix((string)$s['fbr_credit_no']) : null];
        return ['id' => $id, 'bill_no' => $s['bill_no'], 'bill_seq' => $seq, 'bill_label' => \sprintf('%04d', $seq), 'account_no' => $s['account_no'],
            'next_bill' => \sprintf('%04d', $seq + 1), 'subtotal' => (float)$s['subtotal'], 'discount' => (float)$s['discount'], 'tax' => (float)$s['tax_amount'],
            'sale_total' => (float)$s['sale_total'], 'return_total' => (float)$s['return_total'], 'void_total' => (float)$s['void_total'],
            'void_count' => (int)$s['void_count'], 'pos_fee' => (float)$s['pos_fee'], 'total' => (float)$s['total'],
            'paid_cash' => (float)$s['paid_cash'], 'paid_card' => (float)$s['paid_card'], 'change' => (float)$s['change_amount'],
            'payment_method' => $s['payment_method'], 'status' => $s['status'], 'customer_name' => $s['customer_name'], 'price_level' => $s['price_level'],
            'counter_name' => $s['counter_name'], 'cashier_name' => $s['cashier_name'],
            'sold_at' => \date('d-m-Y H:i', \strtotime((string)$s['sold_at'])), 'items' => $items, 'repeat' => $repeat, 'fbr_saved' => $fbr];
    }

    /**
     * V231 — a closed bill is LOCKED. There is no edit anywhere; the
     * server refuses. A mistake is fixed with a Return (F12) on a new bill.
     */
    public static function refuseEdit(): void
    {
        throw new \RuntimeException('A closed bill cannot be edited. Use Return (F12) on a new bill.');
    }

    /** FIFO: sab se pehle expire hone wala batch pehle khatam hota hai. */
    private static function consumeBatches(PDO $pdo, string $productId, float $qty): void
    {
        $q = $pdo->prepare(
            "SELECT id, qty FROM rtl_batches
              WHERE product_id=? AND tenant_id=? AND deleted_at IS NULL AND qty > 0
              ORDER BY (expiry_date IS NULL), expiry_date ASC, received_on ASC");
        $q->execute([$productId, tenant_id()]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $b) {
            if ($qty <= 0) break;
            $take = \min($qty, (float)$b['qty']);
            $pdo->prepare("UPDATE rtl_batches SET qty = qty - ? WHERE id=? AND tenant_id=?")
                ->execute([$take, $b['id'], tenant_id()]);
            $qty -= $take;
        }
    }

    /* ================= sales list / receipt ================= */

    /**
     * Bills ki fehrist. `q` ho to bill number ya customer ke shuru ke
     * harfon se dhoondta hai (index par chalta hai — `%q%` nahi).
     * Pehle Duplicate Bill sirf aakhri 100 bill dikha sakta tha.
     */
    public static function sales(int $limit = 100, string $q = '', string $date = '', array $f = []): array
    {
        RetailCounter::ensureSchema();
        $limit = \max(1, \min(500, $limit));
        $sql = "SELECT * FROM rtl_sales WHERE tenant_id=? AND site_id=? AND deleted_at IS NULL";
        $args = [tenant_id(), site_id()];
        /* V231 — a cashier sees only the bills of his OWN account(s);
           the owner / a manager sees all. */
        $acct = '';
        if (!RetailCounter::isBoss()) {
            $sql .= " AND cashier_user_id=?"; $args[] = (string)((Auth::user() ?: [])['id'] ?? '');
            $cur = RetailShift::current();
            if (empty($f['account']) && $cur && !empty($cur['account_no'])) $f['account'] = $cur['account_no'];
        }
        if (!empty($f['account'])) { $acct = (string)$f['account']; $sql .= " AND account_no=?"; $args[] = $acct; }
        if (!empty($f['counter'])) { $sql .= " AND counter_name=?"; $args[] = (string)$f['counter']; }
        if (!empty($f['pay'])) {
            $pm = \strtoupper((string)$f['pay']);
            if ($pm === 'VOID') $sql .= " AND status='Void'";
            elseif ($pm === 'REFUND') $sql .= " AND (status='Refund' OR return_total>0)";
            elseif (\in_array($pm, ['CASH','CARD','MIXED','CREDIT'], true)) { $sql .= " AND payment_method=? AND status<>'Void'"; $args[] = $pm; }
        }
        /* V193 — ek din ke bills (Duplicate bill ki date). sold_at par
           range, taake (tenant_id, sold_at) wala index kaam aaye. */
        if (\preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $sql .= " AND sold_at >= ? AND sold_at < ? + INTERVAL 1 DAY";
            $args[] = $date . ' 00:00:00'; $args[] = $date . ' 00:00:00';
        }
        $q = \trim($q);
        if ($q !== '') {
            /* V193 — teen alag raaste, har ek apne index par. Pehle teeno
               ek OR mein the; lakhon bills par MariaDB poora table parhta.
               Aur "10" likhne par INV-1001 nahi milta tha (sirf poora number). */
            if (\preg_match('#^[A-Za-z][A-Za-z0-9]*-\d{6}-\d+(/\d*)?$#', $q)) {
                /* V231 — full number C1-261213-1/0041 (or just the account part) */
                $sql .= " AND bill_no LIKE ?";
                $args[] = \strtoupper($q) . '%';
            } elseif (\ctype_digit($q) && \strlen($q) <= 5 && !empty($acct)) {
                /* V231 — bill 41 / 0041 of one account */
                $sql .= " AND bill_no=?";
                $args[] = self::billNo($acct, (int)$q);
            } elseif (\ctype_digit($q)) {
                $sql .= " AND bill_no LIKE ?";            // 1001 / 10 -> INV-10...
                $args[] = 'INV-' . $q . '%';
            } elseif (\preg_match('/^inv-?\d*$/i', $q)) {
                $sql .= " AND bill_no LIKE ?";
                $args[] = 'INV-' . \preg_replace('/\D/', '', $q) . '%';
            } else {
                /* V193 — naam se: pehle customers mein dhoondo (chhoti
                   table), phir un ke bills customer_id index se. Pehle
                   `customer_name LIKE` poore rtl_sales par chalta tha —
                   9 lakh bills par jo naam na mile us par 6-11 second, aur
                   counter us dauran ruka rehta. Walk-in bills ka koi
                   customer nahi hota; unhein bill number ya date se dhoondein. */
                $cq = DB::pdo()->prepare(
                    "SELECT id FROM customers WHERE tenant_id=? AND deleted_at IS NULL
                        AND (full_name LIKE ? OR phone LIKE ?) LIMIT 50");
                $cq->execute([tenant_id(), $q . '%', $q . '%']);
                $ids = $cq->fetchAll(PDO::FETCH_COLUMN);
                if (!$ids) return [];
                /* Do qadam: (1) sirf bill ids — ix_rs_cust_sold index se, rows
                   parhe baghair; (2) phir woh chand bills primary key se. */
                $in = \implode(',', \array_fill(0, \count($ids), '?'));
                $w  = "tenant_id=? AND site_id=? AND customer_id IN ($in)";
                $a2 = \array_merge([tenant_id(), site_id()], $ids);
                if (!RetailCounter::isBoss()) { $w .= " AND cashier_user_id=?"; $a2[] = (string)((Auth::user() ?: [])['id'] ?? ''); }
                if ($acct !== '') { $w .= " AND account_no=?"; $a2[] = $acct; }
                if (\preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                    $w .= " AND sold_at >= ? AND sold_at < ? + INTERVAL 1 DAY";
                    $a2[] = $date . ' 00:00:00'; $a2[] = $date . ' 00:00:00';
                }
                /* FORCE INDEX: warna MariaDB sold_at wala index chun kar lakhon
                   bills ulte parhta hai (2 s). Index na bana ho (migration
                   nakaam) to baghair hint ke — dheema magar sahi. */
                try {
                    $iq = DB::pdo()->prepare("SELECT id FROM rtl_sales FORCE INDEX(ix_rs_cust_sold) WHERE $w ORDER BY sold_at DESC LIMIT " . $limit);
                    $iq->execute($a2);
                } catch (\PDOException $e) {
                    $iq = DB::pdo()->prepare("SELECT id FROM rtl_sales WHERE $w ORDER BY sold_at DESC LIMIT " . $limit);
                    $iq->execute($a2);
                }
                $sid = $iq->fetchAll(PDO::FETCH_COLUMN);
                if (!$sid) return [];
                $st = DB::pdo()->prepare("SELECT * FROM rtl_sales WHERE id IN (" .
                    \implode(',', \array_fill(0, \count($sid), '?')) . ") AND deleted_at IS NULL ORDER BY sold_at DESC");
                $st->execute($sid);
                return $st->fetchAll(PDO::FETCH_ASSOC);
            }
        }
        $sql .= " ORDER BY sold_at DESC LIMIT " . $limit;
        $st = DB::pdo()->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function sale(string $idOrBill): ?array
    {
        $q = DB::pdo()->prepare(
            "SELECT * FROM rtl_sales WHERE tenant_id=? AND (id=? OR bill_no=?) LIMIT 1");
        $q->execute([tenant_id(), $idOrBill, $idOrBill]);
        $s = $q->fetch(PDO::FETCH_ASSOC);
        if (!$s) return null;
        $i = DB::pdo()->prepare("SELECT * FROM rtl_sale_items WHERE sale_id=? AND tenant_id=?
                                  ORDER BY FIELD(line_kind,'SALE','RETURN','VOID'), created_at");
        $i->execute([$s['id'], tenant_id()]);
        $s['items'] = $i->fetchAll(PDO::FETCH_ASSOC);
        /* V231 — a cashier may open only the bills of his own accounts */
        if (!RetailCounter::isBoss() && (string)$s['cashier_user_id'] !== (string)((Auth::user() ?: [])['id'] ?? '')) return null;
        $s['bill_label'] = !empty($s['bill_seq']) ? \sprintf('%04d', (int)$s['bill_seq']) : (string)$s['bill_no'];
        if (!empty($s['fbr_invoice_no'])) { try { $s['fbr_qr'] = Qr::matrix((string)$s['fbr_invoice_no']); } catch (\Throwable $e) {} }
        if (!empty($s['fbr_credit_no'])) { try { $s['fbr_credit_qr'] = Qr::matrix((string)$s['fbr_credit_no']); } catch (\Throwable $e) {} }
        return $s;
    }

    /**
     * Ek bill mein se abhi kitna wapas ho sakta hai, aur kis rate par.
     *
     * Rate = jo customer ne asal mein diya: line ka discount nikal kar,
     * aur bill discount ka hissa bhi. Is se zyada refund kabhi nahi.
     * Pehle return ka rate haath se likha jata tha (2,450 ke item ka
     * refund 9,000) aur ek hi bill do dafa wapas ho jata tha.
     *
     * @return array product_id => [name, sold, returned, left, rate, unit_code, tax_rate]
     */
    public static function returnable(string $saleId, ?PDO $pdo = null, string $exceptDocId = ''): array
    {
        $pdo = $pdo ?: DB::pdo();
        $s = $pdo->prepare("SELECT id, subtotal, discount FROM rtl_sales WHERE id=? AND tenant_id=? AND deleted_at IS NULL");
        $s->execute([$saleId, tenant_id()]);
        $sale = $s->fetch(PDO::FETCH_ASSOC);
        if (!$sale) return [];

        $i = $pdo->prepare("SELECT product_id, product_name, unit_code, qty, line_total, tax_rate
                              FROM rtl_sale_items WHERE sale_id=? AND tenant_id=? AND line_kind='SALE'");
        $i->execute([$saleId, tenant_id()]);
        $out = [];
        $lineSum = 0.0;
        $rows = $i->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) $lineSum += (float)$r['line_total'];
        /* Bill discount ka hissa har line par us ke hisse ke mutabiq. */
        $billDisc = (float)$sale['discount'];
        $factor = $lineSum > 0 ? \max(0.0, ($lineSum - \min($billDisc, $lineSum)) / $lineSum) : 1.0;

        foreach ($rows as $r) {
            $pid = (string)$r['product_id'];
            if (!isset($out[$pid])) {
                $out[$pid] = ['product_id' => $pid, 'name' => (string)$r['product_name'],
                              'unit_code' => (string)$r['unit_code'], 'sold' => 0.0, 'value' => 0.0,
                              'returned' => 0.0, 'tax_rate' => (float)$r['tax_rate']];
            }
            $out[$pid]['sold']  += (float)$r['qty'];
            $out[$pid]['value'] += (float)$r['line_total'] * $factor;
        }

        $rq = $pdo->prepare(
            "SELECT l.product_id, SUM(l.qty) q FROM rtl_doc_lines l
               JOIN rtl_docs d ON d.id = l.doc_id AND d.tenant_id = l.tenant_id
              WHERE d.tenant_id=? AND d.doc_type='RET' AND d.source_sale_id=? AND d.id<>?
                AND d.status='POSTED' AND d.deleted_at IS NULL
              GROUP BY l.product_id");
        $rq->execute([tenant_id(), $saleId, $exceptDocId]);
        foreach ($rq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($out[$r['product_id']])) $out[$r['product_id']]['returned'] = (float)$r['q'];
        }
        foreach ($out as &$o) {
            $o['rate'] = $o['sold'] > 0 ? \round($o['value'] / $o['sold'], 4) : 0.0;
            $o['left'] = \max(0.0, \round($o['sold'] - $o['returned'], 4));
            unset($o['value']);
        }
        return $out;
    }

    /**
     * Duplicate bill.
     *
     * Har copy ka apna record banta hai. `reprint_count` receipt par bhi
     * chhapta hai, taake haath mein pakri parchi khud bata de ke yeh
     * asal nahi copy hai.
     */
    public static function reprint(string $idOrBill, string $reason = ''): array
    {
        $sale = self::sale($idOrBill);
        if (!$sale) throw new \RuntimeException('Bill not found');
        /* V231 — FBR was down when the bill closed: try again first, so the
           duplicate carries the FBR number and QR. */
        if (\in_array((string)($sale['fbr_status'] ?? ''), ['PENDING', 'FAILED'], true)) {
            try { RetailFiscal::submit((string)$sale['id']); $sale = self::sale((string)$sale['id']) ?: $sale; } catch (\Throwable $e) {}
        }
        $user = Auth::user() ?: [];

        return DB::tx(function (PDO $pdo) use ($sale, $reason, $user) {
            $copy = (int)$sale['reprint_count'] + 1;
            $pdo->prepare("UPDATE rtl_sales SET reprint_count=?, last_reprint_at=NOW(6) WHERE id=? AND tenant_id=?")
                ->execute([$copy, $sale['id'], tenant_id()]);
            $pdo->prepare(
                "INSERT INTO rtl_bill_reprints(id,tenant_id,site_id,sale_id,bill_no,copy_no,
                    user_id,user_name,counter_name,reason)
                 VALUES(?,?,?,?,?,?,?,?,?,?)")
                ->execute([\uuid(), tenant_id(), site_id(), $sale['id'], $sale['bill_no'], $copy,
                           ($user['id'] ?? null), (string)($user['full_name'] ?? ''),
                           (string)$sale['counter_name'], \substr($reason, 0, 250)]);
            try { Audit::log('REPRINT', 'rpos', ['record_id' => (string)$sale['id'],
                             'bill_no' => (string)$sale['bill_no'], 'copy' => $copy, 'reason' => $reason]); }
            catch (\Throwable $e) {}

            $sale['reprint_count'] = $copy;
            $sale['last_reprint_at'] = \date('Y-m-d H:i');
            $sale['reprinted_by'] = (string)($user['full_name'] ?? '');
            $sale['is_duplicate'] = true;
            return $sale;
        });
    }

    /* ================= held bills ================= */

    /**
     * V193 — counter diya ho to SIRF us counter ke held bills. Pehle har
     * counter ko sab ke held bills dikhte the; Counter 2 par F5 / Alt+1
     * dabane se Counter 1 ka bill khul jata tha.
     */
    public static function heldBills(string $counter = ''): array
    {
        RetailCounter::ensureSchema();
        $sql = "SELECT * FROM rtl_held_bills WHERE tenant_id=? AND site_id=? AND deleted_at IS NULL";
        $args = [tenant_id(), site_id()];
        /* V231 — held bills belong to the cashier's OWN account */
        $cur = RetailShift::current();
        if ($cur && !empty($cur['account_no'])) { $sql .= " AND shift_id=?"; $args[] = $cur['id']; }
        else {
            $counter = \trim($counter);
            if ($counter !== '') { $sql .= " AND counter_name=?"; $args[] = $counter; }
        }
        $q = DB::pdo()->prepare($sql . " ORDER BY created_at DESC");
        $q->execute($args);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['cart'] = \json_decode((string)$r['cart_json'], true) ?: [];
            unset($r['cart_json']);
            $r['total'] = (float)$r['total'];
            $r['customer'] = (string)$r['customer_name'];
            $r['lines'] = (int)$r['line_count'];
        }
        return $rows;
    }

    public static function hold(array $d): string
    {
        RetailCounter::ensureSchema();
        $cur = RetailShift::current();
        if (!$cur || empty($cur['account_no'])) throw new \RuntimeException('Open your account first');
        $id = \uuid();
        $user = Auth::user() ?: [];
        /* Customer sirf isi business ka ho sakta hai. */
        $cid = ($d['customer_id'] ?? null) ?: null;
        if ($cid) {
            $c = DB::pdo()->prepare("SELECT COUNT(*) FROM customers WHERE id=? AND tenant_id=?");
            $c->execute([$cid, tenant_id()]);
            if (!(int)$c->fetchColumn()) $cid = null;
        }
        DB::pdo()->prepare(
            "INSERT INTO rtl_held_bills(id,tenant_id,site_id,bill_no,counter_name,customer_id,customer_name,
                price_level,line_count,total,cart_json,held_by,shift_id)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$id, tenant_id(), site_id(),
                (string)($d['bill_no'] ?? ''), (string)$cur['counter_name'],
                $cid, (string)($d['customer_name'] ?? 'Walk-in'),
                (string)($d['price_level'] ?? 'Retail'), (int)($d['line_count'] ?? 0),
                (float)($d['total'] ?? 0), \json_encode($d['cart'] ?? []),
                (string)($user['full_name'] ?? ''), $cur['id']]);
        return $id;
    }

    public static function releaseHold(string $id): void
    {
        $cur = RetailShift::current();
        DB::pdo()->prepare("UPDATE rtl_held_bills SET deleted_at=NOW(6) WHERE id=? AND tenant_id=? AND (shift_id IS NULL OR shift_id=?)")
                 ->execute([$id, tenant_id(), $cur['id'] ?? '']);
    }

    /**
     * V193 — held bill wapas lena ek hi qadam mein: jo counter pehle
     * pohnche usi ko milta hai. `deleted_at IS NULL` wali shart ki wajah se
     * doosra counter 0 rows paata hai aur usay saaf message milta hai.
     * Pehle dono counter list se cart utha lete the — ek bill do dafa bikta.
     */
    public static function claimHold(string $id): array
    {
        return DB::tx(function (PDO $pdo) use ($id) {
            $q = $pdo->prepare("SELECT * FROM rtl_held_bills WHERE id=? AND tenant_id=? AND site_id=? FOR UPDATE");
            $q->execute([$id, tenant_id(), site_id()]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
            if (!$r) throw new \RuntimeException('Held bill not found');
            $cur = RetailShift::current($pdo);
            if (!empty($r['shift_id']) && (!$cur || $cur['id'] !== $r['shift_id'])) throw new \RuntimeException('This held bill belongs to another account');
            if ($r['deleted_at'] !== null) {
                throw new \RuntimeException('This bill was already recalled. Refresh the held list.');
            }
            $pdo->prepare("UPDATE rtl_held_bills SET deleted_at=NOW(6) WHERE id=? AND tenant_id=? AND deleted_at IS NULL")
                ->execute([$id, tenant_id()]);
            $r['cart'] = \json_decode((string)$r['cart_json'], true) ?: [];
            unset($r['cart_json']);
            $r['total'] = (float)$r['total'];
            $r['customer'] = (string)$r['customer_name'];
            $r['lines'] = (int)$r['line_count'];
            return $r;
        });
    }

    /* ================= khata ================= */

    public static function ledger(string $customerId, int $limit = 100): array
    {
        $q = DB::pdo()->prepare(
            "SELECT * FROM rtl_customer_ledger WHERE tenant_id=? AND customer_id=?
              ORDER BY entry_at DESC LIMIT " . (int)$limit);
        $q->execute([tenant_id(), $customerId]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Udhaar ki wapsi.
     * V191 — kis ne li aur kis tareeqe se, ledger par likha jata hai
     * (ref_table='users', ref_id=user, ref_no=CASH/CARD/BANK). Shift ka
     * expected cash isi se khate ki CASH wasooli ginta hai.
     */
    public static function receivePayment(string $customerId, float $amount, string $method = 'CASH', string $note = ''): array
    {
        if ($amount <= 0) throw new \RuntimeException('Amount must be greater than zero');
        $method = \strtoupper(\trim($method));
        if (!\in_array($method, ['CASH', 'CARD', 'BANK'], true)) $method = 'CASH';
        $uid = (string)((Auth::user() ?: [])['id'] ?? '');
        RetailCounter::ensureSchema();
        /* V231 — cash received for khata goes into the receiving cashier's
           OWN open account (it shows in his closing). No account, no cash. */
        $cur = RetailShift::current();
        $shiftId = ($cur && !empty($cur['account_no'])) ? (string)$cur['id'] : null;
        if ($method === 'CASH' && !$shiftId) {
            throw new \RuntimeException('Cash can be received only by a cashier with an open account. For card / bank, choose that method.');
        }
        return DB::tx(function (PDO $pdo) use ($customerId, $amount, $method, $note, $uid, $shiftId) {
            $cq = $pdo->prepare("SELECT balance FROM customers WHERE id=? AND tenant_id=? FOR UPDATE");
            $cq->execute([$customerId, tenant_id()]);
            $bal = $cq->fetchColumn();
            if ($bal === false) throw new \RuntimeException('Customer not found');


            $pdo->prepare("UPDATE customers SET balance = balance - ?, updated_at=NOW(6) WHERE id=? AND tenant_id=?")
                ->execute([$amount, $customerId, tenant_id()]);
            $after = (float)$bal - $amount;
            $pdo->prepare(
                "INSERT INTO rtl_customer_ledger(id,tenant_id,site_id,customer_id,entry_type,
                    ref_table,ref_id,ref_no,debit,credit,balance_after,note,entry_at,shift_id)
                 VALUES(?,?,?,?, 'RECEIPT','users',?,?,0,?,?,?,NOW(6),?)")
                ->execute([$lid = \uuid(), tenant_id(), site_id(), $customerId, $uid ?: null, $method, $amount, $after,
                           \trim($method . ' ' . $note), $shiftId]);
            $nm = $pdo->prepare("SELECT full_name, phone FROM customers WHERE id=?"); $nm->execute([$customerId]); $c = $nm->fetch(PDO::FETCH_ASSOC) ?: [];
            $acct = $pdo->prepare("SELECT account_no, counter_name FROM cashier_shifts WHERE id=?"); $acct->execute([$shiftId ?? '']); $a = $acct->fetch(PDO::FETCH_ASSOC) ?: [];
            return ['balance' => $after, 'received' => $amount, 'id' => $lid, 'method' => $method, 'customer' => (string)($c['full_name'] ?? ''),
                    'phone' => (string)($c['phone'] ?? ''), 'account_no' => (string)($a['account_no'] ?? ''), 'counter' => (string)($a['counter_name'] ?? ''),
                    'cashier' => (string)((Auth::user() ?: [])['full_name'] ?? ''), 'before' => (float)$bal, 'at' => \date('d-m-Y H:i'), 'note' => $note];
        });
    }

    /* ================= dashboard ================= */

    /** Aaj ka asli hisaab — dashboard ke liye. Koi number gadha hua nahi. */
    public static function dashboard(): array
    {
        $pdo = DB::pdo();
        $tid = tenant_id(); $sid = site_id();
        $day = function (string $d) use ($pdo, $tid, $sid) {
            $q = $pdo->prepare(
                "SELECT COUNT(*) bills, COALESCE(SUM(total),0) total,
                        COALESCE(SUM(CASE WHEN payment_method<>'CREDIT' THEN paid_cash - change_amount ELSE 0 END),0) cash
                   FROM rtl_sales
                  WHERE tenant_id=? AND site_id=? AND deleted_at IS NULL AND status NOT IN ('Refunded','Void')
                    AND sold_at >= ? AND sold_at < ? + INTERVAL 1 DAY");
            $q->execute([$tid, $sid, $d, $d]);
            return $q->fetch(PDO::FETCH_ASSOC);
        };
        $today = \date('Y-m-d');
        $t = $day($today);
        $y = $day(\date('Y-m-d', \strtotime('-1 day')));

        $h = $pdo->prepare(
            "SELECT HOUR(sold_at) h, COUNT(*) n FROM rtl_sales
              WHERE tenant_id=? AND site_id=? AND deleted_at IS NULL
                AND sold_at >= ? AND sold_at < ? + INTERVAL 1 DAY
              GROUP BY HOUR(sold_at)");
        $h->execute([$tid, $sid, $today, $today]);
        $hours = [];
        foreach ($h->fetchAll(PDO::FETCH_ASSOC) as $r) $hours[(int)$r['h']] = (int)$r['n'];

        $u = $pdo->prepare(
            "SELECT COALESCE(SUM(i.qty),0) units,
                    COALESCE(SUM(i.line_total - i.qty * p.cost_price),0) margin
               FROM rtl_sale_items i
               JOIN rtl_sales s ON s.id = i.sale_id AND s.tenant_id = i.tenant_id
               LEFT JOIN rtl_products p ON p.id = i.product_id AND p.tenant_id = i.tenant_id
              WHERE s.tenant_id=? AND s.site_id=? AND s.deleted_at IS NULL
                AND s.sold_at >= ? AND s.sold_at < ? + INTERVAL 1 DAY");
        $u->execute([$tid, $sid, $today, $today]);
        $um = $u->fetch(PDO::FETCH_ASSOC) ?: ['units' => 0, 'margin' => 0];

        $r = $pdo->prepare(
            "SELECT COALESCE(SUM(total),0) FROM rtl_docs
              WHERE tenant_id=? AND site_id=? AND doc_type='RET' AND status='POSTED'
                AND posted_at >= ? AND posted_at < ? + INTERVAL 1 DAY");
        $r->execute([$tid, $sid, $today, $today]);
        $returns = (float)$r->fetchColumn();

        $sh = $pdo->prepare("SELECT COUNT(*) FROM cashier_shifts WHERE tenant_id=? AND site_id=? AND status='OPEN' AND deleted_at IS NULL");
        $sh->execute([$tid, $sid]);

        $tt = (float)$t['total']; $yt = (float)$y['total'];
        return [
            'today_total'   => \round($tt, 2),
            'today_bills'   => (int)$t['bills'],
            'today_cash'    => \round((float)$t['cash'], 2),
            'yesterday'     => \round($yt, 2),
            'vs_yesterday'  => $yt > 0 ? \round(($tt - $yt) / $yt * 100, 1) : null,
            'returns'       => \round($returns, 2),
            'units'         => (float)$um['units'],
            'margin'        => \round((float)$um['margin'], 2),
            'hours'         => $hours,
            'open_shifts'   => (int)$sh->fetchColumn(),
        ];
    }
}

// build: V233 build 2026-12-13
