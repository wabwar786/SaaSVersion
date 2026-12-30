<?php
namespace Aio\Services;

use Aio\Services\ErrorLog;

use Aio\DB;
use PDO;

/**
 * Sync — offline-first local <-> cloud synchronisation.
 *
 *  - LOCAL node ke reads/writes hamesha LOCAL MySQL par hote hain (offline bhi).
 *  - Jab internet + cloud reachable ho, PUSH: local changed rows cloud par upsert.
 *  - PULL: cloud master data local par upsert (last-write-wins by updated_at).
 *  - Watermark-based: koi trigger/per-write code nahi. updated_at (ya created_at)
 *    ke basis par sirf changed rows bhejte hain. Sab upserts idempotent hain.
 */
final class Sync
{
    /** Column existence cache per table. */
    private static array $colCache = [];

    /** V218 — retail supplier payables (RetailPayables::ensureSchema makes them). */
    public const PAYABLE_TABLES = ['rtl_pay_slips', 'rtl_pay_slip_bills', 'rtl_supplier_payments', 'rtl_supplier_pay_alloc', 'rtl_doc_prints'];

    /** Aakhri connectivity error (diagnostics ke liye). */
    public static string $lastError = '';

    /** Is installation ka build (VERSION file se). */
    public static function localBuild(): string
    {
        static $v = null;
        if ($v !== null) return $v;
        $v = 'unknown';
        try {
            // Sealed package mein VERSION bundle ke andar hoti hai
            if (isset($GLOBALS['__sealed_files']['VERSION'])) {
                $t = (string)$GLOBALS['__sealed_files']['VERSION'];
                if (\trim($t) !== '') return $v = \trim($t);
            }
            $root = \defined('APP_ROOT') ? APP_ROOT : \dirname(__DIR__, 2);
            if (@\is_file($root . '/VERSION')) {
                $t = @\file_get_contents($root . '/VERSION');
                if ($t !== false && \trim($t) !== '') $v = \trim($t);
            }
        } catch (\Throwable $e) {}
        return $v;
    }

    /**
     * Cloud ka build. Dono taraf ka build match na kare to naye fixes
     * aadhe adhoore chalte hain — UI ko saaf batana is required.
     */
    public static function cloudBuild(int $ttl = 300): array
    {
        try {
            $q = DB::pdo()->prepare(
                "SELECT last_error, TIMESTAMPDIFF(SECOND,last_run_at,NOW()) age
                   FROM sync_state WHERE scope='cloud_build' LIMIT 1");
            $q->execute();
            if ($r = $q->fetch()) {
                $age = (int)$r['age'];
                if ($age >= 0 && $age < $ttl) {
                    return ['build' => (string)($r['last_error'] ?? ''), 'cached' => true];
                }
            }
        } catch (\Throwable $e) {}

        $build = '';
        try {
            $cc = self::cfg();
            [$code, $body] = self::httpPost(self::endpoint('sync-ping'),
                ['Content-Type: application/json', 'X-Sync-Token: ' . ($cc['token'] ?? ''),
                 'X-Node-Build: ' . self::localBuild(),
                 'X-Node-Code: '  . (string)($GLOBALS['config']['app']['node_code'] ?? '')], '{}', 4, 12);
            if ($code === 200) {
                $j = \json_decode((string)$body, true);
                $build = (string)($j['build'] ?? '');
                if (empty($j['features']['bulk_sync'])) $build .= ' (no bulk sync)';
            }
        } catch (\Throwable $e) {}

        try {
            DB::pdo()->prepare(
                "INSERT INTO sync_state (scope,watermark,last_run_at,last_status,last_error)
                 VALUES ('cloud_build','1970-01-01 00:00:00.000000',NOW(6),?,?)
                 ON DUPLICATE KEY UPDATE last_run_at=NOW(6), last_status=VALUES(last_status), last_error=VALUES(last_error)"
            )->execute([$build !== '' ? 'OK' : 'ERROR', $build]);
        } catch (\Throwable $e) {}

        return ['build' => $build, 'cached' => false];
    }

    /** CA bundle: package ke saath aaya hua, warna system ka. */
    public static function caBundle(): string
    {
        static $ca = null;
        if ($ca !== null) return $ca;
        $ca = '';
        $root = \defined('APP_ROOT') ? APP_ROOT : \dirname(__DIR__, 2);
        foreach ([$root . '/runtime/cacert.pem', $root . '/vendor/cacert.pem'] as $p) {
            if (\is_file($p) && \filesize($p) > 1000) { $ca = $p; return $ca; }
        }
        $ini = (string) \ini_get('curl.cainfo');
        if ($ini !== '' && \is_file($ini)) { $ca = $ini; return $ca; }
        foreach (['/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt'] as $p) {
            if (\is_file($p)) { $ca = $p; return $ca; }
        }
        return $ca;
    }

    /**
     * Step-by-step connectivity check. Chip par "Offline" dikhe to yeh
     * batata hai ke masla theek kahan hai.
     * @return array<int,array{step:string,ok:bool,detail:string}>
     */
    public static function diagnose(): array
    {
        $out = [];
        $add = function (string $step, bool $ok, string $detail) use (&$out) {
            $out[] = ['step' => $step, 'ok' => $ok, 'detail' => $detail];
        };
        $c = self::cfg();

        $add('Configuration', !empty($c['enabled']), !empty($c['enabled']) ? 'Sync is enabled' : 'Sync disabled in config');
        $url = (string)($c['cloud_api_url'] ?? '');
        $add('Cloud URL', $url !== '', $url !== '' ? $url : 'Not set - re-download the offline package');
        $add('Sync token', !empty($c['token']), !empty($c['token']) ? 'Present (' . \strlen((string)$c['token']) . ' chars)' : 'Missing - re-download the package');
        if ($url === '') return $out;

        $parts  = \parse_url($url) ?: [];
        $host   = (string)($parts['host'] ?? '');
        $scheme = (string)($parts['scheme'] ?? 'http');
        $port   = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        // curl na ho to bhi stream fallback chalta hai - is liye yeh failure nahi
        $add('HTTP client', true, \function_exists('curl_init')
            ? ('cURL ' . (\curl_version()['version'] ?? ''))
            : 'Built-in fallback (cURL not loaded)');

        if ($scheme === 'https') {
            $ca = self::caBundle();
            $add('SSL certificates', $ca !== '', $ca !== '' ? $ca : 'No CA bundle found - HTTPS will fail on Windows');
        }

        if (\filter_var($host, FILTER_VALIDATE_IP)) {
            $add('DNS lookup', true, "$host is a direct IP address (no lookup needed)");
        } else {
            $ip = $host !== '' ? \gethostbyname($host) : '';
            $dnsOk = ($ip !== '' && $ip !== $host);
            $add('DNS lookup', $dnsOk, $dnsOk ? "$host -> $ip"
                : "Could not resolve $host - an internet or DNS problem");
        }

        $t0 = \microtime(true);
        $sock = @\fsockopen(($scheme === 'https' ? 'ssl://' : '') . $host, $port, $en, $es, 6);
        $ms = (int)((\microtime(true) - $t0) * 1000);
        if ($sock) { \fclose($sock); $add('Connection', true, "Connected to $host:$port in {$ms}ms"); }
        else { $add('Connection', false, "Cannot reach $host:$port - $es (errno $en). Firewall/antivirus ya proxy check please."); return $out; }

        try {
            $cx = self::cfg();
            [$code, $res] = self::httpPost(self::endpoint('sync-ping'),
                ['Content-Type: application/json', 'X-Sync-Token: ' . ($cx['token'] ?? ''),
                 'X-Node-Build: ' . self::localBuild()], '{}', 6, 15);
            $j = \json_decode((string)$res, true);
            $add('Cloud response', $code === 200, $code === 200
                ? ('HTTP 200 - server role: ' . (string)($j['role'] ?? '?'))
                : ("HTTP $code - " . \substr(\strip_tags((string)$res), 0, 120)));
            if ($code === 200) {
                $cb = (string)($j['build'] ?? '');
                $lb = self::localBuild();
                $same = ($cb !== '' && \strtok($cb, ' ') === \strtok($lb, ' '));
                $add('Build match', $same,
                    $same ? "Both on $lb"
                          : "This computer: $lb  |  Cloud: " . ($cb !== '' ? $cb : 'unknown')
                            . " - deploy the latest build to the cloud and re-download the offline package");
                $diff = self::schemaDiff();
                $bad = \array_slice($diff, 0, 4);
                $add('Schema match', empty($diff), empty($diff)
                    ? 'Cloud database matches this computer'
                    : \implode(' | ', \array_map(
                        fn($d) => $d['table'] . '.' . $d['column'] . ': ' . $d['issue'], $bad))
                      . (\count($diff) > 4 ? (' (+' . (\count($diff) - 4) . ' more)') : ''));
                $add('Bulk sync support', !empty($j['features']['bulk_sync']),
                    !empty($j['features']['bulk_sync'])
                        ? 'Cloud supports fast bulk sync'
                        : 'Cloud is on an older build - sync will be slow and may time out');

                /* V62.2 — MODULE IDS.
                   `platform_modules.id` pehle har installation par random
                   thi. Node ki `user_module_access` rows cloud par kisi
                   module se match hi nahi karti thin, is liye online har
                   user "0 Modules" dikhata tha — bina kisi error ke.
                   Ab yeh mismatch SAAF NAZAR AATA hai. */
                try {
                    $cf = (string)(self::post('sync-schema', ['tables' => []])['module_fingerprint'] ?? '');
                    $lf = self::moduleFingerprint();
                    $mok = ($cf !== '' && $lf !== '' && $cf === $lf);
                    $add('Module IDs match', $mok, $mok
                        ? 'Module IDs match between the cloud and this computer'
                        : 'MISMATCH — permissions will not sync (every user shows "0 Modules" online). '
                          . 'Dono taraf `php scripts/migrate_module_ids.php` first.  '
                          . 'This: ' . substr($lf, 0, 8) . '  |  Cloud: ' . (($cf !== '') ? substr($cf, 0, 8) : 'unknown'));
                } catch (\Throwable $e) {
                    $add('Module IDs match', false, 'The check could not run: ' . substr($e->getMessage(), 0, 90));
                }
            }
        } catch (\Throwable $e) {
            $add('Cloud response', false, $e->getMessage());
            return $out;
        }

        try {
            [$code2, $res2] = self::httpPost(self::endpoint('sync-push'),
                ['Content-Type: application/json', 'X-Sync-Token: ' . ($c['token'] ?? '')],
                \json_encode(['table' => 'customers', 'rows' => []]), 6, 15);
            $j2 = \json_decode((string)$res2, true);
            $ok2 = ($code2 === 200 && !empty($j2['ok']));
            $add('Token accepted', $ok2, $ok2 ? 'Cloud accepted this business token'
                : ('Rejected: ' . (string)($j2['message'] ?? "HTTP $code2")));
        } catch (\Throwable $e) {
            $add('Token accepted', false, $e->getMessage());
        }
        return $out;
    }

    private static function cfg(): array
    {
        $c = $GLOBALS['config']['sync'] ?? [];
        /* Backward-compatible: kuch configs mein 'endpoint' likha hota hai
           aur kuch mein 'cloud_api_url'. Dono chalne is required. */
        if (empty($c['cloud_api_url'])) {
            if (!empty($c['endpoint']))      $c['cloud_api_url'] = $c['endpoint'];
            elseif (!empty($GLOBALS['config']['app']['cloud_url'])) {
                $c['cloud_api_url'] = rtrim((string)$GLOBALS['config']['app']['cloud_url'], '/') . '/api.php';
            }
        }
        /* V62 — DELETE CHANNEL.
           `sync_tombstones` har installation mein sync honi CHAHIYE, chahe
           config purani ho. Pehle sync sirf "kya badla" bhejti thi; "kya mit
           gaya" ka koi rasta nahi tha, is liye cloud par delete/reset hua
           data branch computer par zinda reh jata tha. Config edit karne ka
           intezar nahi kar sakte — yahan zabardasti daal rahe hain.

           V62.2 — wahi kahani PERMISSIONS ki thi. `user_module_access`
           kisi list mein thi hi nahi, is liye node par assign kiye hue
           modules kabhi cloud tak pohanchte hi nahi the aur online har
           user "0 Modules" dikhata tha. Purani config wale nodes ko bhi
           yeh milna is required. */
        /* V90 — `licence_keys_used` sync mein KABHI na jaye: wo us
           computer ki apni yaad-dasht hai. Warna node reset kar ke wahi
           key dobara lagai ja sakti. */
        /* V148 — `site_settings` ka bhi bilkul wahi qissa tha. Tax rates,
           price mode (inclusive/exclusive), currency, rounding aur
           receipt ki header/footer sab usi table par hain, aur wo table
           na node ki push list mein thi na pull mein. Portal par tax
           badal do — till purana hi charge karta rehta tha, aur kahin
           koi error nahi.

           Yahan (force mein) daalne ki wajah: PEHLE SE LAGE HUE nodes ki
           config un ki disk par likhi hui hai. Us list mein daalne se
           sirf nayi download hui packages theek hoti; yahan daalne se
           har purana node bhi sirf UPDATE.bat chala kar theek ho jata
           hai — aur customer ko offline version dobara download nahi
           karna parta. `is_secret` rows (FBR access key) phir bhi nahi
           jatin — wo shart changedRows() mein hai. */
        $force = [
            'sync_tombstones',
            'users', 'user_roles', 'roles', 'role_modules',
            'user_module_access', 'user_form_permissions',
            'site_settings',
        ];
        /* V218 — RETAIL SYNC. The offline package's own lists never had the
           supermarket tables, and the cloud refused every rtl_* table, so a
           retail shop PC never sent its sales, stock, purchases or supplier
           payments up. Now, ONLY on a retail business's shop PC:
             PUSH: every rtl_* table (sales, stock moves, purchases, returns,
                   supplier ledger, payment slips, CPV / BPV ...);
             PULL: catalogue master data + supplier ledger + payables, so a
                   CPV / BPV made by Accounts on the cloud reaches the shop.
           Restaurant shop PCs get nothing new here. Numbers made on a shop PC
           carry its code (PS-S1-000001), so the two sides never clash. */
        $forceBy = ['push_tables' => $force, 'pull_tables' => $force];
        /* V226 — item refunds (restaurant): both ways, like payments. */
        if (!self::isRetailNode()) {
            try { RefundService::ensureSchema(); } catch (\Throwable $e) {}
            $forceBy['push_tables'] = \array_merge($forceBy['push_tables'], RefundService::TABLES);
            $forceBy['pull_tables'] = \array_merge($forceBy['pull_tables'], RefundService::TABLES);
        }
        if (self::isRetailNode()) {
            $forceBy['push_tables'] = \array_merge($force, self::retailTables());
            $forceBy['pull_tables'] = \array_merge($force, ['rtl_departments', 'rtl_categories', 'rtl_brands', 'rtl_products',
                'rtl_product_barcodes', 'rtl_product_uom', 'units', 'suppliers', 'rtl_supplier_ledger',
                'rtl_docs', 'rtl_doc_lines'], self::PAYABLE_TABLES);   /* docs: a bill entered on the cloud shows in the shop's Supplier Payment too */
        }
        foreach (['push_tables', 'pull_tables'] as $k) {
            $list = (array)($c[$k] ?? []);
            if ($list) {
                foreach ($forceBy[$k] as $t) if (!in_array($t, $list, true)) $list[] = $t;
            }
            $c[$k] = $list;
        }
        return $c;
    }

    /** V218 — is this a shop PC of a RETAIL business? (never true on the cloud) */
    private static ?bool $retailNode = null;
    private static function isRetailNode(): bool
    {
        if (self::$retailNode !== null) return self::$retailNode;
        if ((string)($GLOBALS['config']['app']['role'] ?? '') === 'cloud') return self::$retailNode = false;
        $tid = (string)($GLOBALS['config']['app']['tenant_id'] ?? '');
        if ($tid === '') return self::$retailNode = false;
        try {
            $q = DB::pdo()->prepare("SELECT industry_code FROM tenants WHERE id=? LIMIT 1");
            $q->execute([$tid]);
            return self::$retailNode = \strtoupper((string)$q->fetchColumn()) === 'RETAIL';
        } catch (\Throwable $e) { return self::$retailNode = false; }
    }

    /** Every rtl_* table on this computer that sync can follow (has updated_at / created_at). */
    private static function retailTables(): array
    {
        $out = [];
        try {
            if (self::isRetailNode()) { try { RetailPayables::ensureSchema(); } catch (\Throwable $e) {} }
            foreach (DB::pdo()->query("SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()
                                        AND table_name LIKE 'rtl\\_%' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN) as $t) {
                if (self::tsColumn((string)$t)) $out[] = (string)$t;
            }
        } catch (\Throwable $e) {}
        return $out;
    }

    /** UI ke liye: sync kyun band hai, saaf wajah. */
    public static function statusReason(): string
    {
        $c = self::cfg();
        if (empty($c['enabled']))       return 'Sync is turned off in the configuration.';
        if (empty($c['cloud_api_url'])) return 'Cloud URL is not set in this installation.';
        if (empty($c['token']))         return 'Sync token is missing - download the offline package again.';
        return '';
    }

    public static function enabled(): bool
    {
        $c = self::cfg();
        return !empty($c['enabled']) && !empty($c['cloud_api_url']);
    }

    /* ------------------------- schema helpers ------------------------- */

    private static function columns(string $table): array
    {
        if (isset(self::$colCache[$table])) return self::$colCache[$table];
        /* Schema ka naam ASLI connection se lo, config se nahi.
           Railway/managed hosting par config ka database naam aksar us
           schema se mukhtalif hota hai jis se connection bana hota hai
           (misal env alag, ya alias). Us soorat mein information_schema
           khali lautata tha, tableExists() false ho jata tha aur har
           table "cloud par mojood nahi" keh kar reject ho jati thi. */
        $cols = [];
        try {
            $q = DB::pdo()->prepare(
                "SELECT column_name AS column_name FROM information_schema.columns
                  WHERE table_schema = DATABASE() AND table_name = ?"
            );
            $q->execute([$table]);
            $cols = array_column($q->fetchAll(PDO::FETCH_ASSOC), 'column_name');
        } catch (\Throwable $e) { $cols = []; }

        if (!$cols) {
            // Fallback: config wala naam bhi try kar lo
            try {
                $db = (string)($GLOBALS['config']['db']['database'] ?? '');
                if ($db !== '') {
                    $q = DB::pdo()->prepare(
                        "SELECT column_name AS column_name FROM information_schema.columns
                          WHERE table_schema = ? AND table_name = ?"
                    );
                    $q->execute([$db, $table]);
                    $cols = array_column($q->fetchAll(PDO::FETCH_ASSOC), 'column_name');
                }
            } catch (\Throwable $e) {}
        }
        if (!$cols) {
            // Aakhri koshish: seedha table se poochho
            try {
                foreach (DB::pdo()->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $cols[] = $r['Field'] ?? ($r['field'] ?? null);
                }
                $cols = array_values(array_filter($cols));
            } catch (\Throwable $e) { $cols = []; }
        }
        return self::$colCache[$table] = $cols;
    }

    private static function tableExists(string $table): bool
    {
        return count(self::columns($table)) > 0;
    }

    /** Which timestamp column to watermark on. */
    private static function tsColumn(string $table): ?string
    {
        $cols = self::columns($table);
        if (in_array('updated_at', $cols, true)) return 'updated_at';
        if (in_array('created_at', $cols, true)) return 'created_at';
        return null;
    }

    public static function tsCol(string $table): ?string { return self::tsColumn($table); }

    /**
     * platform_modules ka fingerprint — cloud aur node par HAMESHA barabar
     * hona is required. Alag ho to permissions sync ho kar bhi be-asar rehti
     * hain (join match hi nahi karta).
     */
    public static function moduleFingerprint(): string
    {
        /* ============================================================
           V144 — fingerprint ab PHP mein banta hai, SQL mein nahi.

           Pehle yeh ek hi SQL line thi:
               MD5(GROUP_CONCAT(CONCAT(module_key,':',id) ORDER BY ...))
           Us mein DO kharabiyan thin, aur dono ne cloud/node ko alag
           jawab diya — yani theek wahi cheez jo yeh fingerprint rokne
           ke liye bana tha:

           1) GROUP_CONCAT khamoshi se KAAT deta hai.
              Poori string 39 modules par ~2.3 KB hoti hai, magar MySQL 8
              ka default `group_concat_max_len` sirf 1024 hai (MariaDB ka
              1048576). Yani Railway (MySQL 8) 1024 bytes par kaat kar
              fingerprint banata tha aur offline node (MariaDB) poori
              string par — bilkul ek jaise data se DO ALAG fingerprint.
              Na error, na warning. Diagnostics hamesha "MISMATCH"
              dikhati rahi.

           2) SQL ka MD5 har server par uplabdh maana gaya tha.
              Railway ke log par:
                 SQLSTATE[42000]: 1305 FUNCTION railway.MD5 does not exist
              aur `migrate_module_ids.php` wahin mar gayi.

           PHP mein ginne se dono masle khatam: na koi limit, na kisi DB
           function par bharosa. Har MySQL/MariaDB version par bilkul
           wahi natija.
           ============================================================ */
        try {
            $rows = DB::pdo()->query(
                "SELECT module_key, id
                   FROM platform_modules
                  WHERE is_active=1
                  ORDER BY module_key"
            )->fetchAll(\PDO::FETCH_ASSOC);
            if (!$rows) return '';
            $parts = [];
            foreach ($rows as $r) $parts[] = (string)$r['module_key'] . ':' . (string)$r['id'];
            return \md5(\implode('|', $parts));
        } catch (\Throwable $e) { return ''; }
    }

    /* ------------------------- read/apply ------------------------- */

    /** Local rows changed after $since (exclusive), oldest first. */
    public static function changedRows(string $table, string $since, int $limit): array
    {
        if (!self::tableExists($table)) return [];
        $ts = self::tsColumn($table);
        if (!$ts) return [];
        // TENANT SCOPE: cloud par pull sirf usi tenant ki rows deta hai jo
        // token se authenticate hua. Warna ek node doosron ka data parh leta.
        $scope = $GLOBALS['sync_tenant_id'] ?? null;
        $site  = $GLOBALS['sync_site_id'] ?? null;
        $cols  = self::columns($table);
        $args  = [$since];
        $where = "`$ts` > ?";
        if ($scope && in_array('tenant_id', $cols, true)) {
            $where .= " AND tenant_id = ?";
            $args[] = $scope;
        }
        // Branch scope: multi-branch business mein ek branch ko doosri
        // branch ka transactional data neeche nahi aana is required.
        if ($site && in_array('site_id', $cols, true)) {
            /* NULL site_id = tenant-level data (misal customers jo kisi ek
               branch se bandhe nahi). Pehle sirf "site_id = ?" tha, is liye
               aisi saari rows kabhi neeche NahI aati thin. */
            $where .= " AND (site_id = ? OR site_id IS NULL)";
            $args[] = $site;
        }
        /* V148 — `site_settings` sync mein aaya (tax rates, price mode,
           currency, receipt lines — yeh portal par badalte the aur branch
           tak kabhi pohanchte hi nahi the). Magar `is_secret` rows NahI
           jatin: FBR ka access key / POS id us computer ki cheez hai aur
           usay network par bhejne ki koi wajah nahi. Yeh shart yahan ek
           dafa likhi hai, is liye PUSH aur PULL dono par lagti hai. */
        if (in_array('is_secret', $cols, true)) {
            $where .= " AND is_secret = 0";
        }
        $sql = "SELECT * FROM `$table` WHERE $where ORDER BY `$ts` ASC LIMIT $limit";
        $q = DB::pdo()->prepare($sql);
        $q->execute($args);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);

        /* ============================================================
           V159 — ITEM KI TASWEER UPAR NAHI JATI.

           `menu_items.image_url` mein poori tasweer BASE64 ban kar
           baithti hai — har item tak ~1MB. Aur `menu_items` sync ki
           dono fehriston mein hai, is liye counter par lagayi hui har
           tasweer cloud database mein chali jati thi. Chand sau items
           ke baad yeh sainkaron MB ban jata hai: backup bhara, pull
           sust, aur hosting ka kharcha barha — jabke us tasweer ko
           cloud par koi dekhta hi nahi.

           Ab tasweer SIRF us computer par rehti hai jahan lagayi gayi.

           SHART SIRF LOCAL NODE PAR hai, dono taraf nahi:
             local -> cloud (push)  : tasweer nikal di jati hai
             cloud -> local (pull)  : tasweer SAATH AATI HAI

           Kyunke cloud ki tasweeren QR menu aur customer ke mobile
           menu par nazar aati hain — wo malik khud lagata hai aur wo
           har branch tak pohanchni chahiyen. Neeche aane par wo local
           ki apni tasweer ko mitati bhi nahi (dekhein applyRows).
           ============================================================ */
        if ($rows && $table === 'menu_items' && cfg('app.role') !== 'cloud'
            && in_array('image_url', $cols, true)) {
            foreach ($rows as &$r) { $r['image_url'] = null; }
            unset($r);
        }

        return $rows;
    }

