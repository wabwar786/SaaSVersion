<?php
declare(strict_types=1);

namespace Aio\Services;

/**
 * V240 — a real PDF file for a subscription invoice (no library needed).
 *
 * Before, "Download PDF" only opened the browser print box ("Save as PDF"),
 * which on many phones / browsers did not download anything. This writes a
 * small A4 PDF (built-in Helvetica fonts, WinAnsi text) that works on the
 * cloud and on the shop PC, with or without internet.
 */
final class InvoicePdf
{
    private array $ops = [];
    private const W = 595.28;   /* A4 in points */
    private const H = 841.89;

    public static function render(array $inv, array $vendor, array $billing): string
    {
        $d = new self();
        $d->draw($inv, $vendor, $billing);
        return $d->output();
    }

    /* ------------------------------------------------------------ drawing */

    private function draw(array $inv, array $v, array $b): void
    {
        $cur = (string)($inv['currency'] ?? 'PKR') ?: 'PKR';
        $money = fn($x) => $cur . ' ' . \number_format((float)$x, 2);
        $L = 50.0; $R = self::W - 50.0; $y = self::H - 60.0;

        /* vendor (left) + INVOICE (right) */
        $this->text($L, $y, (string)($v['company'] ?? ''), 16, true);
        $this->text($R, $y, 'INVOICE', 22, true, 'R');
        $y -= 18;
        $this->text($L, $y, \trim(($v['phone'] ?? '') . '  ·  ' . ($v['email'] ?? '')), 9.5);
        $this->text($R, $y, (string)($inv['invoice_no'] ?? ''), 11, true, 'R');
        $y -= 13;
        $this->text($L, $y, (string)($v['website'] ?? ''), 9.5);
        $st = \strtoupper((string)($inv['status'] ?? ''));
        $this->text($R, $y, $st === 'PAID' ? 'PAID' : ($st === 'CANCELLED' ? 'CANCELLED' : (!empty($inv['overdue']) ? 'UNPAID · OVERDUE' : 'UNPAID')), 10, true, 'R',
                    $st === 'PAID' ? [0.10, 0.45, 0.25] : [0.70, 0.12, 0.10]);
        $y -= 20;
        $this->line($L, $y, $R, $y, 1.2);
        $y -= 24;

        /* billed to + dates */
        $this->text($L, $y, 'BILLED TO', 8.5, true, 'L', [0.40, 0.40, 0.40]);
        $this->text(330, $y, 'DETAILS', 8.5, true, 'L', [0.40, 0.40, 0.40]);
        $y -= 15;
        $this->text($L, $y, (string)($inv['business_name'] ?? ''), 12, true);
        $rows = [['Issued on', self::d($inv['issued_on'] ?? '')], ['Due on', self::d($inv['due_on'] ?? '')],
                 ['Period', self::d($inv['period_from'] ?? '') . ' to ' . self::d($inv['period_to'] ?? '')]];
        $yy = $y;
        foreach ($rows as $r) { $this->text(330, $yy, $r[0], 10); $this->text($R, $yy, $r[1], 10, true, 'R'); $yy -= 14; }
        $y -= 14;
        if (!empty($inv['to_email'])) { $this->text($L, $y, (string)$inv['to_email'], 10); $y -= 13; }
        if (!empty($inv['to_phone'])) { $this->text($L, $y, (string)$inv['to_phone'], 10); $y -= 13; }
        $y = \min($y, $yy) - 20;

        /* item table */
        $this->rect($L, $y - 6, $R - $L, 20, [0.93, 0.95, 0.94]);
        $this->text($L + 8, $y, 'Description', 9.5, true);
        $this->text(400, $y, 'Months', 9.5, true, 'R');
        $this->text($R - 8, $y, 'Amount', 9.5, true, 'R');
        $y -= 26;
        $months = (int)($inv['months'] ?? 1) ?: 1;
        $this->text($L + 8, $y, 'Software subscription — ' . (string)($inv['business_name'] ?? ''), 10.5);
        $this->text(400, $y, (string)$months, 10.5, false, 'R');
        $this->text($R - 8, $y, $money($inv['amount'] ?? 0), 10.5, false, 'R');
        $y -= 13;
        $this->text($L + 8, $y, self::d($inv['period_from'] ?? '') . ' to ' . self::d($inv['period_to'] ?? ''), 9, false, 'L', [0.40, 0.40, 0.40]);
        $y -= 14;
        $this->line($L, $y, $R, $y, 0.6);
        $y -= 20;

        /* totals */
        $tx = 340.0;
        $this->text($tx, $y, 'Subtotal', 10.5); $this->text($R - 8, $y, $money($inv['amount'] ?? 0), 10.5, false, 'R'); $y -= 16;
        if ((float)($inv['tax_amount'] ?? 0) > 0) {
            $this->text($tx, $y, 'Tax ' . \rtrim(\rtrim(\number_format((float)($inv['tax_pct'] ?? 0), 2), '0'), '.') . '%', 10.5);
            $this->text($R - 8, $y, $money($inv['tax_amount']), 10.5, false, 'R'); $y -= 16;
        }
        $y -= 10;
        $this->rect($tx - 8, $y - 8, ($R - $tx) + 8, 26, [0.07, 0.44, 0.33]);
        $this->text($tx, $y, 'TOTAL', 12, true, 'L', [1, 1, 1]);
        $this->text($R - 8, $y, $money($inv['total'] ?? 0), 13, true, 'R', [1, 1, 1]);
        $y -= 34;
        if ($st === 'PAID') {
            $this->text($tx, $y, 'Paid on ' . self::d((string)($inv['paid_at'] ?? '')) . (!empty($inv['paid_method']) ? ' · ' . $inv['paid_method'] : ''), 10, true, 'L', [0.10, 0.45, 0.25]);
            $y -= 14;
            if (!empty($inv['paid_reference'])) { $this->text($tx, $y, 'Ref ' . $inv['paid_reference'], 9.5); $y -= 14; }
        }
        $y -= 10;

        /* how to pay */
        if ($st !== 'PAID' && $st !== 'CANCELLED') {
            $pay = [];
            foreach ([['bank_name', 'Bank'], ['account_title', 'Account title'], ['account_number', 'Account number'], ['iban', 'IBAN'],
                      ['easypaisa', 'Easypaisa'], ['jazzcash', 'JazzCash']] as [$k, $lab]) {
                if (\trim((string)($b[$k] ?? '')) !== '') $pay[] = [$lab, (string)$b[$k]];
            }
            if ($pay) {
                $this->text($L, $y, 'HOW TO PAY', 8.5, true, 'L', [0.40, 0.40, 0.40]); $y -= 16;
                foreach ($pay as [$lab, $val]) { $this->text($L, $y, $lab, 10); $this->text(200, $y, $val, 10, true); $y -= 14; }
                $y -= 6;
                $this->text($L, $y, 'After paying, send the transaction reference on the Activate / Renew screen, or call ' . ($v['phone'] ?? '') . '.', 9.5);
                $y -= 14;
            }
        }
        if (\trim((string)($inv['note'] ?? '')) !== '') { $this->text($L, $y, 'Note: ' . $inv['note'], 9.5); $y -= 14; }

        /* footer */
        $this->line($L, 70, $R, 70, 0.6);
        $this->text($L, 56, (string)($v['company'] ?? '') . ' · ' . ($v['phone'] ?? '') . ' · ' . ($v['email'] ?? ''), 8.5, false, 'L', [0.40, 0.40, 0.40]);
        $this->text($R, 56, 'Invoice ' . ($inv['invoice_no'] ?? ''), 8.5, false, 'R', [0.40, 0.40, 0.40]);
    }

