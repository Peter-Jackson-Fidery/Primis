<?php
declare(strict_types=1);
/** Extra duty report: work on weekends / public holidays, and (optionally) long days that run well past the schedule's end time. */
require_once __DIR__ . '/attendance_report_export.php';

const ATT_OT_MIN_MINUTES = 60;   // fallback only; HR sets the real values per schedule (Configuration > Schedules)

function att_extra_title(): string { return 'Extra Duty Report'; }

/**
 * @param string $type all | days (weekend/holiday only) | hours (after hours only)
 * @return array{rows:list<array>, people:list<array>, totals:array}
 */
function att_extra_duty(PDO $pdo, string $from, string $to, array $opt = [], string $type = 'all'): array
{
    $att = att_compute($pdo, $from, $to, $opt);
    $rows = []; $people = [];
    foreach ($att['rows'] as $r) {
        $endMin = (int)substr($r['end'], 0, 2) * 60 + (int)substr($r['end'], 3, 2);
        $p = ['name' => $r['name'], 'check_no' => $r['check_no'], 'department' => $r['department'], 'off_days' => 0, 'after_days' => 0, 'minutes' => 0];
        foreach ($r['days'] as $date => $d) {
            if (!$d['punches'] || $date > date('Y-m-d')) continue;
            $kind = null; $mins = 0; $outMin = $d['out'] ? (int)substr($d['out'], 0, 2) * 60 + (int)substr($d['out'], 3, 2) : null;
            if ($d['kind'] !== 'Working') {
                if ($type === 'hours') continue;
                $min = $d['kind'] === 'Holiday' ? $r['ot_holiday'] : $r['ot_weekend'];
                if ($min > 0 && (int)$d['minutes'] < $min) continue;   // too short (or no check-out) to reach HR's minimum
                $kind = $d['kind'] === 'Holiday' ? 'Public holiday' . ($d['holiday'] !== '' ? ' (' . $d['holiday'] . ')' : '') : date('l', strtotime($date));
                $mins = (int)$d['minutes']; $p['off_days']++;
            } else {
                if ($type === 'days' || $outMin === null || $outMin - $endMin < $r['ot_weekday']) continue;
                $kind = 'After hours'; $mins = $outMin - $endMin; $p['after_days']++;
            }
            $p['minutes'] += $mins;
            $rows[] = ['name' => $r['name'], 'check_no' => $r['check_no'], 'department' => $r['department'], 'date' => $date, 'day' => date('D', strtotime($date)), 'kind' => $kind, 'in' => $d['in'], 'out' => $d['out'], 'minutes' => $mins];
        }
        if ($p['off_days'] || $p['after_days']) $people[] = $p;
    }
    usort($rows, fn($a, $b) => [$a['name'], $a['date']] <=> [$b['name'], $b['date']]);
    $t = ['people' => count($people), 'off_days' => array_sum(array_column($people, 'off_days')), 'after_days' => array_sum(array_column($people, 'after_days')), 'minutes' => array_sum(array_column($people, 'minutes'))];
    return ['rows' => $rows, 'people' => $people, 'totals' => $t];
}

function att_extra_labels(PDO $pdo, string $from, string $to, int $dept, int $emp, string $type): array
{
    $l = att_report_labels($pdo, $from, $to, $dept, $emp);
    $l['Type'] = ['all' => 'Weekend / holiday and after hours', 'days' => 'Weekends and holidays only', 'hours' => 'After hours only'][$type] ?? 'All';
    return $l;
}