    /**
     * Generic idempotent upsert of $rows into $table (match by primary key `id`).
     * Runs with FK checks off inside a transaction — source data is trusted.
     * Returns number of rows applied.
     */
    /**
     * @param string|null $forceTenantId Cloud par: jo tenant token se
     *   authenticate hua uska id. Har incoming row par FORCE hota hai —
     *   ek node doosre tenant ka data likh hi nahi sakta.
     */
    /**
     * Rows ko is DB mein daalta/update karta hai.
     *
     * @param string|null $forceTenantId Cloud par: token se authenticate hue
     *   tenant ka id. Har row par FORCE hota hai — ek node doosre tenant ka
     *   data likh hi nahi sakta.
     * @param bool $lastWriteWins Pull (cloud -> local) ke liye true: agar
     *   local row zyada nayi hai to use overwrite NahI kiya jata, warna
     *   abhi kaata gaya bill purani cloud copy se mit jata.
     */
    public static function applyRows(string $table, array $rows, ?string $forceTenantId = null, bool $lastWriteWins = false): int
    {
        self::$lastKept = 0;
        if (!$rows) return 0;
        /* V218 — payables tables are made on first use; rows arriving first make them. */
        if (\in_array($table, self::PAYABLE_TABLES, true) && !self::tableExists($table)) {
            try { RetailPayables::ensureSchema(); self::$colCache = []; } catch (\Throwable $e) {}
        }
        /* V231 — retail sale-counter columns / rtl_pin_log: made on first use.
           Only for retail rows (rtl_* tables, or account rows that carry an
           account_no) — a restaurant's rows never trigger it. */
        static $v231 = false;
        if (!$v231 && (\strncmp($table, 'rtl_', 4) === 0 || ($table === 'cashier_shifts' && \array_key_exists('account_no', (array)($rows[0] ?? []))))) {
            $v231 = true;
            try { RetailCounter::ensureSchema(); self::$colCache = []; } catch (\Throwable $e) {}
        }
        if (\in_array($table, RefundService::TABLES, true) && !self::tableExists($table)) {   /* V226 */
            try { RefundService::ensureSchema(); self::$colCache = []; } catch (\Throwable $e) {}
        }
        if (!self::tableExists($table)) {
            // Yeh bhi ek KHAMOSH rasta tha: table cloud par mojood na ho to
            // chupchaap 0 wapas aata tha - node ko "rejected" dikhta, wajah
            // kahin nahi.
            self::$lastRowErrors[$table] = 'table does not exist on the cloud database (run the migrations there)';
            return 0;
        }
        $cols      = self::columns($table);
        $pdo       = DB::pdo();
        $hasTenant = in_array('tenant_id', $cols, true);
        $ts        = self::tsColumn($table);

        $applied = 0; $skipped = 0; $failed = 0; $conflicts = 0; $noId = 0; $lastErr = '';
        self::$lastAudit = [];   // har row ka anjaam (diagnostics ke liye)
        $touched = []; $rehomed = [];   /* V207 — jin bills ko baad mein jaanchna hai */
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($rows as $row) {
            $data = array_intersect_key((array)$row, array_flip($cols));
            if (!isset($data['id'])) {
                // PEHLE: yeh row CHUPCHAAP gir jati thi - na applied, na
                // failed, na conflict. Node ko sirf "rejected by cloud"
                // dikhta tha aur wajah kahin darj hi nahi hoti thi.
                $noId++;
                $rid = (string)(((array)$row)['id'] ?? '');
                self::$lastAudit[] = ['id' => $rid, 'status' => 'SKIPPED',
                    'reason' => $rid === ''
                        ? 'row has no id'
                        : 'the cloud table has no "id" column for this row'];
                continue;
            }
            if ($forceTenantId !== null && $hasTenant) $data['tenant_id'] = $forceTenantId;

            /* ============================================================
               V159 — KHALI TASWEER KISI MOJOOD TASWEER KO NA MITAYE.

               `changedRows()` push par `image_url` nikal deta hai, is
               liye node se cloud par hamesha KHALI aati hai. Agar hum
               usay waise hi likh dein to:

                 * cloud par: malik ki lagayi hui QR-menu wali tasweer
                   har sync par mit jati (jabke node ne bheji hi nahi
                   thi, sirf khali jagah bheji thi)
                 * node par: cloud khali ho to counter par lagayi hui
                   tasweer agle pull par gayab ho jati

               Is liye qanoon ek hi hai, dono taraf: KHALI tasweer ko
               likha hi nahi jata. Tasweer tabhi badalti hai jab doosri
               taraf se asal tasweer aaye. Mitani ho to usi computer
               par se hatani hogi jahan lagi hai — wahi theek bhi hai.
               ============================================================ */
            if ($table === 'menu_items' && array_key_exists('image_url', $data)
                && ($data['image_url'] === null || $data['image_url'] === '')) {
                unset($data['image_url']);
            }

            /* ============================================================
               V191 — RETAIL: CLOUD KA PURANA STOCK DUKAN KA STOCK NA MITAYE.

               `rtl_products` pull mein hai (malik portal par price ya naam
               badle to dukan tak aaye). Magar poori row aati thi — stock
               samet. Audit mein: node par stock 71.5, cloud ki copy (sirf
               price badli thi) aayi aur stock 100 ho gaya, koi stock move
               nahi bana.

               Stock dukan ke computer par banta hai (bill, GRN, ginti) —
               wohi aakhri faisla hai. Is liye PULL par (`$lastWriteWins`
               sirf pull par true hota hai) `stock_qty` likha hi nahi
               jata. Push par (dukan -> cloud) waisa hi jata hai jaisa tha.
               Sirf yeh ek table, sirf yeh ek column — restaurant ki kisi
               table par asar nahi.
               ============================================================ */
            if ($lastWriteWins && $table === 'rtl_products') {
                unset($data['stock_qty']);
            }

            /* ============================================================
               V174 — BAND HO CHUKA BILL SYNC SE DOBARA NAHI KHULTA.

               Shikayat: "bill close hone ke baad kabhi kabhi wapis Hold
               mein aa jata hai."

               Poore software mein `order_status='OPEN'` SIRF naya order
               banate waqt likha jata hai — koi bhi code band bill ko
               dobara nahi kholta. Magar SYNC row ko poora badal deta
               hai, aur cloud push par last-write-wins lagta hi nahi:
               jo row node bhejta hai, cloud bilkul waise hi likh deta
               hai.

               Nateeja yeh banta tha:
                 - bill cloud par band hua (ya pehle sync ho kar band
                   hua aur node ki apni copy khuli reh gayi)
                 - node ne agle sync par apni PURANI khuli copy bheji
                 - cloud ne CLOSED ko OPEN kar diya, hold_status 1 —
                   aur bill dobara Hold Bills mein aa gaya

               Chala kar dekha gaya: CLOSED -> OPEN, hold_status 0 -> 1,
               node ki row 10 minute purani hone ke bawajood.

               Qanoon ab yeh hai: bill ka safar sirf AAGE chalta hai.
               OPEN -> CLOSED/CANCELLED/VOID. Jo bill yahan khatam ho
               chuka, usay koi bahar se aane wali row dobara nahi khol
               sakti. Aisi row chhorh di jati hai aur log mein darj ho
               jati hai, taake nazar bhi aaye.

               Poori row chhorhte hain, sirf status nahi — kyunke agar
               node ki copy abhi khuli hai to us par naye items bhi lag
               chuke ho sakte hain, aur wo band bill par likhna wohi
               purana "band bill dobara likh diya" wala nuqsaan hai.
               ============================================================ */
            if ($table === 'orders'
                && isset($data['order_status'])
                && strtoupper(trim((string)$data['order_status'])) === 'OPEN') {
                try {
                    $sq = $pdo->prepare("SELECT order_status FROM orders WHERE id=? LIMIT 1");
                    $sq->execute([$data['id']]);
                    $localStatus = strtoupper(trim((string)($sq->fetchColumn() ?: '')));
                    if ($localStatus !== '' && $localStatus !== 'OPEN') {
                        /* V207 — nishani: bhejne wale ke paas yeh bill abhi KHULA hai,
                           yani us ki nayi lines band hone ke baad ki hain (neeche). */
                        try { self::markOpenCopy($pdo, (string)$data['id']); } catch (\Throwable $e) {}
                        $skipped++;
                        self::$lastAudit[] = ['id' => (string)$data['id'], 'status' => 'KEPT',
                            'reason' => 'bill '.(string)($data['bill_no'] ?? '').' is already '
                                        .$localStatus.' here - an OPEN copy cannot reopen it'];
                        continue;
                    }
                } catch (\Throwable $e) { /* pehra na chale to purana amal */ }
            }

            /* ============================================================
               V207 — DO JAGAH BAND HUA BILL: JO PEHLE BAND HUA WOHI ASAL.

               Audit: hold bill cloud par bhi charge hua aur sync se pehle
               shop PC par bhi. Dono taraf bill CLOSED, magar alag waqt,
               alag account. Pehle jo copy baad mein pohanchti wo pehli ko
               mita deti — aur har taraf alag "aakhri" copy reh jati.
               Ab dono taraf ek hi qanoon: jis ka band hone ka waqt PEHLE
               hai wohi rehti hai. Baad wali copy chhorh di jati hai (aur
               us ki payment neeche resolveOrders() alag kar deta hai).
               Pull par last-write-wins is faisle ko nahi palatta.
               ============================================================ */
            $forceApply = false;
            if ($table === 'orders' && !empty($data['closed_at'])
                && in_array(strtoupper(trim((string)($data['order_status'] ?? ''))), ['CLOSED','VOID','CANCELLED'], true)) {
                try {
                    $fq = $pdo->prepare("SELECT order_status, closed_at FROM orders WHERE id=? LIMIT 1");
                    $fq->execute([$data['id']]);
                    if ($lo = $fq->fetch(\PDO::FETCH_ASSOC)) {
                        $lst = strtoupper((string)$lo['order_status']);
                        $lc = self::tsNorm((string)($lo['closed_at'] ?? ''));
                        $ic = self::tsNorm((string)$data['closed_at']);
                        if (in_array($lst, ['CLOSED','VOID','CANCELLED'], true) && $lc !== '' && $lc !== $ic) {
                            $touched[(string)$data['id']] = true;
                            if (strcmp($ic, $lc) > 0) {
                                $skipped++;
                                self::$lastAudit[] = ['id' => (string)$data['id'], 'status' => 'KEPT',
                                    'reason' => 'bill '.(string)($data['bill_no'] ?? '').' was closed here earlier - the later close is a sync conflict'];
                                continue;
                            }
                            $forceApply = true;
                        }
                    }
                } catch (\Throwable $e) { /* pehra na chale to purana amal */ }
            }

            /* ============================================================
               V207 — BAND BILL MEIN NAYI LINE NAHI JURTI.

               Audit: cloud ne bill Rs 960 par band kiya; shop PC ko abhi
               pata nahi tha aur waiter ne Naan (Rs 80) jor diya. Sync ke
               baad band bill mein 1,040 ki lines, paisa 960 — Naan muft.
               Ab aisi NAYI line usi table ke ek naye khule (hold) bill mein
               jaati hai, taake us ke paise liye ja saken. Band bill ki
               mojooda line ko badalne wali copy (qty/raqam) chhorh di jati
               hai aur conflict list mein darj hoti hai.
               ============================================================ */
            if ($table === 'order_items' && !empty($data['order_id'])) {
                try {
                    $oq = $pdo->prepare("SELECT id, tenant_id, site_id, bill_no, order_status, order_source, service_mode,
                                                table_id, customer_id, waiter_user_id, guest_count, created_by_user_id
                                           FROM orders WHERE id=? LIMIT 1");
                    $oq->execute([$data['order_id']]);
                    $ord = $oq->fetch(\PDO::FETCH_ASSOC);
                    if ($ord && in_array(strtoupper((string)$ord['order_status']), ['CLOSED','VOID','CANCELLED'], true)) {
                        /* Sirf tab jab bhejne wale ne is bill ki KHULI copy bheji thi.
                           Aam sync mein band bill pehle aata hai aur us ki lines baad
                           mein — woh asal lines hain, unhen haath nahi lagana. */
                        $wasOpen = self::hasOpenCopy($pdo, (string)$ord['id']);
                        $lq = $pdo->prepare("SELECT order_id, qty, unit_price, line_total, voided_qty FROM order_items WHERE id=? LIMIT 1");
                        $lq->execute([$data['id']]);
                        $loc = $lq->fetch(\PDO::FETCH_ASSOC);
                        $orig = $data;
                        if (!$loc && $wasOpen) {
                            $nid = self::rehomeOrder($pdo, $ord);
                            $data['order_id'] = $nid;
                            if ($ts) $data[$ts] = date('Y-m-d H:i:s').'.'.sprintf('%06d', (int)(fmod(microtime(true), 1) * 1e6));
                            $rehomed[$nid] = true;
                            self::conflictNote($pdo, $ord, 'LINE_AFTER_CLOSE', 'order_items', (string)$data['id'],
                                (float)($data['line_total'] ?? 0), $orig,
                                'Line '.(string)($data['item_name_snapshot'] ?? '').' came after bill '.$ord['bill_no']
                                .' was closed - moved to new open bill '.self::billOf($pdo, $nid));
                        } elseif ($loc && (string)$loc['order_id'] !== (string)$data['order_id']) {
                            $data['order_id'] = $loc['order_id'];   /* yahan pehle hi naye bill mein ja chuki */
                        } elseif ($loc && $wasOpen && (abs((float)$loc['qty'] - (float)($data['qty'] ?? $loc['qty'])) > 0.0001
                               || abs((float)$loc['unit_price'] - (float)($data['unit_price'] ?? $loc['unit_price'])) > 0.0001
                               || abs((float)$loc['line_total'] - (float)($data['line_total'] ?? $loc['line_total'])) > 0.0001
                               || abs((float)$loc['voided_qty'] - (float)($data['voided_qty'] ?? $loc['voided_qty'])) > 0.0001)) {
                            $skipped++;
                            self::conflictNote($pdo, $ord, 'LINE_CHANGED_AFTER_CLOSE', 'order_items', (string)$data['id'].'@'.(string)($data[$ts] ?? ''),
                                (float)($data['line_total'] ?? 0) - (float)$loc['line_total'], $data,
                                'Change to '.(string)($data['item_name_snapshot'] ?? 'a line').' on closed bill '.$ord['bill_no']
                                .' (qty '.(float)$loc['qty'].' -> '.(float)($data['qty'] ?? 0).') not applied');
                            self::$lastAudit[] = ['id' => (string)$data['id'], 'status' => 'KEPT',
                                'reason' => 'bill '.$ord['bill_no'].' is closed here - line change not applied'];
                            continue;
                        }
                    }
                } catch (\Throwable $e) { /* pehra na chale to purana amal */ }
            }
            /* V207 — hataye gaye doosre stock-kami ki lines baad mein aayen to bhi nahi likhi jatin */
            if ($table === 'stock_transaction_lines' && !empty($data['stock_transaction_id'])) {
                try {
                    self::conflictsEnsure($pdo);
                    $xq = $pdo->prepare("SELECT 1 FROM sync_bill_conflicts WHERE ref_table='stock_transactions' AND ref_id=? LIMIT 1");
                    $xq->execute([$data['stock_transaction_id']]);
                    if ($xq->fetchColumn()) {
                        $skipped++;
                        self::$lastAudit[] = ['id' => (string)$data['id'], 'status' => 'KEPT',
                            'reason' => 'belongs to a duplicate stock deduction removed as a sync conflict'];
                        continue;
                    }
                } catch (\Throwable $e) {}
            }
            if ($table === 'payments' && !empty($data['order_id'])) $touched[(string)$data['order_id']] = true;
            if ($table === 'stock_transactions' && strtoupper((string)($data['reference_type'] ?? '')) === 'ORDER'
                && !empty($data['reference_id'])) $touched[(string)$data['reference_id']] = true;

            try {
                // Last-write-wins: local copy nayi ho to chhoR do
                if ($lastWriteWins && !$forceApply && $ts && !empty($data[$ts])) {
                    $q = $pdo->prepare("SELECT `$ts` FROM `$table` WHERE id=? LIMIT 1");
                    $q->execute([$data['id']]);
                    $localTs = $q->fetchColumn();
                    if ($localTs !== false && \strtotime((string)$localTs) > \strtotime((string)$data[$ts])) {
                        $skipped++; continue;
                    }
                }
                /* PEHLE: "INSERT ... ON DUPLICATE KEY UPDATE" chalti thi. Agar
                   doosre node ki row ka koi UNIQUE key (misal site+date+bill_no)
                   takra jata to wo MOJOODA row ko overwrite kar deti thi —
                   do alag bills mil kar ek ban jate the aur raqam badal jati
                   thi, phir bhi "applied" count barh jata tha. Ab:
                     - wahi id maujood  -> UPDATE by id
                     - nahi maujood     -> INSERT; koi doosri unique takra
                                           jaye to row REJECT + conflict log. */
                /* ============================================================
                   V174 — EK BUSINESS KI ROW DOOSRE BUSINESS SE NA BADLE.

                   Pehle row sirf `id` se dhoondi jati thi aur `UPDATE
                   ... WHERE id=?` chalti thi — tenant ki koi shart nahi.
                   Saath hi upar `tenant_id` zabardasti bhejne wale node
                   ka laga diya jata hai. Dono mil kar yeh bante thay:

                     agar kisi doosre business ki row ka id wohi nikla,
                     to us ki row BADAL bhi jati aur us ka tenant_id bhi
                     is business ka ho jata — yani doosre ka bill, menu
                     ya customer is business mein chala aata.

                   UUID random hote hain, is liye yeh ittefaqan nahi hota.
                   Magar ek bohat aam shortcut se zaroor hota: kisi naye
                   customer ke liye chalta hua offline folder COPY kar
                   dena. Us soorat mein dono ke saare id bilkul ek jaise
                   hote hain, aur cloud par dono businesses ek doosre ka
                   data mitate rehte — bilkul khamoshi se.

                   Ab row apne hi business ke andar dhoondi jati hai, aur
                   UPDATE bhi usi shart ke sath chalti hai. Kisi doosre
                   business ki row mile to usay HAATH NAHI LAGATE —
                   conflict mein darj kar ke chhorh dete hain.
                   ============================================================ */
                $scoped = ($hasTenant && $forceTenantId !== null);
                $ex = $pdo->prepare($scoped
                        ? "SELECT tenant_id FROM `$table` WHERE id=? LIMIT 1"
                        : "SELECT 1 FROM `$table` WHERE id=? LIMIT 1");
                $ex->execute([$data['id']]);
                $found = $ex->fetchColumn();
                if ($scoped && $found !== false && (string)$found !== (string)$forceTenantId) {
                    $conflicts++;
                    self::$lastConflicts[] = ['table' => $table, 'id' => (string)$data['id'],
                        'key' => isset($data['bill_no']) ? ('bill '.$data['bill_no']) : '',
                        'error' => 'this id already belongs to another business - row not applied'];
                    self::$lastAudit[] = ['id' => (string)$data['id'], 'status' => 'CONFLICT',
                        'reason' => 'this id already belongs to another business on the cloud'];
                    continue;
                }
                if ($found !== false) {
                    $upd = array_diff_key($data, ['id' => 1]);
                    if ($upd) {
                        $set = implode(',', array_map(fn($k) => "`$k`=?", array_keys($upd)));
                        $args = array_values($upd); $args[] = $data['id'];
                        $sql = "UPDATE `$table` SET $set WHERE id=?";
                        if ($scoped) { $sql .= " AND tenant_id=?"; $args[] = $forceTenantId; }
                        $pdo->prepare($sql)->execute($args);
                    }
                    $applied++;
                    self::$lastAudit[] = ['id' => (string)$data['id'], 'status' => 'UPDATED', 'reason' => ''];
                } else {
                    $keys = array_keys($data);
                    $ph   = implode(',', array_fill(0, count($keys), '?'));
                    try {
                        $pdo->prepare("INSERT INTO `$table` (`" . implode('`,`', $keys) . "`) VALUES ($ph)")
                            ->execute(array_values($data));
                        $applied++;
                        self::$lastAudit[] = ['id' => (string)$data['id'], 'status' => 'INSERTED', 'reason' => ''];
                    } catch (\PDOException $pe) {
                        if ((int)$pe->getCode() === 23000) {
                            $conflicts++;
                            self::$lastConflicts[] = ['table' => $table, 'id' => (string)$data['id'],
                                'key' => isset($data['bill_no']) ? ('bill '.$data['bill_no']) : '',
                                'error' => \substr($pe->getMessage(), 0, 140)];
                            self::$lastAudit[] = ['id' => (string)$data['id'], 'status' => 'CONFLICT',
                                'reason' => \substr(\preg_replace('/\s+/', ' ', $pe->getMessage()) ?? '', 0, 180)];
                            continue;
                        }
                        throw $pe;
                    }
                }
            } catch (\Throwable $e) {
                // Ek row ka masla (misal duplicate bill number) poori batch
                // ko na rokay — baqi rows chalti rahen.
                $failed++;
                $lastErr = \substr(\preg_replace('/\s+/', ' ', $e->getMessage()) ?? '', 0, 220);
                self::$lastAudit[] = ['id' => (string)($data['id'] ?? '?'), 'status' => 'FAILED',
                    'reason' => $lastErr];
            }
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

        /* V207 — is batch ke bills: ek bill, ek payment, ek stock kami. */
        foreach (array_keys($rehomed) as $rid) {
            try { self::rehomeTotals($pdo, (string)$rid); } catch (\Throwable $e) {}
        }
        foreach (array_keys($touched) as $oid) {
            try { self::resolveOrder($pdo, (string)$oid); } catch (\Throwable $e) {
                self::$lastRowErrors[$table] = 'conflict check: '.\substr($e->getMessage(), 0, 160);
            }
        }

        if ($failed > 0) {
            self::$lastRowErrors[$table] = "$failed row(s) skipped: $lastErr";
        }
        if ($noId > 0) {
            self::$lastRowErrors[$table] = ($p0 = self::$lastRowErrors[$table] ?? '')
                . ($p0 ? ' | ' : '')
                . "$noId row(s) skipped - the cloud table is missing columns this row needs (schema is older on the cloud)";
        }
        if ($conflicts > 0) {
            self::$lastRowErrors[$table] = ($self = self::$lastRowErrors[$table] ?? '')
                . ($self ? ' | ' : '')
                . "$conflicts row(s) rejected - duplicate key (another device already used that number)";
        }
        self::$lastSkipped += $skipped;
        /* V207 — KEPT = jaan boojh kar rakhi gayi local copy (band bill dobara
           nahi khulta, pehle band hua bill asal, band bill ki line nahi badalti).
           Yeh faisla hai, kharabi nahi: bhejne wala in rows par atak kar 3 dafa
           dobara koshish na kare. */
        self::$lastKept = count(array_filter(self::$lastAudit, fn($a) => $a['status'] === 'KEPT'));
        return $applied;
    }

    /* ======================= V207 sync conflicts ======================= */

    private static function tsNorm(string $t): string
    {
        $t = trim($t);
        if ($t === '') return '';
        if (strpos($t, '.') === false) $t .= '.000000';
        return str_pad(substr($t, 0, 26), 26, '0');
    }

    private static function billOf(\PDO $pdo, string $id): string
    {
        $q = $pdo->prepare("SELECT bill_no FROM orders WHERE id=?"); $q->execute([$id]);
        return (string)($q->fetchColumn() ?: '');
    }

    private static function uuidFrom(string $seed): string
    {
        $h = md5($seed);
        return substr($h,0,8).'-'.substr($h,8,4).'-4'.substr($h,13,3).'-a'.substr($h,17,3).'-'.substr($h,20,12);
    }

    /** Jis computer par yeh chal raha hai us ki taraf ka naam: shop PC ka code, ya C (cloud). */
    private static function sideTag(): string
    {
        if ((string)($GLOBALS['config']['app']['role'] ?? '') === 'cloud') {
            /* cloud par: line jis shop PC se aayi, naya bill usi ka */
            $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($_SERVER['HTTP_X_NODE_CODE'] ?? '')) ?? '');
            return $c !== '' ? substr($c, 0, 4) : 'N';
        }
        return 'C';   /* shop PC par pull: line cloud se aayi */
    }

