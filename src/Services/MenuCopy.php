<?php
// build: V217 build 2026-11-29
namespace Aio\Services;

use Aio\DB;
use PDO;
use Throwable;

/**
 * V217 — SUPER ADMIN: AIK HOTEL KA MENU DOOSRE HOTEL MEIN COPY.
 *
 * Sirf restaurant. Kya copy hota hai:
 *   - menu_categories (parent/child rishta bhi)
 *   - menu_items (rate, description, POS/online, tarteeb; tasweer optional)
 *   - menu_item_variants (sizes / half-full)
 *
 * Kya JAAN BOOJH KAR copy nahi hota (har hotel ka apna hota hai):
 *   - recipes / inventory link  -> naye item par consumption_type='NONE'
 *   - department printers       -> naye hotel ke printer alag hain
 *   - modifiers, orders, stock  -> kuch nahi
 *
 * Hifazat:
 *   - Source hotel sirf PARHA jata hai, us mein kuch nahi badalta.
 *   - Target mein usi naam ki category ho to wahi istemal hoti hai.
 *   - Target mein usi naam ka item (kisi bhi category mein) ho to item
 *     CHHOR diya jata hai — dobara nahi banta, purana nahi badalta.
 *   - Item code target mein pehle se ho to naye item ka code khali.
 *   - Sab kuch aik transaction mein: ya poora copy, ya kuch bhi nahi.
 *   - Nayi rows ka updated_at = abhi, is liye shop PC sync par khud le leta hai.
 */
