<?php
namespace Aio\Services;

use Aio\DB;
use Aio\Auth;
use PDO;

/**
 * RetailStockView — Stock on Hand screen (V227). RETAIL ONLY. Read-only.
 *
 * The screen used to load every product into the browser and filter there
 * (26,000+ rows on a real mart). Now the server does the work and sends one
 * page at a time:
 *   - search: an exact barcode (leading zeros kept) finds that item only;
 *     otherwise every word typed must be in the item name (word start,
 *     "key 800" finds "KEY OYSTER SAUCE 800ML"), or the barcode starts with
 *     what was typed;
 *   - filters: department, status, hide zero stock;
 *   - sort: problems first (negative, out, low, no cost), or name / qty / value;
 *   - summary strip: whole store, not affected by the filters.
 *
 * Excel export is OFF for every business. Super Admin switches it on per
 * business (features_json key `stock_export`, the same explicit-only rule
 * as the owner app). The server checks it on every export call.
 */
final class RetailStockView
{
    public const EXPORT_KEY = 'stock_export';

    private const STOP = ['a','about','an','are','as','at','be','by','com','de','en','for','from','how','i','in','is','it',
                          'la','of','on','or','that','the','this','to','was','what','when','where','who','will','with','und','www'];

    /** Explicit-only: on only when Super Admin wrote the key. Empty features (= all modules) does NOT switch it on. */
    public static function canExport(): bool
    {
        $f = Auth::tenantFeatures();
        return \is_array($f) && \in_array(self::EXPORT_KEY, $f, true);
    }

    /** Status order used for "problems first" and for the status filter. */
    private const ST = "CASE WHEN p.stock_qty < 0 THEN 0
                            WHEN p.stock_qty = 0 THEN 1
                            WHEN p.min_stock > 0 AND p.stock_qty <= p.min_stock THEN 2
                            WHEN p.cost_price <= 0 THEN 3
                            ELSE 4 END";
    private const ST_KEYS = ['neg' => 0, 'out' => 1, 'low' => 2, 'nocost' => 3, 'ok' => 4];

    /** WHERE for the filters. Returns [sql, args]. */
    private static function where(PDO $p, array $f): array
    {
        $w = "p.tenant_id=? AND p.deleted_at IS NULL"; $a = [tenant_id()];
        if (!empty($f['department_id'])) { $w .= " AND p.department_id=?"; $a[] = (string)$f['department_id']; }
        $st = (string)($f['status'] ?? '');
        if ($st === 'in') $w .= " AND p.stock_qty > 0";
        elseif (isset(self::ST_KEYS[$st])) { $w .= " AND (".self::ST.")=".self::ST_KEYS[$st]; }
        if (!empty($f['hide_zero'])) $w .= " AND p.stock_qty <> 0";

        $q = \trim(\preg_replace('/\s+/', ' ', (string)($f['q'] ?? '')));
        if ($q === '') return [$w, $a];

        /* 1) Exact barcode (item code or box code) — the scanner case. */
        if (\strpos($q, ' ') === false && \strlen($q) <= 64) {
            $e = $p->prepare("SELECT product_id FROM rtl_product_barcodes WHERE tenant_id=? AND barcode=? AND deleted_at IS NULL
                              UNION SELECT product_id FROM rtl_product_uom WHERE tenant_id=? AND barcode=? AND deleted_at IS NULL");
            $e->execute([tenant_id(), $q, tenant_id(), $q]);
            $ids = \array_values(\array_unique($e->fetchAll(PDO::FETCH_COLUMN)));
            if ($ids) {
                $w .= " AND p.id IN (".\implode(',', \array_fill(0, \count($ids), '?')).")";
                return [$w, \array_merge($a, $ids)];
            }
        }

        /* 2) Name words (all must match) OR barcode starts with the text. */
        $ft = []; $like = []; $la = [];
        foreach (\explode(' ', $q) as $t) {
            if ($t === '') continue;
            $plain = \preg_match('/^[\p{L}\p{N}]+$/u', $t) === 1;
            if ($plain && \mb_strlen($t) >= 3 && !\in_array(\mb_strtolower($t), self::STOP, true)) $ft[] = '+'.$t.'*';
            else { $like[] = "p.name LIKE ?"; $la[] = '%'.\addcslashes($t, '%_\\').'%'; }
        }
        $nameSql = []; $na = [];
        if ($ft && self::hasFulltext($p)) { $nameSql[] = "MATCH(p.name) AGAINST (? IN BOOLEAN MODE)"; $na[] = \implode(' ', $ft); }
        elseif ($ft) { foreach ($ft as $t) { $nameSql[] = "p.name LIKE ?"; $na[] = '%'.\addcslashes(\trim($t, '+*'), '%_\\').'%'; } }
        foreach ($like as $i => $s) { $nameSql[] = $s; $na[] = $la[$i]; }
        $bc = \addcslashes($q, '%_\\').'%';
        $w .= " AND ((".\implode(' AND ', $nameSql).")
                 OR EXISTS (SELECT 1 FROM rtl_product_barcodes b WHERE b.tenant_id=p.tenant_id AND b.product_id=p.id
                            AND b.deleted_at IS NULL AND b.barcode LIKE ?))";
        return [$w, \array_merge($a, $na, [$bc])];
    }

