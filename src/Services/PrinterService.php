<?php
namespace Aio\Services;

use Aio\DB;
use PDO;

/**
 * PrinterService — printer waqai chal raha hai ya nahi.
 *
 * Pehle Printers page par ek "Status" ka dropdown tha jise user KHUD
 * Online/Offline set karta tha. Yani woh status ek raye thi, haqeeqat
 * nahi — printer band pare hone par bhi "Online" likha rehta tha aur
 * bill kho jata tha.
 *
 * Ab do asli test:
 *   check()     — printer ke port par TCP connect (raw 9100 / IPP 631)
 *   testPrint() — asli ESC/POS test receipt bheji jati hai
 *
 * TCP connect ko ICMP ping par tarjeeh di gayi hai: ping ka jawab dena
 * yeh sabit nahi karta ke printer PRINT bhi kar sakta hai; port khula
 * hona zyada kaam ka jawab hai. Ping sirf tab aazmaya jata hai jab TCP
 * fail ho, taake farq bataya ja sake:
 *   "network par hai magar port band"  vs  "network par hai hi nahi"
 */
final class PrinterService
{
    public const DEFAULT_PORT = 9100;      // raw / JetDirect
    private const TIMEOUT     = 2.0;

    /** @return array{ok:bool,status:string,message:string,ms:int} */
    public static function check(string $ip, int $port = 0): array
    {
        $ip   = trim($ip);
        $port = $port > 0 ? $port : self::DEFAULT_PORT;

        if ($ip === '') {
            return ['ok' => false, 'status' => 'NO_IP', 'ms' => 0,
                    'message' => 'No IP address set for this printer.'];
        }
        if (!filter_var($ip, FILTER_VALIDATE_IP) && !preg_match('/^[a-z0-9.\-]+$/i', $ip)) {
            return ['ok' => false, 'status' => 'BAD_IP', 'ms' => 0,
                    'message' => 'That does not look like a valid IP address or host name.'];
        }

        /* 1) TCP — asli sawaal yehi hai */
        $t0 = microtime(true);
        $errno = 0; $errstr = '';
        $sock = @fsockopen($ip, $port, $errno, $errstr, self::TIMEOUT);
        $ms = (int)round((microtime(true) - $t0) * 1000);

        if ($sock) {
            fclose($sock);
            return ['ok' => true, 'status' => 'ONLINE', 'ms' => $ms,
                    'message' => 'Printer responded on ' . $ip . ':' . $port . ' in ' . $ms . ' ms.'];
        }

        /* 2) TCP nakaam — kya machine network par hai bhi?
              Ping har jagah maujood nahi hota (kuch hosting par exec band
              hota hai). Aisi soorat mein hum yeh DAWA nahi karenge ke
              printer network par hai hi nahi — sirf itna kehenge jitna
              hum waqai jante hain. */
        $ping = self::ping($ip);          // true | false | null (pata nahi)

        if ($ping === true) {
            return ['ok' => false, 'status' => 'PORT_CLOSED', 'ms' => $ms,
                    'message' => $ip . ' is on the network but port ' . $port . ' is not open. '
                               . 'Check the printer port setting (usually 9100), or the printer may be busy or asleep.'];
        }
        if ($ping === null) {
            return ['ok' => false, 'status' => 'NO_RESPONSE', 'ms' => $ms,
                    'message' => 'No response from ' . $ip . ':' . $port . '. '
                               . 'Check that the printer is switched on, on the same network, '
                               . 'and that the IP address and port are correct.'];
        }
        return ['ok' => false, 'status' => 'UNREACHABLE', 'ms' => $ms,
                'message' => $ip . ' did not respond to a network ping either. '
                           . 'Check that the printer is switched on, connected to the same network, '
                           . 'and that the IP address is correct.'];
    }

    /**
     * ICMP ping — sirf farq batane ke liye; faisla hamesha TCP karta hai.
     * @return bool|null  true = jawab diya, false = nahi diya,
     *                    null  = ping chalaya hi nahi ja saka
     */
    private static function ping(string $host): ?bool
    {
        if (!function_exists('exec')) return null;
        $win = stripos(PHP_OS_FAMILY, 'Windows') !== false;
        $bin = $win ? 'ping' : 'ping';
        /* ping maujood hai bhi ya nahi — warna hum ghalat natija nikalte
           ("network par hai hi nahi") jo bilkul gumrah-kun hai. */
        if (!$win) {
            $w = []; $wc = 1;
            @exec('command -v ping 2>/dev/null', $w, $wc);
            if ($wc !== 0 || !$w) return null;
        }
        $cmd = $win
            ? $bin . ' -n 1 -w 1000 ' . escapeshellarg($host)
            : $bin . ' -c 1 -W 1 ' . escapeshellarg($host);
        $out = []; $code = 1;
        try { @exec($cmd . ' 2>&1', $out, $code); } catch (\Throwable $e) { return null; }
        return $code === 0;
    }

