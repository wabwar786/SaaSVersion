<?php
namespace Aio\Services;

use Aio\Auth;
use Aio\DB;
use PDO;

/* ============================================================
   V226 — ITEM REFUND (restaurant).

   A closed bill stays as it was. A refund is its own record:
     order_refunds       one per refund (R-0001), with its money split
                         into items / discount / service / tax the same
                         way as the bill, the account (shift) the money
                         left from, the way it went back, the reason,
                         the manager who approved it;
     order_refund_items  which lines and how many.
   Reports and the cash drawer subtract refunds by the refund's own date
   and account, so yesterday's bill refunded today comes out of today.
   Both tables sync like payments (shop PC <-> cloud).
   ============================================================ */
final class RefundService
{
    public const TABLES = ['order_refunds', 'order_refund_items'];
    private static bool $ready = false;

    public static function ensureSchema(): void
    {
        if (self::$ready) return;
        $p = DB::pdo();
        /* V240 — "CREATE TABLE IF NOT EXISTS" MySQL mein table pehle se ho
           tab bhi chalu transaction ko khamoshi se COMMIT kar deta hai.
           Shift band karte waqt yeh report ke andar (transaction ke beech)
           chalta tha: account band ho jata, magar aakhri commit par
           "There is no active transaction" aata aur POS ko report nahi
           milti. Ab tables mojood hon to koi DDL nahi chalta. */
        try {
            $q = $p->query("SELECT COUNT(*) FROM information_schema.TABLES
                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('order_refunds','order_refund_items')");
            if ((int)$q->fetchColumn() === 2) { self::$ready = true; return; }
        } catch (\Throwable $e) {}
        if ($p->inTransaction()) return;   /* DDL transaction ke beech kabhi nahi */
        $p->exec("CREATE TABLE IF NOT EXISTS order_refunds (
            id char(36) NOT NULL PRIMARY KEY,
            tenant_id char(36) NOT NULL,
            site_id char(36) NOT NULL,
            order_id char(36) NOT NULL,
            refund_no varchar(40) NOT NULL,
            shift_id char(36) DEFAULT NULL,
            method_type varchar(20) NOT NULL DEFAULT 'CASH',
            items_amount decimal(18,4) NOT NULL DEFAULT 0,
            discount_amount decimal(18,4) NOT NULL DEFAULT 0,
            service_amount decimal(18,4) NOT NULL DEFAULT 0,
            delivery_amount decimal(18,4) NOT NULL DEFAULT 0,
            tax_amount decimal(18,4) NOT NULL DEFAULT 0,
            total decimal(18,4) NOT NULL DEFAULT 0,
            reason varchar(80) NOT NULL DEFAULT '',
            note varchar(300) DEFAULT NULL,
            restock tinyint(1) NOT NULL DEFAULT 0,
            approved_by_user_id char(36) DEFAULT NULL,
            approved_by_name varchar(120) DEFAULT NULL,
            created_by_user_id char(36) DEFAULT NULL,
            created_by_name varchar(120) DEFAULT NULL,
            status varchar(20) NOT NULL DEFAULT 'DONE',
            refunded_at datetime(6) NOT NULL DEFAULT current_timestamp(6),
            created_at datetime(6) NOT NULL DEFAULT current_timestamp(6),
            updated_at datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
            row_version bigint unsigned NOT NULL DEFAULT 1,
            origin_node_id char(36) DEFAULT NULL,
            deleted_at datetime(6) DEFAULT NULL,
            UNIQUE KEY ux_refund_no (site_id, refund_no),
            KEY ix_refund_order (order_id),
            KEY ix_refund_site_at (site_id, refunded_at),
            KEY ix_refund_shift (shift_id)
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $p->exec("CREATE TABLE IF NOT EXISTS order_refund_items (
            id char(36) NOT NULL PRIMARY KEY,
            tenant_id char(36) NOT NULL,
            site_id char(36) NOT NULL,
            refund_id char(36) NOT NULL,
            order_id char(36) NOT NULL,
            order_item_id char(36) NOT NULL,
            menu_item_id char(36) DEFAULT NULL,
            item_name varchar(200) NOT NULL DEFAULT '',
            qty decimal(18,6) NOT NULL DEFAULT 0,
            unit_price decimal(18,4) NOT NULL DEFAULT 0,
            amount decimal(18,4) NOT NULL DEFAULT 0,
            created_at datetime(6) NOT NULL DEFAULT current_timestamp(6),
            updated_at datetime(6) NOT NULL DEFAULT current_timestamp(6) ON UPDATE current_timestamp(6),
            row_version bigint unsigned NOT NULL DEFAULT 1,
            origin_node_id char(36) DEFAULT NULL,
            KEY ix_ri_refund (refund_id),
            KEY ix_ri_order_item (order_item_id),
            KEY ix_ri_order (order_id)
          ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::$ready = true;
    }

    /** Refunded qty per order line. */
    private static function refundedQty(PDO $p, string $orderId): array
    {
        $q = $p->prepare("SELECT ri.order_item_id, SUM(ri.qty) q FROM order_refund_items ri
                            JOIN order_refunds r ON r.id = ri.refund_id
                           WHERE ri.order_id=? AND r.deleted_at IS NULL AND r.status='DONE'
                           GROUP BY ri.order_item_id");
        $q->execute([$orderId]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['order_item_id']] = (float)$r['q'];
        return $out;
    }

    /** Everything the bill view shows. */
    public static function bill(string $orderId): array
    {
        self::ensureSchema();
        $p = DB::pdo();
        [$sw, $sa] = Scope::orderWhere('o');
        $q = $p->prepare("SELECT o.*, COALESCE(u.full_name,'-') cashier, dt.display_name table_name,
                                 cs.shift_no, cs.shift_seq, cs.status shift_status
                            FROM orders o
                            LEFT JOIN users u ON u.id = o.created_by_user_id
                            LEFT JOIN dining_tables dt ON dt.id = o.table_id
                            LEFT JOIN cashier_shifts cs ON cs.id = o.shift_id
                           WHERE o.id=? AND o.site_id=? AND $sw LIMIT 1");
        $q->execute(array_merge([$orderId, site_id()], $sa));
        $o = $q->fetch(PDO::FETCH_ASSOC);
        if (!$o) throw new \RuntimeException('Bill not found.');

        $done = self::refundedQty($p, $orderId);
        $iq = $p->prepare("SELECT id, menu_item_id, item_name_snapshot name, variant_name_snapshot variant, kitchen_note,
                                  qty, unit_price, line_total
                             FROM order_items WHERE order_id=? AND status<>'VOID' AND qty>0 ORDER BY created_at, id");
        $iq->execute([$orderId]);
        $items = [];
        foreach ($iq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rq = $done[(string)$r['id']] ?? 0.0;
            $items[] = ['id' => $r['id'],
                'name' => (string)$r['name'] . ($r['variant'] ? ' (' . $r['variant'] . ')' : ''),
                'note' => (string)($r['kitchen_note'] ?? ''),
                'qty' => (float)$r['qty'], 'price' => (float)$r['unit_price'], 'amount' => (float)$r['line_total'],
                'refunded' => $rq, 'left' => max(0, round((float)$r['qty'] - $rq, 6))];
        }

        $pq = $p->prepare("SELECT GROUP_CONCAT(DISTINCT pm.name ORDER BY pm.name SEPARATOR ', ')
                             FROM payments py JOIN payment_methods pm ON pm.id = py.payment_method_id
                            WHERE py.order_id=? AND py.status<>'CANCELLED'");
        $pq->execute([$orderId]);

        $rq = $p->prepare("SELECT r.*, (SELECT GROUP_CONCAT(CONCAT(TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM ri.qty)),' × ',ri.item_name) SEPARATOR ', ')
                                          FROM order_refund_items ri WHERE ri.refund_id = r.id) items
                             FROM order_refunds r WHERE r.order_id=? AND r.deleted_at IS NULL ORDER BY r.refunded_at");
        $rq->execute([$orderId]);
        $refunds = array_map(fn($r) => [
            'no' => (string)$r['refund_no'], 'at' => substr((string)$r['refunded_at'], 0, 16), 'total' => (float)$r['total'],
            'method' => (string)$r['method_type'], 'reason' => (string)$r['reason'], 'note' => (string)($r['note'] ?? ''),
            'items' => (string)($r['items'] ?? ''), 'by' => (string)($r['approved_by_name'] ?? ''), 'restock' => (bool)$r['restock'],
        ], $rq->fetchAll(PDO::FETCH_ASSOC));
        $refTotal = array_sum(array_column($refunds, 'total'));

        return [
            'id' => $o['id'], 'bill_no' => bill_show((string)$o['bill_no']), 'bill_raw' => (string)$o['bill_no'],
            'status' => strtoupper((string)$o['order_status']),
            'at' => substr((string)($o['closed_at'] ?: $o['created_at']), 0, 16),
            'cashier' => (string)$o['cashier'], 'mode' => (string)($o['service_mode'] ?? ''),
            'table' => (string)($o['table_name'] ?? ''),
            'account' => $o['shift_no'] ? acct_show($o['shift_seq'] ?? null, (string)$o['shift_no']) : '',
            'account_open' => strtoupper((string)($o['shift_status'] ?? '')) === 'OPEN',
            'paid_by' => (string)($pq->fetchColumn() ?: ''),
            'subtotal' => (float)$o['subtotal'], 'discount' => (float)$o['discount_amount'],
            'service' => (float)$o['service_charge'], 'delivery' => (float)($o['delivery_charge'] ?? 0),
            'tax' => (float)$o['tax_amount'], 'total' => (float)$o['grand_total'],
            'items' => $items, 'refunds' => $refunds, 'refunded_total' => round($refTotal, 2),
            'left_total' => round((float)$o['grand_total'] - $refTotal, 2),
        ];
    }

    /**
     * Make a refund. $lines = [['id' => order_item_id, 'qty' => n], ...].
     * The money follows the bill: items x (discount, service, tax share).
     * When everything still on the bill comes back, the refund is exactly
     * what is left of the bill (no rounding left over).
     */
    public static function create(string $orderId, array $lines, array $opt, array $mgr): array
    {
        self::ensureSchema();
        $reason = substr(trim((string)($opt['reason'] ?? '')), 0, 80);
        if ($reason === '') throw new \RuntimeException('Choose a reason.');
        $method = strtoupper((string)($opt['method'] ?? 'CASH')) === 'CASH' ? 'CASH' : 'CARD';
        $restock = !empty($opt['restock']);
        $note = substr(trim((string)($opt['note'] ?? '')), 0, 300);
        $u = Auth::user() ?? [];

        return DB::tx(function (PDO $p) use ($orderId, $lines, $reason, $method, $restock, $note, $mgr, $u) {
            $p->prepare("SELECT id FROM sites WHERE id=? FOR UPDATE")->execute([site_id()]);
            $q = $p->prepare("SELECT * FROM orders WHERE id=? AND site_id=? FOR UPDATE");
            $q->execute([$orderId, site_id()]);
            $o = $q->fetch(PDO::FETCH_ASSOC);
            if (!$o) throw new \RuntimeException('Bill not found.');
            $st = strtoupper((string)$o['order_status']);
            if ($st === 'VOID') throw new \RuntimeException('This bill is voided — nothing to refund.');
            if (!in_array($st, ['CLOSED', 'PAID'], true)) throw new \RuntimeException('Only a closed (paid) bill can be refunded.');

            $done = self::refundedQty($p, $orderId);
            $iq = $p->prepare("SELECT id, menu_item_id, item_name_snapshot name, variant_name_snapshot variant, qty, unit_price, line_total
                                 FROM order_items WHERE order_id=? AND status<>'VOID' AND qty>0");
            $iq->execute([$orderId]);
            $all = [];
            foreach ($iq->fetchAll(PDO::FETCH_ASSOC) as $r) $all[(string)$r['id']] = $r;

            $pick = []; $base = 0.0; $leftAfter = 0.0;
            foreach ($lines as $l) {
                $id = (string)($l['id'] ?? ''); $n = round((float)($l['qty'] ?? 0), 6);
                if ($n <= 0) continue;
                if (!isset($all[$id])) throw new \RuntimeException('An item is not on this bill.');
                $r = $all[$id]; $left = (float)$r['qty'] - ($done[$id] ?? 0);
                if ($n > $left + 1e-6) throw new \RuntimeException('Only '.rtrim(rtrim(number_format($left, 3, '.', ''), '0'), '.').' × '.$r['name'].' can still be refunded.');
                $unit = (float)$r['qty'] > 0 ? (float)$r['line_total'] / (float)$r['qty'] : (float)$r['unit_price'];
                $pick[$id] = ['row' => $r, 'qty' => $n, 'amount' => round($unit * $n, 4)];
                $base += $unit * $n;
            }
            if (!$pick) throw new \RuntimeException('Choose at least one item to refund.');
            foreach ($all as $id => $r) {
                $left = (float)$r['qty'] - ($done[$id] ?? 0) - ($pick[$id]['qty'] ?? 0);
                if ($left > 1e-6) $leftAfter += $left;
            }

            $sub = (float)$o['subtotal'];
            $ratio = $sub > 0 ? min(1, $base / $sub) : 0;
            $prev = $p->prepare("SELECT COALESCE(SUM(total),0), COALESCE(SUM(tax_amount),0), COALESCE(SUM(discount_amount),0),
                                        COALESCE(SUM(service_amount),0), COALESCE(SUM(delivery_amount),0), COALESCE(SUM(items_amount),0)
                                   FROM order_refunds WHERE order_id=? AND deleted_at IS NULL AND status='DONE'");
            $prev->execute([$orderId]);
            [$pT, $pTax, $pDisc, $pSvc, $pDel, $pItems] = array_map('floatval', $prev->fetch(PDO::FETCH_NUM));
            if ($leftAfter <= 1e-6) {
                /* last items back: exactly what is left of the bill */
                $items = round($sub - $pItems, 2);
                $disc = round((float)$o['discount_amount'] - $pDisc, 2);
                $svc = round((float)$o['service_charge'] - $pSvc, 2);
                $del = round((float)($o['delivery_charge'] ?? 0) - $pDel, 2);
                $tax = round((float)$o['tax_amount'] - $pTax, 2);
                $total = round((float)$o['grand_total'] - $pT, 2);
            } else {
                $items = round($base, 2);
                $disc = round((float)$o['discount_amount'] * $ratio, 2);
                $svc = round((float)$o['service_charge'] * $ratio, 2);
                $del = 0.0;   /* delivery comes back only with the last items */
                $tax = round((float)$o['tax_amount'] * $ratio, 2);
                $total = round(((float)$o['grand_total'] - (float)($o['delivery_charge'] ?? 0)) * $ratio, 2);
            }
            if ($total <= 0) throw new \RuntimeException('Nothing left to refund on this bill.');

            /* The money leaves an open account (drawer). Cash: required. */
            $sq = $p->prepare("SELECT id FROM cashier_shifts WHERE site_id=? AND status='OPEN' AND deleted_at IS NULL
                                ORDER BY (cashier_user_id=?) DESC, opened_at DESC LIMIT 1");
            $sq->execute([site_id(), (string)($u['id'] ?? '')]);
            $shift = $sq->fetchColumn() ?: null;
            if ($method === 'CASH' && !$shift) {
                throw new \RuntimeException('Cash comes out of a drawer: open an account on the POS first, then refund.');
            }

            $pre = PageData::billPrefix();
            /* Only this computer's own numbers (cloud: R-0001, shop PC: R-L1-0001);
               refunds synced from another computer never move the count. */
            $nq = $p->prepare("SELECT refund_no FROM order_refunds WHERE site_id=? AND refund_no REGEXP ? ORDER BY LENGTH(refund_no) DESC, refund_no DESC LIMIT 1");
            $nq->execute([site_id(), '^R-'.preg_quote($pre, '/').'[0-9]+$']);
            $last = (string)($nq->fetchColumn() ?: '');
            $seq = $last !== '' ? ((int)substr($last, strlen('R-'.$pre)) + 1) : 1;
            $no = 'R-'.$pre.str_pad((string)$seq, 4, '0', STR_PAD_LEFT);

            $rid = uuid();
            $origin = (string)(cfg('app.node_id') ?: '') ?: null;
            $p->prepare("INSERT INTO order_refunds(id,tenant_id,site_id,order_id,refund_no,shift_id,method_type,items_amount,discount_amount,
                               service_amount,delivery_amount,tax_amount,total,reason,note,restock,approved_by_user_id,approved_by_name,
                               created_by_user_id,created_by_name,status,refunded_at,origin_node_id)
                         VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'DONE',NOW(6),?)")
              ->execute([$rid, tenant_id(), site_id(), $orderId, $no, $shift, $method, $items, $disc, $svc, $del, $tax, $total,
                         $reason, $note !== '' ? $note : null, $restock ? 1 : 0, $mgr['id'] ?? null, $mgr['manager'] ?? null,
                         $u['id'] ?? null, substr((string)($u['full_name'] ?? ''), 0, 120), $origin]);
            $ins = $p->prepare("INSERT INTO order_refund_items(id,tenant_id,site_id,refund_id,order_id,order_item_id,menu_item_id,item_name,qty,unit_price,amount,origin_node_id)
                                VALUES(?,?,?,?,?,?,?,?,?,?,?,?)");
            $slipItems = [];
            foreach ($pick as $id => $x) {
                $r = $x['row'];
                $name = (string)$r['name'] . ($r['variant'] ? ' (' . $r['variant'] . ')' : '');
                $ins->execute([uuid(), tenant_id(), site_id(), $rid, $orderId, $id, $r['menu_item_id'], substr($name, 0, 200),
                               $x['qty'], (float)$r['unit_price'], $x['amount'], $origin]);
                $slipItems[] = ['name' => $name, 'qty' => $x['qty'], 'amount' => $x['amount']];
            }

            /* Stock back only when asked (cooked food is usually thrown away). */
            $stockLines = 0;
            if ($restock) {
                try {
                    $back = [];
                    $lq = $p->prepare("SELECT stl.inventory_item_id item_id, stl.stock_location_id loc, stl.qty_change qty, stl.unit_cost cost, stl.source_order_item_id oi
                                         FROM stock_transactions st JOIN stock_transaction_lines stl ON stl.stock_transaction_id = st.id
                                        WHERE st.reference_type='ORDER' AND st.reference_id=? AND stl.source_order_item_id IS NOT NULL");
                    $lq->execute([$orderId]);
                    foreach ($lq->fetchAll(PDO::FETCH_ASSOC) as $l) {
                        $oi = (string)$l['oi']; if (!isset($pick[$oi])) continue;
                        $share = $pick[$oi]['qty'] / max(1e-9, (float)$pick[$oi]['row']['qty']);
                        $qty = -(float)$l['qty'] * $share;
                        if (abs($qty) < 1e-9) continue;
                        $back[] = (object)['item_id' => $l['item_id'], 'location_id' => $l['loc'], 'qty' => $qty,
                                           'unit_cost' => (float)$l['cost'], 'source_order_item_id' => $oi];
                    }
                    if ($back) { InventoryService::postMovement($p, 'REFUND_RETURN', 'REFUND', $rid, $no, $back, $u['id'] ?? null); $stockLines = count($back); }
                } catch (\Throwable $e) { /* stock is best-effort, the refund stands */ }
            }

            Audit::log('REFUND', 'pos', ['id' => $orderId, 'label' => $no.' on bill '.bill_show((string)$o['bill_no']).' Rs '.round($total)
                .' ('.$method.', '.$reason.')'.(isset($mgr['manager']) ? ' approved by '.$mgr['manager'] : '')]);

            return ['refund_no' => $no, 'total' => $total, 'method' => $method, 'stock_lines' => $stockLines,
                    'slip' => self::slipLines($o, $no, $slipItems, $items, $disc, $svc, $del, $tax, $total, $method, $reason, $note, $restock,
                                              (string)($mgr['manager'] ?? ''), (string)($u['full_name'] ?? ''), round($pT + $total, 2)),
                    'message' => $no.': Rs '.number_format($total, 0).' refunded ('.($method === 'CASH' ? 'cash' : 'card / online').').'];
        });
    }

    /** Lines for the 80 mm refund slip (same format as the POS bill). */
    private static function slipLines(array $o, string $no, array $items, float $base, float $disc, float $svc, float $del, float $tax,
                                      float $total, string $method, string $reason, string $note, bool $restock,
                                      string $mgr, string $by, float $refundedSoFar): array
    {
        $m = fn($v) => number_format((float)$v, 0);
        $name = '';
        try { $q = DB::pdo()->prepare("SELECT name FROM sites WHERE id=?"); $q->execute([site_id()]); $name = (string)$q->fetchColumn(); } catch (\Throwable $e) {}
        $L = [];
        if ($name !== '') $L[] = ['t' => $name, 'a' => 'C', 'b' => 1];
        $L[] = ['sep' => 1];
        $L[] = ['t' => 'REFUND', 'a' => 'C', 'b' => 1, 'h' => 1];
        $L[] = ['t' => $no, 'a' => 'C'];
        $L[] = ['sep' => 1];
        $L[] = ['lr' => ['Against bill', bill_show((string)$o['bill_no'])]];
        $L[] = ['lr' => ['Bill date', substr((string)($o['closed_at'] ?: $o['created_at']), 0, 16)]];
        $L[] = ['lr' => ['Refund date', date('Y-m-d H:i')]];
        if ($by !== '') $L[] = ['lr' => ['By', $by]];
        if ($mgr !== '') $L[] = ['lr' => ['Approved by', $mgr]];
        $L[] = ['sep' => 1];
        foreach ($items as $i) $L[] = ['lr' => [rtrim(rtrim(number_format($i['qty'], 3, '.', ''), '0'), '.').' x '.$i['name'], $m($i['amount'])]];
        $L[] = ['sep' => 1];
        $L[] = ['lr' => ['Items', $m($base)]];
        if (abs($disc) >= 0.5) $L[] = ['lr' => ['Discount (share)', '-'.$m($disc)]];
        if (abs($svc) >= 0.5) $L[] = ['lr' => ['Service (share)', $m($svc)]];
        if (abs($del) >= 0.5) $L[] = ['lr' => ['Delivery', $m($del)]];
        if (abs($tax) >= 0.5) $L[] = ['lr' => ['Tax (share)', $m($tax)]];
        $L[] = ['lr' => ['REFUND', 'Rs '.$m($total)], 'b' => 1, 'h' => 1];
        $L[] = ['lr' => ['Paid back as', $method === 'CASH' ? 'Cash' : 'Card / online']];
        $L[] = ['sep' => 1];
        $L[] = ['t' => 'Reason: '.$reason.($note !== '' ? ' - '.$note : '')];
        $L[] = ['t' => 'Stock: '.($restock ? 'returned' : 'not returned')];
        $L[] = ['sep' => 1];
        $L[] = ['lr' => ['Bill total', $m($o['grand_total'])]];
        $L[] = ['lr' => ['Refunded so far', $m($refundedSoFar)]];
        $L[] = ['lr' => ['Bill now', $m((float)$o['grand_total'] - $refundedSoFar)], 'b' => 1];
        $L[] = ['t' => ' '];
        $L[] = ['t' => 'Customer sign: ____________'];
        $L[] = ['t' => 'Software by Wabwar Software House @ 0342-5095104', 'a' => 'C'];
        return $L;
    }

    /* ---------- money pieces for reports and the drawer ---------- */

    /** Cash refunds paid out of one account (shift). */
    public static function cashForShift(string $shiftId): float
    {
        if ($shiftId === '') return 0.0;
        try {
            self::ensureSchema();
            $q = DB::pdo()->prepare("SELECT COALESCE(SUM(total),0) FROM order_refunds WHERE shift_id=? AND method_type='CASH' AND status='DONE' AND deleted_at IS NULL");
            $q->execute([$shiftId]);
            return (float)$q->fetchColumn();
        } catch (\Throwable $e) { return 0.0; }
    }

    /** All refunds of one account, by method type (CASH / CARD). */
    public static function byMethodForShift(string $shiftId): array
    {
        $out = [];
        if ($shiftId === '') return $out;
        try {
            self::ensureSchema();
            $q = DB::pdo()->prepare("SELECT method_type, COALESCE(SUM(total),0) a, COUNT(*) n FROM order_refunds
                                      WHERE shift_id=? AND status='DONE' AND deleted_at IS NULL GROUP BY method_type");
            $q->execute([$shiftId]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['method_type']] = ['amount' => (float)$r['a'], 'count' => (int)$r['n']];
        } catch (\Throwable $e) {}
        return $out;
    }
}

// build: V240 build 2026-12-20
