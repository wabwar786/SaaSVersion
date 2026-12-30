<?php
namespace Aio\Services;

use Aio\DB;
use PDO;

/**
 * V241 — DataCopy: ek business ka master data DOOSRE business mein COPY.
 *
 * Shikayat (28 Dec 2026): GT Road ka backup Super Admin -> Import (Update)
 * se Demo Restaurant mein dala. Import ne nayi copy nahi banayi — GT Road
 * ki APNI rows (menu, inventory, tables, printers, user) ka tenant_id badal
 * kar Demo kar diya. GT Road ke paas 0 users / 0 menu reh gaye, aur us ke
 * shop PC ki har push "this id already belongs to another business" par
 * reject hoti rahi.
 *
 * Qanoon ab yeh hai:
 *   1. Doosre business ka data hamesha NAYI ID ke saath aata hai. Asal rows
 *      ko koi haath nahi lagata — har UPDATE mein `tenant_id = target` ki
 *      shart hai, aur jin tables mein tenant_id nahi un mein sirf wohi row
 *      badalti hai jo isi copy ne pehle banayi thi (admin_copy_map).
 *   2. Saare rishte (category -> item, item -> recipe, supplier -> items,
 *      floor -> table, category -> printer route) nayi IDs par jorte hain.
 *   3. Dobara copy karne par double nahi banta: pichli copy ki row update
 *      hoti hai (admin_copy_map yaad rakhta hai kaunsi row kis se bani).
 *   4. Target mein pehle se wohi cheez ho (same code / naam — unique key)
 *      to nayi nahi banti; usi se jor di jati hai ("linked").
 *   5. Users, roles aur logins copy NAHI hote: target ka apna owner rehta
 *      hai. Bills / stock bhi nahi (sirf master data).
 *   6. Preview = poora kaam transaction mein chala kar ROLLBACK — ginti
 *      bilkul wohi jo asal copy mein hogi.
 */
final class DataCopy
{
    /** Parents pehle, children baad mein (rishte jorne ke liye tarteeb zaroori). */
    public const TABLES = [
        'units', 'menu_categories', 'printers', 'menu_items', 'menu_item_variants',
        'menu_category_printer_routes', 'inventory_categories', 'inventory_items',
        'stock_locations', 'recipes', 'recipe_ingredients', 'suppliers', 'supplier_items',
        'customers', 'customer_addresses', 'expense_categories', 'payment_methods',
        'floors', 'dining_tables', 'promotions', 'riders',
    ];

    /** In tables mein tenant_id / site_id nahi — parent se pehchani jati hain. */
    private const CHILD = [
        'recipe_ingredients' => ['recipe_id', 'recipes'],
        'supplier_items'     => ['supplier_id', 'suppliers'],
        'customer_addresses' => ['customer_id', 'customers'],
    ];

    /** Kabhi copy nahi: logins aur permissions target ke apne rehte hain. */
    public const NEVER = ['users', 'user_roles', 'roles', 'role_modules'];

    /* ------------------------------------------------------------------ */

    /** Business A se B (Super Admin -> Copy data). */
    public static function fromBusiness(string $src, string $dst, bool $preview): array
    {
        if ($src === '' || $dst === '') throw new \RuntimeException('Choose both businesses.');
        if ($src === $dst) throw new \RuntimeException('Choose two different businesses.');
        $pdo = DB::pdo();
        $sites = self::sites($src);
        $tables = [];
        foreach (self::TABLES as $t) {
            if (isset(self::CHILD[$t])) continue;
            $tables[$t] = self::rowsOf($t, $src, $sites);
        }
        foreach (self::CHILD as $t => [$fk, $parent]) {
            $ids = array_column($tables[$parent] ?? [], 'id');
            $tables[$t] = $ids ? self::childRows($t, $fk, $ids) : [];
        }
        return self::run($tables, $src, $dst, $preview);
    }

    /** Backup file se (Super Admin -> Import, jab file kisi DOOSRE business ki ho). */
    public static function fromBackup(array $backup, string $dst, bool $preview): array
    {
        $src = (string)($backup['business']['id'] ?? '');
        $tables = [];
        foreach (self::TABLES as $t) $tables[$t] = (array)($backup['tables'][$t] ?? []);
        return self::run($tables, $src, $dst, $preview);
    }

    /* ------------------------------------------------------------------ */

