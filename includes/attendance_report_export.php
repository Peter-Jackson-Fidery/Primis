<?php
declare(strict_types=1);
require_once __DIR__ . '/attendance.php';
require_once __DIR__ . '/helpdesk_reports.php';   // hr_signer()
require_once __DIR__ . '/xlsx_writer.php';
require_once __DIR__ . '/pdf_report.php';

function att_report_title(): string { return 'Attendance Report'; }

/** Parameter labels shown at the top of the report. */
function att_report_labels(PDO $pdo, string $from, string $to, int $dept, int $emp): array
{
    $l = ['Period' => date('d M Y', strtotime($from)) . ' to ' . date('d M Y', strtotime($to)), 'Department' => 'All departments', 'Employee' => 'All employees'];
    if ($dept) { $s = $pdo->prepare('SELECT name FROM departments WHERE id=?'); $s->execute([$dept]); $l['Department'] = (string)($s->fetchColumn() ?: 'All departments'); }
    if ($emp) { $s = $pdo->prepare("SELECT TRIM(CONCAT_WS(' ', firstname, NULLIF(middlename,''), surname)) FROM employees WHERE id=?"); $s->execute([$emp]); $l['Employee'] = (string)($s->fetchColumn() ?: 'All employees'); }
    return $l;
}

function att_report_totals(array $rows): array
{
    $t = ['present' => 0, 'late' => 0, 'absent' => 0, 'leave' => 0, 'minutes' => 0, 'working' => 0, 'incomplete' => 0, 'extra' => 0];
    foreach ($rows as $r) foreach ($t as $k => $_) $t[$k] += $r['sum'][$k];
    $due = $t['working'] - $t['leave']; $t['rate'] = $due > 0 ? round($t['present'] * 100 / $due, 1) : null;
    return $t;
}

function att_build_pdf(array $labels, array $att, array $signer): string
{
    $rows = $att['rows']; $t = att_report_totals($rows);
    $pdf = new PrimisPdfReport(att_report_title(), $signer, 'Pwani Regional Secretariat', 'Attendance');
    $pdf->AddPage();
    $pdf->filterBox($labels);
    $pdf->kpis([['Employees', count($rows)], ['Attendance rate', $t['rate'] === null ? '-' : number_format($t['rate'], 1) . '%'], ['Late arrivals', $t['late']], ['Absent days', $t['absent']], ['Leave days', $t['leave']]]);
    $pdf->sectionTitle('Attendance summary per employee (' . count($rows) . ')');
    $pdf->setTable(['#', 'Employee', 'Check no.', 'Department', 'Work days', 'Present', 'Late', 'Absent', 'Leave', 'Incomplete', 'Extra days', 'Hours', 'Rate'],
                   [8, 48, 24, 42, 18, 16, 14, 16, 14, 18, 16, 17, 26], ['C', 'L', 'L', 'L', 'C', 'C', 'C', 'C', 'C', 'C', 'C', 'C', 'C']);
    $pdf->tableStart();
    if (!$rows) { $pdf->SetFont('Helvetica', 'I', 9); $pdf->Cell(277, 9, 'No enrolled employees match the selected filters.', 1, 1, 'C'); }
    foreach ($rows as $i => $r) {
        $s = $r['sum'];
        $pdf->tableRow([$i + 1, $r['name'], $r['check_no'], $r['department'] ?: '-', $s['working'], $s['present'], $s['late'], $s['absent'], $s['leave'], $s['incomplete'], $s['extra'], att_hm((int)$s['minutes']), $s['rate'] === null ? '-' : number_format((float)$s['rate'], 1) . '%'], $i % 2 === 1);
    }
    $pdf->signOff();
    return $pdf->Output('S');
}