    /** ESC/POS test receipt — printer se asli kaghaz nikalta hai. */
    public static function testPrint(string $printerId): array
    {
        $q = DB::pdo()->prepare("SELECT * FROM printers WHERE id=? AND tenant_id=? AND site_id=? LIMIT 1");
        $q->execute([$printerId, tenant_id(), site_id()]);
        $p = $q->fetch(PDO::FETCH_ASSOC);
        if (!$p) return ['ok' => false, 'message' => 'Printer not found.'];

        $ip   = (string)($p['ip_address'] ?? '');
        $port = (int)($p['port_no'] ?? 0) ?: self::DEFAULT_PORT;

        if ($ip === '' && trim((string)($p['windows_name'] ?? '')) !== '') {
            /* V214 — USB printer (Windows share): shop PC se seedha */
            [$ok, $msg] = self::sendWindows(trim((string)$p['windows_name']), self::escposTest($p), (string)$p['name']);
            return ['ok' => $ok, 'message' => $msg];
        }

        $chk = self::check($ip, $port);
        if (!$chk['ok']) return ['ok' => false, 'message' => $chk['message'], 'status' => $chk['status']];

        $errno = 0; $errstr = '';
        $sock = @fsockopen($ip, $port, $errno, $errstr, self::TIMEOUT);
        if (!$sock) return ['ok' => false, 'message' => 'Could not open a connection to the printer.'];

        try {
            @stream_set_timeout($sock, 3);
            fwrite($sock, self::escposTest($p));
            fclose($sock);
        } catch (\Throwable $e) {
            @fclose($sock);
            return ['ok' => false, 'message' => 'Connected, but sending the test page failed: '
                                              . substr($e->getMessage(), 0, 120)];
        }

        return ['ok' => true, 'message' => 'Test page sent to ' . $p['name']
                                         . ' (' . $ip . ':' . $port . '). Check the printer for paper.'];
    }

    /** Chhota ESC/POS test page — aam thermal printers samajhte hain. */
    private static function escposTest(array $p): string
    {
        $ESC = "\x1B"; $GS = "\x1D";
        $out  = $ESC . '@';                    // reset
        $out .= $ESC . 'a' . "\x01";           // centre
        $out .= $ESC . '!' . "\x30";           // double width+height
        $out .= "TEST PRINT\n";
        $out .= $ESC . '!' . "\x00";           // normal
        $out .= str_repeat('-', 32) . "\n";
        $out .= $ESC . 'a' . "\x00";           // left
        $out .= 'Printer : ' . substr((string)$p['name'], 0, 22) . "\n";
        $out .= 'Type    : ' . substr((string)$p['printer_type'], 0, 22) . "\n";
        $out .= 'Address : ' . (string)$p['ip_address'] . ':' . ((int)$p['port_no'] ?: self::DEFAULT_PORT) . "\n";
        $out .= 'Time    : ' . date('d M Y  H:i:s') . "\n";
        $out .= str_repeat('-', 32) . "\n";
        $out .= "If you can read this, the printer\n";
        $out .= "is set up correctly.\n";
        $out .= $ESC . 'a' . "\x01";
        $out .= "Wabwar Software House\n";
        $out .= "\n\n\n";
        $out .= $GS . 'V' . "\x42" . "\x00";   // partial cut
        return $out;
    }

    /* ---------- category -> printer routing ---------- */