    private static ?bool $ft = null;
    private static function hasFulltext(PDO $p): bool
    {
        if (self::$ft !== null) return self::$ft;
        try {
            $q = $p->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema=DATABASE()
                             AND table_name='rtl_products' AND index_name='ft_rp_name'");
            self::$ft = (int)$q->fetchColumn() > 0;
        } catch (\Throwable $e) { self::$ft = false; }
        return self::$ft;
    }

    private static function order(array $f): string
    {
        $d = \strtolower((string)($f['dir'] ?? '')) === 'desc' ? 'DESC' : 'ASC';
        switch ((string)($f['sort'] ?? 'status')) {
            case 'name':  return "p.name $d, p.id";
            case 'qty':   return "p.stock_qty $d, p.name, p.id";
            case 'value': return "(GREATEST(p.stock_qty,0)*p.cost_price) $d, p.name, p.id";
            default:      return "(".self::ST.") $d, p.name, p.id";
        }
    }

    /** Whole-store numbers for the summary strip (filters do not change them). */
    public static function summary(): array
    {
        $q = DB::pdo()->prepare("SELECT COUNT(*) items,
                   COALESCE(SUM(GREATEST(stock_qty,0)*cost_price),0) val_cost,
                   COALESCE(SUM(GREATEST(stock_qty,0)*retail_price),0) val_sale,
                   COALESCE(SUM(stock_qty>0 AND min_stock>0 AND stock_qty<=min_stock),0) low,
                   COALESCE(SUM(stock_qty=0),0) out_,
                   COALESCE(SUM(stock_qty<0),0) neg,
                   COALESCE(SUM(cost_price<=0),0) nocost
              FROM rtl_products WHERE tenant_id=? AND deleted_at IS NULL");
        $q->execute([tenant_id()]);
        $r = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['items' => (int)($r['items'] ?? 0), 'val_cost' => \round((float)($r['val_cost'] ?? 0), 2),
                'val_sale' => \round((float)($r['val_sale'] ?? 0), 2), 'low' => (int)($r['low'] ?? 0),
                'out' => (int)($r['out_'] ?? 0), 'neg' => (int)($r['neg'] ?? 0), 'nocost' => (int)($r['nocost'] ?? 0)];
    }

    public static function departments(): array
    {
        $q = DB::pdo()->prepare("SELECT id, name FROM rtl_departments WHERE tenant_id=? AND deleted_at IS NULL ORDER BY sort_order, name");
        $q->execute([tenant_id()]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private const COLS = "p.id, p.name, p.stock_qty, p.min_stock, p.max_stock, p.cost_price, p.retail_price,
                          d.name dept, un.code unit, (".self::ST.") st";

    /** One page of the stock list. */
    public static function page(array $f): array
    {
        $p = DB::pdo();
        $size = (int)($f['size'] ?? 20); if (!\in_array($size, [20, 50, 100], true)) $size = 20;
        $page = \max(1, (int)($f['page'] ?? 1));
        [$w, $a] = self::where($p, $f);
        $c = $p->prepare("SELECT COUNT(*) FROM rtl_products p WHERE $w"); $c->execute($a);
        $total = (int)$c->fetchColumn();
        $pages = \max(1, (int)\ceil($total / $size)); if ($page > $pages) $page = $pages;
        $q = $p->prepare("SELECT ".self::COLS." FROM rtl_products p
                       LEFT JOIN rtl_departments d ON d.id=p.department_id
                       LEFT JOIN units un ON un.id=p.base_unit_id
                           WHERE $w ORDER BY ".self::order($f)." LIMIT $size OFFSET ".(($page - 1) * $size));
        $q->execute($a);
        $rows = self::finish($p, $q->fetchAll(PDO::FETCH_ASSOC));
        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'size' => $size];
    }

    /** Every row that matches the filters — for the export only (Super Admin switch). */
    public static function all(array $f): array
    {
        $p = DB::pdo();
        [$w, $a] = self::where($p, $f);
        $q = $p->prepare("SELECT ".self::COLS." FROM rtl_products p
                       LEFT JOIN rtl_departments d ON d.id=p.department_id
                       LEFT JOIN units un ON un.id=p.base_unit_id
                           WHERE $w ORDER BY ".self::order($f));
        $q->execute($a);
        $out = [];
        foreach (\array_chunk($q->fetchAll(PDO::FETCH_ASSOC), 1000) as $chunk) foreach (self::finish($p, $chunk) as $r) $out[] = $r;
        return $out;
    }

    /** Adds barcode, last received date, to-order and status label — a fixed number of queries per page. */
    private static function finish(PDO $p, array $rows): array
    {
        if (!$rows) return [];
        $ids = \array_column($rows, 'id');
        $ph = \implode(',', \array_fill(0, \count($ids), '?'));
        $b = $p->prepare("SELECT product_id, barcode FROM rtl_product_barcodes WHERE tenant_id=? AND deleted_at IS NULL
                           AND product_id IN ($ph) ORDER BY created_at, id");
        $b->execute(\array_merge([tenant_id()], $ids));
        $codes = [];
        foreach ($b->fetchAll(PDO::FETCH_ASSOC) as $r) if (!isset($codes[$r['product_id']])) $codes[$r['product_id']] = $r['barcode'];
        $last = [];
        try {
            $l = $p->prepare("SELECT l.product_id, MAX(COALESCE(d.bill_date, d.doc_date)) dt
                                FROM rtl_doc_lines l JOIN rtl_docs d ON d.id=l.doc_id
                               WHERE l.tenant_id=? AND l.product_id IN ($ph) AND l.deleted_at IS NULL
                                 AND d.doc_type='GRN' AND d.status='POSTED' AND d.deleted_at IS NULL
                            GROUP BY l.product_id");
            $l->execute(\array_merge([tenant_id()], $ids));
            foreach ($l->fetchAll(PDO::FETCH_ASSOC) as $r) $last[$r['product_id']] = \substr((string)$r['dt'], 0, 10);
        } catch (\Throwable $e) { /* older DB without purchase columns — column stays empty */ }
        $lab = [0 => 'neg', 1 => 'out', 2 => 'low', 3 => 'nocost', 4 => 'ok'];
        $out = [];
        foreach ($rows as $r) {
            $q = (float)$r['stock_qty']; $mn = (float)$r['min_stock']; $mx = (float)$r['max_stock'];
            $out[] = [
                'id' => $r['id'], 'code' => $codes[$r['id']] ?? '', 'name' => $r['name'],
                'dept' => (string)($r['dept'] ?? ''), 'unit' => (string)($r['unit'] ?? ''),
                'qty' => $q, 'min' => $mn, 'max' => $mx,
                'to_order' => ($mn > 0 && $q <= $mn && $mx > $q) ? $mx - $q : 0,
                'cost' => (float)$r['cost_price'], 'sale' => (float)$r['retail_price'],
                'value' => \round(\max($q, 0) * (float)$r['cost_price'], 2),
                'last' => $last[$r['id']] ?? '', 'st' => $lab[(int)$r['st']] ?? 'ok',
            ];
        }
        return $out;
    }
}

// build: V227 build 2026-12-13
