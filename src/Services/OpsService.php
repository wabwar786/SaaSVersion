<?php
namespace Aio\Services;

use Aio\Auth;
use Aio\DB;
use PDO;

/**
 * OpsService — wo rozana ke kaam jo ab tak "screen only" the.
 *
 * Audit (docs/MODULE_STATUS.md) mein yeh char sab se ahem the:
 *
 *   Kitchen / KDS       — 1,119 lines ka page, magar `const orders=[...]`
 *                         hardcoded. POS asli KOT `kitchen_tickets` mein
 *                         bhejta tha aur KDS unhen PARHTA HI NAHI tha.
 *   Opening & Closing   — `cashier_shifts` table maujood, page `ui_records`
 *                         mein likhta tha. Cash ka koi hisab nahi.
 *   Running Orders      — `orders` table maujood, page alag duniya mein.
 *   Void / Refund       — bill void karne ka asli kaam DeleteService mein
 *                         pehle se tha, page us tak pohanchta hi nahi tha.
 *
 * Ab chaaron asli tables par hain.
 */
final class OpsService
{
    /* ==================== KDS ==================== */

    /**
     * Kitchen ke asli tickets. POS ka `sendKot()` inhen banata hai aur
     * printer ke hisab se group karta hai — yani har station ko sirf
     * uske apne items dikhte hain.
     */
    public static function kdsTickets(int $minutes = 240): array
    {
        $q = DB::pdo()->prepare(
            "SELECT kt.id, kt.ticket_no, kt.ticket_status, kt.station_code,
                    kt.sent_at, kt.started_at, kt.ready_at,
                    o.bill_no, o.service_mode, o.id AS order_id,
                    COALESCE(dt.display_name,'') AS table_name,
                    COALESCE(pr.name,'') AS printer,
                    COALESCE(u.full_name,'') AS taken_by,
                    TIMESTAMPDIFF(MINUTE, kt.sent_at, NOW()) AS mins
               FROM kitchen_tickets kt
               JOIN orders o        ON o.id = kt.order_id
               LEFT JOIN dining_tables dt ON dt.id = o.table_id
               LEFT JOIN printers pr      ON pr.id = kt.printer_id
               LEFT JOIN users u          ON u.id = kt.created_by_user_id
              WHERE kt.site_id = ?
                AND kt.sent_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)
                AND o.order_status <> 'VOID'
              ORDER BY kt.sent_at ASC");
        $q->execute([site_id(), $minutes]);
        $tickets = $q->fetchAll(PDO::FETCH_ASSOC);
        if (!$tickets) return [];

        $ids = array_column($tickets, 'id');
        $in  = implode(',', array_fill(0, count($ids), '?'));
        $iq = DB::pdo()->prepare(
            /* V199 — bill se hati hui (VOID) line kitchen par CANCELLED. */
            "SELECT kti.kitchen_ticket_id AS tid, kti.qty_sent AS qty,
                    CASE WHEN oi.status='VOID' THEN 'CANCELLED' ELSE kti.item_status END AS item_status,
                    CASE WHEN oi.status='VOID' THEN 'CANCELLED - mat banayein'
                         WHEN oi.qty < kti.qty_sent THEN CONCAT('Make only ', TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM oi.qty)), ' - rest cancelled')
                         ELSE kti.note_snapshot END AS note,
                    CONCAT(CASE WHEN oi.status='VOID' THEN 'CANCELLED: '
                                WHEN oi.qty < kti.qty_sent THEN 'KAM: ' ELSE '' END,
                           COALESCE(oi.item_name_snapshot, mi.name, 'Item')) AS name   /* V201 — qty kam hui */
               FROM kitchen_ticket_items kti
               LEFT JOIN order_items oi ON oi.id = kti.order_item_id
               LEFT JOIN menu_items mi  ON mi.id = oi.menu_item_id
              WHERE kti.kitchen_ticket_id IN ($in)");
        $iq->execute($ids);

        $byTicket = [];
        foreach ($iq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byTicket[$r['tid']][] = [
                'name'   => (string)$r['name'],
                'qty'    => (float)$r['qty'],
                'note'   => (string)($r['note'] ?? ''),
                'status' => (string)($r['item_status'] ?? 'PENDING'),
            ];
        }

        $modes = ['DINE_IN'=>'Dine In','TAKEAWAY'=>'Takeaway','TAKE_AWAY'=>'Takeaway',
                  'DELIVERY'=>'Delivery','QR'=>'QR Order'];
        $map   = ['SENT'=>'New','PENDING'=>'New','PREPARING'=>'Preparing',
                  'READY'=>'Ready','COMPLETED'=>'Done','SERVED'=>'Done'];

