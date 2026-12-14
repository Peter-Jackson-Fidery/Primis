<?php
declare(strict_types=1);
require_once __DIR__ . '/helpdesk_reports.php';
require_once __DIR__ . '/xlsx_writer.php';
require_once __DIR__ . '/pdf_report.php';

const HR_STATUS_RGB = ['Open' => [37, 99, 235], 'Assigned' => [124, 58, 237], 'In Progress' => [217, 119, 6], 'Pending' => [180, 83, 9], 'Resolved' => [22, 163, 74], 'Closed' => [71, 85, 105], 'Cancelled' => [185, 28, 28]];

/** Build the formal PDF and return its binary string. */
function hr_build_pdf(array $f, array $rows, array $sum, array $labels, array $signer, bool $truncated): string
{
    $pdf = new PrimisPdfReport(hr_title(), $signer);
    $pdf->AddPage();
    $pdf->filterBox($labels);
    $open = $sum['by_status']['Open'] + $sum['by_status']['Assigned'] + $sum['by_status']['In Progress'] + $sum['by_status']['Pending'];
    $pdf->kpis([['Total tickets', $sum['total']], ['Resolved / Closed', $sum['resolved']], ['Still active', $open],
                ['Avg. hours to resolve', $sum['avg_hours'] === null ? '-' : number_format((float)$sum['avg_hours'], 1)]]);
    $pdf->sectionTitle('Summary');
    $y0 = $pdf->GetY();
    $y1 = $pdf->miniTable('Status', array_filter($sum['by_status'], fn($v) => $v > 0) ?: ['No tickets' => 0], $sum['total'], 10, 90);
    $pdf->SetY($y0);
    $y2 = $pdf->miniTable('Priority', array_filter($sum['by_priority'], fn($v) => $v > 0) ?: ['No tickets' => 0], $sum['total'], 105, 80);
    $pdf->SetY($y0);
    $y3 = $pdf->miniTable('Category (top 8)', array_slice($sum['by_category'], 0, 8, true) ?: ['No tickets' => 0], $sum['total'], 190, 97);
    $pdf->SetY(max($y1, $y2, $y3) + 5);

    $pdf->sectionTitle('Detailed ticket listing (' . count($rows) . ')');
    $pdf->setTable(['#', 'Ticket No.', 'Created', 'Subject', 'Category', 'Priority', 'Status', 'Requester', 'Dept.', 'Assigned agent', 'Hrs'],
                   [8, 26, 22, 56, 30, 17, 20, 36, 16, 32, 14], ['C', 'L', 'C', 'L', 'L', 'C', 'C', 'L', 'C', 'L', 'C']);
    $pdf->tableStart();
    if (!$rows) {
        $pdf->SetFont('Helvetica', 'I', 9); $pdf->Cell(277, 9, 'No tickets match the selected filters.', 1, 1, 'C');
    }
    foreach ($rows as $i => $r) {
        $pdf->tableRow([$i + 1, $r['ticket_number'], date('d M Y', strtotime((string)$r['created_at'])), $r['subject'], $r['category'] ?: '-', $r['priority'], $r['status'],
            $r['requester'] ?: '-', $r['department'] ?: '-', $r['agent'], $r['hours_to_resolve'] === null ? '-' : number_format((float)$r['hours_to_resolve'], 1)],
            $i % 2 === 1, ['col' => 6, 'rgb' => HR_STATUS_RGB[$r['status']] ?? [11, 33, 66]]);
    }
    if ($truncated) { $pdf->Ln(2); $pdf->SetFont('Helvetica', 'I', 8); $pdf->Cell(0, 5, 'Note: only the first ' . HR_MAX_ROWS . ' tickets are listed. Narrow the date range to see the rest.', 0, 1); }
    $pdf->signOff();
    return $pdf->Output('S');
}

