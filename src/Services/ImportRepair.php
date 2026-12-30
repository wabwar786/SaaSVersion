<?php
namespace Aio\Services;

use Aio\DB;
use PDO;

/**
 * V241 — ImportRepair: purane (V240 tak ke) Import ne jo rows DOOSRE business
 * ke naam kar di thin, unhen wapas un ke asal business mein le jana.
 *
 * Kaun si rows: sirf woh jin ki id us backup file mein hai jo import ki gayi
 * thi, AUR jo ab bhi us business ke naam hain jis mein galti se import hui.
 * Kuch delete nahi hota; bills / payments / shifts ko haath nahi lagta.
 *
 * Shop PC (asal business ka local DB) ko koi asar nahi:
 *   - wapas aane wali row ka `updated_at` file wale waqt se 1 second PEHLE
 *     rakha jata hai. Pull mein sirf nayi copy jeet-ti hai — shop PC ki copy
 *     hamesha nayi rehti hai, is liye cloud ki yeh copy wahan kabhi nahi
 *     likhi jati (chahe galat business ne beech mein usay badla ho).
 *   - phir cloud shop PC ko "resend" ka signal deta hai (sync_resend). Shop PC
 *     agli sync par apni push ki jagah backup ke waqt par wapas le jata hai
 *     aur us ke baad ka SAB data dobara bhejta hai — woh data jo in dinon
 *     cloud ne "this id already belongs to another business" keh kar rad
 *     kiya tha. Push mein shop PC ki copy jeet-ti hai, is liye cloud par
 *     wahi aata hai jo dukaan mein hai.
 */
final class ImportRepair
{
    public static function run(array $backup, string $into, bool $preview, string $by): array
    {
        $own = (string)($backup['business']['id'] ?? '');
        if (($backup['format'] ?? '') !== 'smartpos-backup' || $own === '')
            throw new \RuntimeException('This is not a SmartPOS backup file.');
        if ($own === $into) throw new \RuntimeException('Choose the business the file was imported INTO, not the business it came from.');
        $pdo = DB::pdo();
        $nq = $pdo->prepare("SELECT id, name FROM tenants WHERE id IN (?,?)");
        $nq->execute([$own, $into]);
        $names = array_column($nq->fetchAll(PDO::FETCH_ASSOC), 'name', 'id');
        if (!isset($names[$own])) throw new \RuntimeException('The business in this file no longer exists on this server.');
        if (!isset($names[$into])) throw new \RuntimeException('Target business not found.');

        self::ensure();   /* DDL transaction se pehle */

        $tables = array_merge(AdminData::MASTER_TABLES, ['users', 'user_roles']);
        $report = []; $moved = 0;
        $pdo->beginTransaction();
        try {
            foreach ($tables as $t) {
                $rows = (array)($backup['tables'][$t] ?? []);
                if (!$rows) continue;
                $cols = AdminData::cols($t);
                if (!$cols || !in_array('tenant_id', $cols, true)) continue;   /* bina tenant_id: parent ke saath khud theek */
                $hasS = in_array('site_id', $cols, true);
                $hasU = in_array('updated_at', $cols, true);
                $c = ['moved' => 0, 'already_home' => 0, 'not_found' => 0, 'other_business' => 0];
                $look = $pdo->prepare("SELECT tenant_id FROM `$t` WHERE id=? LIMIT 1");
                foreach ($rows as $r) {
                    $id = (string)($r['id'] ?? '');
                    if ($id === '') continue;
                    $look->execute([$id]);
                    $now = $look->fetchColumn();
                    if ($now === false) { $c['not_found']++; continue; }
                    if ((string)$now === $own) { $c['already_home']++; continue; }
                    if ((string)$now !== $into) { $c['other_business']++; continue; }
                    /* Poori row backup file wali (GT Road ki apni) — galat business ne
                       beech mein jo badla, woh wapas nahi jata. */
                    $set = array_diff_key(array_intersect_key((array)$r, array_flip($cols)), ['id' => 1]);
                    $set['tenant_id'] = $own;
                    if ($hasS && array_key_exists('site_id', $r)) $set['site_id'] = $r['site_id'];
                    if ($hasU && !empty($r['updated_at'])) {
                        $ts = strtotime((string)$r['updated_at']);
                        if ($ts) $set['updated_at'] = date('Y-m-d H:i:s', $ts - 1);
                    }
                    $sql = "UPDATE `$t` SET " . implode(',', array_map(fn($k) => "`$k`=?", array_keys($set)))
                         . " WHERE id=? AND tenant_id=?";
                    $a = array_values($set); $a[] = $id; $a[] = $into;
                    $st = $pdo->prepare($sql); $st->execute($a);
                    if ($st->rowCount() > 0) { $c['moved']++; $moved++; }
                }
                $report[$t] = $c;
            }

            $since = '';
            $ct = strtotime((string)($backup['created_at'] ?? ''));
            if ($ct) $since = date('Y-m-d H:i:s', $ct - 3600);   /* ek ghanta pehle se: zyada bhejna nuqsan nahi */
            if (!$preview && $since !== '') {
                $pdo->prepare("INSERT INTO sync_resend(tenant_id, token, since_at, reason, created_by, created_at)
                               VALUES(?,?,?,?,?,NOW(6))
                               ON DUPLICATE KEY UPDATE token=VALUES(token), since_at=LEAST(since_at, VALUES(since_at)),
                                 reason=VALUES(reason), created_by=VALUES(created_by), created_at=NOW(6)")
                    ->execute([$own, bin2hex(random_bytes(8)), $since,
                               'import repair: rows back from ' . $names[$into], $by]);
            }
            if ($preview) $pdo->rollBack(); else $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return ['ok' => true, 'preview' => $preview, 'moved' => $moved,
                'from' => $names[$into], 'back_to' => $names[$own],
                'resend_since' => $since, 'per_table' => $report];
    }

    /** Cloud: shop PC poochta hai "kya mujhe kuch dobara bhejna hai?" */
    public static function resendFor(string $tenantId): ?array
    {
        try {
            $q = DB::pdo()->prepare("SELECT token, since_at FROM sync_resend WHERE tenant_id=? LIMIT 1");
            $q->execute([$tenantId]);
            $r = $q->fetch(PDO::FETCH_ASSOC);
            return $r ? ['token' => (string)$r['token'], 'since' => (string)$r['since_at']] : null;
        } catch (\Throwable $e) { return null; }   /* table abhi nahi bani = koi signal nahi */
    }

    public static function ensure(): void
    {
        DB::pdo()->exec("CREATE TABLE IF NOT EXISTS sync_resend (
            tenant_id  CHAR(36) NOT NULL PRIMARY KEY,
            token      VARCHAR(32) NOT NULL,
            since_at   DATETIME(6) NOT NULL,
            reason     VARCHAR(255) NULL,
            created_by VARCHAR(190) NULL,
            created_at DATETIME(6) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
}

// build: V241 build 2026-12-30