    /** Band bill par aayi nayi line ke liye usi table par naya khula (hold) bill. */
    private static function rehomeOrder(\PDO $pdo, array $o): string
    {
        $tag  = self::sideTag();
        $base = preg_replace('~/.*$~', '', (string)$o['bill_no']);
        /* bill shop PC ka ho to us ka prefix (L9-) rakho; cloud ka naya bill
           bina prefix — taake jis taraf line bani wahi charge kare */
        if ($tag === 'C') $base = preg_replace('/^[A-Z0-9]{1,4}-/i', '', $base);
        elseif (!preg_match('/^[A-Z0-9]{1,4}-/i', $base)) $base = $tag.'-'.$base;
        for ($n = 1; $n <= 9; $n++) {
            $bill = $base.'/'.($n === 1 ? 'A' : chr(64 + $n));
            $id = self::uuidFrom('v207-rehome|'.$o['id'].'|'.$tag.'|'.$n);
            $q = $pdo->prepare("SELECT order_status FROM orders WHERE id=? LIMIT 1"); $q->execute([$id]);
            $st = $q->fetchColumn();
            if ($st === 'OPEN') return $id;
            if ($st !== false) continue;
            try {
                $pdo->prepare("INSERT INTO orders(id,tenant_id,site_id,bill_no,business_date,order_source,service_mode,
                                    order_status,payment_status,table_id,customer_id,waiter_user_id,guest_count,
                                    subtotal,grand_total,hold_status,held_at,opened_at,created_by_user_id,notes,updated_at)
                               VALUES(?,?,?,?,?,?,?,'OPEN','UNPAID',?,?,?,?,0,0,1,NOW(6),NOW(6),?,?,NOW(6))")
                    ->execute([$id, $o['tenant_id'], $o['site_id'], $bill, date('Y-m-d'), $o['order_source'] ?: 'POS',
                               $o['service_mode'] ?: 'DINE_IN', $o['table_id'], $o['customer_id'], $o['waiter_user_id'],
                               $o['guest_count'], $o['created_by_user_id'],
                               '[V207 sync: item added after bill '.$o['bill_no'].' was closed]']);
                return $id;
            } catch (\PDOException $e) {
                if ((int)$e->getCode() !== 23000) throw $e;   /* number pehle se: agla harf */
            }
        }
        throw new \RuntimeException('could not open a new bill for a line on closed bill '.$o['bill_no']);
    }

