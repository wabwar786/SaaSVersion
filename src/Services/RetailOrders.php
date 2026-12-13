<?php
namespace Aio\Services;

use Aio\DB;
use Aio\Auth;
use PDO;

/**
 * RetailOrders — Purchase Orders screen (V229). RETAIL ONLY.
 *
 * Only an order list: it never changes stock, cost or a supplier's account.
 * Stored as rtl_docs doc_type 'PO' (the table that already syncs both ways),
 * so Purchase Entry can still load an open order's lines, as before.
 *
 * Status shown on the screen:
 *   Draft     status DRAFT                      (editable)
 *   Printed   status DRAFT + entry_kind PRINTED (sent for approval, locked)
 *   Approved  status POSTED + approved_by       (manager pressed Approve)
 *   Received  a posted Purchase Entry was made from it
 *   Cancelled status CANCELLED
 * Expected cost = the last purchase cost of the item (net per piece), else
 * its cost price. Demand qty is in pieces (base unit).
 */
final class RetailOrders
{
    private static function t(): string { return tenant_id(); }

    public static function boot(): array
    {
        $p = DB::pdo(); $tid = self::t();
        $s = $p->prepare("SELECT id, name FROM suppliers WHERE tenant_id=? AND deleted_at IS NULL ORDER BY name");
        $s->execute([$tid]);
        $d = $p->prepare("SELECT id, name FROM rtl_departments WHERE tenant_id=? AND deleted_at IS NULL ORDER BY sort_order, name");
        $d->execute([$tid]);
        $bz = '';
        try { $q = $p->prepare("SELECT COALESCE(display_name,name) FROM tenants WHERE id=?"); $q->execute([$tid]); $bz = (string)$q->fetchColumn(); } catch (\Throwable $e) {}
        $me = Auth::user() ?? [];
        return ['suppliers' => $s->fetchAll(PDO::FETCH_ASSOC), 'departments' => $d->fetchAll(PDO::FETCH_ASSOC),
                'biz' => $bz, 'me' => (string)($me['full_name'] ?? ''), 'today' => \date('Y-m-d'),
                'is_manager' => Auth::isManager() || Auth::isAdmin()];
    }

    /* ---------------- item info ---------------- */

