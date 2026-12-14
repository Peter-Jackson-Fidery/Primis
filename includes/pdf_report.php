<?php
declare(strict_types=1);
require_once __DIR__ . '/vendor/fpdf/fpdf.php';

/**
 * Formal PDF report: letterhead + report title on every page, "Page X of Y", footer with the name and title of
 * the user who downloaded it, and a sign-off block with the user's signature.
 * Built on FPDF (bundled in includes/vendor/fpdf, permissive licence).
 */
final class PrimisPdfReport extends FPDF
{
    private string $reportTitle; private string $orgLine; private array $signer; private string $generated; private string $logo;
    private array $navy = [11, 33, 66]; private array $blue = [23, 105, 224]; private array $soft = [238, 243, 250]; private array $line = [203, 213, 225];
    private array $widths = []; private array $heads = []; private array $aligns = [];

    private string $module = 'Help Desk';

    public function __construct(string $reportTitle, array $signer, string $orgLine = 'Shinyanga Regional Secretariat', string $module = 'Help Desk')
    {
        $this->module = $module;
        parent::__construct('L', 'mm', 'A4');
        $this->reportTitle = $reportTitle; $this->signer = $signer; $this->orgLine = $orgLine;
        $this->generated = date('d M Y, H:i');
        $this->logo = dirname(__DIR__) . '/public/assets/img/login-logo/government.png';
        $this->SetMargins(10, 10, 10); $this->SetAutoPageBreak(true, 22); $this->AliasNbPages('{nb}');
        $this->SetTitle($this->t($reportTitle)); $this->SetAuthor($this->t($signer['name'])); $this->SetCreator('PRIMIS');
    }

