<?php
namespace Aio\Services;

use Aio\Auth;
use Aio\DB;
use PDO;

/**
 * RetailShift — the cashier's ACCOUNT (till) at a supermarket counter.
 *
 * V231 RULES (strict):
 *  - Only a CASHIER opens an account, on a counter, with opening cash.
 *    No account opens by itself any more; no bill without an open account.
 *  - One open account per cashier and one per counter.
 *  - Account no. = <counter code>-<yymmdd>-<n>, e.g. C1-261213-1
 *    (n = 1st, 2nd … account of that day on that counter).
 *  - Every bill, return, void and khata cash receipt is written WITH the
 *    account id (shift_id). The closing counts only that account —
 *    nothing from another account is ever merged in.
 *  - Only the cashier closes his own account. A manager can close a
 *    forgotten one; it is marked "closed by manager".
 *
 * Accounts opened before V231 (no account_no) keep the old time-window
 * summary, so their history does not change.
 *
 * RESTAURANT: not used. Only the retail rshift-* / rpos-* actions call this.
 */
final class RetailShift
{
    public const OPEN   = 'OPEN';
    public const CLOSED = 'CLOSED';
    public const DENOMS = [5000, 1000, 500, 100, 50, 20, 10, 5, 2, 1];

    private static function uid(): string
    {
        return (string)((Auth::user() ?: [])['id'] ?? '');
    }