function att_build_xlsx(string $path, array $labels, array $att, array $signer): void
{
    $X = 'XlsxWriter'; $N = 13; $now = date('d M Y, H:i'); $rows = $att['rows']; $tot = att_report_totals($rows);
    $who = $signer['name'] . ($signer['title'] !== '' ? ', ' . $signer['title'] : '');
    $t = []; $merges = [];
    $add = static function (array $spec, ?float $h = null) use (&$t, &$merges, $N): int {
        $r = count($t) + 1; $row = array_fill(0, $N, []);
        foreach ($spec as $c => $d) {
            $ci = ord($c) - 65; $row[$ci] = ['v' => $d[0], 's' => $d[1]];
            if (isset($d[2])) { [$a, $b] = explode(':', $d[2]); for ($k = ord($a) - 64; $k <= ord($b) - 65; $k++) $row[$k] = ['s' => $d[1]]; $merges[] = $a . $r . ':' . $b . $r; }
        }
        if ($h !== null) $row = ['_h' => $h] + $row;
        $t[] = $row; return $r;
    };
    $blank = static function () use ($add) { $add([], 8); };

    $add(['A' => ['UNITED REPUBLIC OF TANZANIA', $X::S_ORG, 'A:M']], 22);
    $add(['A' => ['Pwani Regional Secretariat  |  PRIMIS - Attendance', $X::S_NOTE, 'A:M']], 16);
    $add(['A' => [mb_strtoupper(att_report_title()), $X::S_RTITLE, 'A:M']], 26);
    $blank();
    $add(['A' => ['REPORT PARAMETERS', $X::S_HEAD, 'A:M']], 20);
    $add(['A' => ['Period', $X::S_LABEL, 'A:B'], 'C' => [$labels['Period'], $X::S_VALUE, 'C:D'], 'E' => ['Department', $X::S_LABEL, 'E:F'], 'G' => [$labels['Department'], $X::S_VALUE, 'G:I'], 'J' => ['Employee', $X::S_LABEL], 'K' => [$labels['Employee'], $X::S_VALUE, 'K:M']], 18);
    $blank();
    $k = [['Employees', count($rows)], ['Attendance rate', $tot['rate'] === null ? '-' : number_format($tot['rate'], 1) . '%'], ['Late arrivals', $tot['late']], ['Absent days', $tot['absent']]];
    $kc = [['A', 'A:C'], ['D', 'D:F'], ['G', 'G:I'], ['J', 'J:M']]; $v = []; $l = [];
    foreach ($k as $i => [$lab, $val]) { [$c, $rg] = $kc[$i]; $v[$c] = [$val, $X::S_KPI, $rg]; $l[$c] = [$lab, $X::S_KPILAB, $rg]; }
    $add($v, 30); $add($l, 18); $blank();

    $add(['A' => ['ATTENDANCE SUMMARY PER EMPLOYEE (' . count($rows) . ')', $X::S_SUB, 'A:M']], 22);
    $hRow = count($t) + 1;
    $t[] = ['_h' => 22] + array_map(fn($h) => ['v' => $h, 's' => $X::S_HEAD], ['#', 'Employee', 'Check no.', 'Department', 'Work days', 'Present', 'Late', 'Absent', 'Leave', 'Incomplete', 'Extra days', 'Hours', 'Rate']);
    foreach ($rows as $i => $r) {
        $z = $i % 2 === 1; $c = $z ? $X::S_CELL_Z : $X::S_CELL; $cc = $z ? $X::S_CELL_CZ : $X::S_CELL_C; $s = $r['sum'];
        $t[] = [['v' => $i + 1, 's' => $cc], ['v' => $r['name'], 's' => $c], ['v' => $r['check_no'], 's' => $c], ['v' => $r['department'] ?: '-', 's' => $c],
            ['v' => $s['working'], 's' => $cc], ['v' => $s['present'], 's' => $cc], ['v' => $s['late'], 's' => $cc], ['v' => $s['absent'], 's' => $cc], ['v' => $s['leave'], 's' => $cc], ['v' => $s['incomplete'], 's' => $cc], ['v' => $s['extra'], 's' => $cc],
            ['v' => att_hm((int)$s['minutes']), 's' => $cc], ['v' => $s['rate'] === null ? '-' : number_format((float)$s['rate'], 1) . '%', 's' => $cc]];
    }
    $lastData = count($t);
    if (!$rows) $add(['A' => ['No enrolled employees match the selected filters.', $X::S_CELL_C, 'A:M']], 22);
    $blank();
    $add(['A' => ['REPORT DOWNLOADED AND CERTIFIED BY', $X::S_HEAD, 'A:M']], 20);
    foreach ([['Name', $signer['name']], ['Title', $signer['title'] !== '' ? $signer['title'] : $signer['role']], ['Department', $signer['department'] ?: '-'], ['Date & time', $now]] as [$lab, $val])
        $add(['A' => [$lab, $X::S_LABEL, 'A:B'], 'C' => [$val, $X::S_VALUE, 'C:F']], 18);
    $sigRow = $add(['A' => ['Signature', $X::S_LABEL, 'A:B'], 'C' => ['', $X::S_VALUE, 'C:F']], 46);
    $img = $signer['signature'] ? ['path' => $signer['signature'], 'col' => 2, 'row' => $sigRow - 1, 'w' => 150, 'h' => 56] : null;

    $w = new XlsxWriter();
    $w->addSheet('Attendance', $t, ['widths' => [6, 32, 16, 28, 11, 10, 8, 9, 8, 13, 11, 10, 10], 'merges' => $merges, 'filter' => 'A' . $hRow . ':M' . max($hRow, $lastData), 'repeat' => $hRow,
        'landscape' => true, 'header' => 'PRIMIS - ' . att_report_title(), 'footer' => 'Downloaded by ' . $who . ' | ' . $now, 'image' => $img]);
    $w->save($path);
}