    private static function run(array $tables, string $src, string $dst, bool $preview): array
    {
        $pdo = DB::pdo();
        $tq = $pdo->prepare("SELECT name FROM tenants WHERE id=?");
        $tq->execute([$dst]);
        $dstName = (string)($tq->fetchColumn() ?: '');
        if ($dstName === '') throw new \RuntimeException('Target business not found.');
        $dstSites = self::sites($dst);
        if (!$dstSites) throw new \RuntimeException('The target business has no branch. Open it once, then try again.');
        $dstSite = $dstSites[0];

        self::ensureMap();   /* DDL — transaction se PEHLE (MySQL DDL par khud commit kar deta hai) */

        /* Pichli copies ki yaad: source id -> target id */
        $map = []; $fromMap = [];
        $mq = $pdo->prepare("SELECT source_id, new_id FROM admin_copy_map WHERE target_tenant_id=?");
        $mq->execute([$dst]);
        foreach ($mq->fetchAll(PDO::FETCH_ASSOC) as $m) { $map[$m['source_id']] = $m['new_id']; $fromMap[$m['source_id']] = true; }

        /* Har source row ko pehle se nayi id (aage ke rishte bhi jur saken) */
        foreach (self::TABLES as $t) {
            foreach ((array)($tables[$t] ?? []) as $r) {
                $id = (string)($r['id'] ?? '');
                if ($id !== '' && !isset($map[$id])) $map[$id] = self::uuid();
            }
        }

        $report = []; $errors = [];
        $pdo->beginTransaction();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach (self::TABLES as $t) {
                $rows = (array)($tables[$t] ?? []);
                if (!$rows) continue;
                $cols = self::cols($t);
                if (!$cols) { $errors[] = "$t: not in this database"; continue; }
                $info = self::colInfo($t);
                $hasT = in_array('tenant_id', $cols, true);
                $hasS = in_array('site_id', $cols, true);
                $uniq = self::uniqueKeys($t);
                $c = ['inserted' => 0, 'updated' => 0, 'linked' => 0, 'skipped' => 0];

                foreach ($rows as $r) {
                    $sid = (string)($r['id'] ?? '');
                    if ($sid === '') { $c['skipped']++; continue; }
                    $data = array_intersect_key((array)$r, array_flip($cols));
                    $new = $map[$sid];
                    foreach ($data as $k => $v) {
                        if ($k === 'id' || $k === 'tenant_id' || $k === 'site_id') continue;
                        if (!is_string($v) || $v === '') continue;
                        if (isset($map[$v])) { $data[$k] = $map[$v]; continue; }
                        /* Kisi aisi cheez ki id jo copy nahi hoti (user, role, doosri branch):
                           target mein us ka koi matlab nahi — khali kar do agar ho sake. */
                        if (self::looksId($v) && (str_ends_with($k, '_id') || str_ends_with($k, '_by'))
                            && ($info[$k]['nullable'] ?? false)) {
                            $data[$k] = null;
                        }
                    }
                    $data['id'] = $new;
                    if ($hasT) $data['tenant_id'] = $dst;
                    if ($hasS) $data['site_id'] = (isset($r['site_id']) && $r['site_id'] !== null) ? $dstSite : null;
                    if (in_array('updated_at', $cols, true)) $data['updated_at'] = date('Y-m-d H:i:s');

                    /* 1) isi copy ki pehli row maujood -> wohi update (sirf target ki) */
                    if (!empty($fromMap[$sid]) && self::existsInTarget($t, $new, $hasT, $dst)) {
                        $set = array_diff_key($data, ['id' => 1]);
                        $sql = "UPDATE `$t` SET " . implode(',', array_map(fn($k) => "`$k`=?", array_keys($set)))
                             . " WHERE id=?" . ($hasT ? " AND tenant_id=?" : "");
                        $args = array_values($set); $args[] = $new; if ($hasT) $args[] = $dst;
                        $pdo->prepare($sql)->execute($args);
                        $c['updated']++;
                        continue;
                    }
                    /* 2) target mein wohi cheez pehle se (same code / naam) -> jor do */
                    $hit = self::uniqueHit($t, $uniq, $data, $hasT, $dst);
                    if ($hit !== null) {
                        $map[$sid] = $hit;
                        self::remember($t, $dst, $sid, $hit);
                        $c['linked']++;
                        continue;
                    }
                    /* 3) nayi row */
                    try {
                        $keys = array_keys($data);
                        $pdo->prepare("INSERT INTO `$t` (`" . implode('`,`', $keys) . "`) VALUES ("
                                      . implode(',', array_fill(0, count($keys), '?')) . ")")
                            ->execute(array_values($data));
                        self::remember($t, $dst, $sid, $new);
                        $c['inserted']++;
                    } catch (\PDOException $e) {
                        $c['skipped']++;
                        if (count($errors) < 8) $errors[] = $t . ': ' . substr(preg_replace('/\s+/', ' ', $e->getMessage()) ?? '', 0, 140);
                    }
                }
                $report[$t] = $c;
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            if ($preview) $pdo->rollBack(); else $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            throw $e;
        }

        $sum = fn($k) => array_sum(array_column($report, $k));
        return [
            'ok' => true, 'preview' => $preview, 'into' => $dstName,
            'inserted' => $sum('inserted'), 'updated' => $sum('updated'),
            'linked' => $sum('linked'), 'skipped' => $sum('skipped'),
            'per_table' => $report, 'errors' => $errors,
            'not_copied' => 'users, roles and permissions (the target keeps its own logins); bills and stock',
        ];
    }