    public static function routes(): array
    {
        try {
            $q = DB::pdo()->prepare(
                "SELECT r.id, r.category_id, r.printer_id, r.print_rule,
                        mc.name AS category, pr.name AS printer
                   FROM menu_category_printer_routes r
                   JOIN menu_categories mc ON mc.id = r.category_id
                   JOIN printers pr        ON pr.id = r.printer_id
                  WHERE r.tenant_id=? AND r.site_id=?
                  ORDER BY mc.sort_order, mc.name");
            $q->execute([tenant_id(), site_id()]);
            return $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) { return []; }
    }

    /** Ek category ka printer set/hataana. */
    public static function setRoute(string $categoryId, string $printerId): array
    {
        $p = DB::pdo();
        $p->prepare("DELETE FROM menu_category_printer_routes
                      WHERE tenant_id=? AND site_id=? AND category_id=?")
          ->execute([tenant_id(), site_id(), $categoryId]);

        if ($printerId !== '') {
            $p->prepare("INSERT INTO menu_category_printer_routes
                          (id,tenant_id,site_id,category_id,printer_id,is_primary,route_priority,print_rule,is_active)
                         VALUES(?,?,?,?,?,1,1,'PENDING_QTY_ONLY',1)")
              ->execute([uuid(), tenant_id(), site_id(), $categoryId, $printerId]);
        }
        return ['ok' => true];
    }

    /* ================================================================
       V205 — KITCHEN KI PARCHIYAN ASAL MEIN PRINT HON.

       Pehle server har KOT / tablet-QR KOT / cancel parchi sirf
       `printer_jobs` mein PENDING likh deta tha — use printer tak koi
       bhejta hi nahi tha (test: 43 pending, 0 printed). Jis shop mein
       KDS screen nahi, wahan tablet ke order aur cancel kitchen tak
       pohanchte hi nahi the.

       Ab counter ka POS har 10 second `kitchen-poll` chalata hai:
         - Shop PC (offline node) + printer ka IP: server seedha printer
           (ESC/POS, port 9100) par bhejta hai.
         - Cloud, ya printer ka IP nahi: parchi POS ko milti hai, POS
           apne printer par chhapta hai, phir `kitchen-done`.
       Ek parchi sirf EK counter uthata hai (atomic claim). 30 minute se
       purani parchi kabhi print nahi hoti (deploy par purana dher na
       nikle). Bill banne ki raftar par asar nahi: yeh kaam sale ki
       request mein nahi, alag poll mein hota hai.
       ================================================================ */
    private static function deadFile(string $pid): string { return sys_get_temp_dir().'/aio_prn_'.preg_replace('/[^a-z0-9-]/i','',$pid); }

    public static function sendRaw(string $ip, int $port, string $text, string $pid = ''): bool
    {
        if ($pid !== '' && is_file(self::deadFile($pid)) && (time() - (int)@filemtime(self::deadFile($pid))) < 60) return false;
        $errno = 0; $errstr = '';
        $sock = @fsockopen($ip, $port ?: self::DEFAULT_PORT, $errno, $errstr, 1.5);
        if (!$sock) { if ($pid !== '') @touch(self::deadFile($pid)); return false; }
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if ($t === false) $t = preg_replace('/[^\x09\x0A\x20-\x7E]/', '?', $text);
        $ok = @fwrite($sock, "\x1b@" . $t . "\n\n\n\n\x1dV\x01") !== false;
        @fclose($sock);
        if ($ok && $pid !== '') @unlink(self::deadFile($pid));
        return $ok;
    }

    public static function kitchenPoll(bool $direct): array
    {
        $p = DB::pdo(); $sid = site_id();
        foreach (['PENDING','PRINTING','FAILED'] as $__st) $p->prepare("UPDATE printer_jobs SET status='EXPIRED' WHERE site_id=? AND status=? AND queued_at < NOW(6) - INTERVAL 30 MINUTE")->execute([$sid, $__st]);   /* V206 — index wala */
        /* POS ne utha li thi magar 2 minute mein "done" nahi aaya: dobara qatar mein */
        $p->prepare("UPDATE printer_jobs SET status='PENDING' WHERE site_id=? AND status='PRINTING' AND printed_at < NOW(6) - INTERVAL 2 MINUTE")->execute([$sid]);
        $q = $p->prepare("SELECT pj.id, pj.payload_text, pj.job_type, pj.reference_type, pj.reference_id, pr.name, pr.ip_address, pr.port_no,
                                 pr.windows_name, pr.paper_width_mm
                            FROM printer_jobs pj LEFT JOIN printers pr ON pr.id = pj.printer_id
                           WHERE pj.site_id=? AND pj.status='PENDING' ORDER BY pj.queued_at LIMIT 10");
        $q->execute([$sid]);
        $claim = $p->prepare("UPDATE printer_jobs SET status='PRINTING', printed_at=NOW(6), attempts=attempts+1 WHERE id=? AND status='PENDING'");
        $done  = $p->prepare("UPDATE printer_jobs SET status=?, printed_at=NOW(6), last_error=? WHERE id=?");
        $out = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $j) {
            $claim->execute([$j['id']]);
            if ($claim->rowCount() !== 1) continue;           // doosre counter ne utha li
            $ip = trim((string)($j['ip_address'] ?? ''));
            /* V216 — kitchen ticket: department-wise kati hui parchiyan (IP ya USB printer) */
            $k = ($j['reference_type'] ?? '') === 'KITCHEN_TICKET' ? self::kotSlips((string)$j['reference_id']) : null;
            if ($k && $direct && ($ip !== '' || trim((string)($j['windows_name'] ?? '')) !== '')) {
                $bytes = ''; foreach ($k['slips'] as $sl) $bytes .= self::escpos($sl['lines'], (int)($j['paper_width_mm'] ?? 80) ?: 80);
                [$ok, $msg] = self::deliver($j, $bytes);
                $done->execute([$ok ? 'PRINTED' : 'FAILED', mb_substr($msg, 0, 250), $j['id']]);
                continue;
            }
            if ($k && !$direct) {
                foreach ($k['slips'] as $sl) $out[] = ['id' => $j['id'], 'printer' => $sl['dept'] ?: (string)($j['name'] ?? 'Kitchen'),
                    'text' => implode("\n", array_map(fn($l) => isset($l['lr']) ? implode('   ', $l['lr']) : (!empty($l['sep']) ? '--------------------------------' : (string)($l['t'] ?? '')), $sl['lines']))];
                continue;
            }
            if ($direct && $ip !== '') {
                $ok = self::sendRaw($ip, (int)($j['port_no'] ?? 0), (string)$j['payload_text'], md5($ip.':'.(int)($j['port_no'] ?? 0)));
                $done->execute([$ok ? 'PRINTED' : 'FAILED', $ok ? 'sent to '.$ip : 'printer '.$ip.' not reachable', $j['id']]);
                continue;
            }
            $out[] = ['id' => $j['id'], 'printer' => (string)($j['name'] ?? 'Kitchen'), 'text' => (string)$j['payload_text']];
        }
        return ['print' => $out] + self::kitchenStatus();
    }

    public static function kitchenStatus(): array
    {
        /* V206 — index (site_id, status, queued_at) ke saath: pehle har poll
           saari purani parchiyan parhta tha (3 lakh par 0.2 second, har
           counter har 10 second). */
        $q = DB::pdo()->prepare("SELECT
               (SELECT COUNT(*) FROM printer_jobs WHERE site_id=? AND status='FAILED'  AND queued_at > NOW(6) - INTERVAL 30 MINUTE) failed,
               (SELECT COUNT(*) FROM printer_jobs WHERE site_id=? AND status='PENDING' AND queued_at > NOW(6) - INTERVAL 30 MINUTE AND queued_at < NOW(6) - INTERVAL 60 SECOND) waiting");
        $q->execute([site_id(), site_id()]); $r = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['failed' => (int)($r['failed'] ?? 0), 'waiting' => (int)($r['waiting'] ?? 0)];
    }

    public static function kitchenDone(array $ids): int
    {
        $n = 0; $u = DB::pdo()->prepare("UPDATE printer_jobs SET status='PRINTED', printed_at=NOW(6), last_error='printed at counter' WHERE id=? AND site_id=? AND status='PRINTING'");
        foreach (array_slice($ids, 0, 20) as $id) { $u->execute([(string)$id, site_id()]); $n += $u->rowCount(); }
        return $n;
    }

    public static function kitchenRetry(): int
    {
        foreach (glob(sys_get_temp_dir().'/aio_prn_*') ?: [] as $f) @unlink($f);
        $u = DB::pdo()->prepare("UPDATE printer_jobs SET status='PENDING' WHERE site_id=? AND status='FAILED' AND queued_at > NOW(6) - INTERVAL 30 MINUTE");
        $u->execute([site_id()]); return $u->rowCount();
    }

    /* POS ne apni KOT khud chhap di (counter par) — wahi parchi dobara na nikle. */
    public static function markCounterPrinted(string $orderId, string $since): void
    {
        DB::pdo()->prepare("UPDATE printer_jobs pj JOIN kitchen_tickets kt ON kt.id = pj.reference_id
                               SET pj.status='PRINTED', pj.printed_at=NOW(6), pj.last_error='printed at counter (KOT button)'
                             WHERE kt.order_id=? AND pj.site_id=? AND pj.status='PENDING' AND pj.reference_type='KITCHEN_TICKET' AND pj.queued_at >= ?")
          ->execute([$orderId, site_id(), $since]);
    }

    /* ================================================================
       V214 — SEEDHA PRINT (PREVIEW KE BAGHAIR) + DEPARTMENT-WISE KOT.

       Settings (site_settings group 'print', har branch ki apni):
         bill_printer            — close bill ki raseed
         prebill_printer         — payment se pehle ka bill ('' = bill wala)
         kitchen_default_printer — jin categories ka printer set nahi
         bill_copies             — 1 ya 2
       Seedha print sirf shop PC (offline node) se hota hai: wahi dukan ke
       network / USB printer tak pohanchta hai. Cloud par POS browser se
       chhapta hai (pehle jaisa).
       Network printer: ESC/POS, port 9100. USB printer: Windows par
       share kiya hua printer, `copy /b` se raw bytes.
       ================================================================ */
    public const SETTING_KEYS = ['bill_printer', 'prebill_printer', 'kitchen_default_printer', 'bill_copies', 'kot_style'];   /* V242 — kot_style: '' = har department ki alag parchi, 'COMBINED' = ek parchi */

    public static function canDirect(): bool { return (string)cfg('app.role') !== 'cloud'; }

    public static function printSettings(): array
    {
        $o = [];
        foreach (self::SETTING_KEYS as $k) $o[$k] = (string)(SiteSetting::one('print', $k, $k === 'bill_copies' ? '1' : '') ?? '');
        $o['bill_copies'] = (string)\max(1, \min(3, (int)$o['bill_copies']));
        return $o;
    }

    public static function savePrintSettings(array $d): array
    {
        foreach (self::SETTING_KEYS as $k) {
            if (!\array_key_exists($k, $d)) continue;
            $v = \trim((string)$d[$k]);
            if ($k === 'bill_copies') $v = (string)\max(1, \min(3, (int)$v));
            elseif ($k === 'kot_style') $v = \strtoupper($v) === 'COMBINED' ? 'COMBINED' : '';   /* V242 */
            elseif ($v !== '' && !self::printer($v)) throw new \RuntimeException('Printer not found');
            SiteSetting::put('print', $k, $v);
        }
        return self::printSettings();
    }

    public static function printer(string $id): ?array
    {
        if ($id === '') return null;
        $q = DB::pdo()->prepare("SELECT id,name,connection_type,ip_address,port_no,windows_name,paper_width_mm,station_code
                                   FROM printers WHERE id=? AND tenant_id=? AND site_id=? AND deleted_at IS NULL AND is_active=1");
        $q->execute([$id, tenant_id(), site_id()]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Printer for a role: BILL / PREBILL / KITCHEN. */
    public static function printerFor(string $role): ?array
    {
        $s = self::printSettings();
        if ($role === 'PREBILL') return self::printer($s['prebill_printer']) ?: self::printer($s['bill_printer']);
        if ($role === 'KITCHEN') return self::printer($s['kitchen_default_printer']);
        return self::printer($s['bill_printer']);
    }

    /** Raw bytes to a printer row. @return array{0:bool,1:string} */
    public static function deliver(array $pr, string $bytes): array
    {
        $ip = \trim((string)($pr['ip_address'] ?? ''));
        $win = \trim((string)($pr['windows_name'] ?? ''));
        if ($ip !== '') {
            $port = (int)($pr['port_no'] ?? 0) ?: self::DEFAULT_PORT;
            $key = \md5($ip.':'.$port);
            if (\is_file(self::deadFile($key)) && (\time() - (int)@\filemtime(self::deadFile($key))) < 20) return [false, $pr['name'].' ('.$ip.') is not reachable'];
            $errno = 0; $errstr = '';
            $sock = @\fsockopen($ip, $port, $errno, $errstr, 1.5);
            if (!$sock) { @\touch(self::deadFile($key)); return [false, $pr['name'].' ('.$ip.') is not reachable']; }
            \stream_set_timeout($sock, 3);
            $ok = @\fwrite($sock, $bytes) === \strlen($bytes);
            @\fclose($sock);
            if ($ok) @\unlink(self::deadFile($key));
            return [$ok, $ok ? 'Printed on '.$pr['name'] : 'Could not send to '.$pr['name']];
        }
        if ($win !== '') return self::sendWindows($win, $bytes, (string)$pr['name']);
        return [false, $pr['name'].' has no IP address or Windows printer name'];
    }

    /** USB printer shared in Windows ("Kitchen1" or \\PC\Kitchen1): raw copy. */
    public static function sendWindows(string $share, string $bytes, string $label = ''): array
    {
        if (\PHP_OS_FAMILY !== 'Windows') return [false, ($label ?: $share).': USB / Windows printers print only from the shop PC'];
        $target = \str_starts_with($share, '\\\\') ? $share : '\\\\localhost\\'.$share;
        if (!\preg_match('/^\\\\\\\\[A-Za-z0-9._\-]+\\\\[^"\/:*?<>|]+$/', $target)) return [false, 'Windows printer name is not valid'];
        $tmp = \tempnam(\sys_get_temp_dir(), 'prn');
        \file_put_contents($tmp, $bytes);
        $out = []; $rc = 1;
        @\exec('copy /b '.\escapeshellarg($tmp).' '.\escapeshellarg($target).' 2>&1', $out, $rc);
        @\unlink($tmp);
        return [$rc === 0, $rc === 0 ? 'Printed on '.($label ?: $share) : ($label ?: $share).' did not accept the print ('.\trim(\implode(' ', $out)).')'];
    }

    /**
     * ESC/POS from simple lines. Each line: {t, a:L|C|R, b:bold, h:big,
     * lr:[left,right], sep:1, qr:'data', feed:n}. Width 48 chars (80 mm) or 32 (58 mm).
     */
    public static function escpos(array $lines, int $paperMm = 80): string
    {
        $W = $paperMm <= 58 ? 32 : 48;
        $E = "\x1b"; $G = "\x1d";
        $o = $E.'@'.$E.'t'."\x00";
        $asc = function ($t) {
            $t = (string)$t;
            $r = @\iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $t);
            return $r === false ? \preg_replace('/[^\x20-\x7E]/', '?', $t) : \preg_replace('/[^\x20-\x7E]/', '', $r);
        };
        foreach ($lines as $l) {
            if (!\is_array($l)) $l = ['t' => (string)$l];
            if (!empty($l['sep'])) { $o .= $E.'a'."\x00".\str_repeat('-', $W)."\n"; continue; }
            if (!empty($l['feed'])) { $o .= \str_repeat("\n", \max(1, \min(8, (int)$l['feed']))); continue; }
            if (isset($l['qr']) && $l['qr'] !== '') {
                $d = $asc($l['qr']); $n = \strlen($d) + 3;
                $o .= $E.'a'."\x01"
                    .$G.'(k'."\x04\x00\x31\x41\x32\x00"
                    .$G.'(k'."\x03\x00\x31\x43\x05"
                    .$G.'(k'."\x03\x00\x31\x45\x31"
                    .$G.'(k'.\chr($n % 256).\chr(\intdiv($n, 256))."\x31\x50\x30".$d
                    .$G.'(k'."\x03\x00\x31\x51\x30"."\n";
                continue;
            }
            $big = !empty($l['h']); $w = $big ? \intdiv($W, 2) : $W;
            $o .= $E.'E'.(!empty($l['b']) ? "\x01" : "\x00").$G.'!'.($big ? "\x11" : "\x00");
            if (isset($l['lr'])) {
                $L = $asc($l['lr'][0] ?? ''); $R = $asc($l['lr'][1] ?? '');
                $room = \max(1, $w - \strlen($R) - 1);
                foreach (\explode("\n", \wordwrap($L === '' ? ' ' : $L, $room, "\n", true)) as $i => $part)
                    $o .= $E.'a'."\x00".($i === 0 ? \str_pad($part, $w - \strlen($R)).$R : $part)."\n";
            } else {
                $a = ['L' => "\x00", 'C' => "\x01", 'R' => "\x02"][$l['a'] ?? 'L'] ?? "\x00";
                $t = $asc($l['t'] ?? '');
                $o .= $E.'a'.$a;
                foreach (\explode("\n", \wordwrap($t, $w, "\n", true)) as $chunk) $o .= $chunk."\n";
            }
        }
        $o .= $E.'E'."\x00".$G.'!'."\x00".$E.'a'."\x00"."\n\n\n\n".$G.'V'."\x42\x00";
        return $o;
    }

    /** Print lines on a role printer (BILL / PREBILL). */
    public static function printLines(string $role, array $lines, int $copies = 1, string $ref = ''): array
    {
        $pr = self::printerFor($role);
        if (!$pr) return ['direct' => false, 'printed' => false, 'reason' => 'NO_PRINTER', 'message' => 'No '.\strtolower($role === 'PREBILL' ? 'pre-bill' : 'bill').' printer set in Printers / Devices'];
        if (!self::canDirect()) return ['direct' => false, 'printed' => false, 'reason' => 'CLOUD', 'printer' => $pr['name'], 'message' => 'Direct printing works on the shop PC'];
        if (\trim((string)($pr['ip_address'] ?? '')) === '' && \trim((string)($pr['windows_name'] ?? '')) === '')
            return ['direct' => false, 'printed' => false, 'reason' => 'NO_ADDRESS', 'printer' => $pr['name'], 'message' => $pr['name'].' has no IP address or USB name'];
        $bytes = \str_repeat(self::escpos($lines, (int)($pr['paper_width_mm'] ?? 80) ?: 80), \max(1, \min(3, $copies)));
        [$ok, $msg] = self::deliver($pr, $bytes);
        try {
            DB::pdo()->prepare("INSERT INTO printer_jobs(id,tenant_id,site_id,printer_id,job_type,reference_type,reference_id,payload_text,status,printed_at,last_error)
                                VALUES(?,?,?,?,?,?,?,?,?,NOW(6),?)")
              ->execute([uuid(), tenant_id(), site_id(), $pr['id'], $role, 'BILL', $ref ?: null, \mb_substr(\implode("\n", \array_map(fn($l) => \is_array($l) ? (isset($l['lr']) ? \implode('  ', $l['lr']) : ($l['t'] ?? '')) : (string)$l, $lines)), 0, 4000),
                         $ok ? 'PRINTED' : 'FAILED', \mb_substr($msg, 0, 250)]);
        } catch (\Throwable $e) {}
        return ['direct' => true, 'printed' => $ok, 'printer' => $pr['name'], 'message' => $msg];
    }

    /**
     * V216 — Kitchen slips for one ticket, ONE SLIP PER DEPARTMENT (menu
     * category), even when several categories share one printer.
     * @return array{printer:string, slips:array<int,array{dept:string,lines:array}>}|null
     */
    public static function kotSlips(string $ticketId): ?array
    {
        $p = DB::pdo();
        try {
            $q = $p->prepare("SELECT kt.ticket_no, kt.sent_at, kt.order_id, pr.name printer, o.bill_no, o.service_mode,
                                     COALESCE(dt.display_name, dt.table_code) table_name, u.full_name waiter,
                                     (SELECT COUNT(*) FROM kitchen_tickets k2 WHERE k2.order_id=kt.order_id AND k2.sent_at < kt.sent_at - INTERVAL 300000 MICROSECOND) earlier
                                FROM kitchen_tickets kt JOIN orders o ON o.id=kt.order_id
                           LEFT JOIN printers pr ON pr.id=kt.printer_id
                           LEFT JOIN dining_tables dt ON dt.id=o.table_id
                           LEFT JOIN users u ON u.id=COALESCE(o.waiter_user_id,o.created_by_user_id)
                               WHERE kt.id=?");
            $q->execute([$ticketId]); $t = $q->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            $q = $p->prepare("SELECT kt.ticket_no, kt.sent_at, kt.order_id, pr.name printer, o.bill_no, o.service_mode, '' table_name, '' waiter, 0 earlier
                                FROM kitchen_tickets kt JOIN orders o ON o.id=kt.order_id LEFT JOIN printers pr ON pr.id=kt.printer_id WHERE kt.id=?");
            $q->execute([$ticketId]); $t = $q->fetch(PDO::FETCH_ASSOC);
        }
        if (!$t) return null;
        $i = $p->prepare("SELECT kti.qty_sent, kti.note_snapshot, oi.item_name_snapshot, COALESCE(mc.name, '') dept
                            FROM kitchen_ticket_items kti JOIN order_items oi ON oi.id=kti.order_item_id
                       LEFT JOIN menu_items mi ON mi.id=oi.menu_item_id
                       LEFT JOIN menu_categories mc ON mc.id=mi.category_id
                           WHERE kti.kitchen_ticket_id=? ORDER BY mc.sort_order, mc.name, oi.created_at, oi.id");
        $i->execute([$ticketId]);
        $groups = [];
        /* V242 — "One combined slip" (chhota restaurant, ek hi kitchen): saare
           departments ki items EK parchi mein, department ki tarteeb se, bina
           department ke naam ke, aur aakhir mein ek hi cut. */
        $combined = (string)(SiteSetting::one('print', 'kot_style', '') ?? '') === 'COMBINED';
        foreach ($i->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $key = $combined ? '' : ($r['dept'] !== '' ? $r['dept'] : (string)($t['printer'] ?: 'Kitchen'));
            $groups[$key][] = $r;
        }
        $mode = \strtoupper(\str_replace('_', ' ', (string)($t['service_mode'] ?: 'DINE IN')));
        $slips = [];
        foreach ($groups as $dept => $items) {
            $L = [['t' => $dept === '' ? 'KOT' : \strtoupper((string)$dept), 'a' => 'C', 'b' => 1, 'h' => 1],
                  ['t' => $mode.($t['table_name'] ? ' - '.$t['table_name'] : ''), 'a' => 'C', 'b' => 1, 'h' => 1],
                  ['t' => ((int)$t['earlier'] > 0 ? 'RUNNING ORDER' : 'NEW ORDER'), 'a' => 'C', 'b' => 1],
                  ['lr' => ['Bill #'.$t['bill_no'], (string)$t['ticket_no']]],
                  ['lr' => [($t['waiter'] ? 'Waiter: '.$t['waiter'] : ''), \date('h:i A d-m-y', \strtotime((string)$t['sent_at']))]],
                  ['sep' => 1]];
            foreach ($items as $r) {
                $qs = \rtrim(\rtrim(\number_format((float)$r['qty_sent'], 2, '.', ''), '0'), '.');
                $L[] = ['t' => $qs.' x '.$r['item_name_snapshot'], 'b' => 1, 'h' => 1];
                if (\trim((string)$r['note_snapshot']) !== '') $L[] = ['t' => '   * '.$r['note_snapshot']];
            }
            $L[] = ['sep' => 1];
            $slips[] = ['dept' => (string)$dept, 'lines' => $L];
        }
        return ['printer' => (string)$t['printer'], 'slips' => $slips];
    }

    /** Back-compat: first slip of the ticket. */
    public static function kotLines(string $ticketId): ?array
    {
        $k = self::kotSlips($ticketId);
        return $k && $k['slips'] ? ['printer' => $k['printer'], 'lines' => $k['slips'][0]['lines']] : null;
    }

    /**
     * KOT button: every department slip of this order queued since $since
     * goes to its own printer now. Cloud: slips come back for the counter.
     */
    public static function kotPrint(string $orderId, string $since): array
    {
        $p = DB::pdo();
        $q = $p->prepare("SELECT pj.id, pj.reference_id, pj.payload_text, pr.id pid, pr.name, pr.ip_address, pr.port_no, pr.windows_name, pr.paper_width_mm
                            FROM printer_jobs pj JOIN kitchen_tickets kt ON kt.id=pj.reference_id
                       LEFT JOIN printers pr ON pr.id=pj.printer_id
                           WHERE kt.order_id=? AND pj.site_id=? AND pj.status='PENDING' AND pj.reference_type='KITCHEN_TICKET' AND pj.queued_at>=?
                           ORDER BY pr.name");
        $q->execute([$orderId, site_id(), $since]);
        $claim = $p->prepare("UPDATE printer_jobs SET status='PRINTING', printed_at=NOW(6), attempts=attempts+1 WHERE id=? AND status='PENDING'");
        $done  = $p->prepare("UPDATE printer_jobs SET status=?, printed_at=NOW(6), last_error=? WHERE id=?");
        $direct = self::canDirect(); $res = []; $slips = [];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $j) {
            $claim->execute([$j['id']]);
            if ($claim->rowCount() !== 1) continue;
            $k = self::kotSlips((string)$j['reference_id']) ?: ['printer' => (string)$j['name'], 'slips' => [['dept' => '', 'lines' => \explode("\n", (string)$j['payload_text'])]]];
            /* V215 — printer bina address (IP / USB naam) ke: parchi counter (browser) chhapega */
            if ($direct && $j['pid'] && (\trim((string)$j['ip_address']) !== '' || \trim((string)$j['windows_name']) !== '')) {
                /* har department ki alag kati hui parchi — aik hi printer par bhi */
                $bytes = '';
                foreach ($k['slips'] as $sl) $bytes .= self::escpos($sl['lines'], (int)($j['paper_width_mm'] ?? 80) ?: 80);
                [$ok, $msg] = self::deliver(['name' => $j['name'], 'ip_address' => $j['ip_address'], 'port_no' => $j['port_no'], 'windows_name' => $j['windows_name']], $bytes);
                $done->execute([$ok ? 'PRINTED' : 'FAILED', \mb_substr($msg, 0, 250), $j['id']]);
                $res[] = ['printer' => (string)$j['name'], 'ok' => $ok, 'message' => $msg, 'depts' => \array_column($k['slips'], 'dept')];
            } else {
                foreach ($k['slips'] as $n => $sl) $slips[] = ['id' => $j['id'], 'printer' => $sl['dept'] ?: $k['printer'], 'lines' => $sl['lines']];
            }
        }
        /* V215 — kitne jobs bane (koi aur — kitchen-poll — pehle utha le to bhi counter dobara na chhape) */
        $c = $p->prepare("SELECT COUNT(*) FROM printer_jobs pj JOIN kitchen_tickets kt ON kt.id=pj.reference_id
                           WHERE kt.order_id=? AND pj.site_id=? AND pj.reference_type='KITCHEN_TICKET' AND pj.queued_at>=?");
        $c->execute([$orderId, site_id(), $since]);
        return ['direct' => $direct, 'results' => $res, 'slips' => $slips, 'jobs' => (int)$c->fetchColumn()] + self::kitchenStatus();
    }
}

// build: V242 build 2026-12-30