    /** Barcode, stock, reorder, box size, expected cost and last purchase date for product ids. */
    private static function info(array $ids): array
    {
        $ids = \array_values(\array_unique(\array_filter($ids)));
        if (!$ids) return [];
        $p = DB::pdo(); $tid = self::t();
        $ph = \implode(',', \array_fill(0, \count($ids), '?'));
        $q = $p->prepare("SELECT p.id, p.name, p.stock_qty, p.min_stock, p.max_stock, p.cost_price, un.code unit, d.name dept
                            FROM rtl_products p LEFT JOIN units un ON un.id=p.base_unit_id
                            LEFT JOIN rtl_departments d ON d.id=p.department_id
                           WHERE p.tenant_id=? AND p.id IN ($ph)");
        $q->execute(\array_merge([$tid], $ids));
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[$r['id']] = ['product_id' => $r['id'], 'name' => $r['name'], 'unit' => (string)($r['unit'] ?? ''), 'dept' => (string)($r['dept'] ?? ''),
                'stock' => (float)$r['stock_qty'], 'min' => (float)$r['min_stock'], 'max' => (float)$r['max_stock'],
                'cost' => (float)$r['cost_price'], 'code' => '', 'box' => 1.0, 'last' => ''];
        }
        $b = $p->prepare("SELECT product_id, barcode FROM rtl_product_barcodes WHERE tenant_id=? AND deleted_at IS NULL AND product_id IN ($ph) ORDER BY created_at, id");
        $b->execute(\array_merge([$tid], $ids));
        foreach ($b->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($out[$r['product_id']]) && $out[$r['product_id']]['code'] === '') $out[$r['product_id']]['code'] = $r['barcode'];
        $u = $p->prepare("SELECT product_id, factor FROM rtl_product_uom WHERE tenant_id=? AND deleted_at IS NULL AND product_id IN ($ph) ORDER BY created_at, id");
        $u->execute(\array_merge([$tid], $ids));
        $seen = [];
        foreach ($u->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($seen[$r['product_id']]) && isset($out[$r['product_id']])) { $seen[$r['product_id']] = 1; $out[$r['product_id']]['box'] = \max(1.0, (float)$r['factor']); }
        /* last posted purchase: date + net cost per piece */
        try {
            $l = $p->prepare("SELECT l.product_id, COALESCE(d.bill_date, d.doc_date) dt, l.qty, l.net_amt, l.unit_cost
                                FROM rtl_doc_lines l JOIN rtl_docs d ON d.id=l.doc_id
                               WHERE l.tenant_id=? AND l.product_id IN ($ph) AND l.deleted_at IS NULL
                                 AND d.doc_type='GRN' AND d.status='POSTED' AND d.deleted_at IS NULL
                            ORDER BY COALESCE(d.bill_date, d.doc_date) DESC, d.posted_at DESC");
            $l->execute(\array_merge([$tid], $ids));
            $got = [];
            foreach ($l->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $pid = $r['product_id']; if (isset($got[$pid]) || !isset($out[$pid])) continue; $got[$pid] = 1;
                $out[$pid]['last'] = \substr((string)$r['dt'], 0, 10);
                $qty = (float)$r['qty'];
                $c = ($qty > 0 && (float)$r['net_amt'] > 0) ? (float)$r['net_amt'] / $qty : (float)$r['unit_cost'];
                if ($c > 0) $out[$pid]['cost'] = \round($c, 2);
            }
        } catch (\Throwable $e) { /* no purchase columns yet — cost price stays */ }
        foreach ($out as &$o) {
            $o['suggested'] = $o['max'] > $o['stock'] ? $o['max'] - $o['stock'] : ($o['min'] > $o['stock'] ? $o['min'] - $o['stock'] : 0.0);
        }
        return $out;
    }

    /** Scan / search for the add-item box: exact barcode first, else name words (max 15). */
    public static function find(string $q): array
    {
        $q = \trim(\preg_replace('/\s+/', ' ', $q));
        if ($q === '') return [];
        $p = DB::pdo(); $tid = self::t();
        $e = $p->prepare("SELECT product_id FROM rtl_product_barcodes WHERE tenant_id=? AND barcode=? AND deleted_at IS NULL
                          UNION SELECT product_id FROM rtl_product_uom WHERE tenant_id=? AND barcode=? AND deleted_at IS NULL");
        $e->execute([$tid, $q, $tid, $q]);
        $ids = $e->fetchAll(PDO::FETCH_COLUMN);
        $exact = (bool)$ids;
        if (!$ids) {
            $w = "tenant_id=? AND deleted_at IS NULL"; $a = [$tid];
            foreach (\explode(' ', $q) as $t) if ($t !== '') { $w .= " AND name LIKE ?"; $a[] = '%'.\addcslashes($t, '%_\\').'%'; }
            $s = $p->prepare("SELECT id FROM rtl_products WHERE $w ORDER BY name LIMIT 15"); $s->execute($a);
            $ids = $s->fetchAll(PDO::FETCH_COLUMN);
        }
        $info = self::info($ids); $out = [];
        foreach ($ids as $id) if (isset($info[$id])) $out[] = $info[$id];
        return ['rows' => $out, 'exact' => $exact];
    }

    /** "+ Add low-stock items": by reorder level, or by the last 30 days' sale. */
    public static function suggest(string $by, string $deptId): array
    {
        $p = DB::pdo(); $tid = self::t();
        $dw = $deptId !== '' ? " AND p.department_id=?" : ''; $da = $deptId !== '' ? [$deptId] : [];
        if ($by === 'sale30') {
            $q = $p->prepare("SELECT p.id, SUM((CASE WHEN i.line_kind='RETURN' THEN -i.qty WHEN i.line_kind='VOID' THEN 0 ELSE i.qty END)) sold FROM rtl_sale_items i JOIN rtl_sales s ON s.id=i.sale_id
                                JOIN rtl_products p ON p.id=i.product_id
                               WHERE i.tenant_id=? AND s.sold_at >= ? AND s.deleted_at IS NULL AND i.deleted_at IS NULL
                                 AND p.deleted_at IS NULL $dw
                            GROUP BY p.id HAVING sold > MAX(p.stock_qty) ORDER BY sold DESC LIMIT 300");
            $q->execute(\array_merge([$tid, \date('Y-m-d', \strtotime('-30 days'))], $da));
            $sold = []; foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $sold[$r['id']] = (float)$r['sold'];
            $info = self::info(\array_keys($sold)); $out = [];
            foreach ($sold as $id => $s) if (isset($info[$id])) { $r = $info[$id]; $r['suggested'] = \max(0, $s - \max(0, $r['stock'])); if ($r['suggested'] > 0) $out[] = $r; }
            return $out;
        }
        $q = $p->prepare("SELECT p.id FROM rtl_products p WHERE p.tenant_id=? AND p.deleted_at IS NULL
                             AND p.min_stock > 0 AND p.stock_qty <= p.min_stock $dw ORDER BY p.name LIMIT 300");
        $q->execute(\array_merge([$tid], $da));
        $ids = $q->fetchAll(PDO::FETCH_COLUMN);
        $info = self::info($ids); $out = [];
        foreach ($ids as $id) if (isset($info[$id]) && $info[$id]['suggested'] > 0) $out[] = $info[$id];
        return $out;
    }

    /* ---------------- orders ---------------- */

    private static function state(array $d): string
    {
        if ($d['status'] === 'CANCELLED') return 'cancelled';
        if (!empty($d['received'])) return 'received';
        if ($d['status'] === 'POSTED') return 'approved';
        return ($d['entry_kind'] ?? '') === 'PRINTED' ? 'printed' : 'draft';
    }

    private const RECV = "EXISTS (SELECT 1 FROM rtl_docs g WHERE g.tenant_id=po.tenant_id AND g.doc_type='GRN'
                                  AND g.status='POSTED' AND g.source_doc_id=po.id AND g.deleted_at IS NULL)";

    public static function list(array $f): array
    {
        $p = DB::pdo(); $tid = self::t();
        $w = "po.tenant_id=? AND po.doc_type='PO' AND po.deleted_at IS NULL"; $a = [$tid];
        $q = \trim((string)($f['q'] ?? ''));
        if ($q !== '') {
            $w .= " AND (po.doc_no LIKE ? OR EXISTS (SELECT 1 FROM rtl_doc_lines l WHERE l.doc_id=po.id AND l.deleted_at IS NULL AND l.product_name LIKE ?))";
            $a[] = '%'.\addcslashes($q, '%_\\').'%'; $a[] = '%'.\addcslashes($q, '%_\\').'%';
        }
        $st = (string)($f['status'] ?? '');
        if ($st === 'draft') $w .= " AND po.status='DRAFT' AND COALESCE(po.entry_kind,'')<>'PRINTED'";
        elseif ($st === 'printed') $w .= " AND po.status='DRAFT' AND po.entry_kind='PRINTED' AND NOT ".self::RECV;
        elseif ($st === 'approved') $w .= " AND po.status='POSTED' AND NOT ".self::RECV;
        elseif ($st === 'received') $w .= " AND po.status<>'CANCELLED' AND ".self::RECV;
        elseif ($st === 'cancelled') $w .= " AND po.status='CANCELLED'";
        $s = $p->prepare("SELECT po.id, po.doc_no, po.doc_date, po.supplier_name, po.line_count, po.total, po.status, po.entry_kind,
                                 ".self::RECV." received
                            FROM rtl_docs po WHERE $w ORDER BY po.created_at DESC LIMIT 200");
        $s->execute($a);
        $out = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['id' => $r['id'], 'doc_no' => $r['doc_no'], 'date' => $r['doc_date'], 'supplier' => (string)($r['supplier_name'] ?: 'Open market'),
                      'items' => (int)$r['line_count'], 'total' => (float)$r['total'], 'state' => self::state($r)];
        }
        return $out;
    }

    public static function get(string $id): array
    {
        $p = DB::pdo(); $tid = self::t();
        $q = $p->prepare("SELECT po.*, ".self::RECV." received FROM rtl_docs po WHERE po.id=? AND po.tenant_id=? AND po.doc_type='PO' AND po.deleted_at IS NULL");
        $q->execute([$id, $tid]);
        $d = $q->fetch(PDO::FETCH_ASSOC);
        if (!$d) throw new \RuntimeException('Purchase order not found');
        $l = $p->prepare("SELECT product_id, product_name, qty, unit_cost, line_total FROM rtl_doc_lines WHERE doc_id=? AND tenant_id=? AND deleted_at IS NULL ORDER BY created_at, id");
        $l->execute([$id, $tid]);
        $lines = $l->fetchAll(PDO::FETCH_ASSOC);
        $info = self::info(\array_column($lines, 'product_id'));
        $rows = [];
        foreach ($lines as $x) {
            $r = $info[$x['product_id']] ?? ['product_id' => $x['product_id'], 'name' => $x['product_name'], 'unit' => '', 'stock' => 0, 'min' => 0, 'max' => 0, 'code' => '', 'box' => 1, 'last' => '', 'suggested' => 0, 'dept' => ''];
            $r['qty'] = (float)$x['qty']; $r['cost'] = (float)$x['unit_cost'];
            $rows[] = $r;
        }
        $names = [];
        $uids = \array_filter([$d['created_by'] ?? null, $d['approved_by'] ?? null]);
        if ($uids) {
            $u = $p->prepare("SELECT id, full_name FROM users WHERE id IN (".\implode(',', \array_fill(0, \count($uids), '?')).")");
            $u->execute(\array_values($uids));
            foreach ($u->fetchAll(PDO::FETCH_ASSOC) as $x) $names[$x['id']] = $x['full_name'];
        }
        return ['id' => $d['id'], 'doc_no' => $d['doc_no'], 'date' => $d['doc_date'], 'needed_by' => (string)($d['bill_date'] ?? ''),
                'supplier_id' => (string)($d['supplier_id'] ?? ''), 'supplier' => (string)($d['supplier_name'] ?: 'Open market'),
                'note' => (string)($d['note'] ?? ''), 'total' => (float)$d['total'], 'state' => self::state($d),
                'created_at' => (string)$d['created_at'], 'prepared_by' => $names[$d['created_by'] ?? ''] ?? '',
                'approved_by' => $names[$d['approved_by'] ?? ''] ?? '', 'approved_at' => (string)($d['approved_at'] ?? ''),
                'lines' => $rows];
    }

    private static function nextNo(PDO $p): string
    {
        $tag = RetailPayables::sideTag($p);
        $year = ($tag === '' ? '' : \ltrim($tag, '-').'-').\date('Y');
        $q = $p->prepare("SELECT doc_no FROM rtl_docs WHERE tenant_id=? AND doc_type='PO' AND doc_no LIKE ? ORDER BY doc_no DESC LIMIT 1 FOR UPDATE");
        $q->execute([self::t(), 'PO-'.$year.'-%']);
        $last = (string)$q->fetchColumn();
        for ($n = $last !== '' ? ((int)\substr($last, -4) + 1) : 1, $i = 0; $i < 20; $n++, $i++) {
            $no = 'PO-'.$year.'-'.\str_pad((string)$n, 4, '0', STR_PAD_LEFT);
            $c = $p->prepare("SELECT COUNT(*) FROM rtl_docs WHERE tenant_id=? AND doc_type='PO' AND doc_no=?");
            $c->execute([self::t(), $no]);
            if (!(int)$c->fetchColumn()) return $no;
        }
        return 'PO-'.$year.'-'.\substr(\uuid(), 0, 6);
    }

    private static function dateOk($v): ?string { $v = \trim((string)$v); return \preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null; }

    /** Save a Draft (new or edit). Printed / approved / cancelled orders cannot be changed. */
    public static function save(array $d): array
    {
        $tid = self::t();
        $id = \trim((string)($d['id'] ?? ''));
        $clean = []; $total = 0.0; $seen = [];
        foreach ((array)($d['lines'] ?? []) as $l) {
            $pid = \trim((string)($l['product_id'] ?? '')); $qty = \round((float)($l['qty'] ?? 0), 3); $cost = \round((float)($l['cost'] ?? 0), 4);
            if ($pid === '' || $qty <= 0) continue;
            if ($cost < 0) throw new \RuntimeException('Expected cost cannot be negative');
            if (isset($seen[$pid])) throw new \RuntimeException('The same item is on the order twice');
            $seen[$pid] = 1;
            $clean[] = ['pid' => $pid, 'qty' => $qty, 'cost' => $cost, 'lt' => \round($qty * $cost, 4)];
            $total += $qty * $cost;
        }
        if (!$clean) throw new \RuntimeException('Add at least one item with a demand qty');
        if (\count($clean) > 1000) throw new \RuntimeException('Too many lines on one order (max 1000)');
        $date = self::dateOk($d['doc_date'] ?? '') ?: \date('Y-m-d');
        $need = self::dateOk($d['needed_by'] ?? '');
        $note = \mb_substr(\trim((string)($d['note'] ?? '')), 0, 250);
        $user = Auth::user()['id'] ?? null;
        return DB::tx(function (PDO $p) use ($id, $tid, $clean, $total, $date, $need, $note, $user, $d) {
            $ph = \implode(',', \array_fill(0, \count($clean), '?'));
            $pq = $p->prepare("SELECT id, name FROM rtl_products WHERE tenant_id=? AND deleted_at IS NULL AND id IN ($ph)");
            $pq->execute(\array_merge([$tid], \array_column($clean, 'pid')));
            $names = []; foreach ($pq->fetchAll(PDO::FETCH_ASSOC) as $r) $names[$r['id']] = $r['name'];
            foreach ($clean as $l) if (!isset($names[$l['pid']])) throw new \RuntimeException('An item on the order was not found');
            $supId = \trim((string)($d['supplier_id'] ?? '')) ?: null; $supNm = '';
            if ($supId) {
                $sq = $p->prepare("SELECT name FROM suppliers WHERE id=? AND tenant_id=? AND deleted_at IS NULL"); $sq->execute([$supId, $tid]);
                $supNm = (string)($sq->fetchColumn() ?: ''); if ($supNm === '') throw new \RuntimeException('Supplier not found');
            }
            if ($id === '') {
                $id = \uuid();
                $p->prepare("INSERT INTO rtl_docs(id,tenant_id,site_id,doc_type,doc_no,doc_date,status,supplier_id,supplier_name,line_count,subtotal,discount,tax_amount,total,note,created_by,bill_date)
                             VALUES(?,?,?,'PO',?,?,'DRAFT',?,?,?,?,0,0,?,?,?,?)")
                  ->execute([$id, $tid, site_id(), self::nextNo($p), $date, $supId, $supNm ?: null, \count($clean), \round($total, 4), \round($total, 4), $note, $user, $need]);
            } else {
                $s = $p->prepare("SELECT status, entry_kind FROM rtl_docs WHERE id=? AND tenant_id=? AND doc_type='PO' AND deleted_at IS NULL FOR UPDATE");
                $s->execute([$id, $tid]); $cur = $s->fetch(PDO::FETCH_ASSOC);
                if (!$cur) throw new \RuntimeException('Purchase order not found');
                if ($cur['status'] !== 'DRAFT' || ($cur['entry_kind'] ?? '') === 'PRINTED') throw new \RuntimeException('Only a Draft order can be changed. This one is already printed / approved / cancelled.');
                $p->prepare("UPDATE rtl_docs SET doc_date=?, supplier_id=?, supplier_name=?, line_count=?, subtotal=?, total=?, note=?, bill_date=?, updated_at=NOW(6), row_version=row_version+1 WHERE id=? AND tenant_id=?")
                  ->execute([$date, $supId, $supNm ?: null, \count($clean), \round($total, 4), \round($total, 4), $note, $need, $id, $tid]);
                /* lines are replaced (Purchase Entry reads every line of the order, so
                   old ones are removed); each removal leaves a sync tombstone. */
                $ol = $p->prepare("SELECT id FROM rtl_doc_lines WHERE doc_id=? AND tenant_id=?"); $ol->execute([$id, $tid]);
                foreach ($ol->fetchAll(PDO::FETCH_COLUMN) as $lid) DeleteService::tombstone($p, 'rtl_doc_lines', (string)$lid, 'PO line replaced');
                $p->prepare("DELETE FROM rtl_doc_lines WHERE doc_id=? AND tenant_id=?")->execute([$id, $tid]);
            }
            $ins = $p->prepare("INSERT INTO rtl_doc_lines(id,tenant_id,doc_id,product_id,product_name,qty,unit_cost,line_total) VALUES(?,?,?,?,?,?,?,?)");
            foreach ($clean as $l) $ins->execute([\uuid(), $tid, $id, $l['pid'], $names[$l['pid']], $l['qty'], $l['cost'], $l['lt']]);
            try { Audit::log('SAVE', 'retail_po', ['id' => $id]); } catch (\Throwable $e) {}
            return self::get($id);
        });
    }

    /** Print: the first print locks the order ("Printed"); later prints are DUPLICATE. */
    public static function printed(string $id): array
    {
        $tid = self::t(); $p = DB::pdo();
        $s = $p->prepare("SELECT status, entry_kind FROM rtl_docs WHERE id=? AND tenant_id=? AND doc_type='PO' AND deleted_at IS NULL");
        $s->execute([$id, $tid]); $cur = $s->fetch(PDO::FETCH_ASSOC);
        if (!$cur) throw new \RuntimeException('Purchase order not found');
        if ($cur['status'] === 'CANCELLED') throw new \RuntimeException('This order is cancelled');
        $dup = ($cur['entry_kind'] ?? '') === 'PRINTED' || $cur['status'] === 'POSTED';
        if (!$dup) $p->prepare("UPDATE rtl_docs SET entry_kind='PRINTED', updated_at=NOW(6), row_version=row_version+1 WHERE id=? AND tenant_id=?")->execute([$id, $tid]);
        try { Audit::log($dup ? 'REPRINT' : 'PRINT', 'retail_po', ['id' => $id]); } catch (\Throwable $e) {}
        return self::get($id) + ['duplicate' => $dup];
    }

    public static function approve(string $id): array
    {
        if (!(Auth::isManager() || Auth::isAdmin())) throw new \RuntimeException('Only a manager or the owner can approve an order');
        $tid = self::t(); $p = DB::pdo();
        $s = $p->prepare("SELECT status FROM rtl_docs WHERE id=? AND tenant_id=? AND doc_type='PO' AND deleted_at IS NULL");
        $s->execute([$id, $tid]); $st = $s->fetchColumn();
        if ($st === false) throw new \RuntimeException('Purchase order not found');
        if ($st !== 'DRAFT') throw new \RuntimeException($st === 'POSTED' ? 'Already approved' : 'This order is cancelled');
        $p->prepare("UPDATE rtl_docs SET status='POSTED', entry_kind='PRINTED', approved_by=?, approved_at=NOW(6), updated_at=NOW(6), row_version=row_version+1 WHERE id=? AND tenant_id=?")
          ->execute([Auth::user()['id'] ?? null, $id, $tid]);
        try { Audit::log('APPROVE', 'retail_po', ['id' => $id]); } catch (\Throwable $e) {}
        return self::get($id);
    }

    public static function cancel(string $id): array
    {
        $tid = self::t(); $p = DB::pdo();
        $d = self::get($id);
        if ($d['state'] === 'cancelled') throw new \RuntimeException('Already cancelled');
        if ($d['state'] === 'received') throw new \RuntimeException('Goods are already received against this order');
        if ($d['state'] === 'approved' && !(Auth::isManager() || Auth::isAdmin())) throw new \RuntimeException('Only a manager or the owner can cancel an approved order');
        $p->prepare("UPDATE rtl_docs SET status='CANCELLED', updated_at=NOW(6), row_version=row_version+1 WHERE id=? AND tenant_id=?")->execute([$id, $tid]);
        try { Audit::log('CANCEL', 'retail_po', ['id' => $id]); } catch (\Throwable $e) {}
        return self::get($id);
    }
}

// build: V232 build 2026-12-13