    private static function d(string $s): string
    {
        $s = \substr(\trim($s), 0, 10);
        if (!\preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return $s;
        return \date('d M Y', (int)\strtotime($s));
    }

    /* ------------------------------------------------------------ primitives */

    /** Helvetica widths (1/1000 em) — enough for right-aligned numbers and short labels. */
    private static function width(string $s, float $size, bool $bold): float
    {
        $w = 0;
        $n = \strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $c = $s[$i];
            if (\ctype_digit($c)) $w += 556;
            elseif ($c === ' ') $w += 278;
            elseif ($c === ',' || $c === '.' || $c === ':') $w += 278;
            elseif ($c === '-') $w += 333;
            elseif (\ctype_upper($c)) $w += $bold ? 722 : 667;
            elseif (\strpos('ijlt', $c) !== false) $w += 260;
            elseif (\strpos('mw', $c) !== false) $w += 833;
            else $w += $bold ? 600 : 556;
        }
        return $w * $size / 1000;
    }

    private static function enc(string $s): string
    {
        $s = \str_replace(['—', '–', '·', '’', '“', '”'], ['-', '-', '·', "'", '"', '"'], $s);
        $t = @\iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
        if ($t === false) $t = \preg_replace('/[^\x20-\x7E]/', '?', $s);
        return \str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], (string)$t);
    }

    private function text(float $x, float $y, string $s, float $size, bool $bold = false, string $align = 'L', array $rgb = [0, 0, 0]): void
    {
        if ($s === '') return;
        $e = self::enc($s);
        $w = self::width((string)@\iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s), $size, $bold);
        if ($align === 'R') $x -= $w; elseif ($align === 'C') $x -= $w / 2;
        $this->ops[] = \sprintf('BT %.3F %.3F %.3F rg /%s %.2F Tf %.2F %.2F Td (%s) Tj ET',
            $rgb[0], $rgb[1], $rgb[2], $bold ? 'F2' : 'F1', $size, $x, $y, $e);
    }

    private function line(float $x1, float $y1, float $x2, float $y2, float $w): void
    {
        $this->ops[] = \sprintf('%.2F w 0.75 0.78 0.77 RG %.2F %.2F m %.2F %.2F l S', $w, $x1, $y1, $x2, $y2);
    }

    private function rect(float $x, float $y, float $w, float $h, array $rgb): void
    {
        $this->ops[] = \sprintf('%.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f', $rgb[0], $rgb[1], $rgb[2], $x, $y, $w, $h);
    }

    private function output(): string
    {
        $content = \implode("\n", $this->ops);
        $objs = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            \sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>', self::W, self::H),
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
            "<< /Length " . \strlen($content) . " >>\nstream\n" . $content . "\nendstream",
        ];
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $off = [];
        foreach ($objs as $i => $o) { $off[] = \strlen($pdf); $pdf .= ($i + 1) . " 0 obj\n" . $o . "\nendobj\n"; }
        $x = \strlen($pdf);
        $pdf .= "xref\n0 " . (\count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($off as $o) $pdf .= \sprintf("%010d 00000 n \n", $o);
        $pdf .= "trailer\n<< /Size " . (\count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n" . $x . "\n%%EOF\n";
        return $pdf;
    }
}

// build: V240 build 2026-12-20