    /** UTF-8 -> Latin-1 (FPDF core fonts). Unsupported characters become "?" instead of breaking the file. */
    public function t(?string $s): string
    {
        $s = (string)$s;
        $s = strtr($s, ["\u{2013}" => '-', "\u{2014}" => '-', "\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"', "\u{2026}" => '...', "\u{00A0}" => ' ']);
        $o = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $s);
        return $o === false ? mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8') : $o;
    }

    public function Header(): void
    {
        $first = $this->PageNo() === 1;
        if (is_file($this->logo)) $this->Image($this->logo, 10, 8, $first ? 15 : 10);
        $x = $first ? 28 : 23;
        $this->SetXY($x, 8); $this->SetTextColor(...$this->navy);
        $this->SetFont('Helvetica', 'B', $first ? 13 : 10); $this->Cell(0, 5.5, $this->t('UNITED REPUBLIC OF TANZANIA'), 0, 2);
        $this->SetFont('Helvetica', '', $first ? 10 : 8.5); $this->Cell(0, 4.5, $this->t($this->orgLine . '  |  PRIMIS - ' . $this->module), 0, 2);
        if ($first) { $this->SetFont('Helvetica', 'B', 15); $this->SetTextColor(...$this->blue); $this->Cell(0, 7, $this->t(mb_strtoupper($this->reportTitle)), 0, 2); }
        else { $this->SetFont('Helvetica', 'B', 9); $this->SetTextColor(...$this->blue); $this->Cell(0, 4.5, $this->t($this->reportTitle), 0, 2); }
        $y = $first ? 30 : 22;
        $this->SetDrawColor(...$this->navy); $this->SetLineWidth(0.7); $this->Line(10, $y, 287, $y);
        $this->SetDrawColor(...$this->blue); $this->SetLineWidth(0.25); $this->Line(10, $y + 1.1, 287, $y + 1.1);
        $this->SetY($y + 4);
        if (!$first && $this->heads) $this->tableHead();
    }

    public function Footer(): void
    {
        $this->SetY(-14);
        $this->SetDrawColor(...$this->line); $this->SetLineWidth(0.2); $this->Line(10, $this->GetY(), 287, $this->GetY());
        $this->SetFont('Helvetica', '', 7.5); $this->SetTextColor(100, 116, 139);
        $who = $this->signer['name'] . ($this->signer['title'] !== '' ? ', ' . $this->signer['title'] : '');
        $this->SetXY(10, -12.5); $this->Cell(190, 4, $this->t('Downloaded by: ' . $who . '  |  ' . $this->generated), 0, 0, 'L');
        $this->SetFont('Helvetica', 'B', 8.5); $this->SetTextColor(...$this->navy);
        $this->Cell(87, 4, $this->t('Page ' . $this->PageNo() . ' of {nb}'), 0, 0, 'R');
        $this->SetXY(10, -8.5); $this->SetFont('Helvetica', 'I', 7); $this->SetTextColor(148, 163, 184);
        $this->Cell(0, 4, $this->t('Confidential - for official use only. ' . $this->reportTitle), 0, 0, 'L');
    }

    /** "Label: value" grid for the active filters. */
    public function filterBox(array $labels): void
    {
        $this->SetFillColor(...$this->soft); $this->SetDrawColor(...$this->line);
        $this->SetFont('Helvetica', 'B', 9); $this->SetTextColor(...$this->navy);
        $this->Cell(277, 6, $this->t('REPORT PARAMETERS'), 'LTR', 1, 'L', true);
        $per = 3; $w = 277 / $per; $i = 0; $this->SetFont('Helvetica', '', 8.5);
        $items = array_chunk($labels, $per, true);
        foreach ($items as $ri => $chunk) {
            $last = $ri === count($items) - 1; $x0 = $this->GetX(); $y0 = $this->GetY();
            $this->SetFillColor(255, 255, 255);
            $this->Cell(277, 6, '', ($last ? 'LRB' : 'LR'), 0, 'L', true);
            $this->SetXY($x0, $y0); $k = 0;
            foreach ($chunk as $lab => $val) {
                $this->SetX($x0 + $k * $w + 2); $this->SetTextColor(100, 116, 139); $this->Cell(24, 6, $this->t($lab . ':'), 0, 0);
                $this->SetTextColor(...$this->navy); $this->SetFont('Helvetica', 'B', 8.5); $this->Cell($w - 26, 6, $this->t($val), 0, 0); $this->SetFont('Helvetica', '', 8.5); $k++;
            }
            $this->SetXY($x0, $y0 + 6);
        }
        $this->Ln(4);
    }

    /** Row of KPI boxes: [[label, value], ...]. */
    public function kpis(array $items): void
    {
        $n = count($items); $gap = 4; $w = (277 - $gap * ($n - 1)) / $n; $y = $this->GetY(); $x = 10;
        foreach ($items as $k => [$label, $value]) {
            $bx = $x + $k * ($w + $gap);
            $this->SetFillColor(...$this->soft); $this->SetDrawColor(...$this->line); $this->Rect($bx, $y, $w, 16, 'DF');
            $this->SetFillColor(...$this->blue); $this->Rect($bx, $y, 1.6, 16, 'F');
            $this->SetXY($bx + 4, $y + 2); $this->SetFont('Helvetica', 'B', 15); $this->SetTextColor(...$this->navy); $this->Cell($w - 6, 7, $this->t((string)$value), 0, 2);
            $this->SetFont('Helvetica', '', 8); $this->SetTextColor(100, 116, 139); $this->Cell($w - 6, 4.5, $this->t($label), 0, 0);
        }
        $this->SetY($y + 20);
    }

    /** Small two-column summary table (label / count / %). */
    public function miniTable(string $caption, array $data, int $total, float $x, float $w): float
    {
        $y = $this->GetY();
        $this->SetXY($x, $y); $this->SetFillColor(...$this->navy); $this->SetTextColor(255, 255, 255); $this->SetFont('Helvetica', 'B', 8.5);
        $this->Cell($w - 30, 6, $this->t($caption), 1, 0, 'L', true); $this->Cell(14, 6, 'Count', 1, 0, 'C', true); $this->Cell(16, 6, '%', 1, 1, 'C', true);
        $this->SetFont('Helvetica', '', 8.5); $z = false;
        foreach ($data as $k => $v) {
            $this->SetX($x); $this->SetFillColor($z ? 247 : 255, $z ? 250 : 255, $z ? 253 : 255); $this->SetTextColor(...$this->navy);
            $this->Cell($w - 30, 5.5, $this->t((string)$k), 1, 0, 'L', true); $this->Cell(14, 5.5, (string)$v, 1, 0, 'C', true);
            $this->Cell(16, 5.5, $total ? number_format($v * 100 / $total, 1) . '%' : '-', 1, 1, 'C', true); $z = !$z;
        }
        return $this->GetY();
    }

    public function sectionTitle(string $text): void
    {
        $this->CheckPageBreak(18);
        $this->SetFont('Helvetica', 'B', 10.5); $this->SetTextColor(...$this->navy); $this->Cell(0, 7, $this->t($text), 0, 1);
        $this->SetDrawColor(...$this->blue); $this->SetLineWidth(0.4); $this->Line(10, $this->GetY(), 40, $this->GetY()); $this->SetLineWidth(0.2); $this->Ln(2);
    }

    public function setTable(array $heads, array $widths, array $aligns): void { $this->heads = $heads; $this->widths = $widths; $this->aligns = $aligns; }

    private function tableHead(): void
    {
        $this->SetFillColor(...$this->navy); $this->SetTextColor(255, 255, 255); $this->SetDrawColor(...$this->navy); $this->SetFont('Helvetica', 'B', 8);
        foreach ($this->heads as $i => $h) $this->Cell($this->widths[$i], 7, $this->t($h), 1, 0, 'C', true);
        $this->Ln(); $this->SetTextColor(...$this->navy);
    }

    public function tableStart(): void { $this->CheckPageBreak(24); $this->tableHead(); }

    public function CheckPageBreak(float $h): void { if ($this->GetY() + $h > $this->PageBreakTrigger) $this->AddPage($this->CurOrientation); }

    private function nbLines(float $w, string $txt): int
    {
        $cw = $this->CurrentFont['cw']; $wmax = ($w - 2 * $this->cMargin) * 1000 / $this->FontSize;
        $s = str_replace("\r", '', $txt); $nb = strlen($s); if ($nb > 0 && $s[$nb - 1] === "\n") $nb--;
        $sep = -1; $i = 0; $j = 0; $l = 0; $nl = 1;
        while ($i < $nb) {
            $c = $s[$i];
            if ($c === "\n") { $i++; $sep = -1; $j = $i; $l = 0; $nl++; continue; }
            if ($c === ' ') $sep = $i;
            $l += $cw[$c] ?? 500;
            if ($l > $wmax) {
                if ($sep === -1) { if ($i === $j) $i++; } else $i = $sep + 1;
                $sep = -1; $j = $i; $l = 0; $nl++;
            } else $i++;
        }
        return $nl;
    }

    /** One data row with wrapping cells; $zebra alternates the background. */
    public function tableRow(array $cells, bool $zebra, ?array $statusColour = null): void
    {
        $this->SetFont('Helvetica', '', 8);
        $cells = array_map(fn($c) => $this->t((string)$c), $cells);
        $nl = 1; foreach ($cells as $i => $c) $nl = max($nl, $this->nbLines($this->widths[$i], $c));
        $h = 4.6 * $nl + 1.6;
        $this->CheckPageBreak($h);
        $x = $this->GetX(); $y = $this->GetY();
        $this->SetDrawColor(...$this->line); $this->SetTextColor(...$this->navy);
        foreach ($cells as $i => $c) {
            $w = $this->widths[$i];
            $this->SetFillColor($zebra ? 247 : 255, $zebra ? 250 : 255, $zebra ? 253 : 255);
            $this->Rect($x, $y, $w, $h, 'DF');
            if ($statusColour && $i === $statusColour['col']) { $this->SetTextColor(...$statusColour['rgb']); $this->SetFont('Helvetica', 'B', 8); }
            $this->SetXY($x, $y + 0.8);
            $this->MultiCell($w, 4.6, $c, 0, $this->aligns[$i] ?? 'L');
            if ($statusColour && $i === $statusColour['col']) { $this->SetTextColor(...$this->navy); $this->SetFont('Helvetica', '', 8); }
            $x += $w;
        }
        $this->SetXY(10, $y + $h);
    }

    /**
     * One row of a grouped table (e.g. objective / target / activity / line): its own fill colour, font style and size,
     * the first cell indented by $indent mm, an optional thicker blue line above, and $redCol (>= 0) printed in bold red.
     */
    public function styledRow(array $cells, array $fill, string $style, float $size, float $indent, bool $ruleAbove = false, int $redCol = -1): void
    {
        $this->SetFont('Helvetica', $style, $size);
        $cells = array_map(fn($c) => $this->t((string)$c), $cells);
        $lh = $size * 0.5;
        // measured 1.5 mm narrower than drawn, so a line that only just fits still gets room for wrapping
        $nl = 1; foreach ($cells as $i => $c) $nl = max($nl, $this->nbLines($this->widths[$i] - ($i === 0 ? $indent : 0) - 1.5, $c));
        $h = $lh * $nl + 2;
        $this->CheckPageBreak($h);
        $x = $this->GetX(); $y = $this->GetY();
        $this->SetDrawColor(...$this->line);
        foreach ($cells as $i => $c) {
            $w = $this->widths[$i];
            $this->SetFillColor(...$fill); $this->Rect($x, $y, $w, $h, 'DF');
            $this->SetTextColor(...($i === $redCol ? [185, 28, 28] : $this->navy));
            $this->SetFont('Helvetica', $i === $redCol ? 'B' : $style, $size);
            $pad = $i === 0 ? $indent : 0;
            $this->SetXY($x + $pad, $y + 1);
            $this->MultiCell($w - $pad, $lh, $c, 0, $this->aligns[$i] ?? 'L');
            $x += $w;
        }
        if ($ruleAbove) { $this->SetDrawColor(...$this->blue); $this->SetLineWidth(0.5); $this->Line(10, $y, 10 + array_sum($this->widths), $y); $this->SetLineWidth(0.2); }
        $this->SetTextColor(...$this->navy); $this->SetXY(10, $y + $h);
    }

    /** Bold, larger subtotal row: the label spans every column before the amounts. */
    public function subtotalRow(string $label, array $amounts): void
    {
        $n = count($amounts); $lead = count($this->widths) - $n; $h = 8;
        $this->CheckPageBreak($h);
        $x = $this->GetX(); $y = $this->GetY(); $lw = array_sum(array_slice($this->widths, 0, $lead));
        $this->SetDrawColor(...$this->line); $this->SetFillColor(224, 236, 250); $this->SetTextColor(...$this->navy); $this->SetFont('Helvetica', 'B', 9.5);
        $this->SetXY($x, $y); $this->Cell($lw, $h, $this->t($label), 1, 0, 'L', true);
        foreach ($amounts as $k => $v) $this->Cell($this->widths[$lead + $k], $h, $this->t((string)$v), 1, 0, 'R', true);
        $this->SetXY($x, $y + $h); $this->SetFont('Helvetica', '', 8);
    }

    /** Sign-off block: who downloaded, role/title, date and the signature (image if stored, otherwise a signing line). */
    public function signOff(): void
    {
        $this->heads = [];   // no repeated table header above the sign-off block
        $this->CheckPageBreak(52); $this->Ln(6);
        $y = $this->GetY();
        $this->SetFillColor(...$this->soft); $this->SetDrawColor(...$this->line); $this->Rect(10, $y, 277, 42, 'DF');
        $this->SetFillColor(...$this->navy); $this->Rect(10, $y, 277, 6.5, 'F');
        $this->SetXY(13, $y + 0.8); $this->SetFont('Helvetica', 'B', 9); $this->SetTextColor(255, 255, 255); $this->Cell(120, 5, $this->t('REPORT DOWNLOADED AND CERTIFIED BY'), 0, 0);
        $rows = [['Name', $this->signer['name']], ['Title', $this->signer['title'] !== '' ? $this->signer['title'] : $this->signer['role']], ['Department', $this->signer['department'] ?: '-'], ['Date & time', $this->generated]];
        $yy = $y + 10;
        foreach ($rows as [$k, $v]) {
            $this->SetXY(13, $yy); $this->SetFont('Helvetica', '', 8.5); $this->SetTextColor(100, 116, 139); $this->Cell(26, 5.5, $this->t($k . ':'), 0, 0);
            $this->SetFont('Helvetica', 'B', 9.5); $this->SetTextColor(...$this->navy); $this->Cell(100, 5.5, $this->t($v), 0, 0); $yy += 7.5;
        }
        // signature area
        $sx = 175; $sw = 100;
        $this->SetXY($sx, $y + 9); $this->SetFont('Helvetica', '', 8.5); $this->SetTextColor(100, 116, 139); $this->Cell($sw, 5, $this->t('Signature:'), 0, 0);
        if (!empty($this->signer['signature']) && is_file($this->signer['signature'])) {
            try { $this->Image($this->signer['signature'], $sx + 14, $y + 11, 0, 17); } catch (Throwable $e) { /* unreadable image: fall back to the line */ }
        }
        $this->SetDrawColor(...$this->navy); $this->SetLineWidth(0.4); $this->Line($sx, $y + 32, $sx + $sw, $y + 32); $this->SetLineWidth(0.2);
        $this->SetXY($sx, $y + 33); $this->SetFont('Helvetica', 'B', 8.5); $this->SetTextColor(...$this->navy);
        $this->Cell($sw, 4.5, $this->t($this->signer['name']), 0, 2, 'C'); $this->SetFont('Helvetica', '', 7.5); $this->SetTextColor(100, 116, 139);
        $this->Cell($sw, 4, $this->t($this->signer['title'] !== '' ? $this->signer['title'] : $this->signer['role']), 0, 0, 'C');
        $this->SetY($y + 44);
    }
}