final class MenuCopy
{
    /** Restaurant businesses + un ki branches, menu ginti ke saath. */
    public static function sources(): array
    {
        $p = DB::pdo();
        $rows = $p->query(
            "SELECT t.id tenant_id, t.name tenant_name, s.id site_id, s.name site_name,
                    (SELECT COUNT(*) FROM menu_categories c WHERE c.site_id=s.id AND c.deleted_at IS NULL) cats,
                    (SELECT COUNT(*) FROM menu_items m WHERE m.site_id=s.id AND m.deleted_at IS NULL) items
               FROM tenants t JOIN sites s ON s.tenant_id=t.id AND s.deleted_at IS NULL
              WHERE t.industry_code='RESTAURANT' AND t.status<>'DELETED'
              ORDER BY t.name, s.created_at"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) { $r['cats'] = (int)$r['cats']; $r['items'] = (int)$r['items']; }
        return $rows;
    }

    /** Site aur us ka tenant; restaurant na ho to error. */
    private static function site(PDO $p, string $siteId): array
    {
        $q = $p->prepare("SELECT s.id, s.tenant_id, s.name, t.name tenant_name, t.industry_code
                            FROM sites s JOIN tenants t ON t.id=s.tenant_id
                           WHERE s.id=? AND s.deleted_at IS NULL");
        $q->execute([$siteId]);
        $s = $q->fetch(PDO::FETCH_ASSOC);
        if (!$s) throw new \RuntimeException('Hotel / branch not found.');
        if (strtoupper((string)$s['industry_code']) !== 'RESTAURANT')
            throw new \RuntimeException('Menu copy is only for restaurant businesses ("' . $s['tenant_name'] . '" is not a restaurant).');
        return $s;
    }

    private static function key(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }

    /** Kya hoga — bagair kuch likhe. */
    public static function preview(string $fromSite, string $toSite): array
    {
        return self::run($fromSite, $toSite, false, false);
    }

    public static function copy(string $fromSite, string $toSite, bool $pictures): array
    {
        return self::run($fromSite, $toSite, $pictures, true);
    }

    private static function run(string $fromSite, string $toSite, bool $pictures, bool $write): array
    {
        if ($fromSite === '' || $toSite === '') throw new \RuntimeException('Choose both hotels.');
        if ($fromSite === $toSite) throw new \RuntimeException('Choose a different hotel to copy from.');
        $p = DB::pdo();
        $src = self::site($p, $fromSite);
        $dst = self::site($p, $toSite);
        $tid = (string)$dst['tenant_id'];

        /* ---- source (sirf parhna) ---- */
        $q = $p->prepare("SELECT * FROM menu_categories WHERE site_id=? AND deleted_at IS NULL
                           ORDER BY (parent_id IS NOT NULL), sort_order, name");
        $q->execute([$fromSite]);
        $cats = $q->fetchAll(PDO::FETCH_ASSOC);
        $q = $p->prepare("SELECT * FROM menu_items WHERE site_id=? AND deleted_at IS NULL ORDER BY sort_order, name");
        $q->execute([$fromSite]);
        $items = $q->fetchAll(PDO::FETCH_ASSOC);
        $q = $p->prepare("SELECT v.* FROM menu_item_variants v JOIN menu_items m ON m.id=v.menu_item_id
                           WHERE m.site_id=? AND m.deleted_at IS NULL AND v.deleted_at IS NULL
                           ORDER BY v.sort_order");
        $q->execute([$fromSite]);
        $vars = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $v) $vars[$v['menu_item_id']][] = $v;

        /* ---- target mein pehle se kya hai ---- */
        $q = $p->prepare("SELECT id, name, parent_id FROM menu_categories WHERE site_id=? AND deleted_at IS NULL");
        $q->execute([$toSite]);
        $haveCat = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $c) $haveCat[self::key($c['name'])] = $c['id'];
        $q = $p->prepare("SELECT name, code FROM menu_items WHERE site_id=? AND deleted_at IS NULL");
        $q->execute([$toSite]);
        $haveItem = []; $haveCode = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $haveItem[self::key($m['name'])] = 1;
            if ((string)$m['code'] !== '') $haveCode[mb_strtolower((string)$m['code'])] = 1;
        }

        $res = ['from' => $src['tenant_name'] . ' — ' . $src['name'], 'to' => $dst['tenant_name'] . ' — ' . $dst['name'],
                'categories_new' => 0, 'categories_existing' => 0,
                'items_new' => 0, 'items_skipped' => 0, 'variants_new' => 0,
                'pictures' => 0, 'skipped_names' => []];

        $catMap = [];           // source cat id -> target cat id
        $catCols = self::cols($p, 'menu_categories');
        $itemCols = self::cols($p, 'menu_items');
        $varCols = self::cols($p, 'menu_item_variants');

        if ($write) $p->beginTransaction();
        try {
            /* Categories: parent pehle (ORDER BY upar). */
            foreach ($cats as $c) {
                $k = self::key($c['name']);
                if (isset($haveCat[$k])) {
                    $catMap[$c['id']] = $haveCat[$k];
                    $res['categories_existing']++;
                    continue;
                }
                $nid = uuid();
                $catMap[$c['id']] = $nid; $haveCat[$k] = $nid;
                $res['categories_new']++;
                if (!$write) continue;
                $row = self::strip($c, $catCols);
                $row['id'] = $nid; $row['tenant_id'] = $tid; $row['site_id'] = $toSite;
                $row['parent_id'] = ($c['parent_id'] && isset($catMap[$c['parent_id']])) ? $catMap[$c['parent_id']] : null;
                self::insert($p, 'menu_categories', $row);
            }

            foreach ($items as $m) {
                $k = self::key($m['name']);
                if (isset($haveItem[$k])) {
                    $res['items_skipped']++;
                    if (count($res['skipped_names']) < 20) $res['skipped_names'][] = $m['name'];
                    continue;
                }
                if (!isset($catMap[$m['category_id']])) {      // category delete ho chuki
                    $res['items_skipped']++;
                    if (count($res['skipped_names']) < 20) $res['skipped_names'][] = $m['name'];
                    continue;
                }
                $haveItem[$k] = 1;
                $res['items_new']++;
                $pic = $pictures && (string)($m['image_url'] ?? '') !== '';
                if ($pic) $res['pictures']++;
                $res['variants_new'] += count($vars[$m['id']] ?? []);
                if (!$write) continue;

                $nid = uuid();
                $row = self::strip($m, $itemCols);
                $row['id'] = $nid; $row['tenant_id'] = $tid; $row['site_id'] = $toSite;
                $row['category_id'] = $catMap[$m['category_id']];
                $code = trim((string)($m['code'] ?? ''));
                if ($code !== '' && isset($haveCode[mb_strtolower($code)])) $code = '';
                $row['code'] = $code !== '' ? $code : null;
                if ($code !== '') $haveCode[mb_strtolower($code)] = 1;
                if (!$pic) $row['image_url'] = null;
                /* Recipe / stock link har hotel ka apna — naye item par khali. */
                foreach (['consumption_type' => 'NONE', 'direct_inventory_item_id' => null,
                          'direct_inventory_qty' => null, 'is_tracked' => 0,
                          'food_cost' => 0, 'food_cost_at' => null] as $col => $val)
                    if (in_array($col, $itemCols, true)) $row[$col] = $val;
                self::insert($p, 'menu_items', $row);

                foreach ($vars[$m['id']] ?? [] as $v) {
                    $vr = self::strip($v, $varCols);
                    $vr['id'] = uuid(); $vr['tenant_id'] = $tid; $vr['site_id'] = $toSite;
                    $vr['menu_item_id'] = $nid;
                    self::insert($p, 'menu_item_variants', $vr);
                }
            }
            if ($write) $p->commit();
        } catch (Throwable $e) {
            if ($write && $p->inTransaction()) $p->rollBack();
            throw $e;
        }
        $res['source_items'] = count($items);
        $res['source_categories'] = count($cats);
        return $res;
    }

    /** Copy na hone wale columns hata do (id/sync/waqt naye bante hain). */
    private static function strip(array $row, array $cols): array
    {
        $drop = ['created_at', 'updated_at', 'deleted_at', 'row_version', 'origin_node_id'];
        $out = [];
        foreach ($row as $k => $v) if (in_array($k, $cols, true) && !in_array($k, $drop, true)) $out[$k] = $v;
        return $out;
    }

    private static array $colCache = [];
    private static function cols(PDO $p, string $t): array
    {
        if (!isset(self::$colCache[$t])) {
            self::$colCache[$t] = array_column($p->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_ASSOC), 'Field');
        }
        return self::$colCache[$t];
    }

    private static function insert(PDO $p, string $t, array $row): void
    {
        $cols = array_keys($row);
        $sql = "INSERT INTO `$t` (`" . implode('`,`', $cols) . "`,`created_at`,`updated_at`) VALUES ("
             . implode(',', array_fill(0, count($cols), '?')) . ",NOW(6),NOW(6))";
        $p->prepare($sql)->execute(array_values($row));
    }
}