/* ---------------------------------------------------------------- "my report": one employee, day by day */

function att_my_title(): string { return 'My Attendance Report'; }

function att_my_labels(array $row, string $from, string $to): array
{
    return ['Period' => date('d M Y', strtotime($from)) . ' to ' . date('d M Y', strtotime($to)), 'Employee' => $row['name'], 'Check no.' => (string)$row['check_no'],
            'Department' => (string)($row['department'] ?: '-'), 'Schedule' => $row['schedule'] . ' (' . $row['start'] . '-' . $row['end'] . ')'];
}

function att_my_pdf(array $labels, array $row, array $signer): string
{
    $s = $row['sum'];
    $pdf = new PrimisPdfReport(att_my_title(), $signer, 'Pwani Regional Secretariat', 'Attendance');
    $pdf->AddPage(); $pdf->filterBox($labels);
    $pdf->kpis([['Days present', $s['present']], ['Days late', $s['late']], ['Days absent', $s['absent']], ['Leave days', $s['leave']], ['Attendance rate', $s['rate'] === null ? '-' : number_format((float)$s['rate'], 1) . '%']]);
    $pdf->sectionTitle('Day by day');
    $pdf->setTable(['Date', 'Day', 'Check-in', 'Check-out', 'Hours', 'Status', 'Remarks'], [30, 20, 24, 24, 22, 32, 125], ['C', 'C', 'C', 'C', 'C', 'C', 'L']);
    $pdf->tableStart(); $i = 0;
    foreach ($row['days'] as $d) {
        if ($d['status'] === '') continue;
        $pdf->tableRow([date('d M Y', strtotime($d['date'])), date('D', strtotime($d['date'])), $d['in'] ?? '-', $d['out'] ?? '-', $d['minutes'] ? att_hm((int)$d['minutes']) : '-', $d['status'], $d['note']], $i++ % 2 === 1);
    }
    $pdf->signOff();
    return $pdf->Output('S');
}