function att_extra_pdf(array $labels, array $x, array $signer): string
{
    $pdf = new PrimisPdfReport(att_extra_title(), $signer, 'Pwani Regional Secretariat', 'Attendance');
    $pdf->AddPage(); $pdf->filterBox($labels); $t = $x['totals'];
    $pdf->kpis([['Employees', $t['people']], ['Weekend / holiday days', $t['off_days']], ['After-hours days', $t['after_days']], ['Total extra hours', att_hm((int)$t['minutes'])]]);
    $pdf->sectionTitle('Summary per employee (' . count($x['people']) . ')');
    $pdf->setTable(['#', 'Employee', 'Check no.', 'Department', 'Weekend / holiday days', 'After-hours days', 'Total hours'], [8, 70, 30, 60, 40, 35, 34], ['C', 'L', 'L', 'L', 'C', 'C', 'C']);
    $pdf->tableStart();
    if (!$x['people']) { $pdf->SetFont('Helvetica', 'I', 9); $pdf->Cell(277, 9, 'No extra duty recorded for the selected period.', 1, 1, 'C'); }
    foreach ($x['people'] as $i => $p) $pdf->tableRow([$i + 1, $p['name'], $p['check_no'], $p['department'] ?: '-', $p['off_days'], $p['after_days'], att_hm((int)$p['minutes'])], $i % 2 === 1);
    if ($x['rows']) {
        $pdf->Ln(4); $pdf->sectionTitle('Daily details (' . count($x['rows']) . ')');
        $pdf->setTable(['#', 'Employee', 'Check no.', 'Date', 'Day', 'Type', 'Check-in', 'Check-out', 'Hours'], [8, 70, 26, 26, 22, 50, 20, 20, 35], ['C', 'L', 'L', 'C', 'C', 'L', 'C', 'C', 'C']);
        $pdf->tableStart();
        foreach ($x['rows'] as $i => $r) $pdf->tableRow([$i + 1, $r['name'], $r['check_no'], date('d M Y', strtotime($r['date'])), $r['day'], $r['kind'], $r['in'] ?? '-', $r['out'] ?? 'none', $r['out'] || $r['kind'] === 'After hours' ? att_hm((int)$r['minutes']) : '-'], $i % 2 === 1);
    }
    $pdf->signOff();
    return $pdf->Output('S');
}