    /** This user's open account (this branch). */
    public static function current(?PDO $pdo = null, ?string $userId = null, bool $lock = false): ?array
    {
        RetailCounter::ensureSchema();
        $pdo = $pdo ?: DB::pdo();
        $uid = $userId ?? self::uid();
        if ($uid === '') return null;
        $q = $pdo->prepare(
            "SELECT * FROM cashier_shifts
              WHERE tenant_id=? AND site_id=? AND cashier_user_id=? AND status='OPEN'
                AND deleted_at IS NULL
              ORDER BY opened_at DESC LIMIT 1" . ($lock ? " FOR UPDATE" : ""));
        $q->execute([tenant_id(), site_id(), $uid]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    public static function byId(string $id, ?PDO $pdo = null, bool $lock = false): ?array
    {
        $pdo = $pdo ?: DB::pdo();
        $q = $pdo->prepare("SELECT s.*, u.full_name cashier FROM cashier_shifts s LEFT JOIN users u ON u.id=s.cashier_user_id
                             WHERE s.id=? AND s.tenant_id=? AND s.site_id=?" . ($lock ? " FOR UPDATE" : ""));
        $q->execute([$id, tenant_id(), site_id()]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Open MY account on a counter.
     * @param string $deviceKey  this PC's key (the counter is fixed to its PC)
     */
    public static function open(string $counterId, float $openingCash, string $deviceKey = '', string $deviceLabel = ''): array
    {
        RetailCounter::ensureSchema();
        $uid = self::uid();
        if ($uid === '') throw new \RuntimeException('Login required');
        if (!RetailCounter::isCashier()) {
            throw new \RuntimeException('Only a cashier can open an account. Log in with a cashier user.');
        }
        if ($openingCash < 0) throw new \RuntimeException('Opening cash cannot be negative');
        if ($counterId === '') throw new \RuntimeException('Choose the counter');
        $deviceKey = \substr(\preg_replace('/[^A-Za-z0-9\-]/', '', $deviceKey), 0, 64);

        return DB::tx(function (PDO $p) use ($counterId, $openingCash, $uid, $deviceKey, $deviceLabel) {
            /* Lock the counter: two cashiers pressing Open on the same
               counter at the same moment cannot both get it. */
            $c = RetailCounter::get($counterId, $p, true);
            if (!$c) throw new \RuntimeException('Counter not found');
            if (\strcasecmp((string)$c['status'], 'Inactive') === 0) throw new \RuntimeException('This counter is inactive');
            if ((string)($c['code'] ?? '') === '') throw new \RuntimeException('This counter has no code. Set it in Counter Management.');

            $mine = self::current($p, $uid, true);
            if ($mine) throw new \RuntimeException('Your account ' . ($mine['account_no'] ?: $mine['shift_no']) . ' is already open. Close it first.');

            $busy = RetailCounter::openOn($counterId, $p);
            if ($busy) {
                $n = $p->prepare("SELECT full_name FROM users WHERE id=?"); $n->execute([$busy['cashier_user_id']]);
                throw new \RuntimeException($c['name'] . ' is busy — ' . ($n->fetchColumn() ?: 'another cashier') . ' has account ' . $busy['account_no'] . ' open.');
            }

            /* Counter fixed to its PC. First open binds it. */
            $bound = (string)($c['device_key'] ?? '');
            if ($bound !== '' && $deviceKey !== '' && $bound !== $deviceKey) {
                throw new \RuntimeException($c['name'] . ' is fixed to another PC (' . ($c['device_label'] ?: $c['device_name'] ?: 'unknown') .
                    '). Use that PC, or ask a manager to free it in Counter Management.');
            }
            if ($bound === '' && $deviceKey !== '') {
                $p->prepare("UPDATE rtl_counters SET device_key=?, device_label=?, device_bound_at=NOW(6), row_version=row_version+1 WHERE id=?")
                  ->execute([$deviceKey, \substr(\trim($deviceLabel), 0, 120) ?: null, $counterId]);
            }

            $date = (string)$p->query("SELECT CURDATE()")->fetchColumn();
            $nq = $p->prepare("SELECT COUNT(*) FROM cashier_shifts WHERE counter_id=? AND tenant_id=? AND business_date=?");
            $nq->execute([$counterId, tenant_id(), $date]);
            $n = (int)$nq->fetchColumn() + 1;
            /* V232 — an account opened ONLINE always gets a "W" after the counter
               code (C1W-261213-1). The shop PC (offline) keeps C1-261213-1. So the
               numbers made on the two sides can never clash when they sync — even
               if the shop PC is installed later the same day. */
            $tag = (string)($GLOBALS['config']['app']['role'] ?? '') === 'cloud' ? 'W' : '';
            $base = \strtoupper((string)$c['code']) . $tag . '-' . \date('ymd', \strtotime($date)) . '-';
            /* The number must never repeat (sync / restore) — step up if taken. */
            $chk = $p->prepare("SELECT 1 FROM cashier_shifts WHERE site_id=? AND account_no=? LIMIT 1");
            while (true) { $chk->execute([site_id(), $base . $n]); if (!$chk->fetchColumn()) break; $n++; }
            $acct = $base . $n;

            $id = \uuid();
            $sq = $p->prepare("SELECT COALESCE(MAX(shift_seq),0)+1 FROM cashier_shifts WHERE site_id=?");
            $sq->execute([site_id()]);
            $p->prepare(
                "INSERT INTO cashier_shifts(id,tenant_id,site_id,shift_no,shift_seq,business_date,
                     cashier_user_id,counter_name,counter_id,account_no,bill_seq,opened_at,opening_cash,status,sa_by)
                 VALUES(?,?,?,?,?,?,?,?,?,?,0,NOW(6),?, 'OPEN',?)")
              ->execute([$id, tenant_id(), site_id(), $acct, (int)$sq->fetchColumn(), $date, $uid,
                         (string)$c['name'], $counterId, $acct, $openingCash,
                         RetailCounter::superBy() !== '' ? \substr(RetailCounter::superBy(), 0, 160) : null]);   /* V233 */

            try { Audit::log('OPEN', 'shift', ['record_id' => $id, 'label' => $acct, 'new' => $openingCash]); }
            catch (\Throwable $e) {}
            return self::byId($id, $p);
        });
    }

    /** V193 — database time, with microseconds (bills use the same). */
    private static function dbNow(PDO $pdo): string
    {
        return (string)$pdo->query("SELECT NOW(6)")->fetchColumn();
    }

    /** One account's figures — from its own bills only. */
    public static function summary(array $s): array
    {
        RetailCounter::ensureSchema();
        if (empty($s['account_no'])) return self::legacySummary($s);
        $pdo = DB::pdo();
        $sid = (string)$s['id'];

        $q = $pdo->prepare(
            "SELECT COUNT(*) bills,
                    COALESCE(SUM(CASE WHEN status<>'Void' THEN 1 ELSE 0 END),0) live_bills,
                    COALESCE(MIN(bill_seq),0) first_seq, COALESCE(MAX(bill_seq),0) last_seq,
                    COALESCE(SUM(sale_total),0) gross,
                    COALESCE(SUM(discount),0) discount,
                    COALESCE(SUM(return_total),0) returns,
                    COALESCE(SUM(total),0) total,
                    COALESCE(SUM(tax_amount),0) tax,
                    COALESCE(SUM(CASE WHEN payment_method<>'CREDIT' THEN paid_cash - change_amount ELSE 0 END),0) cash_net,
                    COALESCE(SUM(CASE WHEN payment_method<>'CREDIT' AND total>0 THEN paid_cash - change_amount ELSE 0 END),0) cash_sales,
                    COALESCE(SUM(CASE WHEN payment_method<>'CREDIT' AND total<0 THEN -(paid_cash - change_amount) ELSE 0 END),0) cash_refunds,
                    COALESCE(SUM(paid_card),0) card,
                    COALESCE(SUM(CASE WHEN payment_method='CREDIT' AND total>0 THEN total ELSE 0 END),0) credit,
                    COALESCE(SUM(CASE WHEN payment_method='CREDIT' AND total<0 THEN -total ELSE 0 END),0) credit_back,
                    COALESCE(SUM(void_count),0) voids, COALESCE(SUM(void_total),0) void_total,
                    COALESCE(SUM(CASE WHEN status='Void' THEN 1 ELSE 0 END),0) void_bills
               FROM rtl_sales
              WHERE tenant_id=? AND shift_id=? AND deleted_at IS NULL");
        $q->execute([tenant_id(), $sid]);
        $a = $q->fetch(PDO::FETCH_ASSOC) ?: [];

        $k = $pdo->prepare(
            "SELECT COALESCE(SUM(CASE WHEN ref_no='CASH' THEN credit ELSE 0 END),0) cash,
                    COALESCE(SUM(CASE WHEN ref_no<>'CASH' THEN credit ELSE 0 END),0) other
               FROM rtl_customer_ledger
              WHERE tenant_id=? AND shift_id=? AND entry_type='RECEIPT' AND deleted_at IS NULL");
        $k->execute([tenant_id(), $sid]);
        $kh = $k->fetch(PDO::FETCH_ASSOC) ?: ['cash' => 0, 'other' => 0];

        $opening  = (float)$s['opening_cash'];
        $expected = $opening + (float)($a['cash_net'] ?? 0) + (float)$kh['cash'];

        $held = 0;
        try {
            $h = $pdo->prepare("SELECT COUNT(*) FROM rtl_held_bills WHERE tenant_id=? AND shift_id=? AND deleted_at IS NULL");
            $h->execute([tenant_id(), $sid]); $held = (int)$h->fetchColumn();
        } catch (\Throwable $e) {}

        return [
            'bills'        => (int)($a['bills'] ?? 0),
            'first_bill'   => (int)($a['first_seq'] ?? 0),
            'last_bill'    => (int)($a['last_seq'] ?? 0),
            'gross'        => \round((float)($a['gross'] ?? 0), 2),
            'discount'     => \round((float)($a['discount'] ?? 0), 2),
            'returns'      => \round((float)($a['returns'] ?? 0), 2),
            'total'        => \round((float)($a['total'] ?? 0), 2),
            'tax'          => \round((float)($a['tax'] ?? 0), 2),
            'cash_sales'   => \round((float)($a['cash_sales'] ?? 0), 2),
            'card_sales'   => \round((float)($a['card'] ?? 0), 2),
            'credit_sales' => \round((float)($a['credit'] ?? 0), 2),
            'credit_back'  => \round((float)($a['credit_back'] ?? 0), 2),
            'khata_cash'   => \round((float)$kh['cash'], 2),
            'khata_other'  => \round((float)$kh['other'], 2),
            'cash_refunds' => \round((float)($a['cash_refunds'] ?? 0), 2),
            'refunds'      => \round((float)($a['returns'] ?? 0), 2),
            'voids'        => (int)($a['voids'] ?? 0),
            'void_total'   => \round((float)($a['void_total'] ?? 0), 2),
            'void_bills'   => (int)($a['void_bills'] ?? 0),
            'held'         => $held,
            'opening'      => \round($opening, 2),
            'expected'     => \round($expected, 2),
        ];
    }

    /** Accounts opened before V231: the old time-window figures (unchanged). */
    private static function legacySummary(array $s): array
    {
        $pdo  = DB::pdo();
        $tid  = tenant_id();
        $uid  = (string)$s['cashier_user_id'];
        $from = (string)$s['opened_at'];
        $to   = $s['closed_at'] ? (string)$s['closed_at'] : self::dbNow($pdo);
        $q = $pdo->prepare(
            "SELECT COUNT(*) bills, COALESCE(SUM(subtotal),0) gross, COALESCE(SUM(discount),0) discount,
                    COALESCE(SUM(total),0) total,
                    COALESCE(SUM(CASE WHEN payment_method<>'CREDIT' THEN paid_cash - change_amount ELSE 0 END),0) cash,
                    COALESCE(SUM(paid_card),0) card,
                    COALESCE(SUM(CASE WHEN payment_method='CREDIT' THEN total ELSE 0 END),0) credit
               FROM rtl_sales
              WHERE tenant_id=? AND site_id=? AND cashier_user_id=? AND deleted_at IS NULL
                AND sold_at >= ? AND sold_at <= ?");
        $q->execute([$tid, site_id(), $uid, $from, $to]);
        $a = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        $r = $pdo->prepare(
            "SELECT COALESCE(SUM(CASE WHEN customer_id IS NULL THEN total ELSE 0 END),0) cash_ref, COALESCE(SUM(total),0) all_ref
               FROM rtl_docs WHERE tenant_id=? AND site_id=? AND doc_type='RET' AND status='POSTED'
                AND posted_by=? AND posted_at >= ? AND posted_at <= ?");
        $r->execute([$tid, site_id(), $uid, $from, $to]);
        $ref = $r->fetch(PDO::FETCH_ASSOC) ?: [];
        $k = $pdo->prepare(
            "SELECT COALESCE(SUM(credit),0) FROM rtl_customer_ledger
              WHERE tenant_id=? AND site_id=? AND entry_type='RECEIPT' AND ref_table='users' AND ref_id=? AND ref_no='CASH'
                AND entry_at >= ? AND entry_at <= ? AND deleted_at IS NULL");
        $k->execute([$tid, site_id(), $uid, $from, $to]);
        $khataCash = (float)$k->fetchColumn();
        $opening = (float)$s['opening_cash'];
        $cash = (float)($a['cash'] ?? 0);
        $cashRef = (float)($ref['cash_ref'] ?? 0);
        return [
            'bills' => (int)($a['bills'] ?? 0), 'first_bill' => 0, 'last_bill' => 0,
            'gross' => \round((float)($a['gross'] ?? 0), 2), 'discount' => \round((float)($a['discount'] ?? 0), 2),
            'returns' => \round((float)($ref['all_ref'] ?? 0), 2), 'total' => \round((float)($a['total'] ?? 0), 2), 'tax' => 0.0,
            'cash_sales' => \round($cash, 2), 'card_sales' => \round((float)($a['card'] ?? 0), 2),
            'credit_sales' => \round((float)($a['credit'] ?? 0), 2), 'credit_back' => 0.0,
            'khata_cash' => \round($khataCash, 2), 'khata_other' => 0.0,
            'cash_refunds' => \round($cashRef, 2), 'refunds' => \round((float)($ref['all_ref'] ?? 0), 2),
            'voids' => 0, 'void_total' => 0.0, 'void_bills' => 0, 'held' => 0,
            'opening' => \round($opening, 2), 'expected' => \round($opening + $cash + $khataCash - $cashRef, 2),
        ];
    }

    /**
     * Close an account with the counted cash (and the note-wise count).
     * Own account: the cashier. Someone else's: only a manager (forgotten
     * account) — marked "closed by manager".
     */
    public static function close(string $id, float $counted, string $note = '', array $denoms = []): array
    {
        RetailCounter::ensureSchema();
        if ($counted < 0) throw new \RuntimeException('Counted cash cannot be negative');
        return DB::tx(function (PDO $p) use ($id, $counted, $note, $denoms) {
            $s = self::byId($id, $p, true);
            if (!$s) throw new \RuntimeException('Account not found');
            if ($s['status'] !== self::OPEN) throw new \RuntimeException('This account is already closed');
            $mine = (string)$s['cashier_user_id'] === self::uid();
            if (!$mine && !RetailCounter::isBoss()) throw new \RuntimeException('You can close only your own account');

            $sum = self::summary($s);
            if ($sum['held'] > 0) throw new \RuntimeException('This account has ' . $sum['held'] . ' held bill(s). Finish or cancel them before closing.');

            /* Note-wise count: the total must be the counted cash. */
            $dj = null;
            if ($denoms) {
                $tot = 0.0; $clean = [];
                foreach ($denoms as $k => $v) {
                    $n = (int)$v; if ($n < 0) throw new \RuntimeException('A note count cannot be negative');
                    if ($n === 0) continue;
                    if ($k === 'coins') { $tot += (float)$v; $clean['coins'] = (float)$v; continue; }
                    if (!\in_array((int)$k, self::DENOMS, true)) continue;
                    $tot += (int)$k * $n; $clean[(string)(int)$k] = $n;
                }
                if (\abs($tot - $counted) > 0.009) throw new \RuntimeException('The note count (' . \number_format($tot, 2) . ') does not match the counted cash');
                $dj = \json_encode($clean);
            }
            $var = \round($counted - $sum['expected'], 2);
            if (\abs($var) > 0.009 && \trim($note) === '') throw new \RuntimeException('Cash is ' . ($var < 0 ? 'short' : 'over') . ' by ' . \number_format(\abs($var), 2) . ' — write a note');
            $byMgr = $mine ? 0 : 1;
            $now = self::dbNow($p);
            $u = Auth::user() ?: [];
            $p->prepare(
                "UPDATE cashier_shifts SET status='CLOSED', closed_at=?, expected_cash=?, actual_cash=?,
                     variance_amount=?, close_note=?, approved_by_user_id=?, closed_by_manager=?, closed_by_name=?, denom_json=?,
                     gross_sales=?, net_sales=?, discount_total=?, cash_sales=?, card_sales=?,
                     credit_sales=?, refund_total=?, invoice_count=?, snapshot_json=?,
                     row_version=row_version+1, updated_at=NOW(6)
                 WHERE id=? AND tenant_id=?")
              ->execute([$now, $sum['expected'], $counted, $var, \substr($note, 0, 1000), self::uid(), $byMgr,
                         (string)($u['full_name'] ?? ''), $dj,
                         $sum['gross'], $sum['total'], $sum['discount'], $sum['cash_sales'], $sum['card_sales'],
                         $sum['credit_sales'], $sum['refunds'], $sum['bills'], \json_encode($sum), $id, tenant_id()]);
            try { Audit::log('CLOSE', 'shift', ['record_id' => $id, 'label' => (string)($s['account_no'] ?: $s['shift_no']),
                             'new' => 'expected ' . $sum['expected'] . ' / counted ' . $counted . ($byMgr ? ' (by manager)' : '')]); }
            catch (\Throwable $e) {}
            $s = self::byId($id, $p);
            return self::shape($s, $sum);
        });
    }

    /** Accounts list. A cashier sees only his own; a manager sees all. */
    public static function listOf(int $limit = 200, array $f = []): array
    {
        RetailCounter::ensureSchema();
        $sql = "SELECT s.*, u.full_name cashier FROM cashier_shifts s
                  LEFT JOIN users u ON u.id = s.cashier_user_id
                 WHERE s.tenant_id=? AND s.site_id=? AND s.deleted_at IS NULL";
        $args = [tenant_id(), site_id()];
        if (!RetailCounter::isBoss() || !empty($f['mine'])) { $sql .= " AND s.cashier_user_id=?"; $args[] = self::uid(); }   /* V233 mine=1: My Account page */
        if (!empty($f['status'])) { $sql .= " AND s.status=?"; $args[] = \strtoupper((string)$f['status']) === 'OPEN' ? 'OPEN' : 'CLOSED'; }
        if (!empty($f['date']) && \preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$f['date'])) { $sql .= " AND s.business_date=?"; $args[] = $f['date']; }
        $sql .= " ORDER BY s.opened_at DESC LIMIT " . \max(1, \min(1000, $limit));
        $q = DB::pdo()->prepare($sql);
        $q->execute($args);
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $s) {
            $sum = null;
            if ($s['status'] === self::CLOSED && !empty($s['snapshot_json'])) {
                $sum = \json_decode((string)$s['snapshot_json'], true) ?: null;
            }
            $out[] = self::shape($s, $sum ?: self::summary($s));
        }
        return $out;
    }

    public static function shape(array $s, array $sum): array
    {
        $closed = $s['status'] === self::CLOSED;
        $seq = (int)($s['bill_seq'] ?? 0);
        return [
            'id'         => (string)$s['id'],
            'account_no' => (string)($s['account_no'] ?? '') ?: (string)$s['shift_no'],
            'legacy'     => (string)($s['account_no'] ?? '') === '',   /* opened before V231 */
            'shift'      => (string)($s['account_no'] ?? '') ?: ((string)($s['shift_seq'] ?? '') !== '' ? (string)$s['shift_seq'] : (string)$s['shift_no']),
            'shift_no'   => (string)$s['shift_no'],
            'date'       => \substr((string)$s['opened_at'], 0, 10),
            'cashier'    => (string)($s['cashier'] ?? ((Auth::user() ?: [])['full_name'] ?? '')) . (!empty($s['sa_by']) ? ' (SA)' : ''),
            'sa_by'      => (string)($s['sa_by'] ?? ''),   /* V233 — opened by Super Admin */
            'cashier_id' => (string)$s['cashier_user_id'],
            'mine'       => (string)$s['cashier_user_id'] === self::uid(),
            'counter'    => (string)($s['counter_name'] ?? ''),
            'counter_id' => (string)($s['counter_id'] ?? ''),
            'opened'     => \substr((string)$s['opened_at'], 11, 5),
            'opened_at'  => (string)$s['opened_at'],
            'closed'     => $closed ? \substr((string)$s['closed_at'], 11, 5) : '',
            'closed_at'  => $closed ? (string)$s['closed_at'] : '',
            'status'     => $closed ? 'Closed' : 'Open',
            'opening'    => (float)$s['opening_cash'],
            'expected'   => $closed ? (float)$s['expected_cash'] : $sum['expected'],
            'counted'    => $closed ? (float)$s['actual_cash'] : null,
            'variance'   => $closed ? (float)$s['variance_amount'] : null,
            'note'       => (string)($s['close_note'] ?? ''),
            'by_manager' => (bool)($s['closed_by_manager'] ?? false),
            'closed_by'  => (string)($s['closed_by_name'] ?? ''),
            'denoms'     => !empty($s['denom_json']) ? (\json_decode((string)$s['denom_json'], true) ?: []) : [],
            'next_bill'  => $seq + 1,
            'next_bill_label' => \sprintf('%04d', $seq + 1),
            'summary'    => $sum,
        ];
    }
}

// build: V233 build 2026-12-13