/** Build the .xlsx file at $path - one sheet laid out like the PDF report (letterhead, parameters, key figures, summary tables, listing, sign-off). */
function hr_build_xlsx(string $path, array $f, array $rows, array $sum, array $labels, array $signer, bool $truncated): void
{
    $X = 'XlsxWriter'; $now = date('d M Y, H:i'); $N = 11;
    $who = $signer['name'] . ($signer['title'] !== '' ? ', ' . $signer['title'] : '');
    $hdr = 'PRIMIS - ' . hr_title(); $ftr = 'Downloaded by ' . $who . ' | ' . $now;
    $col = static fn(string $c): int => ord($c) - 65;
    $t = []; $merges = [];
    /** Add a row from [ 'A' => [value, style, 'A:D' merge range optional] ]; every column is padded so borders/fills render. */
    $add = static function (array $spec, ?float $h = null) use (&$t, &$merges, $N, $col): int {
        $r = count($t) + 1; $row = array_fill(0, $N, []);
        foreach ($spec as $c => $d) {
            [$v, $s] = $d; $row[$col((string)$c)] = ['v' => $v, 's' => $s];
            if (isset($d[2])) { [$a, $b] = explode(':', $d[2]); for ($k = $col($a) + 1; $k <= $col($b); $k++) $row[$k] = ['s' => $s]; $merges[] = $a . $r . ':' . $b . $r; }
        }
        if ($h !== null) $row = ['_h' => $h] + $row;
        $t[] = $row; return $r;
    };
    $blank = static function () use ($add) { $add([], 8); };

    /* ---- letterhead ---- */
    $add(['A' => ['UNITED REPUBLIC OF TANZANIA', $X::S_ORG, 'A:K']], 22);
    $add(['A' => ['Pwani Regional Secretariat  |  PRIMIS - Help Desk', $X::S_NOTE, 'A:K']], 16);
    $add(['A' => [mb_strtoupper(hr_title()), $X::S_RTITLE, 'A:K']], 26);
    $blank();

    /* ---- report parameters (3 per row) ---- */
    $add(['A' => ['REPORT PARAMETERS', $X::S_HEAD, 'A:K']], 20);
    $slots = [['A', 'A:B', 'C', 'C:D'], ['E', 'E:F', 'G', 'G:H'], ['I', 'I:I', 'J', 'J:K']];
    foreach (array_chunk($labels, 3, true) as $chunk) {
        $spec = []; $k = 0;
        foreach ($chunk as $lab => $val) { [$lc, $lr, $vc, $vr] = $slots[$k++]; $spec[$lc] = [$lab, $X::S_LABEL] + [2 => $lr]; $spec[$vc] = [$val, $X::S_VALUE, $vr]; }
        foreach ($spec as $c => &$d) if (($d[2] ?? '') !== '' && explode(':', $d[2])[0] === explode(':', $d[2])[1]) unset($d[2]);
        unset($d);
        $add($spec, 18);
    }
    $blank();

    /* ---- key figures ---- */
    $open = $sum['by_status']['Open'] + $sum['by_status']['Assigned'] + $sum['by_status']['In Progress'] + $sum['by_status']['Pending'];
    $k = [['Total tickets', $sum['total']], ['Resolved / Closed', $sum['resolved']], ['Still active', $open], ['Avg. hours to resolve', $sum['avg_hours'] === null ? '-' : number_format((float)$sum['avg_hours'], 1)]];
    $kc = [['A', 'A:C'], ['D', null], ['E', 'E:G'], ['H', 'H:K']];
    $v = []; $l = [];
    foreach ($k as $i => [$lab, $val]) { [$c, $rg] = $kc[$i]; $v[$c] = [$val, $X::S_KPI] + ($rg ? [2 => $rg] : []); $l[$c] = [$lab, $X::S_KPILAB] + ($rg ? [2 => $rg] : []); }
    $add($v, 30); $add($l, 18);
    $blank();

    /* ---- summary tables ---- */
    $add(['A' => ['SUMMARY', $X::S_SUB, 'A:K']], 22);
    $mini = static function (array $caps) use ($add, $X, $sum): void {
        // $caps: list of [caption, data, [labelCol, labelRange|null, countCol, pctCol, pctRange|null]]
        $head = []; $n = 0;
        foreach ($caps as [$cap, $data, $g]) {
            [$lc, $lr, $cc, $pc, $pr] = $g;
            $head[$lc] = [$cap, $X::S_HEAD] + ($lr ? [2 => $lr] : []); $head[$cc] = ['Count', $X::S_HEAD]; $head[$pc] = ['%', $X::S_HEAD] + ($pr ? [2 => $pr] : []);
            $n = max($n, count($data));
        }
        $add($head, 18);
        for ($i = 0; $i < $n; $i++) {
            $spec = []; $z = $i % 2 === 1;
            foreach ($caps as [$cap, $data, $g]) {
                [$lc, $lr, $cc, $pc, $pr] = $g; $keys = array_keys($data);
                if (!isset($keys[$i])) continue;
                $name = (string)$keys[$i]; $cnt = (int)$data[$keys[$i]];
                $spec[$lc] = [$name, $z ? $X::S_CELL_Z : $X::S_CELL] + ($lr ? [2 => $lr] : []);
                $spec[$cc] = [$cnt, $z ? $X::S_CELL_CZ : $X::S_CELL_C];
                $spec[$pc] = [$sum['total'] ? number_format($cnt * 100 / $sum['total'], 1) . '%' : '-', $z ? $X::S_CELL_CZ : $X::S_CELL_C] + ($pr ? [2 => $pr] : []);
            }
            $add($spec);
        }
    };
    $byStatus = array_filter($sum['by_status'], fn($x) => $x > 0) ?: ['No tickets' => 0];
    $byPrio = array_filter($sum['by_priority'], fn($x) => $x > 0) ?: ['No tickets' => 0];
    $byCat = array_slice($sum['by_category'], 0, 8, true) ?: ['No tickets' => 0];
    $mini([['Status', $byStatus, ['A', 'A:D', 'E', 'F', null]], ['Priority', $byPrio, ['H', null, 'I', 'J', 'J:K']]]);
    $blank();
    $mini([['Category (top 8)', $byCat, ['A', 'A:D', 'E', 'F', null]]]);
    $blank();

    /* ---- detailed listing ---- */
    $add(['A' => ['DETAILED TICKET LISTING (' . count($rows) . ')', $X::S_SUB, 'A:K']], 22);
    $heads = ['#', 'Ticket No.', 'Created', 'Subject', 'Category', 'Priority', 'Status', 'Requester', 'Dept.', 'Assigned agent', 'Hrs'];
    $hRow = count($t) + 1;
    $t[] = ['_h' => 22] + array_map(fn($h) => ['v' => $h, 's' => $X::S_HEAD], $heads);
    foreach ($rows as $i => $r) {
        $z = $i % 2 === 1; $c = $z ? $X::S_CELL_Z : $X::S_CELL; $cc = $z ? $X::S_CELL_CZ : $X::S_CELL_C;
        $t[] = [['v' => $i + 1, 's' => $cc], ['v' => $r['ticket_number'], 's' => $c], ['v' => date('d M Y', strtotime((string)$r['created_at'])), 's' => $cc],
            ['v' => $r['subject'], 's' => $c], ['v' => $r['category'] ?: '-', 's' => $c], ['v' => $r['priority'], 's' => $cc], ['v' => $r['status'], 's' => $X::statusStyle((string)$r['status'], $z)],
            ['v' => $r['requester'] ?: '-', 's' => $c], ['v' => $r['department'] ?: '-', 's' => $cc], ['v' => $r['agent'], 's' => $c],
            ['v' => $r['hours_to_resolve'] === null ? '-' : number_format((float)$r['hours_to_resolve'], 1), 's' => $cc]];
    }
    $lastData = count($t);
    if (!$rows) $add(['A' => ['No tickets match the selected filters.', $X::S_CELL_C, 'A:K']], 22);
    if ($truncated) { $blank(); $add(['A' => ['Note: only the first ' . HR_MAX_ROWS . ' tickets are listed. Narrow the date range to see the rest.', $X::S_NOTE, 'A:K']]); }

    /* ---- sign-off ---- */
    $blank();
    $add(['A' => ['REPORT DOWNLOADED AND CERTIFIED BY', $X::S_HEAD, 'A:K']], 20);
    foreach ([['Name', $signer['name']], ['Title', $signer['title'] !== '' ? $signer['title'] : $signer['role']], ['Department', $signer['department'] ?: '-'], ['Date & time', $now]] as [$lab, $val])
        $add(['A' => [$lab, $X::S_LABEL, 'A:B'], 'C' => [$val, $X::S_VALUE, 'C:F']], 18);
    $sigRow = $add(['A' => ['Signature', $X::S_LABEL, 'A:B'], 'C' => ['', $X::S_VALUE, 'C:F']], 46);
    $img = $signer['signature'] ? ['path' => $signer['signature'], 'col' => 2, 'row' => $sigRow - 1, 'w' => 150, 'h' => 56] : null;

    $w = new XlsxWriter();
    $w->addSheet('Report', $t, ['widths' => [6, 18, 17, 46, 24, 11, 13, 28, 13, 26, 12], 'merges' => $merges,
        'filter' => 'A' . $hRow . ':K' . max($hRow, $lastData), 'repeat' => $hRow, 'landscape' => true, 'header' => $hdr, 'footer' => $ftr, 'image' => $img]);
    $w->save($path);
}