    private static function rehomeTotals(\PDO $pdo, string $id): void
    {
        $pdo->prepare("UPDATE orders o SET
                          subtotal=(SELECT COALESCE(SUM(line_total),0) FROM order_items i WHERE i.order_id=o.id AND i.status='ACTIVE'),
                          grand_total=(SELECT COALESCE(SUM(line_total),0) FROM order_items i WHERE i.order_id=o.id AND i.status='ACTIVE')
                        WHERE o.id=? AND o.order_status='OPEN'")->execute([$id]);
    }

    /** Bhejne wale ne band bill ki KHULI copy bheji (V174 ne chhorh di) — yaad rakho. */
    private static function markOpenCopy(\PDO $pdo, string $orderId): void
    {
        self::conflictsEnsure($pdo);
        $pdo->prepare("INSERT IGNORE INTO sync_bill_conflicts(id,order_id,kind,ref_table,ref_id,note)
                       VALUES(?,?,'OPEN_COPY','orders',?,'sender still had this bill open')")
            ->execute([self::uuidFrom('v207-open|'.$orderId), $orderId, $orderId]);
    }

    private static function hasOpenCopy(\PDO $pdo, string $orderId): bool
    {
        self::conflictsEnsure($pdo);
        $q = $pdo->prepare("SELECT 1 FROM sync_bill_conflicts WHERE ref_table='orders' AND ref_id=? AND kind='OPEN_COPY' LIMIT 1");
        $q->execute([$orderId]);
        return (bool)$q->fetchColumn();
    }

    private static bool $confReady = false;
    public static function conflictsEnsure(\PDO $pdo): void
    {
        if (self::$confReady) return;
        $pdo->exec("CREATE TABLE IF NOT EXISTS sync_bill_conflicts(
            id CHAR(36) NOT NULL PRIMARY KEY,
            tenant_id CHAR(36) NULL, site_id CHAR(36) NULL,
            order_id CHAR(36) NULL, bill_no VARCHAR(40) NULL,
            kind VARCHAR(40) NOT NULL, ref_table VARCHAR(40) NOT NULL, ref_id VARCHAR(80) NOT NULL,
            amount DECIMAL(14,2) NOT NULL DEFAULT 0,
            note VARCHAR(400) NULL, row_json MEDIUMTEXT NULL,
            created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            UNIQUE KEY uq_sc_ref(ref_table, ref_id),
            KEY ix_sc_site(site_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::$confReady = true;
    }

    /** Conflict list + Audit log mein ek dafa darj (wohi row dobara aaye to dobara nahi). */
    private static function conflictNote(\PDO $pdo, array $o, string $kind, string $refTable, string $refId,
                                         float $amount, array $row, string $note): void
    {
        self::conflictsEnsure($pdo);
        $ins = $pdo->prepare("INSERT IGNORE INTO sync_bill_conflicts(id,tenant_id,site_id,order_id,bill_no,kind,ref_table,ref_id,amount,note,row_json)
                              VALUES(?,?,?,?,?,?,?,?,?,?,?)");
        $ins->execute([self::uuidFrom('v207-conf|'.$refTable.'|'.$refId), $o['tenant_id'] ?? null, $o['site_id'] ?? null,
                       $o['id'] ?? null, $o['bill_no'] ?? null, $kind, $refTable, substr($refId, 0, 80),
                       round($amount, 2), substr($note, 0, 400), json_encode($row, JSON_UNESCAPED_UNICODE)]);
        if ($ins->rowCount() < 1) return;
        try {
            $pdo->prepare("INSERT INTO audit_log(id,tenant_id,site_id,user_id,username,role_name,action,module,
                                record_id,record_label,description,created_at)
                           VALUES(?,?,?,NULL,'sync','System','SYNC_CONFLICT','sync',?,?,?,NOW(6))")
                ->execute([uuid(), $o['tenant_id'] ?? null, $o['site_id'] ?? null, $o['id'] ?? null,
                           substr('Bill '.($o['bill_no'] ?? '').' · '.$kind.' · Rs '.round($amount), 0, 200), substr($note, 0, 400)]);
        } catch (\Throwable $e) {}
    }

    /**
     * Ek bill, ek payment. Do jagah charge hua bill: jo payment PEHLE hui wohi
     * rehti hai; doosri sale / galle se nikal kar conflict list mein (poori
     * row mehfooz). Isi tarah bill ki doosri stock-kami bhi. Dono computer
     * yahi qanoon chalate hain, is liye dono par ek hi payment bachti hai.
     */
    public static function resolveOrder(\PDO $pdo, string $orderId): void
    {
        $oq = $pdo->prepare("SELECT id,tenant_id,site_id,bill_no FROM orders WHERE id=? LIMIT 1");
        $oq->execute([$orderId]);
        $o = $oq->fetch(\PDO::FETCH_ASSOC);
        if (!$o) return;


        $pq = $pdo->prepare("SELECT * FROM payments WHERE order_id=? AND status='COMPLETED' ORDER BY paid_at, id");
        $pq->execute([$orderId]);
        $pays = $pq->fetchAll(\PDO::FETCH_ASSOC);
        if (count($pays) > 1) {
            $keep = array_shift($pays);
            foreach ($pays as $py) {
                self::conflictNote($pdo, $o, 'DOUBLE_PAYMENT', 'payments', (string)$py['id'], (float)$py['amount'], $py,
                    'Bill '.$o['bill_no'].' was charged on two computers before sync. Kept the first payment (Rs '
                    .round((float)$keep['amount']).' at '.substr((string)$keep['paid_at'], 0, 19).'); second payment Rs '
                    .round((float)$py['amount']).' at '.substr((string)$py['paid_at'], 0, 19).' removed from sales and till');
                $pdo->prepare("DELETE FROM payments WHERE id=?")->execute([$py['id']]);
            }
        }

        $sq = $pdo->prepare("SELECT * FROM stock_transactions WHERE reference_type='ORDER' AND reference_id=?
                                AND transaction_type='SALE' ORDER BY posted_at, id");
        $sq->execute([$orderId]);
        $txs = $sq->fetchAll(\PDO::FETCH_ASSOC);
        if (count($txs) > 1) {
            array_shift($txs);
            foreach ($txs as $tx) {
                $lq = $pdo->prepare("SELECT * FROM stock_transaction_lines WHERE stock_transaction_id=?");
                $lq->execute([$tx['id']]);
                $tx['_lines'] = $lq->fetchAll(\PDO::FETCH_ASSOC);
                self::conflictNote($pdo, $o, 'DOUBLE_STOCK', 'stock_transactions', (string)$tx['id'], 0, $tx,
                    'Bill '.$o['bill_no'].' took stock twice (charged on two computers) - second stock deduction removed');
                $pdo->prepare("DELETE FROM stock_transaction_lines WHERE stock_transaction_id=?")->execute([$tx['id']]);
                $pdo->prepare("DELETE FROM stock_transactions WHERE id=?")->execute([$tx['id']]);
            }
        }
    }

    /** @var array<string,string> per-table row errors (diagnostics) */
    public static array $lastRowErrors = [];
    /** @var array<int,array{table:string,id:string,key:string,error:string}> */
    public static array $lastConflicts = [];
    /** @var array<int,array{id:string,status:string,reason:string}> har row ka anjaam */
    public static array $lastAudit = [];
    public static int $lastSkipped = 0;
    public static int $lastKept = 0;

    /* ------------------------- watermark state ------------------------- */

    public static function watermark(string $scope): string
    {
        $q = DB::pdo()->prepare("SELECT watermark FROM sync_state WHERE scope=?");
        $q->execute([$scope]);
        return $q->fetchColumn() ?: '1970-01-01 00:00:00.000000';
    }

    /** Kisi scope ke `rows_synced` — koshishon ki ginti yahan rakhi jati hai. */
    private static function stateRows(string $scope): int
    {
        try {
            $q = DB::pdo()->prepare("SELECT rows_synced FROM sync_state WHERE scope=?");
            $q->execute([$scope]);
            return (int)$q->fetchColumn();
        } catch (\Throwable $e) { return 0; }
    }

    public static function setWatermark(string $scope, string $wm, string $status = 'OK', ?string $err = null, int $rows = 0): void
    {
        DB::pdo()->prepare(
            "INSERT INTO sync_state (scope, watermark, last_run_at, last_status, last_error, rows_synced)
             VALUES (?,?,NOW(6),?,?,?)
             ON DUPLICATE KEY UPDATE watermark=VALUES(watermark), last_run_at=NOW(6),
                last_status=VALUES(last_status), last_error=VALUES(last_error),
                rows_synced=rows_synced+VALUES(rows_synced)"
        )->execute([$scope, $wm, $status, $err, $rows]);
    }

    private static function touchState(string $scope, string $status, ?string $err = null): void
    {
        DB::pdo()->prepare(
            "INSERT INTO sync_state (scope, last_run_at, last_status, last_error)
             VALUES (?,NOW(6),?,?)
             ON DUPLICATE KEY UPDATE last_run_at=NOW(6), last_status=VALUES(last_status), last_error=VALUES(last_error)"
        )->execute([$scope, $status, $err]);
    }

    /* ------------------------- HTTP to cloud ------------------------- */

    /**
     * HTTP POST JSON. Uses curl if available, otherwise falls back to a
     * stream context — so sync works even where php-curl is disabled.
     * Returns [httpCode, bodyString]. Throws on transport failure.
     */
    private static function httpPost(string $url, array $headers, string $payload, int $connectTimeout, int $timeout): array
    {
        if (\function_exists('curl_init')) {
            $ch = \curl_init($url);
            $opts = [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => $connectTimeout,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
            ];
            // Windows par PHP ke saath koi CA bundle nahi aata, is liye
            // https:// (Railway) ka certificate verify fail ho jata tha aur
            // sync "Cloud unreachable" par ruk jati thi. Package ke saath
            // bheja gaya cacert.pem yahan use hota hai.
            $ca = self::caBundle();
            if ($ca !== '') $opts[CURLOPT_CAINFO] = $ca;
            \curl_setopt_array($ch, $opts);
            $res = \curl_exec($ch);
            $code = (int) \curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno = \curl_errno($ch);
            $errStr = \curl_error($ch);
            \curl_close($ch);
            if ($errno) {
                self::$lastError = "curl($errno): $errStr";
                throw new \RuntimeException("Cloud unreachable: $errStr (curl $errno)");
            }
            return [$code, (string) $res];
        }
        // stream fallback
        $ctx = \stream_context_create(['http' => [
            'method' => 'POST',
            'header' => \implode("\r\n", $headers),
            'content' => $payload,
            'timeout' => $timeout,
            'ignore_errors' => true,
        ]]);
        $res = @\file_get_contents($url, false, $ctx);
        if ($res === false) {
            $e = \error_get_last();
            self::$lastError = 'stream: ' . \substr((string)($e['message'] ?? 'unknown'), 0, 160);
            throw new \RuntimeException('Cloud unreachable: ' . self::$lastError);
        }
        $code = 200;
        if (isset($http_response_header[0]) && \preg_match('#\s(\d{3})\s#', $http_response_header[0], $m)) $code = (int) $m[1];
        return [$code, (string) $res];
    }

    /** cloud_api_url ya to base URL ho sakta hai ya seedha .../api.php —
     *  dono suraton mein sahi endpoint banao (pehle /api.php/api.php ban
     *  jata tha aur cloud 302 return karta tha). */
    private static function endpoint(string $action): string
    {
        $c = self::cfg();
        $base = \rtrim((string)($c['cloud_api_url'] ?? ''), '/');
        if ($base === '') return '';
        if (\substr($base, -8) !== '/api.php') $base .= '/api.php';
        return $base . '?action=' . $action;
    }

    private static function post(string $action, array $body): array
    {
        // DNS/network kabhi kabhi ek lamhe ke liye fail hota hai (aap ke
        // screenshot mein "Could not resolve host ... curl 6"). Pehle ek hi
        // koshish hoti thi aur poora sync gir jata tha. Ab 3 koshishen.
        $last = null;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                return self::postOnce($action, $body);
            } catch (\Throwable $e) {
                $last = $e;
                $m = \strtolower($e->getMessage());
                $transient = (\strpos($m, 'resolve') !== false || \strpos($m, 'timed out') !== false
                    || \strpos($m, 'timeout') !== false || \strpos($m, 'connection reset') !== false
                    || \strpos($m, 'http 502') !== false || \strpos($m, 'http 503') !== false
                    || \strpos($m, 'http 504') !== false);
                if (!$transient || $attempt === 3) break;
                \usleep(700000 * $attempt);
            }
        }
        throw $last ?: new \RuntimeException('Cloud request failed');
    }

    private static function postOnce(string $action, array $body): array
    {
        $c = self::cfg();
        $url = self::endpoint($action);
        $headers = ['Content-Type: application/json', 'X-Sync-Token: ' . ($c['token'] ?? ''),
                    'X-Node-Build: ' . self::localBuild(),
                    'X-Node-Code: '  . (string)($GLOBALS['config']['app']['node_code'] ?? '')];
        [$code, $res] = self::httpPost($url, $headers, \json_encode($body, JSON_UNESCAPED_UNICODE), 6, 45);
        if ($code !== 200) {
            $hint = \trim(\strip_tags((string)$res));
            if ($hint !== '') $hint = ' - ' . \substr($hint, 0, 120);
            throw new \RuntimeException("Cloud HTTP $code$hint");
        }
        $j = \json_decode($res, true);
        if (!\is_array($j) || empty($j['ok'])) throw new \RuntimeException($j['message'] ?? 'Cloud rejected sync');
        return $j;
    }

    /** Quick reachability probe (no throw). */
    /**
     * Cached online status — har 30 second par live probe karna POS ko
     * block kar deta tha (PHP ka built-in server single-threaded hai).
     * Ab natija 60 second cache hota hai.
     */
    public static function cloudOnlineCached(int $ttl = 60): array
    {
        try {
            /* Age DB ke apne clock se — PHP aur MySQL ke timezone alag ho
               sakte hain, aur microsecond wale timestamp par strtotime()
               fail kar deta hai (isi wajah se cache kabhi hit nahi hota tha). */
            $q = DB::pdo()->prepare(
                "SELECT last_status,last_error,TIMESTAMPDIFF(SECOND,last_run_at,NOW()) age
                   FROM sync_state WHERE scope='cloud_probe' LIMIT 1");
            $q->execute();
            if ($r = $q->fetch()) {
                $age = (int)$r['age'];
                if ($age >= 0 && $age < $ttl) {
                    return ['online' => $r['last_status'] === 'OK', 'error' => (string)($r['last_error'] ?? ''), 'cached' => true, 'age' => $age];
                }
            }
        } catch (\Throwable $e) {}
        $on = self::cloudOnline();
        try {
            DB::pdo()->prepare(
                "INSERT INTO sync_state (scope,watermark,last_run_at,last_status,last_error)
                 VALUES ('cloud_probe','1970-01-01 00:00:00.000000',NOW(6),?,?)
                 ON DUPLICATE KEY UPDATE last_run_at=NOW(6), last_status=VALUES(last_status), last_error=VALUES(last_error)"
            )->execute([$on ? 'OK' : 'ERROR', $on ? null : \substr(self::$lastError, 0, 200)]);
        } catch (\Throwable $e) {}
        return ['online' => $on, 'error' => self::$lastError, 'cached' => false, 'age' => 0];
    }

    public static function cloudOnline(): bool
    {
        if (!self::enabled()) { self::$lastError = self::statusReason(); return false; }
        try {
            $c = self::cfg();
            [$code, $body] = self::httpPost(self::endpoint('sync-ping'),
                ['Content-Type: application/json', 'X-Sync-Token: ' . ($c['token'] ?? ''),
                 'X-Node-Build: ' . self::localBuild(),
                 'X-Node-Code: '  . (string)($GLOBALS['config']['app']['node_code'] ?? '')], '{}', 4, 10);
            if ($code === 200) { self::$lastError = ''; return true; }
            self::$lastError = "Cloud replied HTTP $code";
            return false;
        } catch (\Throwable $e) {
            if (self::$lastError === '') self::$lastError = $e->getMessage();
            return false;
        }
    }

    /* ------------------------- PUSH / PULL ------------------------- */

    public static function push(): array
    {
        $c = self::cfg();
        $batch = (int)($c['batch'] ?? 300);
        $summary = [];
        $payload = [];   // table => rows
        $meta    = [];   // table => [since, maxWm, sent]

        foreach (($c['push_tables'] ?? []) as $table) {
            try {
                $since = self::watermark("push:$table");
                $rows  = self::changedRows($table, $since, $batch);
                if (!$rows) { $summary[$table] = 0; continue; }
                $ts = self::tsColumn($table);
                $payload[$table] = $rows;
                $meta[$table] = ['since' => $since, 'wm' => end($rows)[$ts], 'sent' => count($rows)];
            } catch (\Throwable $e) {
                $summary[$table] = 0;
                self::$tableErrors[] = ['dir' => 'PUSH', 'table' => $table,
                                        'error' => \substr($e->getMessage(), 0, 200)];
            }
        }
        if (!$payload) return $summary;

        // Ek request mein 400 rows tak ke chunks - warna bara payload timeout karta hai
        foreach (self::chunkTables($payload, 400) as $chunk) {
            try {
                $resp = self::post('sync-push-bulk', [
                    'site_id' => $GLOBALS['config']['app']['site_id'] ?? null,
                    'tables'  => $chunk,
                ]);
            } catch (\Throwable $e) {
                $msg = \substr($e->getMessage(), 0, 200);
                foreach (\array_keys($chunk) as $t) {
                    $summary[$t] = 0;
                    self::$tableErrors[] = ['dir' => 'PUSH', 'table' => $t, 'error' => $msg];
                }
                if (self::isFatalError($msg)) { self::$abortedReason = $msg; break; }
                continue;
            }
            foreach ($chunk as $table => $rows) {
                $r       = ($resp['tables'][$table] ?? []);
                $sent    = (int)($r['sent'] ?? count($rows));
                $applied = (int)($r['applied'] ?? 0);
                $conf    = (int)($r['conflicts'] ?? 0);
                $summary[$table] = $applied;

                if (!empty($r['error'])) {
                    self::$tableErrors[] = ['dir' => 'PUSH', 'table' => $table, 'error' => (string)$r['error']];
                    self::setWatermark("push:$table", $meta[$table]['since'], 'ERROR', (string)$r['error'], 0);
                    continue;
                }
                if ($applied >= $sent) {
                    self::setWatermark("push:$table", $meta[$table]['wm'], 'OK', null, $sent);
                    self::clearRetry("push:$table");
                    continue;
                }
                /* Kuch rows qubool nahi huin. Agar sabab duplicate key hai to
                   dobara koshish se bhi kabhi qubool nahi hongi — watermark
                   rok dene se sync HAMESHA usi jagah atka rehta (aap ke
                   "2 rows to upload" ki wajah). Is liye: aage barh jao,
                   magar conflict ko permanently record kar do. */
                $detail = (string)($r['row_error'] ?? '');
                if ($detail === '' && !empty($r['rejected'])) {
                    $bits = [];
                    foreach (\array_slice((array)$r['rejected'], 0, 2) as $b) {
                        $bits[] = \substr((string)($b['id'] ?? '?'), 0, 8) . ': '
                                . (string)($b['status'] ?? '') . ' - ' . (string)($b['reason'] ?? '');
                    }
                    $detail = \implode(' | ', $bits);
                }
                if ($detail === '') {
                    // Cloud ne wajah nahi batayi -> aksar cloud par purana
                    // build hai jo row_error lautata hi nahi.
                    $cb = self::cloudBuild()['build'];
                    $lb = self::localBuild();
                    if ($cb !== '' && \strtok($cb, ' ') !== \strtok($lb, ' ')) {
                        $detail = "cloud is on an older build ($cb) and cannot report the reason - "
                                . "deploy $lb to the server";
                    } else {
                        $detail = 'run "Check" for a schema comparison';
                    }
                }
                $why = $conf > 0
                    ? ($conf . ' row(s) rejected - number already used by another device')
                    : (($sent - $applied) . ' row(s) rejected by cloud - ' . $detail);
                self::$tableErrors[] = ['dir' => 'PUSH', 'table' => $table, 'error' => $why];
                foreach (($r['conflict_detail'] ?? []) as $cd) self::$lastConflicts[] = $cd;

                /* Kuch masle dobara koshish se hal ho jate hain (network,
                   parent row abhi nahi pohanchi). Kuch kabhi hal nahi hote
                   (duplicate key, kharab data). Pehle inhen alag nahi kiya
                   jata tha, is liye sync HAMESHA usi jagah atka rehta tha —
                   aap ke log mein wahi 6 tables baar baar. Ab: 3 koshishon
                   ke baad aage barh jao aur un rows ko quarantine kar do. */
                // Purane bills (prefix se pehle banaye gaye) cloud ke apne
                // bill numbers se takra jate hain. Aise rows ko yahin par
                // node-prefix de kar dobara bhej dete hain — warna wo
                // hamesha ke liye reject rehte.
                if ($table === 'orders' && $conf > 0) {
                    $fixed = self::rebrandConflictingBills($r['conflict_detail'] ?? []);
                    if ($fixed > 0) {
                        self::$tableErrors[] = ['dir' => 'PUSH', 'table' => $table,
                            'error' => "$fixed old bill(s) renumbered with this computer's prefix - they will upload on the next sync"];
                        self::setWatermark("push:$table", $meta[$table]['since'], 'PARTIAL',
                            "$fixed bill(s) renumbered", $applied);
                        self::clearRetry("push:$table");
                        continue;
                    }
                }

                $tries = self::bumpRetry("push:$table");
                $permanent = ($conf > 0 && ($applied + $conf) >= $sent);
                if ($permanent || $tries >= 3) {
                    $note = $permanent ? $why : ($why . ' (gave up after ' . $tries . ' attempts)');
                    self::setWatermark("push:$table", $meta[$table]['wm'], 'PARTIAL', $note, $applied);
                    self::quarantine($table, $sent - $applied, $note);
                    self::clearRetry("push:$table");
                } else {
                    self::setWatermark("push:$table", $meta[$table]['since'], 'ERROR',
                        $why . ' (attempt ' . $tries . ' of 3)', $applied);
                }
            }
            if (self::$abortedReason !== '') break;
        }
        return $summary;
    }

    /** Payload ko rows ki tadaad ke hisab se chunks mein baanto. */
    private static function chunkTables(array $payload, int $maxRows): array
    {
        $chunks = []; $cur = []; $n = 0;
        foreach ($payload as $table => $rows) {
            foreach (\array_chunk($rows, $maxRows) as $part) {
                if ($n > 0 && $n + \count($part) > $maxRows) { $chunks[] = $cur; $cur = []; $n = 0; }
                $cur[$table] = isset($cur[$table]) ? \array_merge($cur[$table], $part) : $part;
                $n += \count($part);
            }
        }
        if ($cur) $chunks[] = $cur;
        return $chunks;
    }

    /**
     * Local aur cloud ke schema ka farq. Row rejection ki sab se aam wajah
     * yehi hoti hai: cloud par column ghayab hai, ya chhota hai, ya NOT NULL
     * hai jabke local uske baghair row bhej raha hai.
     * @return array<int,array{table:string,column:string,issue:string}>
     */
    public static function schemaDiff(array $tables = []): array
    {
        $c = self::cfg();
        if (!$tables) $tables = \array_slice((array)($c['push_tables'] ?? []), 0, 25);
        $out = [];
        try {
            $resp = self::post('sync-schema', ['tables' => \array_values($tables)]);
        } catch (\Throwable $e) {
            return [['table' => '-', 'column' => '-', 'issue' => 'Cloud schema not readable: ' . $e->getMessage()]];
        }
        $cloud = (array)($resp['schema'] ?? []);
        if (!$cloud) {
            return [['table' => '-', 'column' => '-',
                     'issue' => 'Cloud did not return its schema (older build on the server).']];
        }
        $pdo = DB::pdo();
        foreach ($tables as $t) {
            if (!isset($cloud[$t])) continue;
            try {
                $q = $pdo->prepare("SELECT column_name c,column_type t,is_nullable n
                                      FROM information_schema.columns
                                     WHERE table_schema=DATABASE() AND table_name=?");
                $q->execute([$t]);
                $local = [];
                foreach ($q->fetchAll() as $r) $local[$r['c']] = ['type' => $r['t'], 'null' => $r['n']];
            } catch (\Throwable $e) { continue; }

            foreach ($local as $col => $def) {
                if (!isset($cloud[$t][$col])) {
                    $out[] = ['table' => $t, 'column' => $col, 'issue' => 'missing on cloud (data in this column will be dropped)'];
                    continue;
                }
                $cd = $cloud[$t][$col];
                if ($def['type'] !== $cd['type']) {
                    $lm = self::typeLen($def['type']); $cm = self::typeLen($cd['type']);
                    if ($lm > 0 && $cm > 0 && $cm < $lm) {
                        $out[] = ['table' => $t, 'column' => $col,
                                  'issue' => "cloud column is smaller ({$cd['type']} vs {$def['type']}) - rows can be rejected"];
                    }
                }
            }
            foreach ($cloud[$t] as $col => $cd) {
                if (isset($local[$col])) continue;
                if ($cd['null'] === 'NO' && $cd['default'] === null) {
                    $out[] = ['table' => $t, 'column' => $col,
                              'issue' => 'cloud requires this column but this computer does not have it - rows will be rejected'];
                }
            }
        }
        return $out;
    }

    private static function typeLen(string $t): int
    {
        return \preg_match('/\((\d+)/', $t, $m) ? (int)$m[1] : 0;
    }

    /** Lagatar nakaam koshishon ki ginti (scope ke against). */
    private static function bumpRetry(string $scope): int
    {
        try {
            $p = DB::pdo();
            $p->exec("CREATE TABLE IF NOT EXISTS sync_retries (
                scope VARCHAR(120) NOT NULL PRIMARY KEY,
                tries INT NOT NULL DEFAULT 0,
                updated_at DATETIME(6) NOT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            $p->prepare("INSERT INTO sync_retries(scope,tries,updated_at) VALUES(?,1,NOW(6))
                         ON DUPLICATE KEY UPDATE tries=tries+1, updated_at=NOW(6)")->execute([$scope]);
            $q = $p->prepare("SELECT tries FROM sync_retries WHERE scope=?");
            $q->execute([$scope]);
            return (int)$q->fetchColumn();
        } catch (\Throwable $e) { return 3; }
    }

    private static function clearRetry(string $scope): void
    {
        try { DB::pdo()->prepare("DELETE FROM sync_retries WHERE scope=?")->execute([$scope]); }
        catch (\Throwable $e) {}
    }

    /**
     * Jo bills duplicate number ki wajah se reject huay, unhen is node ka
     * prefix de do (0007 -> L2-0007) taake agli sync mein chale jayen.
     * Sirf wahi rows chhui jati hain jo cloud ne reject ki hain.
     */
    private static function rebrandConflictingBills(array $details): int
    {
        $pre = '';
        try { $pre = \Aio\Services\PageData::billPrefix(); } catch (\Throwable $e) {}
        if ($pre === '') return 0;

        $pdo = DB::pdo();
        $fixed = 0;
        foreach ($details as $d) {
            $id = (string)($d['id'] ?? '');
            if ($id === '') continue;
            try {
                $q = $pdo->prepare("SELECT bill_no, site_id, business_date FROM orders WHERE id=? LIMIT 1");
                $q->execute([$id]);
                $row = $q->fetch();
                if (!$row) continue;
                $bill = (string)$row['bill_no'];
                if ($bill === '' || \strpos($bill, $pre) === 0) continue;   // first se prefixed

                $new = $pre . $bill;
                // local par bhi takrao na ho
                $c = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE site_id=? AND business_date=? AND bill_no=? AND id<>?");
                $c->execute([$row['site_id'], $row['business_date'], $new, $id]);
                if ((int)$c->fetchColumn() > 0) $new = $pre . $bill . '-' . \substr($id, 0, 4);

                $pdo->prepare("UPDATE orders SET bill_no=?, updated_at=NOW(6) WHERE id=?")->execute([$new, $id]);
                $fixed++;
            } catch (\Throwable $e) {}
        }
        return $fixed;
    }

    /** Jo rows cloud ne hamesha ke liye reject kar din — record rakho. */
    private static function quarantine(string $table, int $count, string $why): void
    {
        try {
            DB::pdo()->prepare(
                "INSERT INTO sync_activity (id,tenant_id,site_id,direction,table_name,rows_count,status,note,created_at)
                 VALUES (?,?,?,'PUSH',?,?,'REJECTED',?,NOW(6))"
            )->execute([
                \function_exists('uuid') ? uuid() : \bin2hex(\random_bytes(16)),
                (string)($GLOBALS['config']['app']['tenant_id'] ?? ''),
                (string)($GLOBALS['config']['app']['site_id'] ?? ''),
                $table, $count, \substr($why, 0, 300),
            ]);
        } catch (\Throwable $e) {}
    }

    /** @var array<int,array{dir:string,table:string,error:string}> */
    public static array $tableErrors = [];
    public static string $abortedReason = '';

    /**
     * Fatal = har table par wahi masla aayega, is liye foran ruk jao.
     * (Network down, ya token/permission reject.) Warna log 70 ek jaisi
     * errors se bhar jata hai aur asli baat chhup jati hai.
     */
    private static function isFatalError(string $m): bool
    {
        $m = \strtolower($m);
        foreach (['unreachable', 'could not resolve', 'connection refused', 'timed out',
                  'timeout', 'ssl', 'certificate', 'failed to open stream',
                  'http 401', 'http 403', 'invalid sync token', 'suspended',
                  'http 500', 'http 502', 'http 503'] as $n) {
            if (\strpos($m, $n) !== false) return true;
        }
        return false;
    }

    /** Aam aadmi ke liye saaf wajah. */
    public static function friendlyError(string $m): string
    {
        $l = \strtolower($m);
        if (\strpos($l, 'invalid sync token') !== false || \strpos($l, 'http 401') !== false)
            return 'The cloud rejected this installation (invalid sync token). Download the offline package again from the portal.';
        if (\strpos($l, 'suspended') !== false)
            return 'This business is suspended on the cloud. Contact support / renew the subscription.';
        if (\strpos($l, 'http 403') !== false)
            return 'The cloud refused this request (permission denied).';
        if (\strpos($l, 'certificate') !== false || \strpos($l, 'ssl') !== false)
            return 'HTTPS certificate could not be verified. Download a fresh package, or run INSTALL_OFFLINE.bat again.';
        if (\strpos($l, 'could not resolve') !== false)
            return 'Internet is on but the server name could not be resolved (DNS). Check WiFi or try a hotspot.';
        if (\strpos($l, 'connection refused') !== false || \strpos($l, 'unreachable') !== false
            || \strpos($l, 'failed to open stream') !== false)
            return 'Cannot reach the cloud server. Check the internet; Windows Firewall or antivirus may be blocking php.exe.';
        if (\strpos($l, 'timed out') !== false || \strpos($l, 'timeout') !== false)
            return 'The cloud did not respond in time. Slow connection - it will retry automatically.';
        if (\strpos($l, 'http 5') !== false)
            return 'The cloud server returned an error. It will retry automatically; contact support if it continues.';
        if (\strpos($l, 'duplicate') !== false)
            return 'Some records clashed with existing ones and were skipped. Everything else synced.';
        return $m;
    }

    public static function pull(): array
    {
        $c = self::cfg();
        $batch = (int)($c['batch'] ?? 300);
        $tables = (array)($c['pull_tables'] ?? []);
        $summary = [];
        if (!$tables) return $summary;

        // Saari tables ke watermarks ek hi request mein — pehle 56 alag
        // HTTP requests jati thin (60-90 sec, browser timeout).
        $want = [];
        foreach ($tables as $t) { $want[$t] = self::watermark("pull:$t"); $summary[$t] = 0; }

        foreach (\array_chunk($want, 20, true) as $slice) {
            try {
                $resp = self::post('sync-pull-bulk', [
                    'site_id' => $GLOBALS['config']['app']['site_id'] ?? null,
                    'tables'  => $slice,
                    'limit'   => $batch,
                ]);
            } catch (\Throwable $e) {
                $msg = \substr($e->getMessage(), 0, 200);
                foreach (\array_keys($slice) as $t) {
                    self::$tableErrors[] = ['dir' => 'PULL', 'table' => $t, 'error' => $msg];
                }
                if (self::isFatalError($msg)) { self::$abortedReason = $msg; break; }
                continue;
            }
            foreach ($slice as $table => $since) {
                $r = $resp['tables'][$table] ?? null;
                if (!$r) continue;
                if (!empty($r['error'])) {
                    self::$tableErrors[] = ['dir' => 'PULL', 'table' => $table, 'error' => (string)$r['error']];
                    self::setWatermark("pull:$table", $since, 'ERROR', (string)$r['error'], 0);
                    continue;
                }
                $rows = $r['rows'] ?? [];
                if ($rows) {
                    /* ============================================================
                       Watermark SIRF us surat mein aage barhe jab rows waqai
                       lag chuki hon.

                       Pehle `applyRows()` ka nateeja dekha hi nahi jata tha:
                       chahe saari rows reject ho jatin, watermark phir bhi
                       aage kar diya jata. Agli pull par node poochta "is
                       waqt ke baad kya naya hai?" aur cloud kehta "kuch
                       nahi" — kyunke wo rows us waqt se PURANI hain. Wo
                       rows phir kabhi nahi maangi jatin.

                       Yahi wajah thi ke node par categories to aa gayin
                       magar items nahi, aur sync har dafa itminan se
                       "already up to date" kehti rahi. Data hamesha ke
                       liye adhoora reh jata, aur kahin koi shikayat nahi.

                       Ab: sab lag gayin -> watermark aage. Kuch bhi reh
                       gayi -> watermark wahin, taake agli dafa dobara aayen.
                       ============================================================ */
                    $applied = self::applyRows($table, $rows, null, true);
                    $total   = \count($rows);
                    if ($applied >= $total) {
                        self::setWatermark("pull:$table", (string)($r['watermark'] ?? $since), 'OK', null, $applied);
                        /* Kamyabi par koshishon ki ginti sifar. */
                        if ((int)self::stateRows("pullfail:$table") > 0) {
                            self::setWatermark("pullfail:$table", '1970-01-01 00:00:00', 'OK', null, 0);
                        }
                    } else {
                        /* Kuch rows nahi lagin. Watermark rok kar rakho taake
                           agli dafa dobara aayen.

                           MAGAR hamesha ke liye nahi: agar koi row KABHI na
                           lag sake (misaal: aisa data jo is node ki table
                           mein samata hi nahi), to yeh table yahin atak kar
                           reh jayegi aur uske BAAD ka saara data bhi kabhi
                           nahi aayega. Ek tootı hui row poori table ko
                           bandhak bana le, yeh us masle se bhi bura hai jo
                           theek karne chale the.

                           Is liye: paanch dafa koshish, phir aage barh jao
                           aur is nakami ko FATAL likh do — taake wo rows
                           chhooten to nazar ke saamne chhooten, chupke se
                           nahi. */
                        $miss  = $total - $applied;
                        $tries = (int)self::stateRows("pullfail:$table") + 1;   /* 1..5 */
                        $why   = ($miss . ' of ' . $total . ' row(s) rejected locally'
                                 . (($self = self::$lastRowErrors[$table] ?? '') ? ': ' . $self : ''));

                        if ($tries >= 5) {
                            self::setWatermark("pull:$table", (string)($r['watermark'] ?? $since),
                                'FORCED', 'moved past ' . $miss . ' row(s) after 5 attempts', $applied);
                            self::setWatermark("pullfail:$table", '1970-01-01 00:00:00', 'OK', null, 0);
                            self::$tableErrors[] = ['dir' => 'PULL', 'table' => $table,
                                'error' => $why . ' - skipped after 5 attempts'];
                            try { ErrorLog::op('sync/pull/' . $table,
                                $why . '. Given up after 5 attempts; those rows are NOT on this branch.',
                                'FATAL'); } catch (\Throwable $e) { }
                        } else {
                            self::setWatermark("pull:$table", $since, 'PARTIAL',
                                $why . ' - will retry (attempt ' . $tries . ' of 5)', $applied);
                            /* Ginti `rows_synced` mein rakhi jati hai (wo har dafa
                               jama hota hai). Watermark ek DATETIME column hai —
                               pehle maine yahan ginti likh di thi, jo us column
                               mein samati hi nahi, aur counter kabhi barha hi
                               nahi. Nateeja: table hamesha PARTIAL par atki
                               rehti, yani wahi masla jis se bachna tha. */
                            self::setWatermark("pullfail:$table", \date('Y-m-d H:i:s.u'), 'RETRY', $why, 1);
                            self::$tableErrors[] = ['dir' => 'PULL', 'table' => $table, 'error' => $why];
                        }
                    }
                }
                $summary[$table] = \count($rows);
            }
        }
        return $summary;
    }



    /* ==================================================================
       TOMBSTONES — "kya mit gaya" ka channel.

       Yeh V62 ka sab se bara fix hai. Sync engine sirf upsert karti thi
       (updated_at watermark + INSERT/UPDATE). Jab cloud is missing the `DELETE FROM
       orders ...` chalta tha (factory reset / purge / force delete), row
       bina koi nishan chhore ghayab ho jati thi. Node agli pull par
       poochta: "mere watermark ke baad kya naya hai?" — cloud kehta
       "kuch nahi". Node ko khabar hi nahi hoti thi ke hazaron rows mit
       chuki hain, aur wo apna purana data pakde baitha rehta tha.

       Ab har hard delete `sync_tombstones` mein nishan chhorta hai. Wo
       table ek normal syncable table hai, is liye dono taraf pohanchti
       hai; yeh function usay parh kar local rows uda deta hai.

       Do modes:
         ROW  — ek row (row_id se)
         WIPE — us table ki poori tenant/site scope (`before_ts` tak).
                Isi se factory reset ab node tak pohanchta hai.

       `before_ts` guard is liye hai ke wipe idempotent rahe: reset ke
       BAAD banaya gaya naya data kabhi na mite, chahe wohi tombstone
       dobara process ho jaye.
       ================================================================== */

    /** Yeh tables kabhi tombstone se delete nahi hotin. */
    private const TOMBSTONE_DENY = [
        'sync_tombstones', 'sync_tombstones_applied', 'sync_state', 'sync_runs',
        'sync_activity', 'sync_nodes', 'sync_retries', 'deletion_log',
        'platform_users', 'platform_modules', 'tenants', 'organizations',
        'subscription_plans', 'tenant_subscriptions', 'subscription_payments',
    ];

    /**
     * Aayi hui tombstones apply karo.
     * @return array{applied:int,rows:int,errors:array<int,string>}
     */
    public static function applyTombstones(int $limit = 500): array
    {
        $out = ['applied' => 0, 'rows' => 0, 'errors' => []];
        if (!self::tableExists('sync_tombstones')) return $out;
        if (!self::tableExists('sync_tombstones_applied')) return $out;

        $p = DB::pdo();
        try {
            $q = $p->prepare(
                "SELECT t.id, t.tenant_id, t.site_id, t.table_name, t.row_id,
                        t.scope_mode, t.before_ts, t.reason
                   FROM sync_tombstones t
                   LEFT JOIN sync_tombstones_applied a ON a.tombstone_id = t.id
                  WHERE a.tombstone_id IS NULL
                  ORDER BY t.created_at ASC
                  LIMIT $limit"
            );
            $q->execute();
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            $out['errors'][] = 'tombstone read: '.substr($e->getMessage(), 0, 140);
            return $out;
        }
        if (!$rows) return $out;

        foreach ($rows as $t) {
            $table = (string)$t['table_name'];
            $n = 0;

            if ($table === '' || in_array($table, self::TOMBSTONE_DENY, true) || !self::tableExists($table)) {
                self::markTombstoneApplied((string)$t['id'], 0);
                $out['applied']++;
                continue;
            }

            try {
                $cols = self::columns($table);
                $where = []; $args = [];

                if (($t['scope_mode'] ?? 'ROW') === 'WIPE' && (string)$t['row_id'] === 'ALL') {
                    /* poori scope — magar sirf us waqt tak ka data */
                    $where[] = '1=1';
                    if (!empty($t['before_ts'])) {
                        $tsCol = in_array('created_at', $cols, true) ? 'created_at'
                               : (in_array('updated_at', $cols, true) ? 'updated_at' : null);
                        if ($tsCol) { $where[] = "`$tsCol` <= ?"; $args[] = $t['before_ts']; }
                    }
                } else {
                    if (!in_array('id', $cols, true)) {
                        self::markTombstoneApplied((string)$t['id'], 0);
                        $out['applied']++;
                        continue;
                    }
                    $where[] = 'id = ?'; $args[] = (string)$t['row_id'];
                }

                /* Tenant/branch scope — ek business ka tombstone doosre ka
                   data kabhi na chhoo sake. */
                if (!empty($t['tenant_id']) && in_array('tenant_id', $cols, true)) {
                    $where[] = 'tenant_id = ?'; $args[] = $t['tenant_id'];
                }
                if (!empty($t['site_id']) && in_array('site_id', $cols, true)) {
                    $where[] = '(site_id = ? OR site_id IS NULL)'; $args[] = $t['site_id'];
                }

                $p->exec('SET FOREIGN_KEY_CHECKS=0');
                $st = $p->prepare("DELETE FROM `$table` WHERE ".implode(' AND ', $where));
                $st->execute($args);
                $n = $st->rowCount();
                $p->exec('SET FOREIGN_KEY_CHECKS=1');

                self::markTombstoneApplied((string)$t['id'], $n);
                $out['applied']++;
                $out['rows'] += $n;

                if ($n > 0) {
                    /* Wipe ke baad us table ka watermark reset — warna node
                       ka purana watermark aage hone ki wajah se wo rows
                       dobara kabhi push/pull hi nahi hotin. */
                    try {
                        $p->prepare("DELETE FROM sync_state WHERE scope IN (?,?)")
                          ->execute(['push:'.$table, 'pull:'.$table]);
                    } catch (\Throwable $e) {}
                }
            } catch (\Throwable $e) {
                try { $p->exec('SET FOREIGN_KEY_CHECKS=1'); } catch (\Throwable $e2) {}
                /* KHAMOSH NAHI. Reason run log tak jayegi. */
                $out['errors'][] = $table.': '.substr($e->getMessage(), 0, 140);
            }
        }

        /* 90 din se purani tombstones + unke markers saaf */
        try {
            if (random_int(1, 20) === 1) {
                $p->exec("DELETE FROM sync_tombstones_applied WHERE applied_at < DATE_SUB(NOW(), INTERVAL 90 DAY)");
                $p->exec("DELETE FROM sync_tombstones WHERE created_at < DATE_SUB(NOW(), INTERVAL 90 DAY)");
            }
        } catch (\Throwable $e) {}

        return $out;
    }

    private static function markTombstoneApplied(string $id, int $rows): void
    {
        try {
            DB::pdo()->prepare(
                "INSERT INTO sync_tombstones_applied (tombstone_id, rows_deleted, applied_at)
                 VALUES (?,?,NOW(6))
                 ON DUPLICATE KEY UPDATE rows_deleted = VALUES(rows_deleted), applied_at = NOW(6)"
            )->execute([$id, $rows]);
        } catch (\Throwable $e) {}
    }

    /** One full sync run (push then pull). Never throws to the caller. */
    /**
     * Cloud se is business ke feature flags le kar local `tenants` row
     * mein likh do.
     *
     * Iske baghair Super Admin ka "FBR band karo" wala faisla offline
     * node tak pohanchta hi nahi tha — package dobara banwana parta.
     */
    /**
     * Cloud se aaya hua hukm lagao.
     *
     * Abhi ek hi kism hai: REPULL — "sab kuch dobara bhejo". Node apne
     * pull watermarks peeche kar deta hai, aur isi run ki pull poora
     * catalog dobara le aati hai.
     *
     * Kuch MITTA nahi. Node ke apne bills, shifts aur cash ko haath tak
     * nahi lagta — sirf cloud se kaha jata hai ke jo tumhare paas hai wo
     * phir se bhejo. (`resync` command is se alag hai: wahan tables
     * waqai mitai jati hain.)
     *
     * Har hukm ek hi dafa lagta hai: `issued_at` sambhal kar rakha jata
     * hai, warna har sync par watermark peeche jata rehta aur node
     * hamesha poora catalog kheenchta rehta.
     */
    private static function applyDirective(array $d): void
    {
        try {
            $kind = \strtoupper((string)($d['kind'] ?? ''));
            $at   = (string)($d['issued_at'] ?? '');
            if ($kind !== 'REPULL' || $at === '') return;

            $seen = self::watermark('directive:REPULL');
            if ($seen !== '' && $seen >= $at) return;      /* pehle hi lag chuka */

            $tables = $d['tables'] ?? [];
            if (!$tables) $tables = (array)(self::cfg()['pull_tables'] ?? []);

            $n = 0;
            foreach ($tables as $t) {
                $t = \preg_replace('/[^a-z0-9_]/i', '', (string)$t);
                if ($t === '') continue;
                self::setWatermark("pull:$t", '1970-01-01 00:00:00', 'RESET',
                                   'rewound by Super Admin', 0);
                $n++;
            }
            self::setWatermark('directive:REPULL', $at, 'OK', null, $n);
            self::touchState('directive', 'OK', 'Re-pull requested by Super Admin — ' . $n . ' table(s) rewound');

            try { ErrorLog::op('sync/directive', 'Super Admin asked for a full re-pull; '
                               . $n . ' table(s) rewound', 'WARN'); } catch (\Throwable $e) { }
        } catch (\Throwable $e) {
            /* Hukm na lag sake to sync na ruke. */
        }
    }

    /* ============================================================
       V241 — "DOBARA BHEJO" SIGNAL.

       Jab cloud par kisi galat Import ne is business ki rows doosre business
       ke naam kar di thin, to cloud is PC ki har push rad karta raha ("this
       id already belongs to another business") aur yeh PC un rows ko aage
       barh kar bhool gaya (push watermark aage chala gaya). Super Admin ke
       "Repair wrong import" ke baad cloud ek token aur waqt deta hai. Yeh PC
       apne har push watermark ko us waqt par wapas le aata hai — agli push
       us waqt ke baad ka SAB data dobara bhejti hai. Har token sirf EK dafa
       lagta hai. Local DB ka koi data nahi badalta; sirf bhejne ki jagah.
       Purana cloud (yeh action nahi jaanta) = koi signal nahi = kuch nahi.
       ============================================================ */
    private static function applyResend(): void
    {
        try {
            $r = self::post('sync-resend', []);
            $rs = (array)($r['resend'] ?? []);
            $tok = (string)($rs['token'] ?? ''); $since = (string)($rs['since'] ?? '');
            if ($tok === '' || $since === '' || !\strtotime($since)) return;
            $pdo = DB::pdo();
            $q = $pdo->prepare("SELECT last_error FROM sync_state WHERE scope='resend:token'");
            $q->execute();
            if ((string)($q->fetchColumn() ?: '') === $tok) return;   /* yeh signal pehle lag chuka */
            $since = \date('Y-m-d H:i:s', \strtotime($since)) . '.000000';
            $st = $pdo->prepare("UPDATE sync_state SET watermark=? WHERE scope LIKE 'push:%' AND watermark > ?");
            $st->execute([$since, $since]);
            $n = $st->rowCount();
            self::clearAllRetries();
            self::setWatermark('resend:token', $since, 'OK', $tok, $n);
            self::$tableErrors[] = ['dir' => 'PUSH', 'table' => '(all)',
                'error' => "cloud asked to send again everything changed since $since - $n table(s) re-sent"];
        } catch (\Throwable $e) { /* signal best-effort; aam sync chalti rahe */ }
    }

    private static function clearAllRetries(): void
    {
        try { DB::pdo()->exec("DELETE FROM sync_retries"); } catch (\Throwable $e) {}
    }

    public static function pullFeatures(): void
    {
        try {
            $r = self::post('sync-schema', ['tables' => []]);
            if (!\array_key_exists('features', $r)) return;
            $feat = $r['features'];
            $json = \is_array($feat) ? \json_encode(\array_values($feat)) : null;
            DB::pdo()->prepare("UPDATE tenants SET features_json=? WHERE id=?")
                     ->execute([$json, tenant_id()]);

            /* Super Admin ka hukm — agar naya ho to isi run mein lagao. */
            if (!empty($r['directive'])) self::applyDirective((array)$r['directive']);
            self::touchState('features', 'OK',
                $feat === null ? 'Sab modules allowed' : (\count($feat) . ' modules allowed'));
        } catch (\Throwable $e) {
            /* Features na aayein to sync rukni nahi chahiye — purani
               settings par kaam chalta rahe. */
            self::touchState('features', 'SKIPPED', \substr($e->getMessage(), 0, 90));
        }
    }

    public static function run(string $triggeredBy = 'auto'): array
    {
        if (!self::enabled()) {
            self::touchState('engine', 'LOCAL_ONLY', 'cloud_api_url not set — running local-only');
            return ['ok' => true, 'skipped' => true, 'reason' => 'local-only'];
        }
        $runId = \function_exists('uuid') ? uuid() : \bin2hex(\random_bytes(16));
        $t0 = \microtime(true);
        self::$lastRowErrors = [];
        self::$lastSkipped = 0;
        self::$tableErrors = [];
        self::$abortedReason = '';
        self::logRunStart($runId, $triggeredBy);

        try {
            self::touchState('engine', 'SYNCING');
            /* Super Admin ke faisle (features) pehle utha lo — push/pull se
               pehle, taake FBR band/chalu ka asar isi run mein lag jaye. */
            self::pullFeatures();
            self::applyResend();   /* V241 — cloud kahe to purana data dobara bhejo (push se pehle) */
            $pushed = self::push();
            $pulled = self::pull();

            /* Pull ke BAAD — pehle tombstones neeche aani hain, phir apply.
               Yeh wo step hai jis ke baghair cloud par delete kiya hua data
               node par hamesha zinda rehta tha. */
            $tomb = self::applyTombstones();

            /* V65 — licence cloud se le kar locally mehfooz karo, taake
               net band hone par bhi POS ko expiry ka pata rahe. */
            try {
                $lic = self::post('sync-licence', []);
                if (!empty($lic['licence'])) Licence::store($lic['licence']);
            } catch (\Throwable $e) { /* licence best-effort */ }

            $total  = array_sum($pushed) + array_sum($pulled);
            self::touchState('engine', 'OK', null);

            $problems = [];
            foreach (self::$tableErrors as $te) $problems[] = $te['dir'].' '.$te['table'].': '.$te['error'];
            foreach (self::$lastRowErrors as $tb => $er) $problems[] = $tb.': '.$er;
            foreach ($tomb['errors'] as $er) $problems[] = 'DELETE '.$er;

            $status = $problems ? 'PARTIAL' : 'OK';
            if (self::$abortedReason !== '') $status = 'ERROR';

            $errText = self::$abortedReason
                ? (self::friendlyError(self::$abortedReason) . '  [' . self::$abortedReason . ']')
                : ($problems ? \implode(' | ', $problems) : null);
            self::logRunEnd($runId, $t0, $pushed, $pulled, $status, $errText);

            /* ============================================================
               Nakami Error Log tak bhi jaye.

               Yeh masail `sync_state` aur Sync Monitor par to darj hote
               the, magar wahan koi rozana nahi dekhta — aur jab tak koi
               dekhta, branch ka data kai din purana ho chuka hota.

               Har table ki apni entry jati hai, taake grouping kaam kare:
               "PULL menu_items" alag cheez hai "PUSH orders" se.
               ============================================================ */
            try {
                foreach (self::$tableErrors as $te) {
                    ErrorLog::op('sync/' . \strtolower($te['dir']) . '/' . $te['table'],
                                 (string)$te['error'], 'ERROR');
                }
                foreach (self::$lastRowErrors as $tb => $er) {
                    ErrorLog::op('sync/rows/' . $tb, (string)$er, 'WARN');
                }
                if (self::$abortedReason !== '') {
                    ErrorLog::op('sync/aborted', self::friendlyError(self::$abortedReason),
                                 'FATAL', self::$abortedReason);
                }
            } catch (\Throwable $e) { /* logging kabhi sync na roke */ }

            return ['ok' => empty(self::$abortedReason), 'run_id' => $runId,
                    'pushed' => $pushed, 'pulled' => $pulled, 'total' => $total,
                    'deleted_rows' => $tomb['rows'], 'tombstones' => $tomb['applied'],
                    'skipped_rows' => self::$lastSkipped,
                    'table_errors' => self::$tableErrors,
                    'row_errors' => self::$lastRowErrors,
                    'message' => self::$abortedReason ? self::friendlyError(self::$abortedReason) : null,
                    'raw_error' => self::$abortedReason ?: null];
        } catch (\Throwable $e) {
            self::touchState('engine', 'ERROR', $e->getMessage());
            self::logRunEnd($runId, $t0, [], [], 'ERROR',
                self::friendlyError($e->getMessage()) . '  [' . $e->getMessage() . ']');
            try { ErrorLog::op('sync/failed', self::friendlyError($e->getMessage()), 'FATAL', $e->getMessage()); }
            catch (\Throwable $x) { }
            return ['ok' => false, 'run_id' => $runId,
                    'message' => self::friendlyError($e->getMessage()),
                    'raw_error' => $e->getMessage()];
        }
    }

    /* ------------------------- run logging ------------------------- */

    private static function logRunStart(string $runId, string $trigger): void
    {
        try {
            DB::pdo()->prepare(
                "INSERT INTO sync_runs (id,tenant_id,site_id,trigger_by,started_at,status)
                 VALUES (?,?,?,?,NOW(6),'OK')"
            )->execute([$runId,
                (string)($GLOBALS['config']['app']['tenant_id'] ?? ''),
                (string)($GLOBALS['config']['app']['site_id'] ?? ''),
                \substr($trigger, 0, 40)]);
        } catch (\Throwable $e) {}
    }

    private static function logRunEnd(string $runId, float $t0, array $pushed, array $pulled,
                                      string $status, ?string $err): void
    {
        try {
            $detail = [];
            foreach ($pushed as $t => $n) if ($n > 0) $detail[] = ['dir' => 'PUSH', 'table' => $t, 'rows' => $n];
            foreach ($pulled as $t => $n) if ($n > 0) $detail[] = ['dir' => 'PULL', 'table' => $t, 'rows' => $n];
            // NAKAAM tables bhi log mein — warna pata hi nahi chalta ke
            // kaun si table sync nahi hui aur kyun.
            foreach (self::$tableErrors as $te) {
                $detail[] = ['dir' => $te['dir'], 'table' => $te['table'], 'rows' => 0,
                             'failed' => true, 'error' => $te['error']];
            }
            foreach (self::$lastRowErrors as $tb => $er) {
                $detail[] = ['dir' => 'PUSH', 'table' => $tb, 'rows' => 0,
                             'failed' => true, 'error' => $er];
            }

            DB::pdo()->prepare(
                "UPDATE sync_runs SET finished_at=NOW(6), duration_ms=?, pushed_rows=?, pulled_rows=?,
                        tables_touched=?, status=?, detail_json=?, error_text=? WHERE id=?"
            )->execute([
                (int)((\microtime(true) - $t0) * 1000),
                (int)\array_sum($pushed), (int)\array_sum($pulled), \count($detail),
                $status, \json_encode($detail), $err !== null ? \substr($err, 0, 400) : null, $runId,
            ]);

            // per-table activity (local side)
            $ins = DB::pdo()->prepare(
                "INSERT INTO sync_activity (id,tenant_id,site_id,run_id,direction,table_name,rows_count,status,note,created_at)
                 VALUES (?,?,?,?,?,?,?,?,?,NOW(6))");
            foreach ($detail as $d) {
                $ins->execute([
                    \function_exists('uuid') ? uuid() : \bin2hex(\random_bytes(16)),
                    (string)($GLOBALS['config']['app']['tenant_id'] ?? ''),
                    (string)($GLOBALS['config']['app']['site_id'] ?? ''),
                    $runId, $d['dir'], $d['table'], $d['rows'],
                    !empty($d['failed']) ? 'FAILED' : 'OK',
                    isset($d['error']) ? \substr((string)$d['error'], 0, 300) : null,
                ]);
            }
            // purana log khud saaf: 60 din se purani entries hata do
            DB::pdo()->exec("DELETE FROM sync_activity WHERE created_at < DATE_SUB(NOW(), INTERVAL 60 DAY)");
            DB::pdo()->exec("DELETE FROM sync_runs WHERE started_at < DATE_SUB(NOW(), INTERVAL 60 DAY)");
        } catch (\Throwable $e) {}
    }

    /** Log for the dashboard: recent runs with their per-table detail. */
    public static function runLog(int $limit = 20): array
    {
        try {
            $q = DB::pdo()->prepare(
                "SELECT id,trigger_by,started_at,finished_at,duration_ms,pushed_rows,pulled_rows,
                        tables_touched,status,detail_json,error_text
                   FROM sync_runs ORDER BY started_at DESC LIMIT $limit");
            $q->execute();
            $out = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $r['detail'] = $r['detail_json'] ? (\json_decode((string)$r['detail_json'], true) ?: []) : [];
                unset($r['detail_json']);
                $out[] = $r;
            }
            return $out;
        } catch (\Throwable $e) { return []; }
    }

    /** Status for the offline/sync screen. */
    public static function status(): array
    {
        $rows = DB::pdo()->query("SELECT scope,watermark,last_run_at,last_status,last_error,rows_synced FROM sync_state")->fetchAll(PDO::FETCH_ASSOC);
        $engine = ['last_status' => 'IDLE', 'last_run_at' => null, 'last_error' => null];
        $pending = 0; $tables = [];
        foreach ($rows as $r) {
            if ($r['scope'] === 'engine') { $engine = $r; continue; }
            if (\str_starts_with($r['scope'], 'push:')) {
                $t = substr($r['scope'], 5);
                try {
                    $q = DB::pdo()->prepare("SELECT COUNT(*) FROM `$t` WHERE " . (self::tsColumn($t) ?: 'updated_at') . " > ?");
                    $q->execute([$r['watermark']]);
                    $p = (int)$q->fetchColumn(); $pending += $p;
                    $tables[] = ['table' => $t, 'pending' => $p, 'synced' => (int)$r['rows_synced'], 'last' => $r['last_run_at'], 'status' => $r['last_status']];
                } catch (\Throwable $e) {}
            }
        }
        return [
            'enabled' => self::enabled(),
            'role' => $GLOBALS['config']['app']['role'] ?? 'local',
            'cloud_configured' => !empty(self::cfg()['cloud_api_url']),
            'engine' => $engine,
            'pending' => $pending,
            'tables' => $tables,
        ];
    }
}

// build: V241 build 2026-12-30