        $out = [];
        foreach ($tickets as $t) {
            $st   = strtoupper((string)$t['ticket_status']);
            $mins = (int)$t['mins'];
            $lane = $map[$st] ?? 'New';
            /* 15 minute se purana aur abhi tak ready nahi = Delayed.
               Yeh wo cheez hai jis ke liye kitchen screen hoti hai. */
            if ($lane !== 'Done' && $lane !== 'Ready' && $mins >= 15) $lane = 'Delayed';

            $out[] = [
                'id'       => $t['id'],
                'order_id' => $t['order_id'],
                'ticket'   => (string)$t['ticket_no'],
                'bill'     => (string)$t['bill_no'],
                'mode'     => $modes[strtoupper((string)$t['service_mode'])] ?? (string)$t['service_mode'],
                'table'    => (string)$t['table_name'],
                'station'  => (string)($t['printer'] ?: $t['station_code']),
                'waiter'   => (string)$t['taken_by'],
                'status'   => $lane,
                'raw'      => $st,
                'mins'     => $mins,
                'sent_at'  => (string)$t['sent_at'],
                'items'    => $byTicket[$t['id']] ?? [],
            ];
        }
        return $out;
    }

    public static function kdsSetStatus(string $ticketId, string $status): array
    {
        $map = ['PREPARING'=>'PREPARING','READY'=>'READY','DONE'=>'COMPLETED','NEW'=>'SENT'];
        $st  = $map[strtoupper($status)] ?? null;
        if (!$st) throw new \RuntimeException('Unknown kitchen status: ' . $status);

        $col = ['PREPARING'=>'started_at','READY'=>'ready_at','COMPLETED'=>'completed_at'][$st] ?? null;
        $sets = ["ticket_status = ?"];
        $args = [$st];
        if ($col) { $sets[] = "$col = NOW(6)"; }

        $p  = DB::pdo();
        $st2 = $p->prepare("UPDATE kitchen_tickets SET " . implode(', ', $sets)
                         . " WHERE id = ? AND site_id = ?");
        $st2->execute(array_merge($args, [$ticketId, site_id()]));
        if ($st2->rowCount() < 1) {
            throw new \RuntimeException('Ticket not found, or it already had that status.');
        }
        try {
            $p->prepare("UPDATE kitchen_ticket_items SET item_status=? WHERE kitchen_ticket_id=?")
              ->execute([$st === 'COMPLETED' ? 'SERVED' : $st, $ticketId]);
        } catch (\Throwable $e) {}
        return ['ok' => true, 'status' => $st];
    }

    /* ==================== SHIFTS ==================== */

    public static function shiftList(int $limit = 60): array
    {
        /* V79 — YEH LEAK THI. Cashier ko doosre cashier ki shifts bhi
           nazar aa rahi thin (opening cash, counted cash, variance samet).
           `Scope` maujood tha magar yahan lagaya hi nahi gaya tha —
           bilkul wahi ghalti jis se bachne ke liye Scope banaya tha.
           Asli do cashiers se test karne par hi pakri gayi. */
        [$scopeW, $scopeA] = Scope::shiftWhere('cs');
        $q = DB::pdo()->prepare(
            "SELECT cs.id, cs.shift_no, cs.shift_seq, cs.business_date, cs.status,
                    cs.opened_at, cs.closed_at,
                    cs.opening_cash, cs.expected_cash, cs.actual_cash, cs.variance_amount,
                    COALESCE(u.full_name,'-') AS cashier
               FROM cashier_shifts cs
               LEFT JOIN users u ON u.id = cs.cashier_user_id
              WHERE cs.site_id = ? AND cs.deleted_at IS NULL AND $scopeW
              ORDER BY cs.opened_at DESC LIMIT $limit");
        $q->execute(array_merge([site_id()], $scopeA));
        return array_map(fn($x) => [
            'id'       => $x['id'],
            'shift'    => acct_show($x['shift_seq'] ?? null, (string)$x['shift_no']),
            'date'     => (string)$x['business_date'],
            'cashier'  => (string)$x['cashier'],
            'opened'   => substr((string)$x['opened_at'], 0, 16),
            'closed'   => $x['closed_at'] ? substr((string)$x['closed_at'], 0, 16) : '',
            'opening'  => (float)$x['opening_cash'],
            'expected' => (float)$x['expected_cash'],
            'counted'  => (float)$x['actual_cash'],
            'variance' => (float)$x['variance_amount'],
            'status'   => strtoupper((string)$x['status']) === 'OPEN' ? 'Open' : 'Closed',
        ], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Shift ke doran jama hui asli cash — counting se pehle. */
    /* ============================================================
       V173 — DARAZ KA HISAAB EK HI JAGAH SE BANTA HAI.

       Shikayat: "shift closing ke waqt jo calculation hoti hai us mein
       difference nahi aana chahiye."

       Asal masla yeh tha ke do alag hisaab chal rahe thay:

         - Parchi (khuli shift)  : opening + cash sale - kharcha
         - `shiftExpected()`     : opening + cash sale        <- kharcha
                                                                 ghataya hi
                                                                 nahi jata tha

       Nateeja: shift khuli ho to parchi 7,900 likhti, aur band karte hi
       8,500 ho jata. Cashier ne theek 7,900 gine hote aur us par 600 ka
       jhoota shortage par jata — theek utna hi jitna us ne daraz se
       kharcha kiya hota.

       Ab TEENON TUKRE EK HI JAGAH se aate hain (`tillPieces`), aur
       expected bhi wahin se banta hai. Parchi ki teen lakeerein jama
       karo to neeche wala number khud ba khud wahi banta hai.
       ============================================================ */
    public static function shiftExpected(string $shiftId): float
    {
        try {
            $t = self::tillPieces($shiftId);
            return round($t['opening'] + $t['cash'] - $t['expenses'], 2);
        } catch (\Throwable $e) { return 0.0; }
    }

    /**
     * Daraz ke teen tukre: subah ka float, cash sale, aur cash kharcha.
     * Parchi aur `shiftExpected()` DONO yahin se lete hain — warna wohi
     * purana farq dobara paida ho jata hai.
     *
     * @return array{opening:float,cash:float,expenses:float}
     */
    public static function tillPieces(string $shiftId): array
    {
        $p = DB::pdo();
        $q = $p->prepare("SELECT opening_cash, opened_at, closed_at FROM cashier_shifts
                           WHERE id=? AND site_id=? LIMIT 1");
        $q->execute([$shiftId, site_id()]);
        $sh = $q->fetch(PDO::FETCH_ASSOC);
        if (!$sh) return ['opening'=>0.0,'cash'=>0.0,'expenses'=>0.0];

        $open  = (string)$sh['opened_at'];
        $close = (string)($sh['closed_at'] ?: date('Y-m-d H:i:s'));
        [$where, $args] = self::shiftBillWhere($shiftId, $open, $close);

        /* V226 — cash refunds paid out of THIS account leave the drawer:
           'cash' is net of them, 'refunds' shows how much. */
        $ref = RefundService::cashForShift($shiftId);
        return [
            'opening'  => (float)$sh['opening_cash'],
            'cash'     => round(self::cashSales($p, $where, $args) - $ref, 2),
            'refunds'  => $ref,
            'expenses' => self::cashExpenses($p, $shiftId, $open, $close),
        ];
    }

    /* ============================================================
       V173 — KAUN SE BILL IS SHIFT KE HAIN.

       DO TABDEELIYAN:

       1) SIRF POORE HUAY BILL. Pehle shart `order_status<>'VOID'` thi —
          yani CANCEL aur HOLD wale bill bhi "sale" mein gin jate thay.
          Asal data par yeh farq hai:
              CLOSED    123,191   <- asal sale
              CANCELLED  91,442   <- yeh bhi gini ja rahi thi
              OPEN       20,245   <- aur yeh bhi
          Malik ko raat ko qareeb dugni sale nazar aati thi.

       2) BINA SHIFT WALA BILL SIRF EK SHIFT MEIN. Purane bills par
          `shift_id` NULL hota hai, un ke liye waqt dekha jata hai. Magar
          agar ek lambi shift (jaise 3 din wali) ke ANDAR koi chhoti
          shift bhi chali ho, to wohi ek bill DONO ki report mein gin
          jata tha — ek hi sale do dafa. Ab wo bill us shift ko milta
          hai jo sab se BAAD mein khuli aur us waqt chal rahi thi, yani
          sab se andar wali — baqi use nahi gintin.
       ============================================================ */
    private static function shiftBillWhere(string $shiftId, string $open, string $close): array
    {
        $where = "o.site_id=?
                  AND o.order_status='CLOSED'
                  AND (o.shift_id=?
                       OR (o.shift_id IS NULL
                           AND COALESCE(o.closed_at,o.created_at) BETWEEN ? AND ?
                           AND NOT EXISTS (
                                SELECT 1 FROM cashier_shifts s2
                                 WHERE s2.site_id = o.site_id
                                   AND s2.id <> ?
                                   AND s2.deleted_at IS NULL
                                   AND s2.opened_at > ?
                                   AND s2.opened_at <= COALESCE(o.closed_at,o.created_at)
                                   AND (s2.closed_at IS NULL
                                        OR s2.closed_at >= COALESCE(o.closed_at,o.created_at)))))";
        return [$where, [site_id(), $shiftId, $open, $close, $shiftId, $open]];
    }

    /* Daraz mein aane wali sale.
       V173 — `COD` bhi yahan shamil hai: rider wapas aa kar naqd paisa
       daraz mein hi daalta hai, is liye wo cash hai. Card, Raast,
       Easypaisa, JazzCash, bank — in ka paisa daraz mein aata hi nahi,
       wo parchi par "HOW IT WAS PAID" mein alag nazar aate hain. */
    private static function cashSales(PDO $p, string $where, array $args): float
    {
        try {
            $q = $p->prepare(
                "SELECT COALESCE(SUM(pay.amount),0)
                   FROM payments pay
                   JOIN orders o ON o.id = pay.order_id
                   JOIN payment_methods pm ON pm.id = pay.payment_method_id
                  WHERE $where AND pay.status<>'CANCELLED'
                    AND pm.method_type IN ('CASH','COD')");
            $q->execute($args);
            return (float)$q->fetchColumn();
        } catch (\Throwable $e) { return 0.0; }
    }

    /* Wo kharcha jo ISI shift mein DARAZ SE nikla.
       V173 — pehle yahan sirf waqt dekha jata tha. `expenses` par
       `payment_method` aur `shift_id` dono columns pehle se mojood thay
       magar koi unhen parhta hi nahi tha. Nateeja: bank se gaya bijli ka
       bill bhi daraz se ghata diya jata tha, aur doosri shift ka kharcha
       bhi is shift par chars ho jata tha.
       Purani rows par method khali ho sakta hai — un ko CASH hi mana
       jata hai, jaisa pehle hota tha. */
    private static function cashExpenses(PDO $p, string $shiftId, string $open, string $close): float
    {
        try {
            $q = $p->prepare(
                "SELECT COALESCE(SUM(e.amount),0) FROM expenses e
                  WHERE e.site_id=? AND e.status<>'REJECTED' AND e.deleted_at IS NULL
                    AND UPPER(COALESCE(NULLIF(e.payment_method,''),'CASH'))='CASH'
                    AND (e.shift_id=? OR (e.shift_id IS NULL AND e.created_at BETWEEN ? AND ?))");
            $q->execute([site_id(), $shiftId, $open, $close]);
            return (float)$q->fetchColumn();
        } catch (\Throwable $e) { return 0.0; }
    }

    /* ============================================================
       V167 — "ACCOUNT BAND KIYA, PHIR BHI KHULA DIKHA RAHA HAI".

       MASLA: Shift page `shiftList()` ki pehli OPEN row ko "khuli
       shift" maan leta tha — chahe wo KISI AUR cashier ki ho. Malik
       admin hai, is liye usay sab ki shifts nazar aati hain. Natija:

         - Malik apna account band karta hai (POS se ya yahin se)
         - Screen par phir bhi "Shift ... is open" likha aata hai
         - Aur "Close shift" ka button us DOOSRE banday ki shift
           band kar deta — malik ki ginti hui cash ke sath. Yani
           kisi aur ka account malik ke paise par band ho jata.

       Ab saaf farq: `own` sirf is user ki apni khuli shift hai.
       Baqi counter alag se ginn kar bata diye jate hain, taake
       malik ko pata to rahe ke kahin aur till abhi khuli hai —
       magar us par Close ka button na mile.
       ============================================================ */
    public static function shiftOpenState(): array
    {
        $uid = Auth::user()['id'] ?? '';
        $p = DB::pdo();

        $q = $p->prepare(
            "SELECT id, shift_no, shift_seq, opened_at, opening_cash
               FROM cashier_shifts
              WHERE site_id=? AND cashier_user_id=? AND status='OPEN' AND deleted_at IS NULL
              ORDER BY opened_at DESC LIMIT 1");
        $q->execute([site_id(), $uid]);
        $own = $q->fetch(PDO::FETCH_ASSOC) ?: null;

        $o = $p->prepare(
            /* ============================================================
               V183 — DOOSRE KE KHULE ACCOUNT KA `id` BHI BHEJO.

               Pehle yahan sirf naam aur waqt jata tha, is liye screen un
               par sirf ek peela note dikha sakti thi — band karne ka koi
               raasta nahi tha. Malik ki baat: "mere paas admin mein hona
               chahiye ke kisi bhi waqt account band kar sakoon."

               `busy` bhi saath jata hai: us till ka aakhri bill 10 minute
               ke andar bana ho to abhi us par kaam ho raha hai, aur usay
               band karna cashier ko beech manjhdhar mein phansa dega.
               Screen par is ki saaf warning aati hai.
               ============================================================ */
            /* V183 — "doosre" ka matlab: AAP KI MOJOODA SHIFT KE ILAWA
               HAR KHULA TILL — chahe wo aap ka apna purana till ho.

               Pehle yahan shart `cashier_user_id <> me` thi, yani SIRF
               doosre banday ke till. Is se malik ke APNE bhoole huay
               till kahin nazar hi nahi aate thay: screen sirf us ka
               sab se naya account "aap ki shift" dikhati thi aur baqi
               khamoshi se khule pare rehte thay — na fehrist mein, na
               band karne ka koi raasta. Asal customer par aisa hi ek
               till mila jis par ek bhi bill nahi tha aur wo khula hi
               raha.

               Ab shart `cs.id <> meri mojooda shift` hai. Apna purana
               till bhi nazar aata hai aur band ho sakta hai — apna till
               band karne ke liye admin hona zaroori nahi. */
            "SELECT cs.id, cs.shift_no, cs.shift_seq, cs.opened_at,
                    COALESCE(u.full_name,'-') cashier,
                    (COALESCE(cs.cashier_user_id,'') = ?) mine,
                    (SELECT MAX(COALESCE(o.closed_at,o.created_at)) FROM orders o
                      WHERE o.shift_id = cs.id AND o.order_status='CLOSED') last_bill
               FROM cashier_shifts cs
               LEFT JOIN users u ON u.id = cs.cashier_user_id
              WHERE cs.site_id=? AND cs.status='OPEN' AND cs.deleted_at IS NULL
                AND cs.id <> ?
              ORDER BY cs.opened_at");
        $o->execute([$uid, site_id(), (string)($own['id'] ?? '')]);

        return [
            'open' => $own ? [
                'id'      => (string)$own['id'],
                'shift'   => acct_show($own['shift_seq'] ?? null, (string)$own['shift_no']),
                'opened'  => substr((string)$own['opened_at'], 0, 16),
                'opening' => (float)$own['opening_cash'],
            ] : null,
            /* V183 — sirf Admin/Manager hi doosre ka account band kar sakta
               hai. Cashier ko button nazar hi nahi aata. Asal rok server
               par hai (api.php -> shiftmgr-close), screen sirf dikhati hai. */
            'can_close'   => Auth::isManager(),
            'others_open' => array_map(function ($x) {
                $lb = (string)($x['last_bill'] ?? '');
                return [
                    'id'      => (string)$x['id'],
                    'shift'   => acct_show($x['shift_seq'] ?? null, (string)$x['shift_no']),
                    'cashier' => (string)$x['cashier'],
                    'opened'  => substr((string)$x['opened_at'], 0, 16),
                    'mine'    => (bool)$x['mine'],   /* apna purana till */
                    'busy'    => ($lb !== '' && strtotime($lb) >= time() - 600),
                    'last'    => $lb !== '' ? substr($lb, 0, 16) : '',
                ];
            }, $o->fetchAll(PDO::FETCH_ASSOC)),
        ];
    }

    public static function shiftOpen(float $openingCash): array
    {
        $p = DB::pdo();
        $uid = Auth::user()['id'] ?? null;
        $q = $p->prepare("SELECT id FROM cashier_shifts
                           WHERE site_id=? AND cashier_user_id=? AND status='OPEN' AND deleted_at IS NULL LIMIT 1");
        $q->execute([site_id(), $uid]);
        if ($q->fetchColumn()) throw new \RuntimeException('You already have an open shift. Close it first.');

        $no = 'SH-' . date('ymd-His');
        $id = uuid();
        /* V181 — screen par dikhne wala seedha number. `shift_no` waisa hi. */
        $seq = next_acct_seq($p, site_id());
        $p->prepare("INSERT INTO cashier_shifts(id,tenant_id,site_id,shift_no,shift_seq,business_date,
                        cashier_user_id,opened_at,opening_cash,status)
                     VALUES(?,?,?,?,?,CURDATE(),?,NOW(6),?,'OPEN')")
          ->execute([$id, tenant_id(), site_id(), $no, $seq, $uid, max(0, $openingCash)]);
        $label = acct_show($seq, $no);
        return ['id' => $id, 'shift_no' => $no, 'shift_seq' => $seq,
                'account' => $label, 'message' => 'Shift ' . $label . ' opened.'];
    }

    public static function shiftClose(string $shiftId, float $counted, string $note = ''): array
    {
        $p = DB::pdo();
        $q = $p->prepare("SELECT shift_no,status,cashier_user_id FROM cashier_shifts WHERE id=? AND site_id=? LIMIT 1");
        $q->execute([$shiftId, site_id()]);
        $s = $q->fetch(PDO::FETCH_ASSOC);
        if (!$s) throw new \RuntimeException('Shift not found.');
        if (strtoupper((string)$s['status']) !== 'OPEN') throw new \RuntimeException('This shift is already closed.');

        /* ============================================================
           V183 — DOOSRE KA ACCOUNT SIRF ADMIN/MANAGER BAND KARE.

           Yahan koi shart thi hi nahi: jis ke paas `shift` module hai wo
           request bana kar KISI KA BHI till band kar sakta tha. Screen
           par button nahi tha, is liye nazar nahi aaya — magar rok screen
           par rakhna rok nahi hoti. Ab asal faisla yahan hota hai.

           Aur jab koi DOOSRE ka account band kare to closing parchi par
           us ka naam khud likha jata hai, taake baad mein saaf rahe ke
           cashier ne khud band nahi kiya tha.
           ============================================================ */
        $me    = (string)(current_user()['id'] ?? '');
        $owner = (string)($s['cashier_user_id'] ?? '');
        $mine  = ($owner !== '' && $owner === $me);
        if (!$mine && !Auth::isManager()) {
            throw new \RuntimeException('Only an Admin or Manager can close someone else\'s till.');
        }
        if (!$mine) {
            $byName = trim((string)(current_user()['full_name'] ?? '')) ?: 'admin';
            $stamp  = 'Closed by ' . $byName;
            $note   = ($note !== '' && stripos($note, 'Closed by') === false)
                    ? $stamp . ' — ' . $note
                    : $stamp;
        }

        /* V205 — band karna aur bill charge karna ek qatar mein (branch lock). */
        $p->beginTransaction();
        $p->prepare("SELECT id FROM sites WHERE id=? FOR UPDATE")->execute([site_id()]);
        $cq = $p->prepare("SELECT status FROM cashier_shifts WHERE id=? FOR UPDATE"); $cq->execute([$shiftId]);
        if (strtoupper((string)$cq->fetchColumn()) !== 'OPEN') { $p->rollBack(); throw new \RuntimeException('This shift is already closed.'); }
        $till     = self::tillPieces($shiftId);
        $expected = round($till['opening'] + $till['cash'] - $till['expenses'], 2);
        $var      = round($counted - $expected, 2);

        $p->prepare("UPDATE cashier_shifts
                        SET closed_at=NOW(6), expected_cash=?, actual_cash=?, variance_amount=?,
                            close_note=?, status='CLOSED', updated_at=NOW(6)
                      WHERE id=? AND site_id=?")
          ->execute([$expected, $counted, $var, $note !== '' ? $note : null, $shiftId, site_id()]);
        $p->commit();   /* V205 */

        /* V79 — SNAPSHOT yahan bhi.
           Yeh code sirf POS ke `shift-close` endpoint mein tha. Shift
           Management page se band ki gayi shift ka snapshot banta hi
           nahi tha — us ki purani report har dafa dobara ginti, aur
           waqt ke saath badal jati. Do raste the, ek adhoora.
           Ab snapshot ek hi jagah banta hai: yahan. */
        try {
            $snap = self::shiftReport($shiftId);
            $ref  = 'CL-' . date('ymd-His');
            $cash = 0.0; $card = 0.0;
            foreach (($snap['payments'] ?? []) as $x) {
                if (stripos((string)$x['method'], 'cash') !== false) $cash += (float)$x['amount'];
                else $card += (float)$x['amount'];
            }
            $p->prepare("UPDATE cashier_shifts SET snapshot_json=?, closing_ref=?,
                             gross_sales=?, net_sales=?, discount_total=?, invoice_count=?,
                             cash_sales=?, card_sales=?, expense_total=?
                           WHERE id=?")
              ->execute([json_encode($snap, JSON_UNESCAPED_UNICODE), $ref,
                         (float)($snap['total'] ?? 0),
                         (float)(($snap['total'] ?? 0) - ($snap['tax'] ?? 0)),
                         (float)($snap['discount'] ?? 0), (int)($snap['bills'] ?? 0),
                         $cash, $card, (float)($snap['expenses'] ?? 0), $shiftId]);

            /* Owner ko WhatsApp — closing MEHFOOZ hone ke baad. */
            try { WhatsApp::queueShiftClosing($shiftId, $snap); } catch (\Throwable $e) {}
        } catch (\Throwable $e) { /* snapshot na bane to bhi shift band rahe */ }

        Audit::log('SHIFT_CLOSE', 'shift', ['id' => $shiftId, 'label' => (string)$s['shift_no'],
                                            'new' => 'counted ' . $counted]);

        /* V88 — shift band hote hi poore data ka backup, tareekh ke saath.
           Yeh KABHI shift close nahi rokta: disk bhari ho ya D: drive na
           ho, shift phir bhi band rehti hai aur nakami audit mein jati
           hai. Cashier ko counter par rok dena hal nahi hai. */
        BackupService::afterShiftClose((string)$s['shift_no']);

        $word = $var == 0 ? 'exactly balanced'
              : ($var > 0 ? ('over by ' . number_format(abs($var), 2))
                          : ('short by ' . number_format(abs($var), 2)));
        /* V173 — teen tukre bhi wapas bhejte hain. Sirf "CASH SHORT 600"
           keh dena ek bemani ilzaam hai; malik ko yeh nazar aana chahiye
           ke number bana kaise: float + cash sale - kharcha. */
        return ['expected' => $expected, 'counted' => $counted, 'variance' => $var,
                'opening'  => $till['opening'], 'cash_sales' => $till['cash'],
                'cash_expenses' => $till['expenses'],
                'message' => 'Shift ' . $s['shift_no'] . ' closed - cash ' . $word . '.'];
    }

    /**
     * Shift closing report ka poora data — 80mm par chhapne ke liye.
     *
     * Sirf cash ka farq kaafi nahi hota. Malik yeh dekhna chahta hai ke
     * us shift mein BIKA kya: category ke hisab se, aur har category ke
     * andar item aur raqam. Neeche discount aur total.
     */
    public static function shiftReport(string $shiftId): array
    {
        $p = DB::pdo();

        /* V77 — agar shift band ho chuki hai aur us ka SNAPSHOT mehfooz
           hai, to wahi lauta do. Dobara ginne se aaj ka natija alag aa
           sakta hai (beech mein void/refund ho chuke hon), aur purani
           closing report badal jana accounts ke liye na-qabil-e-qabool
           hai. */
        try {
            $sq = $p->prepare("SELECT snapshot_json FROM cashier_shifts
                                WHERE id=? AND site_id=? AND status='CLOSED' LIMIT 1");
            $sq->execute([$shiftId, site_id()]);
            $j = $sq->fetchColumn();
            if ($j) {
                $d = json_decode((string)$j, true);
                if (is_array($d) && !empty($d['shift'])) return $d;
            }
        } catch (\Throwable $e) { /* column purane DB par na ho to normal raste par */ }

        $q = $p->prepare(
            "SELECT cs.*, COALESCE(u.full_name,'-') AS cashier
               FROM cashier_shifts cs
               LEFT JOIN users u ON u.id = cs.cashier_user_id
              WHERE cs.id=? AND cs.site_id=? LIMIT 1");
        $q->execute([$shiftId, site_id()]);
        $sh = $q->fetch(PDO::FETCH_ASSOC);
        if (!$sh) throw new \RuntimeException('Shift not found.');

        $open  = (string)$sh['opened_at'];
        $close = (string)($sh['closed_at'] ?: date('Y-m-d H:i:s'));

        [$where, $args] = self::shiftBillWhere($shiftId, $open, $close);

        $head = $p->prepare("SELECT COUNT(*) bills, COALESCE(SUM(o.subtotal),0) subtotal,
                                    COALESCE(SUM(o.discount_amount),0) discount,
                                    COALESCE(SUM(o.service_charge),0) service,
                                    /* V171 — shift band karte waqt kiraya
                                       alag se nazar aaye; cash milana isi
                                       se theek hota hai. */
                                    COALESCE(SUM(COALESCE(o.delivery_charge,0)),0) delivery,
                                    COALESCE(SUM(o.tax_amount),0) tax,
                                    COALESCE(SUM(o.grand_total),0) total
                               FROM orders o WHERE $where");
        $head->execute($args);
        $tot = $head->fetch(PDO::FETCH_ASSOC) ?: [];

        $iq = $p->prepare(
            "SELECT COALESCE(mc.name,'(uncategorised)') category,
                    COALESCE(oi.item_name_snapshot, mi.name,'(deleted)') item,
                    SUM(oi.qty) qty, SUM(oi.line_total) amount
               FROM order_items oi
               JOIN orders o ON o.id = oi.order_id
               LEFT JOIN menu_items mi      ON mi.id = oi.menu_item_id
               LEFT JOIN menu_categories mc ON mc.id = mi.category_id
              WHERE $where AND oi.status='ACTIVE'
              GROUP BY category, item
              ORDER BY category, amount DESC");
        $iq->execute($args);

        $cats = [];
        foreach ($iq->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $c = (string)$r['category'];
            if (!isset($cats[$c])) $cats[$c] = ['name'=>$c,'qty'=>0,'amount'=>0,'items'=>[]];
            $cats[$c]['items'][] = ['name'=>(string)$r['item'],'qty'=>(float)$r['qty'],'amount'=>(float)$r['amount']];
            $cats[$c]['qty']    += (float)$r['qty'];
            $cats[$c]['amount'] += (float)$r['amount'];
        }

        $pq = $p->prepare(
            "SELECT COALESCE(pm.name,'(unknown)') method, COALESCE(SUM(pay.amount),0) amount
               FROM payments pay
               JOIN orders o ON o.id = pay.order_id
               LEFT JOIN payment_methods pm ON pm.id = pay.payment_method_id
              WHERE $where AND pay.status<>'CANCELLED'
              GROUP BY method ORDER BY amount DESC");
        $pq->execute($args);

        /* V162 — CASH SALES. Closing parchi par "Expected" sifar chhapta
           tha jab tak shift band na ho (expected_cash shift band karte
           waqt bharta hai), aur neeche "BALANCED 0" — jabke din bhar ki
           sale ho chuki hoti. Ab daraz ka asal hisaab parchi par banta
           hai: opening float + cash sales - cash kharcha. */
        /* V173 — ab yeh dono wahin se aate hain jahan se `shiftExpected()`
           leta hai. Pehle ek hi cheez do jagah ginni jati thi aur dono
           ka natija alag hota tha — parchi par "Expected" us hisaab se
           mail hi nahi khata tha jo usi parchi par upar likha hota. */
        $cashRef = RefundService::cashForShift($shiftId);   /* V226 */
        $cash = round(self::cashSales($p, $where, $args) - $cashRef, 2);
        $exp  = self::cashExpenses($p, $shiftId, $open, $close);

        return [
            'shift'    => acct_show($sh['shift_seq'] ?? null, (string)$sh['shift_no']),
            'counter'  => (string)($sh['counter_name'] ?? ''),
            'note'     => (string)($sh['close_note'] ?? ''),
            'expenses' => $exp,
            'cashier'  => (string)$sh['cashier'],
            'date'     => (string)$sh['business_date'],
            'opened'   => substr($open, 0, 16),
            'closed'   => $sh['closed_at'] ? substr((string)$sh['closed_at'], 0, 16) : '',
            'opening'  => (float)$sh['opening_cash'],
            'cash_sales' => $cash,
            'cash_refunds' => $cashRef,   /* V226 — already taken out of cash_sales */
            /* V173 — khuli shift par `expected_cash` column abhi khali
               hota hai (wo band karte waqt bharta hai). Pehle parchi
               khud dobara hisaab lagati thi — aur usi se do alag natije
               paida hote thay. Ab dono soorat mein number YAHIN banta
               hai: band shift ka mehfooz number, khuli shift ka wahi
               teen tukron wala hisaab. */
            'expected' => $sh['closed_at']
                            ? (float)$sh['expected_cash']
                            : round((float)$sh['opening_cash'] + $cash - $exp, 2),
            'counted'  => (float)$sh['actual_cash'],
            'variance' => (float)$sh['variance_amount'],
            'bills'    => (int)($tot['bills'] ?? 0),
            'subtotal' => (float)($tot['subtotal'] ?? 0),
            'discount' => (float)($tot['discount'] ?? 0),
            'service'  => (float)($tot['service'] ?? 0),
            'delivery' => (float)($tot['delivery'] ?? 0),   /* V171 */
            'tax'      => (float)($tot['tax'] ?? 0),
            'total'    => (float)($tot['total'] ?? 0),
            'categories' => array_values($cats),
            'payments' => $pq->fetchAll(PDO::FETCH_ASSOC),
            /* Sirf tracked items — poori inventory bhejna malik ke liye
               be-kaar shor hai. */
            'tracked' => (self::trackedBetween($open, $close)['rows'] ?? []),
        ];
    }

    /** Ek held bill ke items — POS use resume karne ke liye. */
    public static function holdBillItems(string $orderId): array
    {
        $p = DB::pdo();
        $q = $p->prepare(
            "SELECT o.id, o.bill_no, o.row_version, o.service_mode, o.tax_amount, o.discount_amount,
                    COALESCE(o.discount_pct,0) AS discount_pct, o.service_charge,
                    COALESCE(o.delivery_charge,0) AS delivery_charge,
                    COALESCE(dt.display_name,'') AS table_name,
                    COALESCE(c.id,'')   AS cust_id,
                    COALESCE(c.full_name,'') AS cust_name,
                    COALESCE(c.phone,'')     AS cust_phone
               FROM orders o
               LEFT JOIN dining_tables dt ON dt.id = o.table_id
               LEFT JOIN customers c      ON c.id = o.customer_id
              WHERE o.id=? AND o.site_id=? AND o.order_status='OPEN' LIMIT 1");
        $q->execute([$orderId, site_id()]);
        $o = $q->fetch(PDO::FETCH_ASSOC);
        if (!$o) throw new \RuntimeException('That bill is not open any more.');

        $iq = $p->prepare(
            "SELECT oi.id AS lid, oi.menu_item_id, oi.item_name_snapshot AS name, oi.qty,
                    oi.sent_qty, oi.unit_price, oi.kitchen_note AS note
               FROM order_items oi
              WHERE oi.order_id=? AND oi.status='ACTIVE'
              ORDER BY oi.created_at");
        $iq->execute([$orderId]);

        $mode = ucwords(strtolower(str_replace('_', ' ', (string)$o['service_mode'])));
        return [
            'order_id' => (string)$o['id'],
            'rev'      => (int)($o['row_version'] ?? 0),   /* V197 */
            'billNo'   => (string)$o['bill_no'],
            'mode'     => $mode,
            'table'    => (string)$o['table_name'],
            'cust'     => (string)($o['cust_id'] ?: 'walkin'),
            'custName' => (string)($o['cust_name'] ?: 'Walk-in Customer'),
            'custPhone'=> (string)$o['cust_phone'],
            /* V157 — DISCOUNT BHI WAPAS.
               Yeh teen qadar query mein PEHLE SE parhi ja rahi thin,
               magar is array mein kabhi daali hi nahi gayin — is liye
               bill unhold karte hi discount gayab ho jata tha aur poori
               keemat wapas aa jati thi. `pct` isi liye alag hai ke
               "10%" ko 10% hi rehna chahiye, flat raqam nahi. */
            'discount'    => (float)($o['discount_amount'] ?? 0),
            'discountPct' => (float)($o['discount_pct'] ?? 0),
            'service'     => (float)($o['service_charge'] ?? 0),
            /* V171 — delivery charge bhi wapas, warna hold kiya hua
               delivery bill kholte hi kiraya gayab ho jata — bilkul wohi
               ghalti jo upar discount ke saath hui thi. */
            'delivery'    => (float)($o['delivery_charge'] ?? 0),
            'items'    => array_map(fn($x) => [
                'id'       => (string)$x['menu_item_id'],
                'lid'      => (string)$x['lid'],   /* V196 — line ki apni id */
                'name'     => (string)$x['name'],
                'qty'      => (float)$x['qty'],
                'sentQty'  => (float)$x['sent_qty'],
                'price'    => (float)$x['unit_price'],
                'note'     => (string)($x['note'] ?? ''),
            ], $iq->fetchAll(PDO::FETCH_ASSOC)),
        ];
    }


    /**
     * POS ka "Hold Bills" - ASLI khule bills.
     *
     * V94 - POS yeh fehrist `ui_records` se parhta tha, jahan sirf wo
     * bills jate hain jo counter par KHUD hold kiye jayen. Tablet
     * `pos-hold` se ASLI `orders` table mein likhta hai. Do bilkul alag
     * jagahein - is liye tablet ka bheja hua order counter par kahin
     * nazar hi nahi aata tha: na Hold Bills mein, na kisi aur jagah.
     *
     * Ab dono ek hi jagah se: khule orders.
     */
    /* ============================================================
       V182 — HOLD BILLS SIRF USI ACCOUNT KE JO ABHI KHULA HAI.

       MALIK NE PAKRA: Hold Bills mein 22 OCTOBER ka bill baitha tha,
       aur doosre cashier (Mueed Abbasi) ke account ka bill bhi, jabke
       counter par Mubeen ka account khula tha.

       WAJAH: yahan shart sirf itni thi —
           WHERE site_id=? AND order_status='OPEN'
       Na account ki shart, na tareekh ki. Yani site ka HAR khula bill,
       HAMESHA ke liye.

       YEH SIRF BADSOORTI NAHI THI. Aisa purana bill koi bhi RESUME kar
       ke apne account mein band kar sakta tha — aur `touchOrder()` us
       par NAYA `shift_id` likh deta hai. Nateeja: 22 October ka bill
       aaj ke account ki sale ban jata, aur doosre cashier ka bill is
       cashier ke khaate mein chala jata. Bilkul wohi "sale mix" jis se
       bachna sab se ahem hai.

       AB: wohi usool jo Duplicate Bill ki fehrist par pehle se laga
       hua hai — is waqt KHULE account ke bill, aur wo bina-account
       wale bill jo yeh account khulne ke BAAD bane (tablet/QR ka
       order, jin par `shift_id` likha hi nahi jata).

       TAREEKH KI KOI SHART JAAN BOOJH KAR NAHI: ek till subah 11 baje
       khul kar agli raat 2 baje band hota hai. Us ka raat 12 ke baad
       ka hold bhi USI account ka hai.

       ACCOUNT KHULA HI NA HO -> khali fehrist. POS waise bhi bina
       account ke bill banane nahi deta.

       JO PURANE KHULE BILL REH GAYE HON wo gum nahi hote: malik unhein
       Operations > Orders Management par dekh sakta hai aur wahin se
       manager password ke saath Void kar sakta hai. Us screen ko haath
       nahi lagaya gaya.
       ============================================================ */
    public static function holdBills(): array
    {
        [$w, $a] = Scope::orderWhere('o');
        try {
            /* Is waqt is user ka apna khula account */
            $cs = DB::pdo()->prepare(
                "SELECT id, opened_at FROM cashier_shifts
                  WHERE site_id=? AND cashier_user_id=? AND status='OPEN'
                    AND deleted_at IS NULL
                  ORDER BY opened_at DESC LIMIT 1");
            $cs->execute([site_id(), Scope::userId()]);
            $sh = $cs->fetch(PDO::FETCH_ASSOC);
            if (!$sh) return [];          /* account khula hi nahi */
            /* V200 — is cashier ke PICHLE (band) account ka khula bill bhi.
               Account band hone se pehle ab khule bill rok diye jate hain,
               magar jo pehle se is tarah reh gaye — woh yahan nazar aayein,
               gum na hon. Doosre cashier ke bill nahi (Scope ki shart). */
            $shiftW = "(o.shift_id = ? OR (o.shift_id IS NULL
                        AND COALESCE(o.opened_at,o.created_at) >= ?)
                        OR (o.created_by_user_id = ? AND o.shift_id IN
                            (SELECT cs2.id FROM cashier_shifts cs2
                              WHERE cs2.site_id = o.site_id AND cs2.status = 'CLOSED')))";
            $shiftA = [$sh['id'], $sh['opened_at'], Scope::userId()];
        } catch (\Throwable $e) { return []; }
        try {
            $q = DB::pdo()->prepare(
                "SELECT o.id, o.bill_no, o.service_mode, o.shift_id,
                        COALESCE(dt.display_name,'') AS table_name,
                        COALESCE(o.grand_total,0) AS total,
                        COALESCE(c.full_name,'') AS customer,
                        /* V157 — naam se nahi, ID se milaate hain. Do
                           customers ka naam ek jaisa ho sakta hai; POS
                           ko table/customer se bill dhoondna hai, aur
                           wahan ghalti ka matlab doosre ka bill khulna
                           hai. */
                        COALESCE(c.id,'') AS cust_id,
                        COALESCE(u.full_name,'') AS taken_by,
                        COALESCE(o.opened_at, o.created_at) AS opened_at,
                        (SELECT COUNT(*) FROM order_items oi
                          WHERE oi.order_id = o.id AND oi.status = 'ACTIVE') AS line_count,
                        (SELECT COALESCE(SUM(oi.sent_qty),0) FROM order_items oi
                          WHERE oi.order_id = o.id) AS sent_qty
                   FROM orders o
                   LEFT JOIN dining_tables dt ON dt.id = o.table_id
                   LEFT JOIN customers c      ON c.id = o.customer_id
                   LEFT JOIN users u          ON u.id = o.created_by_user_id
                  WHERE o.site_id = ? AND o.order_status = 'OPEN'
                    AND $shiftW
                    AND $w
                  /* ============================================================
                     V182 — TARTEEB: PEHLE DIN, PHIR BILL NUMBER.

                     Pehle yahan waqt ke hisaab se ULTI tarteeb thi (naya
                     bill sab se oopar). Malik ne kaha number tarteeb se
                     aane chahiyen — Duplicate Bill par V177 mein yeh ho
                     chuka tha, Hold Bills reh gayi thi.

                     Pehle TAREEKH, phir number: bill number har raat 1 se
                     dobara shuru hota hai, aur ek till raat 12 ke paar
                     chalta hai. Sirf number par tarteeb lagate to agle
                     din ka 'ek' pehle din ke 'ek' ke sath ja chipakta.
                     ============================================================ */
                  ORDER BY o.business_date,
                           /* SIRF aakhri '-' ke baad wale hindsay. `L206-0009`
                              par poore number ke hindsay ginte to 2060009
                              ban jata aur bill sab se aakhir mein chala jata. */
                           CAST(NULLIF(REGEXP_REPLACE(
                                SUBSTRING_INDEX(o.bill_no,'-',-1),'[^0-9]',''),'') AS UNSIGNED),
                           o.bill_no
                  LIMIT 100");
            $q->execute(array_merge([site_id()], $shiftA, $a));
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) { return []; }

        return array_map(function ($r) use ($sh) {
            $mode = str_replace('_', ' ', (string)$r['service_mode']);
            return [
                'prev'     => (!empty($r['shift_id']) && $r['shift_id'] !== $sh['id']) ? 1 : 0,   /* V200 */
                'id'       => (string)$r['id'],
                'billNo'   => (string)$r['bill_no'],
                'mode'     => ucwords(strtolower($mode)),
                'table'    => (string)$r['table_name'],
                'customer' => (string)$r['customer'],
                'custId'   => (string)($r['cust_id'] ?? ''),
                'by'       => (string)$r['taken_by'],
                'total'    => (float)$r['total'],
                'lines'    => (int)$r['line_count'],
                /* Kitchen ko ja chuka hai ya nahi - cashier ke liye yeh
                   sab se ahem cheez hai. */
                'sent'     => (float)$r['sent_qty'] > 0,
                'at'       => substr((string)$r['opened_at'], 0, 16),
            ];
        }, $rows);
    }


    /**
     * Closing history — purani closing reports dobara chhapne ke liye.
     *
     * Cashier sirf APNI dekh sakta hai; manager sab. Yeh filter server
     * par lagta hai (Scope), UI par nahi — warna cashier request badal
     * kar doosre ki report nikal leta.
     */
    public static function closingHistory(array $f = []): array
    {
        [$w, $a] = Scope::shiftWhere('cs', $f['user'] ?? null);

        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($f['from'] ?? ''))
              ? (string)$f['from'] : date('Y-m-d', strtotime('-30 day'));
        $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($f['to'] ?? ''))
              ? (string)$f['to'] : date('Y-m-d');

        $sql = "SELECT cs.id, cs.shift_no, cs.shift_seq, cs.closing_ref, cs.business_date,
                       cs.opened_at, cs.closed_at, cs.counter_name,
                       cs.opening_cash, cs.expected_cash, cs.actual_cash, cs.variance_amount,
                       cs.invoice_count, cs.gross_sales, cs.discount_total,
                       cs.cash_sales, cs.card_sales,
                       COALESCE(u.full_name,'-') AS cashier,
                       CASE WHEN cs.snapshot_json IS NULL THEN 0 ELSE 1 END AS has_snapshot,
                       /* V204 — account band hone ke BAAD void hue bill: closing
                          slip wahi rehti hai, magar yahan farq saaf nazar aaye. */
                       /* V206 — payments ke shift index se (pehle har account par
                          poori orders table: 2 saal ke data par 4 second). */
                       (SELECT COALESCE(SUM(o.grand_total),0) FROM payments pp JOIN orders o ON o.id=pp.order_id
                         WHERE pp.shift_id=cs.id AND o.order_status='VOID' AND o.updated_at > cs.closed_at) AS void_after
                  FROM cashier_shifts cs
                  LEFT JOIN users u ON u.id = cs.cashier_user_id
                 WHERE cs.site_id = ? AND cs.status='CLOSED' AND cs.deleted_at IS NULL
                   AND cs.business_date BETWEEN ? AND ?
                   AND $w
                 ORDER BY cs.closed_at DESC LIMIT 300";
        $args = array_merge([site_id(), $from, $to], $a);

        try {
            $q = DB::pdo()->prepare($sql);
            $q->execute($args);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Could not load closing history: '.substr($e->getMessage(), 0, 140));
        }

        return ['from' => $from, 'to' => $to,
                'can_see_all' => Scope::isManagement(),
                'rows' => array_map(fn($x) => [
                    'id'       => $x['id'],
                    'ref'      => (string)($x['closing_ref'] ?: acct_show($x['shift_seq'] ?? null, (string)$x['shift_no'])),
                    'shift'    => acct_show($x['shift_seq'] ?? null, (string)$x['shift_no']),
                    'date'     => (string)$x['business_date'],
                    'counter'  => (string)($x['counter_name'] ?? ''),
                    'cashier'  => (string)$x['cashier'],
                    'opened'   => substr((string)$x['opened_at'], 0, 16),
                    'closed'   => substr((string)$x['closed_at'], 0, 16),
                    'invoices' => (int)$x['invoice_count'],
                    'sales'    => (float)$x['gross_sales'],
                    'cash'     => (float)$x['cash_sales'],
                    'card'     => (float)$x['card_sales'],
                    'expected' => (float)$x['expected_cash'],
                    'counted'  => (float)$x['actual_cash'],
                    'variance' => (float)$x['variance_amount'],
                    'saved'    => (int)$x['has_snapshot'] === 1,
                    'void_after' => (float)($x['void_after'] ?? 0),   /* V204 */
                ], $rows)];
    }

    /* ==================== RUNNING ORDERS ==================== */

    public static function runningOrders(): array
    {
        /* Cashier ko sirf apne khule bill. */
        [$scopeW, $scopeA] = Scope::orderWhere('o');
        $q = DB::pdo()->prepare(
            "SELECT o.id, o.bill_no, o.service_mode, o.order_status, o.payment_status,
                    o.grand_total, o.opened_at, o.created_at,
                    COALESCE(dt.display_name,'') AS table_name,
                    COALESCE(c.full_name,'') AS customer,
                    COALESCE(u.full_name,'') AS taken_by,
                    (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id=o.id) AS lines_count,
                    TIMESTAMPDIFF(MINUTE, COALESCE(o.opened_at,o.created_at), NOW()) AS mins
               FROM orders o
               LEFT JOIN dining_tables dt ON dt.id = o.table_id
               LEFT JOIN customers c      ON c.id = o.customer_id
               LEFT JOIN users u          ON u.id = o.created_by_user_id
              WHERE o.site_id = ? AND o.order_status = 'OPEN' AND $scopeW
              ORDER BY COALESCE(o.opened_at,o.created_at) ASC");
        $q->execute(array_merge([site_id()], $scopeA));
        $modes = ['DINE_IN'=>'Dine In','TAKEAWAY'=>'Takeaway','TAKE_AWAY'=>'Takeaway',
                  'DELIVERY'=>'Delivery','QR'=>'QR Order'];
        return array_map(fn($x) => [
            'id'       => $x['id'],
            'bill'     => (string)$x['bill_no'],
            'mode'     => $modes[strtoupper((string)$x['service_mode'])] ?? (string)$x['service_mode'],
            'table'    => (string)$x['table_name'],
            'customer' => (string)$x['customer'],
            'waiter'   => (string)$x['taken_by'],
            'items'    => (int)$x['lines_count'],
            'amount'   => (float)$x['grand_total'],
            'open_min' => (int)$x['mins'],
            'payment'  => (string)$x['payment_status'],
        ], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /* ==================== STOCK TRANSFER ====================
       Pehle yeh page `ui_records` mein likhta tha — transfer karein to
       stock HILTA HI NAHI tha. Ab asli movement dono taraf. */

    public static function transferList(int $limit = 60): array
    {
        $q = DB::pdo()->prepare(
            "SELECT st.id, st.transfer_no, st.transfer_date, st.status, st.notes,
                    COALESCE(f.name,'-') AS from_site, COALESCE(t.name,'-') AS to_site,
                    COALESCE(u.full_name,'-') AS requested_by,
                    (SELECT COUNT(*) FROM stock_transfer_items i WHERE i.transfer_id = st.id) AS lines_count
               FROM stock_transfers st
               LEFT JOIN sites f ON f.id = st.from_site_id
               LEFT JOIN sites t ON t.id = st.to_site_id
               LEFT JOIN users u ON u.id = st.requested_by_user_id
              WHERE st.tenant_id = ? AND st.deleted_at IS NULL
              ORDER BY st.transfer_date DESC, st.created_at DESC LIMIT $limit");
        $q->execute([tenant_id()]);
        return array_map(fn($x) => [
            'id'    => $x['id'],
            'ref'   => (string)$x['transfer_no'],
            'date'  => substr((string)$x['transfer_date'], 0, 10),
            'from'  => (string)$x['from_site'],
            'to'    => (string)$x['to_site'],
            'lines' => (int)$x['lines_count'],
            'by'    => (string)$x['requested_by'],
            'status'=> ucfirst(strtolower((string)$x['status'])),
        ], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Transfer banayein aur stock foran hilao (single-step). */
    public static function transferCreate(string $toSiteId, array $lines, string $notes = ''): array
    {
        if ($toSiteId === '' || $toSiteId === site_id()) {
            throw new \RuntimeException('Choose a different branch to transfer to.');
        }
        $clean = [];
        foreach ($lines as $l) {
            $qty = (float)($l['qty'] ?? 0);
            $item = (string)($l['item_id'] ?? '');
            if ($item === '' || $qty <= 0) continue;
            $clean[] = ['item_id' => $item, 'qty' => $qty];
        }
        if (!$clean) throw new \RuntimeException('Add at least one item with a quantity.');

        return DB::tx(function (PDO $p) use ($toSiteId, $clean, $notes) {
            $id = uuid();
            $no = 'TR-' . date('ymd-His');
            $p->prepare("INSERT INTO stock_transfers(id,tenant_id,from_site_id,to_site_id,transfer_no,
                            transfer_date,status,requested_by_user_id,dispatched_at,received_at,notes)
                         VALUES(?,?,?,?,?,CURDATE(),'RECEIVED',?,NOW(6),NOW(6),?)")
              ->execute([$id, tenant_id(), site_id(), $toSiteId, $no,
                         Auth::user()['id'] ?? null, $notes !== '' ? $notes : null]);

            $out = []; $in = [];
            foreach ($clean as $l) {
                try {
                    $p->prepare("INSERT INTO stock_transfer_items(id,transfer_id,inventory_item_id,
                                    requested_qty,dispatched_qty,received_qty)
                                 VALUES(?,?,?,?,?,?)")
                      ->execute([uuid(), $id, $l['item_id'], $l['qty'], $l['qty'], $l['qty']]);
                } catch (\Throwable $e) { /* items table optional */ }
                $out[] = (object)['item_id'=>$l['item_id'],'location_id'=>null,'qty'=>-$l['qty'],'unit_cost'=>0,'source_order_item_id'=>null];
                $in[]  = (object)['item_id'=>$l['item_id'],'location_id'=>null,'qty'=> $l['qty'],'unit_cost'=>0,'source_order_item_id'=>null];
            }
            /* Stock DONO taraf hilta hai — yehi wo cheez thi jo pehle
               bilkul nahi hoti thi. */
            InventoryService::postMovement($p,'TRANSFER_OUT','STOCK_TRANSFER',$id,$no,$out,Auth::user()['id']??null);
            InventoryService::postMovement($p,'TRANSFER_IN','STOCK_TRANSFER',$id,$no,$in, Auth::user()['id']??null);

            return ['id'=>$id,'ref'=>$no,'message'=>'Transfer '.$no.' completed - stock moved for '.count($clean).' item(s).'];
        });
    }

    /* ==================== PHYSICAL STOCK COUNT ==================== */

    public static function countList(int $limit = 40): array
    {
        $q = DB::pdo()->prepare(
            "SELECT cs.id, cs.count_no, cs.started_at, cs.completed_at, cs.status,
                    COALESCE(sl.name,'-') AS location,
                    COALESCE(u.full_name,'-') AS started_by,
                    (SELECT COUNT(*) FROM stock_count_items i WHERE i.count_session_id = cs.id) AS lines_count
               FROM stock_count_sessions cs
               LEFT JOIN stock_locations sl ON sl.id = cs.stock_location_id
               LEFT JOIN users u ON u.id = cs.started_by_user_id
              WHERE cs.site_id = ? AND cs.deleted_at IS NULL
              ORDER BY cs.started_at DESC LIMIT $limit");
        $q->execute([site_id()]);
        return array_map(fn($x) => [
            'id'      => $x['id'],
            'ref'     => (string)$x['count_no'],
            'location'=> (string)$x['location'],
            'started' => substr((string)$x['started_at'], 0, 16),
            'done'    => $x['completed_at'] ? substr((string)$x['completed_at'], 0, 16) : '',
            'lines'   => (int)$x['lines_count'],
            'by'      => (string)$x['started_by'],
            'status'  => ucfirst(strtolower((string)$x['status'])),
        ], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** System qty vs counted qty ka farq — aur us farq ka asli adjustment. */
    public static function countPost(string $locationId, array $lines, string $note = ''): array
    {
        $clean = [];
        foreach ($lines as $l) {
            $item = (string)($l['item_id'] ?? '');
            if ($item === '') continue;
            $clean[] = ['item_id' => $item, 'counted' => (float)($l['counted'] ?? 0)];
        }
        if (!$clean) throw new \RuntimeException('Enter counted quantities first.');

        return DB::tx(function (PDO $p) use ($locationId, $clean, $note) {
            $id = uuid(); $no = 'SC-' . date('ymd-His');
            $p->prepare("INSERT INTO stock_count_sessions(id,tenant_id,site_id,count_no,stock_location_id,
                            started_at,completed_at,status,started_by_user_id)
                         VALUES(?,?,?,?,?,NOW(6),NOW(6),'COMPLETED',?)")
              ->execute([$id, tenant_id(), site_id(), $no, $locationId ?: null, Auth::user()['id'] ?? null]);

            $moves = []; $diffs = 0;
            foreach ($clean as $l) {
                $bq = $p->prepare("SELECT COALESCE(SUM(qty_on_hand),0) FROM stock_balances
                                    WHERE inventory_item_id=? AND site_id=?"
                                 . ($locationId ? " AND stock_location_id=?" : ""));
                $bq->execute($locationId ? [$l['item_id'], site_id(), $locationId] : [$l['item_id'], site_id()]);
                $system = (float)$bq->fetchColumn();
                $diff   = round($l['counted'] - $system, 3);
                try {
                    $p->prepare("INSERT INTO stock_count_items(id,count_session_id,inventory_item_id,
                                    system_qty,physical_qty,variance_qty)
                                 VALUES(?,?,?,?,?,?)")
                      ->execute([uuid(), $id, $l['item_id'], $system, $l['counted'], $diff]);
                } catch (\Throwable $e) {}
                if (abs($diff) > 0.0001) {
                    $diffs++;
                    $moves[] = (object)['item_id'=>$l['item_id'],'location_id'=>$locationId ?: null,
                                        'qty'=>$diff,'unit_cost'=>0,'source_order_item_id'=>null];
                }
            }
            if ($moves) {
                InventoryService::postMovement($p,'COUNT_ADJUST','STOCK_COUNT',$id,$no,$moves,Auth::user()['id']??null);
            }
            return ['id'=>$id,'ref'=>$no,'checked'=>count($clean),'adjusted'=>$diffs,
                    'message'=>'Count '.$no.' posted - '.count($clean).' item(s) checked, '
                              .$diffs.' adjusted to match the shelf.'];
        });
    }

    /* ==================== ACCOUNTING / CASH ==================== */

    public static function cashBook(string $from = '', string $to = ''): array
    {
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : date('Y-m-01');
        $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)   ? $to   : date('Y-m-d');

        $q = DB::pdo()->prepare(
            "SELECT d, SUM(cash_in) cash_in, SUM(card_in) card_in, SUM(cash_out) cash_out FROM (
                SELECT DATE(p.paid_at) d,
                       SUM(CASE WHEN pm.method_type='CASH' THEN p.amount ELSE 0 END) cash_in,
                       SUM(CASE WHEN pm.method_type<>'CASH' THEN p.amount ELSE 0 END) card_in,
                       0 cash_out
                  FROM payments p
                  JOIN orders o ON o.id = p.order_id
                  LEFT JOIN payment_methods pm ON pm.id = p.payment_method_id
                 WHERE o.site_id=? AND p.status<>'CANCELLED' AND o.order_status<>'VOID'
                   AND DATE(p.paid_at) BETWEEN ? AND ?
                 GROUP BY d
                UNION ALL
                SELECT DATE(e.expense_date) d, 0, 0, SUM(e.amount)
                  FROM expenses e
                 WHERE e.site_id=? AND e.status<>'REJECTED' AND e.deleted_at IS NULL
                   AND DATE(e.expense_date) BETWEEN ? AND ?
                 GROUP BY d
             ) x GROUP BY d ORDER BY d DESC");
        $q->execute([site_id(), $from, $to, site_id(), $from, $to]);

        $rows = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'date'     => (string)$r['d'],
                'cash_in'  => (float)$r['cash_in'],
                'card_in'  => (float)$r['card_in'],
                'cash_out' => (float)$r['cash_out'],
                'net'      => round((float)$r['cash_in'] + (float)$r['card_in'] - (float)$r['cash_out'], 2),
            ];
        }
        return ['from' => $from, 'to' => $to, 'rows' => $rows];
    }

    /* ==================== ONLINE ORDERS ==================== */

    public static function onlineOrders(): array
    {
        $q = DB::pdo()->prepare(
            "SELECT o.id, o.bill_no, o.order_source, o.service_mode, o.order_status,
                    o.grand_total, o.created_at,
                    COALESCE(c.full_name,'Walk-in') AS customer, COALESCE(c.phone,'') AS phone,
                    COALESCE(dl.delivery_status,'') AS delivery_status,
                    COALESCE(rd.name,'') AS rider
               FROM orders o
               LEFT JOIN customers c        ON c.id = o.customer_id
               LEFT JOIN delivery_orders dl ON dl.order_id = o.id
               LEFT JOIN riders rd          ON rd.id = dl.rider_id
              WHERE o.site_id = ?
                AND (o.order_source <> 'POS' OR o.service_mode IN ('DELIVERY','QR'))
                AND DATE(o.created_at) >= DATE_SUB(CURDATE(), INTERVAL 3 DAY)
              ORDER BY o.created_at DESC LIMIT 200");
        $q->execute([site_id()]);
        return array_map(fn($x) => [
            'id'       => $x['id'],
            'bill'     => (string)$x['bill_no'],
            'source'   => (string)$x['order_source'],
            'mode'     => (string)$x['service_mode'],
            'customer' => (string)$x['customer'],
            'phone'    => (string)$x['phone'],
            'amount'   => (float)$x['grand_total'],
            'status'   => (string)$x['order_status'],
            'delivery' => (string)$x['delivery_status'],
            'rider'    => (string)$x['rider'],
            'at'       => substr((string)$x['created_at'], 0, 16),
        ], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /* ==================== NOTIFICATIONS ==================== */

    public static function notifications(int $limit = 200): array
    {
        $q = DB::pdo()->prepare(
            "SELECT id, channel, recipient, template_key, status, attempts,
                    available_at, sent_at, last_error
               FROM notification_queue
              WHERE tenant_id=? AND site_id=?
              ORDER BY COALESCE(sent_at, available_at) DESC LIMIT $limit");
        $q->execute([tenant_id(), site_id()]);
        return array_map(fn($x) => [
            'id'        => $x['id'],
            'channel'   => strtoupper((string)$x['channel']),
            'to'        => (string)$x['recipient'],
            'template'  => (string)$x['template_key'],
            'status'    => ucfirst(strtolower((string)$x['status'])),
            'attempts'  => (int)$x['attempts'],
            'when'      => substr((string)($x['sent_at'] ?: $x['available_at']), 0, 16),
            'error'     => (string)($x['last_error'] ?? ''),
        ], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /* ==================== TRACKED INVENTORY ====================
       Malik har item ka hisab nahi chahta — sirf un chand cheezon ka
       jo qeemti hain ya jinki chori ka andesha hai. Sirf wahi items
       jinpar `is_tracked` on hai. */

    /**
     * Ek arse ka tracked hisab: opening / added / sold / returned /
     * adjusted / remaining.
     */
    public static function trackedInventory(string $from = '', string $to = ''): array
    {
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : date('Y-m-d');
        $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)   ? $to   : date('Y-m-d');
        return self::trackedBetween($from . ' 00:00:00', $to . ' 23:59:59')
             + ['from' => $from, 'to' => $to];
    }

    /**
     * @param string $start  waqt se (shift ke liye opened_at)
     * @param string $end    waqt tak (shift ke liye closed_at)
     */
    public static function trackedBetween(string $start, string $end): array
    {
        try {
            $q = DB::pdo()->prepare(
                "SELECT ii.id, ii.name, ii.sku,
                        COALESCE(u.code,'') AS unit,
                        /* ab kitna para hai */
                        COALESCE((SELECT SUM(sb.qty_on_hand) FROM stock_balances sb
                                   WHERE sb.inventory_item_id = ii.id AND sb.site_id = ?),0) AS on_hand,
                        /* arse ke andar aaya */
                        COALESCE((SELECT SUM(stl.qty_change) FROM stock_transaction_lines stl
                                   JOIN stock_transactions st ON st.id = stl.stock_transaction_id
                                  WHERE stl.inventory_item_id = ii.id AND st.site_id = ?
                                    AND st.posted_at BETWEEN ? AND ?
                                    AND stl.qty_change > 0),0) AS added,
                        /* arse ke andar gaya (bik gaya / nikla) */
                        COALESCE((SELECT -SUM(stl.qty_change) FROM stock_transaction_lines stl
                                   JOIN stock_transactions st ON st.id = stl.stock_transaction_id
                                  WHERE stl.inventory_item_id = ii.id AND st.site_id = ?
                                    AND st.posted_at BETWEEN ? AND ?
                                    AND stl.qty_change < 0
                                    AND st.reference_type = 'ORDER'),0) AS sold,
                        /* wapas aaya (void / refund) */
                        COALESCE((SELECT SUM(stl.qty_change) FROM stock_transaction_lines stl
                                   JOIN stock_transactions st ON st.id = stl.stock_transaction_id
                                  WHERE stl.inventory_item_id = ii.id AND st.site_id = ?
                                    AND st.posted_at BETWEEN ? AND ?
                                    AND st.transaction_type IN ('VOID_RETURN','REVERSAL')),0) AS returned,
                        /* wastage / count / transfer */
                        COALESCE((SELECT SUM(stl.qty_change) FROM stock_transaction_lines stl
                                   JOIN stock_transactions st ON st.id = stl.stock_transaction_id
                                  WHERE stl.inventory_item_id = ii.id AND st.site_id = ?
                                    AND st.posted_at BETWEEN ? AND ?
                                    AND st.reference_type IN ('STOCK_ADJUSTMENT','STOCK_COUNT','STOCK_TRANSFER')),0) AS adjusted
                   FROM inventory_items ii
                   LEFT JOIN units u ON u.id = ii.stock_unit_id
                  WHERE ii.site_id = ? AND ii.is_tracked = 1
                    AND ii.deleted_at IS NULL AND ii.is_active = 1
                  ORDER BY ii.name");
            $q->execute([site_id(),
                         site_id(), $start, $end,
                         site_id(), $start, $end,
                         site_id(), $start, $end,
                         site_id(), $start, $end,
                         site_id()]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return ['rows' => [], 'error' => substr($e->getMessage(), 0, 160)];
        }

        $out = [];
        foreach ($rows as $r) {
            $remaining = (float)$r['on_hand'];
            /* Opening = ab jo para hai, minus jo is arse mein aaya,
               plus jo gaya. Yani peeche ki taraf hisab — kyunke stock
               ka "opening" kahin mehfooz nahi hota. */
            $opening = $remaining - (float)$r['added'] + (float)$r['sold']
                     - (float)$r['returned'] - (float)$r['adjusted'];
            $out[] = [
                'id'        => $r['id'],
                'code'      => (string)($r['sku'] ?? ''),
                'name'      => (string)$r['name'],
                'unit'      => (string)$r['unit'],
                'opening'   => round($opening, 3),
                'added'     => round((float)$r['added'], 3),
                'sold'      => round((float)$r['sold'], 3),
                'returned'  => round((float)$r['returned'], 3),
                'adjusted'  => round((float)$r['adjusted'], 3),
                'remaining' => round($remaining, 3),
            ];
        }
        return ['rows' => $out];
    }

    /* ==================== TABLET: HOLD BILLS ====================
       Har dine-in table, us par khula bill, aur us bill ka abhi ka total.
       Order taker ko yehi chahiye: "kis table par kitna ban gaya" —
       taake customer ke poochne par foran bata sake. */

    public static function tabletTables(): array
    {
        $q = DB::pdo()->prepare(
            "SELECT dt.id, dt.display_name AS name, dt.seats,
                    COALESCE(f.name,'Main Floor') AS floor,
                    o.id AS order_id, o.bill_no, o.subtotal, o.grand_total,
                    TIMESTAMPDIFF(MINUTE, COALESCE(o.opened_at,o.created_at), NOW()) AS mins,
                    (SELECT COUNT(*)  FROM order_items oi WHERE oi.order_id=o.id AND oi.status='ACTIVE') AS lines_count,
                    (SELECT COALESCE(SUM(oi.qty*oi.unit_price),0) FROM order_items oi
                      WHERE oi.order_id=o.id AND oi.status='ACTIVE') AS running,
                    (SELECT COALESCE(SUM(GREATEST(oi.qty-oi.sent_qty,0)),0) FROM order_items oi
                      WHERE oi.order_id=o.id AND oi.status='ACTIVE') AS unsent,
                    /* Kitchen se taiyar — KDS ne jin lines ko READY kaha.
                       Tablet par yeh peela rang banta hai: waiter ko sab se
                       pehle yahi table nazar aani chahiye, kyunke khana
                       bana hua mez par janey ka intezar kar raha hai. */
                    (SELECT COUNT(*) FROM kitchen_tickets kt
                      WHERE kt.order_id=o.id AND kt.ticket_status='READY') AS ready_lines,
                    /* Bill chhap chuka magar payment baqi.

                       Restaurant orders ke liye bill-print ka koi apna
                       record nahi hai — sirf `printer_jobs` mein nishan
                       milta hai. Ideal nahi, magar maujood hai; is se
                       behtar yehi ke jhooti halat dikhane ke bajaye asal
                       nishan par bharosa karein. */
                    (SELECT COUNT(*) FROM printer_jobs pj
                      WHERE pj.reference_id=o.id AND pj.job_type='BILL') AS printed
               FROM dining_tables dt
               LEFT JOIN floors f ON f.id = dt.floor_id
               LEFT JOIN orders o ON o.table_id = dt.id AND o.order_status='OPEN'
              WHERE dt.tenant_id=? AND dt.site_id=? AND dt.deleted_at IS NULL AND dt.is_active=1
              ORDER BY f.sort_order, dt.display_name");
        $q->execute([tenant_id(), site_id()]);

        return array_map(fn($x) => [
            'id'       => $x['id'],
            'name'     => (string)$x['name'],
            'floor'    => (string)$x['floor'],
            'seats'    => (int)$x['seats'],
            'order_id' => (string)($x['order_id'] ?? ''),
            'bill'     => (string)($x['bill_no'] ?? ''),
            'items'    => (int)$x['lines_count'],
            'running'  => (float)$x['running'],
            'unsent'   => (float)$x['unsent'],
            'mins'     => (int)($x['mins'] ?? 0),
            'busy'     => !empty($x['order_id']),
            'ready'    => (int)($x['ready_lines'] ?? 0) > 0,
            'billed'   => (int)($x['printed'] ?? 0) > 0,
        ], $q->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Ek khule bill ki poori tafseel — tablet par table kholne par. */
    public static function tabletOrder(string $tableId): array
    {
        $p = DB::pdo();
        $q = $p->prepare("SELECT id, bill_no, row_version FROM orders
                           WHERE site_id=? AND table_id=? AND order_status='OPEN'
                           ORDER BY created_at DESC LIMIT 1");
        $q->execute([site_id(), $tableId]);
        $o = $q->fetch(PDO::FETCH_ASSOC);
        if (!$o) return ['order_id' => '', 'bill' => '', 'rev' => '', 'items' => []];

        $iq = $p->prepare(
            "SELECT oi.id, oi.menu_item_id, oi.item_name_snapshot AS name,
                    oi.qty, oi.sent_qty, oi.unit_price, oi.kitchen_note AS note
               FROM order_items oi
              WHERE oi.order_id=? AND oi.status='ACTIVE'
              ORDER BY oi.created_at");
        $iq->execute([$o['id']]);
        /* V200 — `rev`: tablet bhi wahi version bhejta hai jo us ne dekha.
           Beech mein counter / QR ne bill badla ho to tablet ka save rukta
           hai (warna tablet ki purani qty QR ke items mita deti). */
        return ['order_id' => $o['id'], 'bill' => (string)$o['bill_no'], 'rev' => (int)$o['row_version'],
                'items' => array_map(fn($x) => [
                    'id'    => $x['id'],
                    'menu_id' => (string)$x['menu_item_id'],
                    'name'  => (string)$x['name'],
                    'qty'   => (float)$x['qty'],
                    'sent'  => (float)$x['sent_qty'],
                    'price' => (float)$x['unit_price'],
                    'note'  => (string)($x['note'] ?? ''),
                ], $iq->fetchAll(PDO::FETCH_ASSOC))];
    }

    /* ==================== VOID / REFUND ==================== */

    /** Void ho chuke bills + wo bills jo abhi void kiye ja sakte hain. */
    public static function voidLog(string $from = '', string $to = '', string $find = ''): array
    {
        [$scopeW, $scopeA] = Scope::orderWhere('o');
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : date('Y-m-d', strtotime('-7 day'));
        $to   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)   ? $to   : date('Y-m-d');
        /* V226 — "Find bill no." searches every date. "7" finds L1-0007 too. */
        $find = trim($find);
        $findW = ''; $findA = [];
        if ($find !== '') {
            $findW = " AND (o.bill_no = ? OR o.bill_no LIKE ?)";
            $num = preg_replace('/\D/', '', $find);
            $findA = [$find, '%' . str_pad($num !== '' ? $num : $find, 4, '0', STR_PAD_LEFT)];
            $from = '2000-01-01'; $to = '2999-12-31';
        }
        $refSql = "0";
        try { RefundService::ensureSchema();
              $refSql = "(SELECT COALESCE(SUM(r.total),0) FROM order_refunds r WHERE r.order_id=o.id AND r.status='DONE' AND r.deleted_at IS NULL)"; }
        catch (\Throwable $e) {}

        $q = DB::pdo()->prepare(
            "SELECT o.id, o.bill_no, o.order_status, o.grand_total,
                    DATE(COALESCE(o.closed_at,o.created_at)) AS d,
                    COALESCE(u.full_name,'-') AS cashier,
                    COALESCE((SELECT dl.reason FROM deletion_log dl
                               WHERE dl.row_id = o.id AND dl.action='VOID'
                               ORDER BY dl.created_at DESC LIMIT 1),'') AS reason,
                    COALESCE((SELECT dl.actor_name FROM deletion_log dl
                               WHERE dl.row_id = o.id AND dl.action='VOID'
                               ORDER BY dl.created_at DESC LIMIT 1),'') AS voided_by,
                    $refSql AS refunded
               FROM orders o
               LEFT JOIN users u ON u.id = o.created_by_user_id
              WHERE o.site_id = ?
                AND DATE(COALESCE(o.closed_at,o.created_at)) BETWEEN ? AND ?
                AND o.order_status IN ('VOID','CLOSED','PAID')
                AND $scopeW $findW
              ORDER BY d DESC, o.bill_no DESC LIMIT 300");
        $q->execute(array_merge([site_id(), $from, $to], $scopeA, $findA));

        return array_map(fn($x) => [
            'id'        => $x['id'],
            'date'      => (string)$x['d'],
            'bill'      => (string)$x['bill_no'],
            'cashier'   => (string)$x['cashier'],
            'amount'    => (float)$x['grand_total'],
            'refunded'  => round((float)$x['refunded'], 2),
            'status'    => strtoupper((string)$x['order_status']) === 'VOID' ? 'Voided'
                         : ((float)$x['refunded'] <= 0 ? 'Closed'
                         : ((float)$x['refunded'] >= (float)$x['grand_total'] - 0.5 ? 'Refunded' : 'Part refunded')),
            'reason'    => (string)$x['reason'],
            'voided_by' => (string)$x['voided_by'],
        ], $q->fetchAll(PDO::FETCH_ASSOC));
    }
}

// build: V226 build 2026-12-09