function att_extra_xlsx(string $path, array $labels, array $x, array $signer): void
{
    $X = 'XlsxWriter'; $N = 9; $now = date('d M Y, H:i'); $t = []; $merges = [];
    $who = $signer['name'] . ($signer['title'] !== '' ? ', ' . $signer['title'] : '');
    $add = static function (array $spec, ?float $h = null) use (&$t, &$merges, $N): int {
        $r = count($t) + 1; $row = array_fill(0, $N, []);
        foreach ($spec as $c => $d) {
            $row[ord($c) - 65] = ['v' => $d[0], 's' => $d[1]];
            if (isset($d[2])) { [$a, $b] = explode(':', $d[2]); for ($k = ord($a) - 64; $k <= ord($b) - 65; $k++) $row[$k] = ['s' => $d[1]]; $merges[] = $a . $r . ':' . $b . $r; }
        }
        if ($h !== null) $row = ['_h' => $h] + $row;
        $t[] = $row; return $r;
    };
    $blank = static function () use ($add) { $add([], 8); };
    $add(['A' => ['UNITED REPUBLIC OF TANZANIA', $X::S_ORG, 'A:I']], 22);
    $add(['A' => ['Pwani Regional Secretariat  |  PRIMIS - Attendance', $X::S_NOTE, 'A:I']], 16);
    $add(['A' => [mb_strtoupper(att_extra_title()), $X::S_RTITLE, 'A:I']], 26); $blank();
    $add(['A' => ['REPORT PARAMETERS', $X::S_HEAD, 'A:I']], 20);
    $add(['A' => ['Period', $X::S_LABEL, 'A:B'], 'C' => [$labels['Period'], $X::S_VALUE, 'C:E'], 'F' => ['Type', $X::S_LABEL], 'G' => [$labels['Type'], $X::S_VALUE, 'G:I']], 18);
    $add(['A' => ['Department', $X::S_LABEL, 'A:B'], 'C' => [$labels['Department'], $X::S_VALUE, 'C:E'], 'F' => ['Employee', $X::S_LABEL], 'G' => [$labels['Employee'], $X::S_VALUE, 'G:I']], 18); $blank();
    $tt = $x['totals']; $k = [['Employees', $tt['people'], 'A', 'A:B'], ['Weekend / holiday days', $tt['off_days'], 'C', 'C:D'], ['After-hours days', $tt['after_days'], 'E', 'E:F'], ['Total extra hours', att_hm((int)$tt['minutes']), 'G', 'G:I']];
    $v = []; $l = []; foreach ($k as [$lab, $val, $c, $rg]) { $v[$c] = [$val, $X::S_KPI, $rg]; $l[$c] = [$lab, $X::S_KPILAB, $rg]; }
    $add($v, 30); $add($l, 18); $blank();
    $add(['A' => ['SUMMARY PER EMPLOYEE (' . count($x['people']) . ')', $X::S_SUB, 'A:I']], 22);
    $t[] = ['_h' => 30] + array_map(fn($h) => ['v' => $h, 's' => $X::S_HEAD], ['#', 'Employee', 'Check no.', 'Department', 'Weekend / holiday days', 'After-hours days', 'Total hours']);
    foreach ($x['people'] as $i => $p) { $z = $i % 2 === 1; $c = $z ? $X::S_CELL_Z : $X::S_CELL; $cc = $z ? $X::S_CELL_CZ : $X::S_CELL_C;
        $t[] = [['v' => $i + 1, 's' => $cc], ['v' => $p['name'], 's' => $c], ['v' => $p['check_no'], 's' => $c], ['v' => $p['department'] ?: '-', 's' => $c], ['v' => $p['off_days'], 's' => $cc], ['v' => $p['after_days'], 's' => $cc], ['v' => att_hm((int)$p['minutes']), 's' => $cc]]; }
    if (!$x['people']) $add(['A' => ['No extra duty recorded for the selected period.', $X::S_CELL_C, 'A:I']], 22);
    $blank();
    $add(['A' => ['DAILY DETAILS (' . count($x['rows']) . ')', $X::S_SUB, 'A:I']], 22);
    $hRow = count($t) + 1;
    $t[] = ['_h' => 22] + array_map(fn($h) => ['v' => $h, 's' => $X::S_HEAD], ['#', 'Employee', 'Check no.', 'Date', 'Day', 'Type', 'Check-in', 'Check-out', 'Hours']);
    foreach ($x['rows'] as $i => $r) { $z = $i % 2 === 1; $c = $z ? $X::S_CELL_Z : $X::S_CELL; $cc = $z ? $X::S_CELL_CZ : $X::S_CELL_C;
        $t[] = [['v' => $i + 1, 's' => $cc], ['v' => $r['name'], 's' => $c], ['v' => $r['check_no'], 's' => $c], ['v' => date('d M Y', strtotime($r['date'])), 's' => $cc], ['v' => $r['day'], 's' => $cc], ['v' => $r['kind'], 's' => $c],
            ['v' => $r['in'] ?? '-', 's' => $cc], ['v' => $r['out'] ?? 'none', 's' => $cc], ['v' => $r['out'] || $r['kind'] === 'After hours' ? att_hm((int)$r['minutes']) : '-', 's' => $cc]]; }
    $lastData = count($t); $blank();
    $add(['A' => ['REPORT DOWNLOADED AND CERTIFIED BY', $X::S_HEAD, 'A:I']], 20);
    foreach ([['Name', $signer['name']], ['Title', $signer['title'] !== '' ? $signer['title'] : $signer['role']], ['Department', $signer['department'] ?: '-'], ['Date & time', $now]] as [$lab, $val]) $add(['A' => [$lab, $X::S_LABEL, 'A:B'], 'C' => [$val, $X::S_VALUE, 'C:F']], 18);
    $sigRow = $add(['A' => ['Signature', $X::S_LABEL, 'A:B'], 'C' => ['', $X::S_VALUE, 'C:F']], 46);
    $img = $signer['signature'] ? ['path' => $signer['signature'], 'col' => 2, 'row' => $sigRow - 1, 'w' => 150, 'h' => 56] : null;
    $w = new XlsxWriter();
    $w->addSheet('Extra duty', $t, ['widths' => [6, 32, 14, 22, 17, 24, 11, 11, 10], 'merges' => $merges, 'filter' => 'A' . $hRow . ':I' . max($hRow, $lastData), 'repeat' => $hRow, 'landscape' => true, 'header' => 'PRIMIS - ' . att_extra_title(), 'footer' => 'Downloaded by ' . $who . ' | ' . $now, 'image' => $img]);
    $w->save($path);
}
