<?php
namespace Aio\Services;

use Aio\Auth;
use Aio\DB;
use PDO;

/**
 * RetailCounter — V231. Sale Counter rules (RETAIL ONLY).
 *
 *  1. Counters have a short CODE (C1, C2 …) that goes into the account
 *     and bill numbers, and are FIXED to one PC (device key) on first use.
 *  2. Only a user with the CASHIER role opens an account (shift). One
 *     open account per cashier, one open account per counter.
 *  3. POS passwords (PINs) for Discount / Void / Return, set by the owner
 *     or a manager. A PIN check gives a one-time approval id that the bill
 *     must carry — the server checks it, so the screen cannot skip it.
 *
 * Nothing here is used by the restaurant. All tables touched are rtl_*
 * or cashier_shifts rows written by RetailShift.
 */
final class RetailCounter
{
    public const ACTIONS = ['disc' => 'Discount', 'void' => 'Void item', 'ret' => 'Return item'];
    private const GROUP = 'rpos_sec';
    private const LOCK_TRIES = 3;
    private const LOCK_SECONDS = 60;

    private static bool $ready = false;

    /* ============================ schema ============================ */

    /**
     * Columns / tables for V231. Runs once per PHP process; after a
     * successful run a marker file stops even the information_schema
     * check (bills must stay fast on a 9-lakh-bill database).
     */
    public static function ensureSchema(): void
    {
        if (self::$ready) return;
        $mark = \dirname(__DIR__, 2) . '/storage/tmp/rtl_v237_schema.ok'   /* V237: new name -> one full check (collation repair) after the update */;
        $p = DB::pdo();
        $add = self::columns();
        if (@\is_file($mark)) {
            /* The marker is per computer; a fresh / restored database still
               needs the columns. V236 — check EVERY column (one cheap
               "SELECT cols LIMIT 0" per table); before, only two were checked,
               so a column that failed once was never added again. */
            try {
                foreach ($add as $t => $list) $p->query("SELECT `" . \implode('`,`', \array_keys($list)) . "` FROM `$t` LIMIT 0");
                self::$ready = true; return;
            } catch (\Throwable $e) { @\unlink($mark); }
        }
        $cols = [];
        $coll = [];
        foreach ($p->query("SELECT table_name t, column_name c, collation_name k FROM information_schema.columns
                             WHERE table_schema=DATABASE() AND table_name IN
                             ('rtl_counters','cashier_shifts','rtl_sales','rtl_sale_items','rtl_products',
                              'rtl_departments','rtl_customer_ledger','rtl_held_bills')")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $cols[\strtolower($r['t']) . '.' . \strtolower($r['c'])] = true;
            $coll[\strtolower($r['t']) . '.' . \strtolower($r['c'])] = (string)$r['k'];
        }
        foreach ($add as $t => $list) {
            $parts = [];
            foreach ($list as $c => $def) {
                $def = self::coll($def);
                if (empty($cols[$t . '.' . $c])) { $parts[] = "ADD COLUMN `$c` $def"; continue; }
                /* V237 — MySQL 8 (Railway): a text column added without a collation took
                   the table / server default (utf8mb4_0900_ai_ci) while the old columns
                   are utf8mb4_unicode_ci -> "Illegal mix of collations" on every join.
                   Put such a column back on utf8mb4_unicode_ci (the project standard). */
                $k = $coll[$t . '.' . $c] ?? '';
                if ($k !== '' && \strcasecmp($k, self::COLL) !== 0 && \preg_match('/^(VARCHAR|CHAR|TEXT)/i', $def)) {
                    try { $p->exec("ALTER TABLE `$t` MODIFY COLUMN `$c` $def"); }
                    catch (\Throwable $e) { self::$errors[] = $t . '.' . $c . ' collation: ' . $e->getMessage(); }
                }
            }
            if ($parts) {
                try { $p->exec("ALTER TABLE `$t` " . \implode(', ', $parts)); }
                catch (\Throwable $e) {
                    /* V236 — one column at a time, so one bad column does not stop the others */
                    foreach ($parts as $one) {
                        try { $p->exec("ALTER TABLE `$t` " . $one); }
                        catch (\Throwable $e2) { self::$errors[] = $t . ': ' . $e2->getMessage(); error_log('v231 schema '.$t.': '.$e2->getMessage()); }
                    }
                }
            }
        }
        $idx = [
            ['cashier_shifts', 'uq_shift_acct', 'UNIQUE KEY uq_shift_acct (site_id, account_no)'],
            ['cashier_shifts', 'ix_shift_counter', 'KEY ix_shift_counter (counter_id, status)'],
            ['rtl_sales', 'ix_rs_shift', 'KEY ix_rs_shift (shift_id, bill_seq)'],
            ['rtl_sale_items', 'ix_rsi_prod', 'KEY ix_rsi_prod (tenant_id, product_id, created_at)'],
            ['rtl_sale_items', 'ix_rsi_ref', 'KEY ix_rsi_ref (ref_item_id)'],
            ['rtl_customer_ledger', 'ix_rcl_shift', 'KEY ix_rcl_shift (shift_id)'],
            ['rtl_sales', 'ix_rs_fbr', 'KEY ix_rs_fbr (tenant_id, fbr_status)'],
            ['rtl_sales', 'ix_rs_cref', 'KEY ix_rs_cref (shift_id, client_ref)'],
        ];
        $ddl = "CREATE TABLE IF NOT EXISTS rtl_pin_log(
            id CHAR(36) PRIMARY KEY, tenant_id CHAR(36) NOT NULL, site_id CHAR(36) NULL,
            action VARCHAR(8) NOT NULL, ok TINYINT NOT NULL DEFAULT 0,
            user_id CHAR(36) NULL, user_name VARCHAR(160) NULL, shift_id CHAR(36) NULL, account_no VARCHAR(40) NULL,
            counter_name VARCHAR(80) NULL, approver VARCHAR(160) NULL, item_name VARCHAR(200) NULL, amount DECIMAL(14,2) NULL,
            sale_id CHAR(36) NULL, bill_no VARCHAR(60) NULL, used_at DATETIME(6) NULL,
            created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
            deleted_at DATETIME(6) NULL, row_version BIGINT NOT NULL DEFAULT 1, origin_node_id CHAR(36) NULL,
            KEY ix_pin_user (tenant_id, user_id, action, created_at), KEY ix_pin_sale (sale_id))
            ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        try { $p->exec($ddl); } catch (\Throwable $e) { self::$errors[] = 'rtl_pin_log: ' . $e->getMessage(); }
        /* V237 — made on MySQL 8 before V237: default collation; put it on the standard */
        try {
            $tc = $p->query("SELECT table_collation FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='rtl_pin_log'")->fetchColumn();
            if ($tc && \strcasecmp((string)$tc, self::COLL) !== 0) $p->exec("ALTER TABLE rtl_pin_log CONVERT TO CHARACTER SET utf8mb4 COLLATE " . self::COLL);
            $bad = $p->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='rtl_pin_log'
                               AND collation_name IS NOT NULL AND collation_name<>'" . self::COLL . "'")->fetchColumn();
            if ((int)$bad > 0) $p->exec("ALTER TABLE rtl_pin_log CONVERT TO CHARACTER SET utf8mb4 COLLATE " . self::COLL);
        } catch (\Throwable $e) { self::$errors[] = 'rtl_pin_log collation: ' . $e->getMessage(); }
        /* Counter codes for counters made before V231: C1, C2 … by name order. */
        try {
            $q = $p->query("SELECT id, tenant_id FROM rtl_counters WHERE (code IS NULL OR code='') AND deleted_at IS NULL ORDER BY tenant_id, created_at, name");
            $n = [];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $t = $r['tenant_id'];
                if (!isset($n[$t])) {
                    $m = $p->prepare("SELECT code FROM rtl_counters WHERE tenant_id=? AND code REGEXP '^C[0-9]+$'");
                    $m->execute([$t]); $mx = 0;
                    foreach ($m->fetchAll(PDO::FETCH_COLUMN) as $c) $mx = \max($mx, (int)\substr($c, 1));
                    $n[$t] = $mx;
                }
                $n[$t]++;
                $p->prepare("UPDATE rtl_counters SET code=? WHERE id=?")->execute(['C' . $n[$t], $r['id']]);
            }
        } catch (\Throwable $e) {}
        /* Indexes on a big shop database (lakhs of bill lines) take a while.
           Only ONE process builds them (named lock); the others carry on —
           bills work without the index, just a little slower until it is ready. */
        $gotLock = (int)$p->query("SELECT GET_LOCK('rtl_v231_idx', 0)")->fetchColumn() === 1;
        if (!$gotLock) { self::$ready = true; return; }
        $have = [];
        foreach ($p->query("SELECT table_name t, index_name i FROM information_schema.statistics
                             WHERE table_schema=DATABASE() AND table_name IN ('cashier_shifts','rtl_sales','rtl_sale_items','rtl_customer_ledger')")
                   ->fetchAll(PDO::FETCH_ASSOC) as $r) $have[\strtolower($r['t'] . '.' . $r['i'])] = true;
        foreach ($idx as [$t, $name, $def]) {
            if (!empty($have[\strtolower("$t.$name")])) continue;
            try { $p->exec("ALTER TABLE `$t` ADD $def"); } catch (\Throwable $e) { error_log('v231 index '.$name.': '.$e->getMessage()); }
        }
        try { $p->query("SELECT RELEASE_LOCK('rtl_v231_idx')"); } catch (\Throwable $e) {}
        self::$ready = true;
        if (!self::$errors) {   /* V236 — marker only when every column is there */
            @\mkdir(\dirname($mark), 0775, true);
            @\file_put_contents($mark, \date('c'));
        }
    }