    /* ------------------------------ helpers --------------------------- */

    private static function ensureMap(): void
    {
        DB::pdo()->exec("CREATE TABLE IF NOT EXISTS admin_copy_map (
            target_tenant_id CHAR(36) NOT NULL,
            source_id        CHAR(36) NOT NULL,
            table_name       VARCHAR(64) NOT NULL,
            new_id           CHAR(36) NOT NULL,
            created_at       DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            PRIMARY KEY (target_tenant_id, source_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    private static function remember(string $t, string $dst, string $src, string $new): void
    {
        DB::pdo()->prepare("INSERT INTO admin_copy_map(target_tenant_id,source_id,table_name,new_id,created_at)
                            VALUES(?,?,?,?,NOW(6)) ON DUPLICATE KEY UPDATE new_id=VALUES(new_id), table_name=VALUES(table_name)")
            ->execute([$dst, $src, $t, $new]);
    }

    private static function existsInTarget(string $t, string $id, bool $hasT, string $dst): bool
    {
        $q = DB::pdo()->prepare("SELECT 1 FROM `$t` WHERE id=?" . ($hasT ? " AND tenant_id=?" : "") . " LIMIT 1");
        $q->execute($hasT ? [$id, $dst] : [$id]);
        return (bool)$q->fetchColumn();
    }

    private static function uniqueHit(string $t, array $uniq, array $data, bool $hasT, string $dst): ?string
    {
        foreach ($uniq as $cols) {
            $w = []; $a = [];
            foreach ($cols as $c) {
                if (!array_key_exists($c, $data) || $data[$c] === null) continue 2;   /* NULL kabhi takrata nahi */
                $w[] = "`$c`=?"; $a[] = $data[$c];
            }
            if ($hasT && !in_array('tenant_id', $cols, true)) { $w[] = "tenant_id=?"; $a[] = $dst; }
            $q = DB::pdo()->prepare("SELECT id FROM `$t` WHERE " . implode(' AND ', $w) . " LIMIT 1");
            $q->execute($a);
            $id = $q->fetchColumn();
            if ($id !== false) return (string)$id;
        }
        return null;
    }

    private static function uniqueKeys(string $t): array
    {
        $q = DB::pdo()->prepare("SELECT INDEX_NAME, COLUMN_NAME FROM information_schema.STATISTICS
                                  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND NON_UNIQUE=0 AND INDEX_NAME<>'PRIMARY'
                                  ORDER BY INDEX_NAME, SEQ_IN_INDEX");
        $q->execute([$t]);
        $k = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $k[$r['INDEX_NAME']][] = $r['COLUMN_NAME'];
        return array_values($k);
    }

    private static function colInfo(string $t): array
    {
        $q = DB::pdo()->prepare("SELECT COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS
                                  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
        $q->execute([$t]);
        $o = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $o[$r['COLUMN_NAME']] = ['nullable' => $r['IS_NULLABLE'] === 'YES'];
        return $o;
    }

    private static function cols(string $t): array { return AdminData::cols($t); }

    private static function sites(string $tid): array
    {
        $q = DB::pdo()->prepare("SELECT id FROM sites WHERE tenant_id=? AND deleted_at IS NULL ORDER BY created_at");
        $q->execute([$tid]);
        return array_column($q->fetchAll(PDO::FETCH_ASSOC), 'id');
    }

    private static function rowsOf(string $t, string $tid, array $sites): array
    {
        $cols = self::cols($t);
        if (!$cols) return [];
        $del = in_array('deleted_at', $cols, true) ? ' AND deleted_at IS NULL' : '';
        if (in_array('tenant_id', $cols, true)) {
            $q = DB::pdo()->prepare("SELECT * FROM `$t` WHERE tenant_id=?$del"); $q->execute([$tid]);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        }
        if (in_array('site_id', $cols, true) && $sites) {
            $q = DB::pdo()->prepare("SELECT * FROM `$t` WHERE site_id IN (" . implode(',', array_fill(0, count($sites), '?')) . ")$del");
            $q->execute($sites);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        }
        return [];
    }

    private static function childRows(string $t, string $fk, array $ids): array
    {
        if (!self::cols($t)) return [];
        $out = [];
        foreach (array_chunk($ids, 500) as $part) {
            $q = DB::pdo()->prepare("SELECT * FROM `$t` WHERE `$fk` IN (" . implode(',', array_fill(0, count($part), '?')) . ")");
            $q->execute($part);
            $out = array_merge($out, $q->fetchAll(PDO::FETCH_ASSOC));
        }
        return $out;
    }

    private static function looksId(string $v): bool
    {
        return (bool)preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v);
    }

    private static function uuid(): string
    {
        if (\function_exists('uuid')) return uuid();
        $d = random_bytes(16);
        $d[6] = chr((ord($d[6]) & 0x0f) | 0x40); $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }
}

// build: V241 build 2026-12-30
