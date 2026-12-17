<?php
namespace Aio\Services;

use Aio\DB;
use Aio\Auth;
use PDO;

/**
 * RetailPurchaseReturn — Purchase Return screen (V218). RETAIL ONLY.
 *
 * Same screen and the same line calculation as Purchase Entry
 * (RetailPurchase::calcLine): Qty, Price, Disc before GST, GST, Disc after
 * GST, Advance tax, Net amount. Stored as rtl_docs doc_type = PRET with
 * entry_kind = 'PRETURN' and posted through the one posting engine
 * (RetailDocs::postInTx): stock goes down, the supplier ledger gets a
 * PURCH_RET debit of the return total.
 *
 * AGAINST A BILL (optional)
 * source_doc_id = the posted purchase (GRN). Only items on that bill can be
 * returned, and never more than bought minus what earlier posted returns of
 * the same bill already took. That bill's balance in Supplier Payment goes
 * down by the return total (RetailPayables::openItems "Returns").
 *
 * WITHOUT A BILL
 * Allowed. The supplier's balance goes down; Supplier Payment uses the
 * amount against the oldest unpaid bill (RetailPayables::openItems).
 */
final class RetailPurchaseReturn
{
    public const KIND = 'PRETURN';

    /** Posted purchases of a supplier that still have something to return. */
    public static function bills(string $supplierId): array
    {
        RetailPurchase::ensureSchema();
        $tid = tenant_id();
        $q = DB::pdo()->prepare(
            "SELECT d.id, d.doc_no, d.ref_no, COALESCE(d.bill_date, d.doc_date) bill_date, d.total, d.line_count,
                    (SELECT COALESCE(SUM(r.total),0) FROM rtl_docs r WHERE r.tenant_id=d.tenant_id AND r.source_doc_id=d.id
                       AND r.doc_type='PRET' AND r.status='POSTED' AND r.deleted_at IS NULL) returned
               FROM rtl_docs d
              WHERE d.tenant_id=? AND d.supplier_id=? AND d.doc_type='GRN' AND d.status='POSTED' AND d.deleted_at IS NULL
              ORDER BY COALESCE(d.bill_date, d.doc_date) DESC, d.posted_at DESC LIMIT 200");
        $q->execute([$tid, $supplierId]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['total'] = (float)$r['total']; $r['returned'] = (float)$r['returned'];
            $out[] = $r;
        }
        return $out;
    }

    /**
     * What is left to return on a bill, per product:
     * [pid => ['left'=>qty, 'bought'=>qty, 'line'=>first bill line]].
     */
    private static function left(PDO $p, string $billId, string $exceptDoc = ''): array
    {
        $tid = tenant_id();
        $q = $p->prepare("SELECT * FROM rtl_doc_lines WHERE doc_id=? AND tenant_id=? AND deleted_at IS NULL ORDER BY created_at");
        $q->execute([$billId, $tid]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $pid = (string)$l['product_id'];
            if (!isset($out[$pid])) $out[$pid] = ['bought' => 0.0, 'left' => 0.0, 'line' => $l, 'name' => (string)$l['product_name']];
            $out[$pid]['bought'] += (float)$l['qty'];
        }
        $r = $p->prepare("SELECT l.product_id, SUM(l.qty) q FROM rtl_doc_lines l JOIN rtl_docs d ON d.id=l.doc_id
                           WHERE d.tenant_id=? AND d.source_doc_id=? AND d.doc_type='PRET' AND d.status='POSTED'
                             AND d.deleted_at IS NULL AND l.deleted_at IS NULL AND d.id<>? GROUP BY l.product_id");
        $r->execute([$tid, $billId, $exceptDoc]);
        $taken = $r->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($out as $pid => &$o) $o['left'] = \max(0.0, \round($o['bought'] - (float)($taken[$pid] ?? 0), 4));
        return $out;
    }

    private static function bill(PDO $p, string $billId, string $supplierId): array
    {
        $q = $p->prepare("SELECT id, doc_no, ref_no, supplier_id, status, doc_type FROM rtl_docs WHERE id=? AND tenant_id=? AND deleted_at IS NULL");
        $q->execute([$billId, tenant_id()]);
        $b = $q->fetch(PDO::FETCH_ASSOC);
        if (!$b || $b['doc_type'] !== 'GRN' || $b['status'] !== 'POSTED') throw new \RuntimeException('Purchase bill not found');
        if ($supplierId !== '' && $b['supplier_id'] !== $supplierId) throw new \RuntimeException('This bill belongs to another supplier');
        return $b;
    }

    /** Bill lines for "Load items": same rates / discounts / taxes, qty = what is left. */
    public static function billLines(string $billId, string $exceptDoc = ''): array
    {
        RetailPurchase::ensureSchema();
        $p = DB::pdo();
        $b = self::bill($p, $billId, '');
        $out = [];
        foreach (self::left($p, $billId, $exceptDoc) as $pid => $o) {
            $l = $o['line'];
            $out[] = ['product_id' => $pid, 'name' => $o['name'], 'barcode' => (string)($l['barcode'] ?? ''),
                      'bought' => $o['bought'], 'left' => $o['left'],
                      'rate' => (float)($l['rate'] ?? $l['unit_cost']), 'disc1_pct' => (float)($l['disc1_pct'] ?? 0),
                      'gst_pct' => (float)($l['gst_pct'] ?? 0), 'disc2_pct' => (float)($l['disc2_pct'] ?? 0),
                      'adv_pct' => (float)($l['adv_pct'] ?? 0), 'prev_cost' => (float)$l['unit_cost'],
                      'sale_price' => (float)($l['sale_price'] ?? $l['unit_price'] ?? 0), 'mkt_price' => (float)($l['mkt_price'] ?? 0)];
        }
        return ['bill' => ['id' => $b['id'], 'doc_no' => $b['doc_no'], 'ref_no' => $b['ref_no']], 'lines' => $out];
    }

    public static function get(string $id): ?array
    {
        RetailPurchase::ensureSchema();
        $doc = RetailDocs::get($id);
        if (!$doc || $doc['doc_type'] !== 'PRET') return null;
        $names = [];
        $ids = \array_filter([$doc['created_by'] ?? null, $doc['approved_by'] ?? null, $doc['verified_by'] ?? null, $doc['posted_by'] ?? null]);
        if ($ids) {
            $q = DB::pdo()->prepare("SELECT id, full_name FROM users WHERE id IN (".\implode(',', \array_fill(0, \count($ids), '?')).")");
            $q->execute(\array_values($ids));
            $names = $q->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        foreach (['created_by', 'approved_by', 'verified_by', 'posted_by'] as $k)
            $doc[$k.'_name'] = !empty($doc[$k]) ? ($names[$doc[$k]] ?? '') : '';
        $doc['bill_doc_no'] = '';
        if (!empty($doc['source_doc_id'])) {
            $q = DB::pdo()->prepare("SELECT CONCAT(doc_no, IF(COALESCE(ref_no,'')<>'', CONCAT(' · bill ', ref_no), '')) FROM rtl_docs WHERE id=?");
            $q->execute([$doc['source_doc_id']]);
            $doc['bill_doc_no'] = (string)$q->fetchColumn();
            $doc['bill_left'] = self::left(DB::pdo(), (string)$doc['source_doc_id'], (string)$doc['id']);
            foreach ($doc['bill_left'] as &$bl) unset($bl['line']);
        }
        return $doc;
    }

    public static function recent(int $limit = 60): array
    {
        $q = DB::pdo()->prepare("SELECT id, doc_no, doc_date, status, supplier_name, ref_no, total, line_count
                                   FROM rtl_docs WHERE tenant_id=? AND doc_type='PRET' AND deleted_at IS NULL
                                  ORDER BY created_at DESC LIMIT ".\max(1, \min(200, $limit)));
        $q->execute([tenant_id()]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /* ======================= saving ======================= */

    private static function prepare(PDO $p, array $d, string $id): array
    {
        $tid = tenant_id();
        $sup = \trim((string)($d['supplier_id'] ?? ''));
        if ($sup === '') throw new \RuntimeException('Select the supplier');
        $sq = $p->prepare("SELECT name FROM suppliers WHERE id=? AND tenant_id=? AND deleted_at IS NULL");
        $sq->execute([$sup, $tid]);
        $supName = (string)($sq->fetchColumn() ?: '');
        if ($supName === '') throw new \RuntimeException('Supplier not found');

        $billId = \trim((string)($d['bill_id'] ?? ''));
        $left = null;
        if ($billId !== '') {
            self::bill($p, $billId, $sup);
            $p->prepare("SELECT id FROM rtl_docs WHERE id=? FOR UPDATE")->execute([$billId]);   /* two returns of one bill: one at a time */
            $left = self::left($p, $billId, $id);
        }

        $lines = []; $want = [];
        $T = ['gross' => 0.0, 'discount' => 0.0, 'gst' => 0.0, 'adv' => 0.0, 'total' => 0.0];
        foreach ((array)($d['lines'] ?? []) as $l) {
            $pid = \trim((string)($l['product_id'] ?? ''));
            if ($pid === '') continue;
            $pq = $p->prepare("SELECT id, name, retail_price, mrp FROM rtl_products WHERE id=? AND tenant_id=? AND deleted_at IS NULL");
            $pq->execute([$pid, $tid]);
            $prod = $pq->fetch(PDO::FETCH_ASSOC);
            if (!$prod) throw new \RuntimeException('Product not found on one of the lines');
            $c = RetailPurchase::calcLine($l);
            if ($c['qty'] <= 0) throw new \RuntimeException($prod['name'].': return quantity must be greater than zero');
            if ($c['rate'] < 0 || $c['total'] < 0 || $c['disc1_amt'] < 0 || $c['disc2_amt'] < 0 || $c['gst_amt'] < 0 || $c['adv_amt'] < 0)
                throw new \RuntimeException($prod['name'].': amounts cannot be negative');
            if ($c['disc1_amt'] > $c['total'] + 0.001) throw new \RuntimeException($prod['name'].': discount is more than the line total');
            if ($left !== null) {
                if (!isset($left[$pid])) throw new \RuntimeException($prod['name'].' is not on the selected bill');
                $want[$pid] = ($want[$pid] ?? 0) + $c['qty'];
                if ($want[$pid] > $left[$pid]['left'] + 0.0001)
                    throw new \RuntimeException($prod['name'].': only '.(float)$left[$pid]['left'].' can be returned on this bill (bought '.(float)$left[$pid]['bought'].')');
            } else {
                /* V239 — no bill chosen: before, any qty of any item could be returned, so
                   stock and the supplier balance went below zero (audit: stock -2, balance -300).
                   Now the qty may not be more than (a) what was bought from THIS supplier
                   less what was already returned to him, and (b) the stock in hand. */
                $want[$pid] = ($want[$pid] ?? 0) + $c['qty'];
                $cap = self::supplierLeft($p, $sup, $pid, $id);
                if ($want[$pid] > $cap + 0.0001)
                    throw new \RuntimeException($prod['name'].': only '.self::q($cap).' can be returned to '.$supName.' (bought from this supplier, less returns)');
                $sq2 = $p->prepare("SELECT stock_qty FROM rtl_products WHERE id=? AND tenant_id=? FOR UPDATE");
                $sq2->execute([$pid, $tid]);
                $have = (float)$sq2->fetchColumn();
                if ($want[$pid] > $have + 0.0001)
                    throw new \RuntimeException($prod['name'].': only '.self::q(\max(0, $have)).' in stock; cannot return '.self::q($want[$pid]));
            }
            $lines[] = $c + ['product_id' => $pid, 'name' => (string)$prod['name'],
                'barcode' => \substr(\trim((string)($l['barcode'] ?? '')), 0, 40),
                'prev_cost' => RetailPurchase::lastCost($pid, 0.0),
                'sale_price' => (float)$prod['retail_price'], 'mkt_price' => (float)$prod['mrp'],
                'reason' => \substr(\trim((string)($l['reason'] ?? '')), 0, 120)];
            $T['gross'] += $c['total']; $T['discount'] += $c['disc1_amt'] + $c['disc2_amt'];
            $T['gst'] += $c['gst_amt']; $T['adv'] += $c['adv_amt']; $T['total'] += $c['net_amt'];
        }
        if (!$lines) throw new \RuntimeException('Add at least one item');
        foreach ($T as $k => $v) $T[$k] = \round($v, 2);
        $date = (string)($d['bill_date'] ?? '');
        $head = ['supplier_id' => $sup, 'supplier_name' => $supName,
                 'ref_no' => \substr(\trim((string)($d['ref_no'] ?? '')), 0, 60),
                 'doc_date' => \preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : \date('Y-m-d'),
                 'pay_mode' => \strtoupper((string)($d['pay_mode'] ?? 'CREDIT')) === 'CASH' ? 'CASH' : 'CREDIT',
                 'source_doc_id' => $billId ?: null,
                 'note' => \substr(\trim((string)($d['note'] ?? '')), 0, 255)];
        return [$head, $lines, $T];
    }

    /** V239 — qty of an item bought from a supplier (posted purchases) less posted returns to him (this draft not counted). */
    private static function supplierLeft(PDO $p, string $sup, string $pid, string $exceptDoc): float
    {
        $q = $p->prepare("SELECT COALESCE(SUM(CASE WHEN d.doc_type='GRN' THEN l.qty ELSE -l.qty END),0)
                            FROM rtl_doc_lines l JOIN rtl_docs d ON d.id=l.doc_id AND d.tenant_id=l.tenant_id
                           WHERE l.tenant_id=? AND l.product_id=? AND d.supplier_id=? AND d.status='POSTED'
                             AND d.doc_type IN ('GRN','PRET') AND d.deleted_at IS NULL AND l.deleted_at IS NULL AND d.id<>?");
        $q->execute([tenant_id(), $pid, $sup, $exceptDoc ?: '-']);
        return \max(0.0, \round((float)$q->fetchColumn(), 3));
    }

    private static function q(float $v): string { return \rtrim(\rtrim(\number_format($v, 3, '.', ''), '0'), '.'); }

    private static function nextNo(PDO $p): string
    {
        $tag = RetailPayables::sideTag($p);   /* PRET-C-2026-0001 on the cloud: never the same number as a shop PC */
        $year = ($tag === '' ? '' : \ltrim($tag, '-').'-').\date('Y');
        for ($try = 0; $try < 12; $try++) {
            $q = $p->prepare("SELECT doc_no FROM rtl_docs WHERE tenant_id=? AND doc_type='PRET' AND doc_no LIKE ? ORDER BY doc_no DESC LIMIT 1");
            $q->execute([tenant_id(), 'PRET-'.$year.'-%']);
            $last = (string)$q->fetchColumn();
            $no = 'PRET-'.$year.'-'.\str_pad((string)(($last !== '' ? (int)\substr($last, -4) : 0) + 1 + $try), 4, '0', STR_PAD_LEFT);
            $c = $p->prepare("SELECT COUNT(*) FROM rtl_docs WHERE tenant_id=? AND doc_type='PRET' AND doc_no=?");
            $c->execute([tenant_id(), $no]);
            if (!(int)$c->fetchColumn()) return $no;
        }
        return 'PRET-'.$year.'-'.\substr(\uuid(), 0, 6);
    }

    private static function write(PDO $p, array $d, string $id): string
    {
        $tid = tenant_id();
        if ($id !== '') {
            $q = $p->prepare("SELECT status, doc_type FROM rtl_docs WHERE id=? AND tenant_id=? FOR UPDATE");
            $q->execute([$id, $tid]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['doc_type'] !== 'PRET') throw new \RuntimeException('Purchase return not found');
            if ($row['status'] !== 'DRAFT') throw new \RuntimeException('This return is already '.\strtolower($row['status']).' and cannot be changed');
        }
        [$h, $lines, $T] = self::prepare($p, $d, $id);
        $user = current_user()['id'] ?? null;
        $cols = [$h['supplier_id'], $h['supplier_name'], $h['ref_no'], $h['doc_date'], $h['doc_date'], $h['pay_mode'], $h['source_doc_id'],
                 \count($lines), $T['gross'], $T['discount'], $T['gst'], $T['total'], $T['adv'], $T['total'], $h['note']];
        if ($id === '') {
            $id = \uuid();
            $p->prepare("INSERT INTO rtl_docs(id,tenant_id,site_id,doc_type,doc_no,status,entry_kind,
                             supplier_id,supplier_name,ref_no,doc_date,bill_date,pay_mode,source_doc_id,
                             line_count,subtotal,discount,tax_amount,total,adv_tax,calc_total,note,created_by)
                         VALUES(?,?,?,'PRET',?,'DRAFT','".self::KIND."',?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
              ->execute(\array_merge([$id, $tid, site_id(), self::nextNo($p)], $cols, [$user]));
        } else {
            $p->prepare("UPDATE rtl_docs SET supplier_id=?,supplier_name=?,ref_no=?,doc_date=?,bill_date=?,pay_mode=?,source_doc_id=?,
                             line_count=?,subtotal=?,discount=?,tax_amount=?,total=?,adv_tax=?,calc_total=?,note=?,entry_kind='".self::KIND."',
                             approved_by=NULL,approved_at=NULL,verified_by=NULL,verified_at=NULL,updated_at=NOW(6)
                          WHERE id=? AND tenant_id=?")
              ->execute(\array_merge($cols, [$id, $tid]));
            $p->prepare("DELETE FROM rtl_doc_lines WHERE doc_id=? AND tenant_id=?")->execute([$id, $tid]);
        }
        $ins = $p->prepare("INSERT INTO rtl_doc_lines(id,tenant_id,doc_id,product_id,product_name,unit_code,qty,
                                unit_cost,unit_price,discount,tax_rate,line_total,reason,
                                barcode,rate,disc1_pct,disc1_amt,gst_pct,gst_amt,disc2_pct,disc2_amt,adv_pct,adv_amt,
                                net_amt,prev_cost,mkt_price,sale_price,old_sale_price,calc_modes,created_at)
                            VALUES(?,?,?,?,?,'',?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $k = 0;
        foreach ($lines as $l) {
            $at = \date('Y-m-d H:i:s').'.'.\str_pad((string)$k++, 6, '0', STR_PAD_LEFT);
            $ins->execute([\uuid(), $tid, $id, $l['product_id'], $l['name'], $l['qty'],
                           \round($l['unit_cost'], 4), $l['sale_price'], $l['disc1_amt'] + $l['disc2_amt'],
                           \round($l['gst_pct'], 3), $l['net_amt'], $l['reason'] ?: null,
                           $l['barcode'] ?: null, \round($l['rate'], 4), \round($l['disc1_pct'], 4), $l['disc1_amt'],
                           \round($l['gst_pct'], 4), $l['gst_amt'], \round($l['disc2_pct'], 4), $l['disc2_amt'],
                           \round($l['adv_pct'], 4), $l['adv_amt'], $l['net_amt'], $l['prev_cost'], $l['mkt_price'],
                           $l['sale_price'], $l['sale_price'], $l['modes'], $at]);
        }
        return $id;
    }

    public static function saveDraft(array $d, string $id = ''): array
    {
        RetailPurchase::ensureSchema();
        $id = DB::tx(fn(PDO $p) => self::write($p, $d, $id));
        try { Audit::log('SAVE', 'retail_purchase_return', ['id' => $id, 'label' => 'Purchase return draft']); } catch (\Throwable $e) {}
        return self::get($id);
    }

    /** Save + post in one transaction: stock out, supplier ledger debit. Manager only. */
    public static function post(array $d, string $id = ''): array
    {
        RetailPurchase::ensureSchema();
        if (!Auth::isManager() && !Auth::isAdmin()) throw new \RuntimeException('Only a manager or the owner can post a purchase return');
        if (empty($d['confirm'])) throw new \RuntimeException('Tick "Confirm" before posting');
        $tid = tenant_id();
        $docId = DB::tx(function (PDO $p) use ($d, $id, $tid) {
            $id = self::write($p, $d, $id);
            $p->prepare("UPDATE rtl_docs SET approved_by=COALESCE(approved_by,?), approved_at=COALESCE(approved_at,NOW(6)) WHERE id=? AND tenant_id=?")
              ->execute([current_user()['id'] ?? null, $id, $tid]);
            RetailDocs::postInTx($p, $id);
            return $id;
        });
        try { Audit::log('POST', 'retail_purchase_return', ['id' => $docId]); } catch (\Throwable $e) {}
        return self::get($docId);
    }

    public static function stamp(string $id, string $what): array
    {
        if (!Auth::isManager() && !Auth::isAdmin()) throw new \RuntimeException('Only a manager or the owner can do this');
        $doc = self::get($id);
        if (!$doc) throw new \RuntimeException('Purchase return not found');
        if ($what === 'approve') {
            if ($doc['status'] !== 'DRAFT') throw new \RuntimeException('Only a draft can be approved');
            DB::pdo()->prepare("UPDATE rtl_docs SET approved_by=?, approved_at=NOW(6) WHERE id=? AND tenant_id=?")
                     ->execute([current_user()['id'] ?? null, $id, tenant_id()]);
        } else {
            if ($doc['status'] === 'CANCELLED') throw new \RuntimeException('A cancelled return cannot be verified');
            DB::pdo()->prepare("UPDATE rtl_docs SET verified_by=?, verified_at=NOW(6) WHERE id=? AND tenant_id=?")
                     ->execute([current_user()['id'] ?? null, $id, tenant_id()]);
        }
        return self::get($id);
    }
}

// build: V239 build 2026-12-16
