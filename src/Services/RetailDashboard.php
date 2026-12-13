<?php
namespace Aio\Services;

use Aio\DB;
use PDO;

/**
 * RetailDashboard — the retail Dashboard page (V230). RETAIL ONLY. Read-only.
 *
 *   sale strip      net sale, bills, gross profit, cash, card / online, credit, returns
 *                   for Today / Yesterday / This week / This month / dates
 *   position strip  stock value, receivable (khata), payable to suppliers,
 *                   cash in drawers, low stock, out of stock — always "now"
 *   charts          sale vs purchase (12 months or 30 days), hourly sale,
 *                   top items, sale by department
 *   attention       what needs action, each with the screen that fixes it
 *   counters        open accounts (shifts) with bills, sale, cash in drawer
 *   item detail     one item: sold / bought in a month, stock, margin, last purchase
 *
 * Money rules are the ones the rest of retail already uses (RetailShift::summary
 * for cash, rtl_docs RET for returns, GRN posted for purchases).
 */
final class RetailDashboard
{
    private static function range(array $f): array
    {
        $p = (string)($f['period'] ?? 'today');
        $d = fn($v) => \preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v) ? (string)$v : null;
        $today = \date('Y-m-d');
        switch ($p) {
            case 'yesterday': $a = $b = \date('Y-m-d', \strtotime('-1 day')); break;
            case 'week':      $a = \date('Y-m-d', \strtotime('monday this week')); $b = $today; break;
            case 'month':     $a = \date('Y-m-01'); $b = $today; break;
            case 'dates':     $a = $d($f['from'] ?? '') ?: $today; $b = $d($f['to'] ?? '') ?: $a; if ($b < $a) [$a, $b] = [$b, $a]; break;
            default:          $p = 'today'; $a = $b = $today;
        }
        return [$p, $a, $b];
    }

    /** Sale numbers for a date range (both days included). */
    private static function sale(PDO $pdo, string $a, string $b): array
    {
        $tid = tenant_id(); $sid = site_id();
        $q = $pdo->prepare("SELECT COUNT(*) bills, COALESCE(SUM(total),0) total,
                    COALESCE(SUM(CASE WHEN payment_method<>'CREDIT' THEN paid_cash - change_amount ELSE 0 END),0) cash,
                    COALESCE(SUM(paid_card),0) card,
                    COALESCE(SUM(CASE WHEN payment_method='CREDIT' THEN total ELSE 0 END),0) credit,
                    COALESCE(SUM(payment_method='CREDIT'),0) credit_bills
               FROM rtl_sales WHERE tenant_id=? AND site_id=? AND deleted_at IS NULL AND status<>'Void'
                AND sold_at >= ? AND sold_at < ? + INTERVAL 1 DAY");
        $q->execute([$tid, $sid, $a, $b]);
        $s = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        $r = $pdo->prepare("SELECT COUNT(*) n, COALESCE(SUM(total),0) t FROM rtl_docs
              WHERE tenant_id=? AND site_id=? AND doc_type='RET' AND status='POSTED' AND deleted_at IS NULL
                AND posted_at >= ? AND posted_at < ? + INTERVAL 1 DAY");
        $r->execute([$tid, $sid, $a, $b]);
        $ret = $r->fetch(PDO::FETCH_ASSOC) ?: [];
        $g = $pdo->prepare("SELECT COALESCE(SUM((CASE WHEN i.line_kind='RETURN' THEN -i.line_total WHEN i.line_kind='VOID' THEN 0 ELSE i.line_total END) - (CASE WHEN i.line_kind='RETURN' THEN -i.qty WHEN i.line_kind='VOID' THEN 0 ELSE i.qty END) * p.cost_price),0) gp,
                                   COALESCE(SUM(CASE WHEN p.cost_price > 0 THEN (CASE WHEN i.line_kind='RETURN' THEN -i.line_total WHEN i.line_kind='VOID' THEN 0 ELSE i.line_total END) ELSE 0 END),0) costed
               FROM rtl_sale_items i JOIN rtl_sales s ON s.id=i.sale_id
               LEFT JOIN rtl_products p ON p.id=i.product_id
              WHERE s.tenant_id=? AND s.site_id=? AND s.deleted_at IS NULL AND i.deleted_at IS NULL
                AND s.sold_at >= ? AND s.sold_at < ? + INTERVAL 1 DAY AND COALESCE(p.cost_price,0) > 0");
        $g->execute([$tid, $sid, $a, $b]);
        $gp = $g->fetch(PDO::FETCH_ASSOC) ?: [];
        $total = (float)($s['total'] ?? 0); $rt = (float)($ret['t'] ?? 0);
        /* V231 — returns made at the POS (F12) are inside the bills (already out of
           the total); show them in Returns too. */
        $pr = $pdo->prepare("SELECT COALESCE(SUM(return_total),0) t, COALESCE(SUM(return_total>0),0) n FROM rtl_sales
              WHERE tenant_id=? AND site_id=? AND deleted_at IS NULL AND status<>'Void' AND sold_at >= ? AND sold_at < ? + INTERVAL 1 DAY");
        $pr->execute([$tid, $sid, $a, $b]);
        $posRet = $pr->fetch(PDO::FETCH_ASSOC) ?: ['t' => 0, 'n' => 0];
        $bills = (int)($s['bills'] ?? 0);
        return [
            'net' => \round($total - $rt, 2), 'gross' => \round($total, 2), 'bills' => $bills,
            'avg' => $bills ? \round($total / $bills, 2) : 0.0,
            'profit' => \round((float)($gp['gp'] ?? 0), 2), 'profit_base' => \round((float)($gp['costed'] ?? 0), 2),
            'cash' => \round((float)($s['cash'] ?? 0), 2), 'card' => \round((float)($s['card'] ?? 0), 2),
            'credit' => \round((float)($s['credit'] ?? 0), 2), 'credit_bills' => (int)($s['credit_bills'] ?? 0),
            'returns' => \round($rt + (float)$posRet['t'], 2), 'return_bills' => (int)($ret['n'] ?? 0) + (int)$posRet['n'],
        ];
    }

    public static function data(array $f): array
    {
        RetailCounter::ensureSchema();   /* V231: line_kind column */
        $pdo = DB::pdo(); $tid = tenant_id(); $sid = site_id();
        [$period, $a, $b] = self::range($f);
        $cur = self::sale($pdo, $a, $b);
        /* compare: today -> same weekday last week; other ranges -> the same number of days just before */
        $days = (int)((\strtotime($b) - \strtotime($a)) / 86400) + 1;
        if ($period === 'today') { $pa = $pb = \date('Y-m-d', \strtotime($a.' -7 days')); $cmp = 'last '.\date('l', \strtotime($a)); }
        else { $pb = \date('Y-m-d', \strtotime($a.' -1 day')); $pa = \date('Y-m-d', \strtotime($pb.' -'.($days - 1).' days')); $cmp = 'the '.$days.' day'.($days > 1 ? 's' : '').' before'; }
        $prev = self::sale($pdo, $pa, $pb);
        $cur['vs'] = $prev['net'] > 0 ? \round(($cur['net'] - $prev['net']) / $prev['net'] * 100, 1) : null;
        $cur['vs_label'] = $cmp;

        /* position — now */
        $st = RetailStockView::summary();
        $k = $pdo->prepare("SELECT COUNT(*) n, COALESCE(SUM(balance),0) t FROM customers WHERE tenant_id=? AND deleted_at IS NULL AND COALESCE(balance,0) > 0");
        $k->execute([$tid]); $kh = $k->fetch(PDO::FETCH_ASSOC) ?: [];
        $pay = ['balance' => 0.0, 'over' => 0.0, 'over_n' => 0];
        try {
            $bl = RetailPayables::balances([]);
            $pay['balance'] = (float)$bl['totals']['balance']; $pay['over'] = (float)$bl['totals']['over'];
            foreach ($bl['rows'] as $r) if ((float)$r['over'] > 0.004) $pay['over_n']++;
        } catch (\Throwable $e) {}
        $counters = self::counters($pdo);
        $drawer = 0.0; $openN = 0;
        foreach ($counters as $c) if ($c['open']) { $drawer += $c['cash']; $openN++; }
        $neg = $pdo->prepare("SELECT COUNT(*) FROM rtl_products WHERE tenant_id=? AND deleted_at IS NULL AND stock_qty < 0"); $neg->execute([$tid]);
        $outName = '';
        if ($st['out'] > 0) { $o = $pdo->prepare("SELECT name FROM rtl_products WHERE tenant_id=? AND deleted_at IS NULL AND stock_qty=0 ORDER BY updated_at DESC LIMIT 1"); $o->execute([$tid]); $outName = (string)$o->fetchColumn(); }
        $position = [
            'stock_value' => $st['val_cost'], 'items' => $st['items'],
            'receivable' => \round((float)($kh['t'] ?? 0), 2), 'receivable_n' => (int)($kh['n'] ?? 0),
            'payable' => \round($pay['balance'], 2), 'payable_over' => \round($pay['over'], 2),
            'drawer' => \round($drawer, 2), 'open_accounts' => $openN,
            'low' => $st['low'], 'out' => $st['out'],
        ];

        /* needs attention */
        $att = [];
        if ($st['out'] > 0)  $att[] = ['tone' => 'r', 'text' => $st['out'].' item'.($st['out'] > 1 ? 's' : '').' out of stock', 'sub' => $outName, 'btn' => 'Create PO', 'href' => 'purchase_orders.html'];
        if ($st['low'] > 0)  $att[] = ['tone' => 'a', 'text' => $st['low'].' item'.($st['low'] > 1 ? 's' : '').' below reorder level', 'sub' => '', 'btn' => 'Purchase order', 'href' => 'purchase_orders.html'];
        if ($pay['over_n'] > 0) $att[] = ['tone' => 'r', 'text' => $pay['over_n'].' supplier'.($pay['over_n'] > 1 ? 's' : '').' overdue', 'sub' => 'Rs '.\number_format($pay['over']), 'btn' => 'Balances', 'href' => 'supplier_balances.html'];
        try {
            $sl = $pdo->prepare("SELECT COUNT(*) n, COALESCE(SUM(amount),0) t FROM rtl_pay_slips WHERE tenant_id=? AND deleted_at IS NULL AND status IN ('OPEN','PART') AND pay_on<=?");
            $sl->execute([$tid, \date('Y-m-d')]); $s = $sl->fetch(PDO::FETCH_ASSOC);
            if ((int)$s['n'] > 0) $att[] = ['tone' => 'a', 'text' => $s['n'].' payment slip'.($s['n'] > 1 ? 's' : '').' due', 'sub' => 'Rs '.\number_format((float)$s['t']), 'btn' => 'Payment slips', 'href' => 'payment_slips.html'];
        } catch (\Throwable $e) {}
        $po = $pdo->prepare("SELECT COUNT(*) n, MIN(doc_no) f FROM rtl_docs WHERE tenant_id=? AND doc_type='PO' AND status='DRAFT' AND entry_kind='PRINTED' AND deleted_at IS NULL");
        $po->execute([$tid]); $pr = $po->fetch(PDO::FETCH_ASSOC);
        if ((int)$pr['n'] > 0) $att[] = ['tone' => 'b', 'text' => $pr['n'].' purchase order'.($pr['n'] > 1 ? 's' : '').' waiting approval', 'sub' => (string)$pr['f'], 'btn' => 'Open', 'href' => 'purchase_orders.html'];
        $nn = (int)$neg->fetchColumn();
        if ($nn > 0) $att[] = ['tone' => 'r', 'text' => $nn.' item'.($nn > 1 ? 's' : '').' with negative stock', 'sub' => '', 'btn' => 'Stock on hand', 'href' => 'stock.html'];
        if ($st['nocost'] > 0) $att[] = ['tone' => 'a', 'text' => \number_format($st['nocost']).' item'.($st['nocost'] > 1 ? 's have' : ' has').' no cost price', 'sub' => 'profit not exact', 'btn' => 'Item creation', 'href' => 'products.html'];

        return [
            'period' => $period, 'from' => $a, 'to' => $b, 'now' => \date('Y-m-d H:i'),
            'sale' => $cur, 'position' => $position, 'attention' => $att, 'counters' => $counters,
            'chart' => self::chart($pdo, (string)($f['chart'] ?? 'months')),
            'hours' => self::hours($pdo, $a, $b),
            'top' => self::top($pdo, $a, $b, (string)($f['top'] ?? 'amount')),
            'departments' => self::departments($pdo, $a, $b),
        ];
    }

    /** Sale vs purchase: 12 months (default) or the last 30 days. */
    private static function chart(PDO $pdo, string $mode): array
    {
        $tid = tenant_id(); $sid = site_id();
        $days = $mode === 'days';
        $from = $days ? \date('Y-m-d', \strtotime('-29 days')) : \date('Y-m-01', \strtotime('first day of -11 months'));
        $keyS = $days ? "DATE(sold_at)" : "DATE_FORMAT(sold_at,'%Y-%m')";
        $keyP = $days ? "COALESCE(bill_date, doc_date)" : "DATE_FORMAT(COALESCE(bill_date, doc_date),'%Y-%m')";
        $s = $pdo->prepare("SELECT $keyS k, COALESCE(SUM(total),0) t FROM rtl_sales WHERE tenant_id=? AND site_id=? AND deleted_at IS NULL AND sold_at >= ? GROUP BY k");
        $s->execute([$tid, $sid, $from]);
        $S = []; foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $S[(string)$r['k']] = (float)$r['t'];
        $p = $pdo->prepare("SELECT $keyP k, COALESCE(SUM(total),0) t FROM rtl_docs WHERE tenant_id=? AND doc_type='GRN' AND status='POSTED' AND deleted_at IS NULL AND COALESCE(bill_date, doc_date) >= ? GROUP BY k");
        $p->execute([$tid, $from]);
        $P = []; foreach ($p->fetchAll(PDO::FETCH_ASSOC) as $r) $P[(string)$r['k']] = (float)$r['t'];
        $out = [];
        for ($i = $days ? 29 : 11; $i >= 0; $i--) {
            $k = $days ? \date('Y-m-d', \strtotime("-$i days")) : \date('Y-m', \strtotime("first day of -$i months"));
            $out[] = ['k' => $k, 'label' => $days ? \date('d', \strtotime($k)) : \date('M', \strtotime($k.'-01')), 'sale' => \round($S[$k] ?? 0, 2), 'purchase' => \round($P[$k] ?? 0, 2)];
        }
        return ['mode' => $days ? 'days' : 'months', 'rows' => $out];
    }

    private static function hours(PDO $pdo, string $a, string $b): array
    {
        $q = $pdo->prepare("SELECT HOUR(sold_at) h, COUNT(*) n, COALESCE(SUM(total),0) t FROM rtl_sales
              WHERE tenant_id=? AND site_id=? AND deleted_at IS NULL AND sold_at >= ? AND sold_at < ? + INTERVAL 1 DAY GROUP BY HOUR(sold_at)");
        $q->execute([tenant_id(), site_id(), $a, $b]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[] = ['h' => (int)$r['h'], 'bills' => (int)$r['n'], 'total' => \round((float)$r['t'], 2)];
        return $out;
    }

    private static function top(PDO $pdo, string $a, string $b, string $by): array
    {
        $ord = $by === 'qty' ? 'qty' : 'sale';
        $q = $pdo->prepare("SELECT i.product_id, MAX(i.product_name) name, SUM((CASE WHEN i.line_kind='RETURN' THEN -i.qty WHEN i.line_kind='VOID' THEN 0 ELSE i.qty END)) qty, SUM((CASE WHEN i.line_kind='RETURN' THEN -i.line_total WHEN i.line_kind='VOID' THEN 0 ELSE i.line_total END)) sale,
                                   SUM(CASE WHEN COALESCE(p.cost_price,0) > 0 THEN (CASE WHEN i.line_kind='RETURN' THEN -i.line_total WHEN i.line_kind='VOID' THEN 0 ELSE i.line_total END) - (CASE WHEN i.line_kind='RETURN' THEN -i.qty WHEN i.line_kind='VOID' THEN 0 ELSE i.qty END) * p.cost_price ELSE NULL END) profit
               FROM rtl_sale_items i JOIN rtl_sales s ON s.id=i.sale_id LEFT JOIN rtl_products p ON p.id=i.product_id
              WHERE s.tenant_id=? AND s.site_id=? AND s.deleted_at IS NULL AND i.deleted_at IS NULL
                AND s.sold_at >= ? AND s.sold_at < ? + INTERVAL 1 DAY
           GROUP BY i.product_id ORDER BY $ord DESC LIMIT 8");
        $q->execute([tenant_id(), site_id(), $a, $b]);
        return \array_map(fn($r) => ['name' => (string)$r['name'], 'qty' => (float)$r['qty'], 'sale' => \round((float)$r['sale'], 2),
                                     'profit' => $r['profit'] === null ? null : \round((float)$r['profit'], 2)], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function departments(PDO $pdo, string $a, string $b): array
    {
        $q = $pdo->prepare("SELECT COALESCE(d.name,'No department') name, SUM((CASE WHEN i.line_kind='RETURN' THEN -i.line_total WHEN i.line_kind='VOID' THEN 0 ELSE i.line_total END)) t
               FROM rtl_sale_items i JOIN rtl_sales s ON s.id=i.sale_id LEFT JOIN rtl_products p ON p.id=i.product_id
               LEFT JOIN rtl_departments d ON d.id=p.department_id
              WHERE s.tenant_id=? AND s.site_id=? AND s.deleted_at IS NULL AND i.deleted_at IS NULL
                AND s.sold_at >= ? AND s.sold_at < ? + INTERVAL 1 DAY
           GROUP BY name ORDER BY t DESC");
        $q->execute([tenant_id(), site_id(), $a, $b]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC); $out = []; $rest = 0.0; $rn = 0;
        foreach ($rows as $i => $r) { if ($i < 6) $out[] = ['name' => $r['name'], 'total' => \round((float)$r['t'], 2)]; else { $rest += (float)$r['t']; $rn++; } }
        if ($rn) $out[] = ['name' => 'Others ('.$rn.')', 'total' => \round($rest, 2)];
        return $out;
    }

    /** Open accounts (shifts) + counters that closed today. */
    private static function counters(PDO $pdo): array
    {
        $q = $pdo->prepare("SELECT s.*, u.full_name FROM cashier_shifts s LEFT JOIN users u ON u.id=s.cashier_user_id
              WHERE s.tenant_id=? AND s.site_id=? AND s.deleted_at IS NULL AND (s.status='OPEN' OR s.closed_at >= CURDATE())
           ORDER BY s.status='OPEN' DESC, s.opened_at DESC");
        $q->execute([tenant_id(), site_id()]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $open = $s['status'] === 'OPEN';
            /* V232 — a closed account uses the figures saved at closing (no recount) */
            $sum = (!$open && !empty($s['snapshot_json'])) ? (\json_decode((string)$s['snapshot_json'], true) ?: RetailShift::summary($s)) : RetailShift::summary($s);
            if (!empty($s['account_no'])) {   /* V231 account: its OWN last bill */
                $l = $pdo->prepare("SELECT MAX(sold_at) FROM rtl_sales WHERE tenant_id=? AND shift_id=? AND deleted_at IS NULL");
                $l->execute([tenant_id(), $s['id']]);
            } else {
                $l = $pdo->prepare("SELECT MAX(sold_at) FROM rtl_sales WHERE tenant_id=? AND site_id=? AND cashier_user_id=? AND deleted_at IS NULL AND sold_at >= ?"
                                   . ($s['closed_at'] ? " AND sold_at <= ?" : ""));
                $l->execute(\array_merge([tenant_id(), site_id(), $s['cashier_user_id'], $s['opened_at']], $s['closed_at'] ? [$s['closed_at']] : []));
            }
            $out[] = ['counter' => (string)($s['counter_name'] ?: 'Counter'), 'cashier' => (string)($s['full_name'] ?? ''),
                      'shift_no' => (string)(($s['account_no'] ?? '') ?: $s['shift_no']),
                      'opened' => (string)$s['opened_at'], 'closed' => (string)($s['closed_at'] ?? ''), 'bills' => (int)($sum['bills'] ?? 0), 'sale' => (float)($sum['total'] ?? 0),
                      'cash' => $open ? (float)$sum['expected'] : 0.0, 'last' => (string)($l->fetchColumn() ?: ''), 'open' => $open];
        }
        return $out;
    }

    /** Item detail: one item in one month. */
    public static function item(string $pid, int $year, int $month): array
    {
        $pdo = DB::pdo(); $tid = tenant_id();
        $p = $pdo->prepare("SELECT id, name, stock_qty, cost_price, retail_price FROM rtl_products WHERE id=? AND tenant_id=? AND deleted_at IS NULL");
        $p->execute([$pid, $tid]); $it = $p->fetch(PDO::FETCH_ASSOC);
        if (!$it) throw new \RuntimeException('Item not found');
        if ($month < 1 || $month > 12) $month = (int)\date('n');
        if ($year < 2000 || $year > 2100) $year = (int)\date('Y');
        $a = \sprintf('%04d-%02d-01', $year, $month); $b = \date('Y-m-t', \strtotime($a));
        $s = $pdo->prepare("SELECT DAY(s.sold_at) d, SUM((CASE WHEN i.line_kind='RETURN' THEN -i.qty WHEN i.line_kind='VOID' THEN 0 ELSE i.qty END)) q, SUM((CASE WHEN i.line_kind='RETURN' THEN -i.line_total WHEN i.line_kind='VOID' THEN 0 ELSE i.line_total END)) t FROM rtl_sale_items i JOIN rtl_sales s ON s.id=i.sale_id
              WHERE i.tenant_id=? AND i.product_id=? AND i.deleted_at IS NULL AND s.deleted_at IS NULL AND s.sold_at >= ? AND s.sold_at < ? + INTERVAL 1 DAY GROUP BY d");
        $s->execute([$tid, $pid, $a, $b]);
        $sold = []; $sq = 0.0; $st = 0.0; foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) { $sold[(int)$r['d']] = (float)$r['q']; $sq += (float)$r['q']; $st += (float)$r['t']; }
        $g = $pdo->prepare("SELECT DAY(COALESCE(d.bill_date, d.doc_date)) d, SUM(l.qty) q FROM rtl_doc_lines l JOIN rtl_docs d ON d.id=l.doc_id
              WHERE l.tenant_id=? AND l.product_id=? AND l.deleted_at IS NULL AND d.doc_type='GRN' AND d.status='POSTED' AND d.deleted_at IS NULL
                AND COALESCE(d.bill_date, d.doc_date) BETWEEN ? AND ? GROUP BY d");
        $g->execute([$tid, $pid, $a, $b]);
        $bought = []; $bq = 0.0; foreach ($g->fetchAll(PDO::FETCH_ASSOC) as $r) { $bought[(int)$r['d']] = (float)$r['q']; $bq += (float)$r['q']; }
        $last = null;
        try {
            $l = $pdo->prepare("SELECT COALESCE(d.bill_date, d.doc_date) dt, d.supplier_name, l.qty, l.net_amt, l.unit_cost FROM rtl_doc_lines l JOIN rtl_docs d ON d.id=l.doc_id
                  WHERE l.tenant_id=? AND l.product_id=? AND l.deleted_at IS NULL AND d.doc_type='GRN' AND d.status='POSTED' AND d.deleted_at IS NULL
               ORDER BY COALESCE(d.bill_date, d.doc_date) DESC, d.posted_at DESC LIMIT 1");
            $l->execute([$tid, $pid]);
            if ($r = $l->fetch(PDO::FETCH_ASSOC)) {
                $q = (float)$r['qty'];
                $last = ['date' => (string)$r['dt'], 'supplier' => (string)($r['supplier_name'] ?: 'Open market'), 'qty' => $q,
                         'cost' => \round($q > 0 && (float)$r['net_amt'] > 0 ? (float)$r['net_amt'] / $q : (float)$r['unit_cost'], 2)];
            }
        } catch (\Throwable $e) {}
        $dim = (int)\date('t', \strtotime($a)); $daily = [];
        for ($d = 1; $d <= $dim; $d++) $daily[] = ['d' => $d, 'sold' => $sold[$d] ?? 0, 'bought' => $bought[$d] ?? 0];
        $cost = (float)$it['cost_price']; $sale = (float)$it['retail_price'];
        return ['name' => $it['name'], 'year' => $year, 'month' => $month, 'sold' => $sq, 'sold_amount' => \round($st, 2), 'bought' => $bq,
                'stock' => (float)$it['stock_qty'], 'margin' => ($sale > 0 && $cost > 0) ? \round(($sale - $cost) / $sale * 100, 2) : null,
                'last' => $last, 'daily' => $daily];
    }
}

// build: V232 build 2026-12-13