    /** V237 — every text column is created on the project's collation. */
    public const COLL = 'utf8mb4_unicode_ci';
    private static function coll(string $def): string
    {
        if (!\preg_match('/^(VARCHAR\(\d+\)|CHAR\(\d+\)|TEXT)/i', $def, $m)) return $def;
        return $m[1] . ' CHARACTER SET utf8mb4 COLLATE ' . self::COLL . \substr($def, \strlen($m[1]));
    }

    /** V236 — the columns the sale counter needs, per table. */
    public static function columns(): array
    {
        return [
            'rtl_counters'   => ['code' => 'VARCHAR(10) NULL', 'device_key' => 'VARCHAR(64) NULL',
                                 'device_bound_at' => 'DATETIME(6) NULL', 'device_label' => 'VARCHAR(120) NULL'],
            'cashier_shifts' => ['account_no' => 'VARCHAR(40) NULL', 'counter_id' => 'CHAR(36) NULL',
                                 'bill_seq' => 'INT NOT NULL DEFAULT 0', 'closed_by_manager' => 'TINYINT NOT NULL DEFAULT 0',
                                 'closed_by_name' => 'VARCHAR(160) NULL', 'denom_json' => 'TEXT NULL',
                                 'sa_by' => 'VARCHAR(160) NULL'],
            'rtl_sales'      => ['shift_id' => 'CHAR(36) NULL', 'account_no' => 'VARCHAR(40) NULL', 'bill_seq' => 'INT NULL',
                                 'sale_total' => 'DECIMAL(14,4) NOT NULL DEFAULT 0', 'return_total' => 'DECIMAL(14,4) NOT NULL DEFAULT 0',
                                 'void_count' => 'INT NOT NULL DEFAULT 0', 'void_total' => 'DECIMAL(14,4) NOT NULL DEFAULT 0',
                                 'pos_fee' => 'DECIMAL(10,2) NOT NULL DEFAULT 0',
                                 'fbr_status' => 'VARCHAR(10) NULL', 'fbr_invoice_no' => 'VARCHAR(80) NULL',
                                 'fbr_credit_no' => 'VARCHAR(80) NULL', 'fbr_msg' => 'VARCHAR(300) NULL',
                                 'fbr_tries' => 'INT NOT NULL DEFAULT 0', 'client_ref' => 'VARCHAR(40) NULL'],
            'rtl_sale_items' => ['line_kind' => "VARCHAR(8) NOT NULL DEFAULT 'SALE'", 'ref_item_id' => 'CHAR(36) NULL',
                                 'ref_sale_id' => 'CHAR(36) NULL', 'ref_bill_no' => 'VARCHAR(60) NULL',
                                 'tax_type' => 'CHAR(1) NULL', 'tax_amount' => 'DECIMAL(14,4) NOT NULL DEFAULT 0',
                                 'mrp' => 'DECIMAL(14,4) NULL', 'pct_code' => 'VARCHAR(20) NULL',
                                 'item_code' => 'VARCHAR(60) NULL', 'approved_by' => 'VARCHAR(160) NULL'],
            'rtl_products'   => ['tax_type' => 'CHAR(1) NULL', 'mrp' => 'DECIMAL(14,4) NULL', 'pct_code' => 'VARCHAR(20) NULL'],
            'rtl_departments'=> ['tax_type' => 'CHAR(1) NULL', 'tax_rate' => 'DECIMAL(6,3) NULL', 'pct_code' => 'VARCHAR(20) NULL'],
            'rtl_customer_ledger' => ['shift_id' => 'CHAR(36) NULL'],
            'rtl_held_bills' => ['shift_id' => 'CHAR(36) NULL'],
        ];
    }