function att_my_xlsx(string $path, array $labels, array $row, array $signer): void
{
    $X = 'XlsxWriter'; $N = 7; $now = date('d M Y, H:i'); $s = $row['sum']; $t = []; $merges = [];
    $who = $signer['name'] . ($signer['title'] !== '' ? ', ' . $signer['title'] : '');
    $add = static function (array $spec, ?float $h = null) use (&$t, &$merges, $N): int {
        $r = count($t) + 1; $rw = array_fill(0, $N, []);
        foreach ($spec as $c => $d) {
            $rw[ord($c) - 65] = ['v' => $d[0], 's' => $d[1]];
            if (isset($d[2])) { [$a, $b] = explode(':', $d[2]); for ($k = ord($a) - 64; $k <= ord($b) - 65; $k++) $rw[$k] = ['s' => $d[1]]; $merges[] = $a . $r . ':' . $b . $r; }
        }
        if ($h !== null) $rw = ['_h' => $h] + $rw;
        $t[] = $rw; return $r;
    };
    $blank = static function () use ($add) { $add([], 8); };
    $add(['A' => ['UNITED REPUBLIC OF TANZANIA', $X::S_ORG, 'A:G']], 22);
    $add(['A' => ['Pwani Regional Secretariat  |  PRIMIS - Attendance', $X::S_NOTE, 'A:G']], 16);
    $add(['A' => [mb_strtoupper(att_my_title()), $X::S_RTITLE, 'A:G']], 26); $blank();
    $add(['A' => ['REPORT PARAMETERS', $X::S_HEAD, 'A:G']], 20);
    $add(['A' => ['Employee', $X::S_LABEL], 'B' => [$labels['Employee'], $X::S_VALUE, 'B:C'], 'D' => ['Check no.', $X::S_LABEL], 'E' => [$labels['Check no.'], $X::S_VALUE, 'E:G']], 18);
    $add(['A' => ['Department', $X::S_LABEL], 'B' => [$labels['Department'], $X::S_VALUE, 'B:C'], 'D' => ['Period', $X::S_LABEL], 'E' => [$labels['Period'], $X::S_VALUE, 'E:G']], 18);
    $add(['A' => ['Schedule', $X::S_LABEL], 'B' => [$labels['Schedule'], $X::S_VALUE, 'B:G']], 18); $blank();
    $k = [['Days present', $s['present'], 'A', 'A:B'], ['Days late', $s['late'], 'C', null], ['Days absent', $s['absent'], 'D', null], ['Leave days', $s['leave'], 'E', null], ['Attendance rate', $s['rate'] === null ? '-' : number_format((float)$s['rate'], 1) . '%', 'F', 'F:G']];
    $v = []; $l = []; foreach ($k as [$lab, $val, $c, $rg]) { $v[$c] = [$val, $X::S_KPI] + ($rg ? [2 => $rg] : []); $l[$c] = [$lab, $X::S_KPILAB] + ($rg ? [2 => $rg] : []); }
    $add($v, 30); $add($l, 18); $blank();
    $add(['A' => ['DAY BY DAY', $X::S_SUB, 'A:G']], 22);
    $hRow = count($t) + 1;
    $t[] = ['_h' => 22] + array_map(fn($h) => ['v' => $h, 's' => $X::S_HEAD], ['Date', 'Day', 'Check-in', 'Check-out', 'Hours', 'Status', 'Remarks']);
    $i = 0;
    foreach ($row['days'] as $d) {
        if ($d['status'] === '') continue; $z = $i++ % 2 === 1; $c = $z ? $X::S_CELL_Z : $X::S_CELL; $cc = $z ? $X::S_CELL_CZ : $X::S_CELL_C;
        $t[] = [['v' => date('d M Y', strtotime($d['date'])), 's' => $cc], ['v' => date('D', strtotime($d['date'])), 's' => $cc], ['v' => $d['in'] ?? '-', 's' => $cc], ['v' => $d['out'] ?? '-', 's' => $cc], ['v' => $d['minutes'] ? att_hm((int)$d['minutes']) : '-', 's' => $cc], ['v' => $d['status'], 's' => $cc], ['v' => $d['note'], 's' => $c]];
    }
    $lastData = count($t); $blank();
    $add(['A' => ['REPORT DOWNLOADED BY', $X::S_HEAD, 'A:G']], 20);
    foreach ([['Name', $signer['name']], ['Date & time', $now]] as [$lab, $val]) $add(['A' => [$lab, $X::S_LABEL], 'B' => [$val, $X::S_VALUE, 'B:D']], 18);
    $w = new XlsxWriter();
    $w->addSheet('My attendance', $t, ['widths' => [16, 8, 11, 11, 9, 14, 46], 'merges' => $merges, 'filter' => 'A' . $hRow . ':G' . max($hRow, $lastData), 'repeat' => $hRow, 'landscape' => true, 'header' => 'PRIMIS - ' . att_my_title(), 'footer' => 'Downloaded by ' . $who . ' | ' . $now]);
    $w->save($path);
}