    /** V236 — what went wrong while preparing the tables (shown to the owner). */
    public static function schemaErrors(): array { return self::$errors; }
    private static array $errors = [];

    /* ============================ bill printer (V239) ============================ */

    /**
     * The receipt printer of a counter: a Receipt printer whose "Counter" is this
     * counter's name or code; else the Bill printer of Printer settings; else the
     * Default receipt printer. Shared `printers` table, read only.
     */
    public static function billPrinter(?array $counter): ?array
    {
        $p = DB::pdo();
        $rows = $p->prepare("SELECT id,name,connection_type,ip_address,port_no,windows_name,paper_width_mm,station_code,is_default
                               FROM printers WHERE tenant_id=? AND site_id=? AND deleted_at IS NULL AND is_active=1
                                AND UPPER(printer_type)='RECEIPT' ORDER BY is_default DESC, name");
        $rows->execute([tenant_id(), site_id()]);
        $all = $rows->fetchAll(PDO::FETCH_ASSOC);
        if (!$all) return null;
        if ($counter) {
            $keys = \array_filter([\strtolower(\trim((string)($counter['name'] ?? ''))), \strtolower(\trim((string)($counter['code'] ?? '')))]);
            foreach ($all as $r) if (\in_array(\strtolower(\trim((string)$r['station_code'])), $keys, true)) return $r;
        }
        try {
            $set = \Aio\Services\PrinterService::printSettings();
            foreach ($all as $r) if ($r['id'] === ($set['bill_printer'] ?? '')) return $r;
        } catch (\Throwable $e) { }
        foreach ($all as $r) if ((int)$r['is_default'] === 1) return $r;
        return \count($all) === 1 ? $all[0] : null;
    }

    /** What the POS needs to know about its printer (no address is sent to the browser). */
    public static function printerInfo(?array $counter): array
    {
        $pr = self::billPrinter($counter);
        if (!$pr) return ['name' => '', 'paper' => 80, 'direct' => false];
        $addr = \trim((string)$pr['ip_address']) !== '' || \trim((string)$pr['windows_name']) !== '';
        return ['name' => (string)$pr['name'], 'paper' => (int)$pr['paper_width_mm'] <= 58 ? 58 : 80,
                'direct' => $addr && \Aio\Services\PrinterService::canDirect()];
    }

    /** Send the bill (simple ESC/POS lines) to the counter's receipt printer. */
    public static function printBill(?array $counter, array $lines, int $copies, string $ref): array
    {
        $pr = self::billPrinter($counter);
        if (!$pr) return ['printed' => false, 'message' => 'No receipt printer set for this counter (Printers & Devices)'];
        if (!\Aio\Services\PrinterService::canDirect()) return ['printed' => false, 'message' => 'Direct printing works on the shop PC'];
        $bytes = \str_repeat(\Aio\Services\PrinterService::escpos($lines, (int)$pr['paper_width_mm'] <= 58 ? 58 : 80), \max(1, \min(3, $copies)));
        [$ok, $msg] = \Aio\Services\PrinterService::deliver($pr, $bytes);
        try {
            DB::pdo()->prepare("INSERT INTO printer_jobs(id,tenant_id,site_id,printer_id,job_type,reference_type,reference_id,payload_text,status,printed_at,last_error)
                                VALUES(?,?,?,?,'BILL','RETAIL_BILL',?,?,?,NOW(6),?)")
              ->execute([\uuid(), tenant_id(), site_id(), $pr['id'], $ref ?: null,
                         \mb_substr(\implode("\n", \array_map(fn($l) => isset($l['lr']) ? \implode('  ', (array)$l['lr']) : (string)($l['t'] ?? ''), $lines)), 0, 4000),
                         $ok ? 'PRINTED' : 'FAILED', \mb_substr($msg, 0, 250)]);
        } catch (\Throwable $e) { }
        return ['printed' => $ok, 'printer' => (string)$pr['name'], 'message' => $msg];
    }

    /* ============================ roles ============================ */

    /** A user with the Cashier role. Only cashiers open accounts and sell. */
    /**
     * V233 — Super Admin "Login as" (cloud only, for checking a business):
     * the session acts as owner AND cashier, so every retail screen and the
     * Sale Point can be used. Returns the Super Admin email, or '' when the
     * session is a normal login.
     */
    public static function superBy(): string
    {
        if (\cfg('app.role') !== 'cloud') return '';
        $im = Auth::impersonator();
        if (!$im) return '';
        if (!empty($im['exp']) && (int)$im['exp'] < \time()) return '';
        return (string)($im['by'] ?? 'Super Admin') ?: 'Super Admin';
    }

    public static function isCashier(?string $userId = null): bool
    {
        if ($userId === null && self::superBy() !== '') return true;
        $uid = $userId ?? (string)((Auth::user() ?: [])['id'] ?? '');
        if ($uid === '') return false;
        /* 1) a role named "...Cashier..." */
        try {
            $q = DB::pdo()->prepare("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id=ur.role_id
                                      WHERE ur.user_id=? AND r.name LIKE '%Cashier%'");
            $q->execute([$uid]);
            if ((int)$q->fetchColumn() > 0) return true;
        } catch (\Throwable $e) { }
        /* 2) V235 — any other role (old, custom or renamed: "Counter Staff",
           "Sales Man"...) that may use the Retail POS, when the user is not the
           owner / a manager. Before, such a user could not open an account at all. */
        try {
            $self = $userId === null || $userId === (string)((Auth::user() ?: [])['id'] ?? '');
            if ($self) {
                if (Auth::isAdmin() || Auth::isManager()) return false;
                return Auth::canModule('rpos');
            }
            $q = DB::pdo()->prepare("SELECT COALESCE(is_tenant_admin,0) FROM users WHERE id=?");
            $q->execute([$uid]);
            if ((int)$q->fetchColumn() === 1) return false;
            $q = DB::pdo()->prepare("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id=ur.role_id
                                      WHERE ur.user_id=? AND (r.name LIKE '%Manager%' OR r.name LIKE '%Owner%' OR r.name LIKE '%Admin%')");
            $q->execute([$uid]);
            if ((int)$q->fetchColumn() > 0) return false;
            return \in_array('rpos', Auth::moduleKeys($uid), true);
        } catch (\Throwable $e) { return false; }
    }

    public static function isBoss(): bool { return Auth::isManager() || Auth::isAdmin() || self::superBy() !== ''; }

    /* ============================ counters ============================ */

    /** Counters with their open account (if any). */
    public static function list(): array
    {
        self::ensureSchema();
        $q = DB::pdo()->prepare(
            "SELECT c.id, c.code, c.name, c.device_name, c.printer, c.drawer, c.status, c.device_key IS NOT NULL AND c.device_key<>'' bound,
                    c.device_label, c.device_bound_at,
                    s.id shift_id, s.account_no, s.opened_at, u.full_name cashier
               FROM rtl_counters c
               LEFT JOIN cashier_shifts s ON s.counter_id=c.id AND s.status='OPEN' AND s.deleted_at IS NULL
               LEFT JOIN users u ON u.id=s.cashier_user_id
              WHERE c.tenant_id=? AND (c.site_id=? OR c.site_id IS NULL) AND c.deleted_at IS NULL
              ORDER BY CAST(SUBSTRING(c.code,2) AS UNSIGNED), c.name");
        $q->execute([tenant_id(), site_id()]);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['bound'] = (bool)$r['bound'];
            $r['active'] = \strcasecmp((string)$r['status'], 'Inactive') !== 0;
            $r['state'] = !$r['active'] ? 'Inactive' : ($r['shift_id'] ? 'Selling' : 'Free');
            $out[] = $r;
        }
        return $out;
    }

    public static function get(string $id, ?PDO $p = null, bool $lock = false): ?array
    {
        $p = $p ?: DB::pdo();
        $q = $p->prepare("SELECT * FROM rtl_counters WHERE id=? AND tenant_id=? AND deleted_at IS NULL" . ($lock ? " FOR UPDATE" : ""));
        $q->execute([$id, tenant_id()]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function save(array $d): array
    {
        self::ensureSchema();
        if (!self::isBoss()) throw new \RuntimeException('Only the owner or a manager can change counters');
        $id = (string)($d['id'] ?? '');
        $name = \trim((string)($d['name'] ?? ''));
        $code = \strtoupper(\trim((string)($d['code'] ?? '')));
        if ($name === '') throw new \RuntimeException('Counter name is required');
        if (!\preg_match('/^[A-Z][A-Z0-9]{0,5}$/', $code)) throw new \RuntimeException('Code: 1–6 letters/numbers starting with a letter, e.g. C1');
        $p = DB::pdo();
        $dq = $p->prepare("SELECT id FROM rtl_counters WHERE tenant_id=? AND code=? AND deleted_at IS NULL AND id<>?");
        $dq->execute([tenant_id(), $code, $id]);
        if ($dq->fetchColumn()) throw new \RuntimeException('Code ' . $code . ' is already used by another counter');
        $status = \strcasecmp((string)($d['status'] ?? 'Active'), 'Inactive') === 0 ? 'Inactive' : 'Active';
        $vals = [$name, $code, \trim((string)($d['device_name'] ?? '')) ?: null, \trim((string)($d['printer'] ?? '')) ?: null,
                 ((string)($d['drawer'] ?? 'Attached')) === 'None' ? 'None' : 'Attached', $status];
        if ($id !== '') {
            $cur = self::get($id);
            if (!$cur) throw new \RuntimeException('Counter not found');
            if ($status === 'Inactive' && self::openOn($id)) throw new \RuntimeException('This counter has an open account. Close it first.');
            if ($cur['code'] !== $code && self::openOn($id)) throw new \RuntimeException('The code cannot change while an account is open on this counter');
            $p->prepare("UPDATE rtl_counters SET name=?, code=?, device_name=?, printer=?, drawer=?, status=?, row_version=row_version+1 WHERE id=? AND tenant_id=?")
              ->execute(\array_merge($vals, [$id, tenant_id()]));
        } else {
            $id = \uuid();
            $p->prepare("INSERT INTO rtl_counters(id,tenant_id,site_id,name,code,device_name,printer,drawer,status) VALUES(?,?,?,?,?,?,?,?,?)")
              ->execute(\array_merge([$id, tenant_id(), site_id()], $vals));
        }
        try { Audit::log('SAVE', 'counters', ['record_id' => $id, 'label' => $code . ' ' . $name]); } catch (\Throwable $e) {}
        return ['id' => $id];
    }

    /** Free a counter from its PC (new PC, browser data cleared …). */
    public static function unbind(string $id): void
    {
        self::ensureSchema();
        if (!self::isBoss()) throw new \RuntimeException('Only the owner or a manager can free a counter');
        if (self::openOn($id)) throw new \RuntimeException('This counter has an open account. Close it first.');
        DB::pdo()->prepare("UPDATE rtl_counters SET device_key=NULL, device_label=NULL, device_bound_at=NULL, row_version=row_version+1 WHERE id=? AND tenant_id=?")
           ->execute([$id, tenant_id()]);
        try { Audit::log('UNBIND', 'counters', ['record_id' => $id]); } catch (\Throwable $e) {}
    }

    public static function openOn(string $counterId, ?PDO $p = null): ?array
    {
        $p = $p ?: DB::pdo();
        $q = $p->prepare("SELECT * FROM cashier_shifts WHERE counter_id=? AND tenant_id=? AND status='OPEN' AND deleted_at IS NULL LIMIT 1");
        $q->execute([$counterId, tenant_id()]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /* ============================ POS security (PINs) ============================ */

    private static function setting(string $k, $def = '')
    {
        $q = DB::pdo()->prepare("SELECT value_json FROM site_settings WHERE tenant_id=? AND site_id=? AND setting_group=? AND setting_key=? LIMIT 1");
        $q->execute([tenant_id(), site_id(), self::GROUP, $k]);
        $v = $q->fetchColumn();
        if ($v === false) return $def;
        $j = \json_decode((string)$v, true);
        return $j === null ? $def : $j;
    }

    private static function put(string $k, $v): void
    {
        $p = DB::pdo();
        $q = $p->prepare("SELECT id FROM site_settings WHERE tenant_id=? AND site_id=? AND setting_group=? AND setting_key=? LIMIT 1");
        $q->execute([tenant_id(), site_id(), self::GROUP, $k]);
        $id = $q->fetchColumn();
        $j = \json_encode($v);
        if ($id) $p->prepare("UPDATE site_settings SET value_json=?, updated_at=NOW(6) WHERE id=?")->execute([$j, $id]);
        else $p->prepare("INSERT INTO site_settings(id,tenant_id,site_id,setting_group,setting_key,value_json) VALUES(?,?,?,?,?,?)")
               ->execute([\uuid(), tenant_id(), site_id(), self::GROUP, $k, $j]);
    }

    /** What the POS needs to know (never the PIN or its hash). */
    public static function security(): array
    {
        self::ensureSchema();
        $out = [];
        foreach (self::ACTIONS as $a => $lab) {
            $hash = (string)self::setting($a . '_hash', '');
            $out[$a] = ['label' => $lab, 'on' => (bool)self::setting($a . '_on', false) && $hash !== '', 'set' => $hash !== ''];
        }
        $out['disc']['free_pct'] = (float)self::setting('disc_free_pct', 0);
        $out['cancel_held_on'] = (bool)self::setting('cancel_held_on', false);
        return $out;
    }

    public static function saveSecurity(array $d): array
    {
        self::ensureSchema();
        if (!self::isBoss()) throw new \RuntimeException('Only the owner or a manager can change POS passwords');
        foreach (self::ACTIONS as $a => $lab) {
            if (!isset($d[$a]) || !\is_array($d[$a])) continue;
            $x = $d[$a];
            $pin = \trim((string)($x['pin'] ?? ''));
            if ($pin !== '') {
                if (!\preg_match('/^\d{4,8}$/', $pin)) throw new \RuntimeException($lab . ': the password must be 4 to 8 digits');
                self::put($a . '_hash', \password_hash($pin, PASSWORD_DEFAULT));
                /* The PIN belongs to whoever set it — that name prints as "approved by". */
                self::put($a . '_by', (string)((Auth::user() ?: [])['full_name'] ?? 'Manager'));
                self::put($a . '_set_at', (string)DB::pdo()->query("SELECT NOW(6)")->fetchColumn());   /* V232: new PIN = fresh tries */
            }
            $on = !empty($x['on']);
            if ($on && (string)self::setting($a . '_hash', '') === '') throw new \RuntimeException($lab . ': set a password first');
            self::put($a . '_on', $on);
        }
        if (\array_key_exists('disc_free_pct', $d)) self::put('disc_free_pct', \max(0, \min(100, (float)$d['disc_free_pct'])));
        if (\array_key_exists('cancel_held_on', $d)) self::put('cancel_held_on', !empty($d['cancel_held_on']));
        try { Audit::log('SETTINGS_CHANGE', 'rpos_security', ['label' => 'POS passwords']); } catch (\Throwable $e) {}
        return self::security();
    }

    /**
     * Check a PIN at the counter. Right PIN -> one-time approval id
     * (the bill must carry it). 3 wrong tries lock that action for this
     * cashier for 1 minute. Every try is written to rtl_pin_log.
     */
    public static function checkPin(string $action, string $pin, array $ctx = []): array
    {
        self::ensureSchema();
        if (!isset(self::ACTIONS[$action])) throw new \RuntimeException('Unknown action');
        $u = Auth::user() ?: [];
        $uid = (string)($u['id'] ?? '');
        $p = DB::pdo();
        /* V233 — Super Admin needs no password; the approval is still logged
           (Void / Return log shows "Super Admin (email)"). */
        $sa = self::superBy();
        if ($sa !== '') {
            $shift = RetailShift::current();
            $id = \uuid(); $approver = \substr('Super Admin (' . $sa . ')', 0, 160);
            $p->prepare("INSERT INTO rtl_pin_log(id,tenant_id,site_id,action,ok,user_id,user_name,shift_id,account_no,counter_name,approver,item_name,amount)
                         VALUES(?,?,?,?,1,?,?,?,?,?,?,?,?)")
              ->execute([$id, tenant_id(), site_id(), $action, $uid, (string)($u['full_name'] ?? ''),
                         $shift['id'] ?? null, $shift['account_no'] ?? null, $shift['counter_name'] ?? null,
                         $approver, \substr((string)($ctx['item'] ?? ''), 0, 200),
                         isset($ctx['amount']) ? (float)$ctx['amount'] : null]);
            return ['approval' => $id, 'approver' => $approver];
        }
        $q = $p->prepare("SELECT COUNT(*) FROM rtl_pin_log WHERE tenant_id=? AND user_id=? AND action=? AND ok=0
                            AND created_at > NOW(6) - INTERVAL " . self::LOCK_SECONDS . " SECOND");
        $q->execute([tenant_id(), $uid, $action]);
        if ((int)$q->fetchColumn() >= self::LOCK_TRIES) {
            throw new \RuntimeException('Too many wrong passwords. ' . self::ACTIONS[$action] . ' is locked for 1 minute.');
        }
        /* V232 — guessing guard: 10 wrong tries (by this cashier, since the PIN
           was last set, within 24 h) lock the action until the owner / manager
           sets the password again. 3 tries a minute alone would allow
           thousands of guesses a day. */
        $since = (string)self::setting($action . '_set_at', '1970-01-01');
        $dq = $p->prepare("SELECT COUNT(*) FROM rtl_pin_log WHERE tenant_id=? AND user_id=? AND action=? AND ok=0
                            AND created_at > GREATEST(?, NOW(6) - INTERVAL 1 DAY)");
        $dq->execute([tenant_id(), $uid, $action, $since]);
        if ((int)$dq->fetchColumn() >= 10) {
            throw new \RuntimeException('Too many wrong passwords today. ' . self::ACTIONS[$action] . ' is locked for you — the owner / manager must set the password again in Settings.');
        }
        $hash = (string)self::setting($action . '_hash', '');
        $ok = $hash !== '' && \password_verify($pin, $hash);
        $shift = RetailShift::current();
        $id = \uuid();
        $approver = \trim((string)self::setting($action . '_by', '')) ?: 'Manager';
        $p->prepare("INSERT INTO rtl_pin_log(id,tenant_id,site_id,action,ok,user_id,user_name,shift_id,account_no,counter_name,approver,item_name,amount)
                     VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)")
          ->execute([$id, tenant_id(), site_id(), $action, $ok ? 1 : 0, $uid, (string)($u['full_name'] ?? ''),
                     $shift['id'] ?? null, $shift['account_no'] ?? null, $shift['counter_name'] ?? null,
                     \substr($approver, 0, 160), \substr((string)($ctx['item'] ?? ''), 0, 200),
                     isset($ctx['amount']) ? (float)$ctx['amount'] : null]);
        if (!$ok) {
            $q->execute([tenant_id(), $uid, $action]);
            $left = self::LOCK_TRIES - (int)$q->fetchColumn();
            throw new \RuntimeException('Wrong password.' . ($left > 0 ? ' ' . $left . ' tries left.' : ' Locked for 1 minute.'));
        }
        return ['approval' => $id, 'approver' => $approver];
    }

    /**
     * Inside saveSale(): every approval the bill uses must be a right PIN of
     * THIS cashier, for THIS action, not used before. Marks them used.
     * @return string approver name (for the bill line)
     */
    public static function useApproval(PDO $p, string $approvalId, string $action, string $saleId, string $billNo): string
    {
        $q = $p->prepare("SELECT * FROM rtl_pin_log WHERE id=? AND tenant_id=? FOR UPDATE");
        $q->execute([$approvalId, tenant_id()]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        $uid = (string)((Auth::user() ?: [])['id'] ?? '');
        if (!$r || !(int)$r['ok'] || $r['action'] !== $action || (string)$r['user_id'] !== $uid) {
            throw new \RuntimeException(self::ACTIONS[$action] . ' needs the manager password');
        }
        if ($r['used_at'] !== null && (string)$r['sale_id'] !== $saleId) {
            throw new \RuntimeException(self::ACTIONS[$action] . ': this approval was already used. Enter the password again.');
        }
        $p->prepare("UPDATE rtl_pin_log SET used_at=COALESCE(used_at,NOW(6)), sale_id=?, bill_no=? WHERE id=?")
          ->execute([$saleId, $billNo, $approvalId]);
        return (string)$r['approver'];
    }

    public static function needs(string $action): bool
    {
        $s = self::security();
        return !empty($s[$action]['on']);
    }
}

// build: V239 build 2026-12-16
