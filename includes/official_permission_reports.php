<?php
declare(strict_types=1);
/**
 * Staff Permissions > Official Permission > Register: the data of the page and its PDF / Excel downloads (one source, same figures).
 * Laid out like the Sick Sheet Register (includes/sicksheet_reports.php): parameters, summary cards, summary per section/unit,
 * details, and the "downloaded and certified by" block. Drafts (never sent) are not in the register.
 */
require_once __DIR__ . '/official_permission.php';
require_once __DIR__ . '/helpdesk_reports.php';   // hr_signer()
require_once __DIR__ . '/xlsx_writer.php';
require_once __DIR__ . '/pdf_report.php';

/** Statuses and report states the register can be filtered on (as shown in the Status and Report columns). */
const OPR_STATUSES = [OP_ST_HOS, OP_ST_RAS, OP_ST_RETURNED, OP_ST_APPROVED, OP_ST_REFUSED, OP_ST_CANCELLED];
const OPR_REPORTS = ['Not attached', 'Waiting for check', 'Accepted', 'Returned', 'Not needed'];

/** Out of office from / to (YYYY-MM-DD, at most one year, default the first day of the month two months ago to the end of next month,
    so trips approved for the coming weeks show too), section/unit (0 = all), status, report. */
function opr_options(array $in): array {
    $ok = static function (string $d): string {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $d : '';
    };
    $from = $ok((string)($in['from'] ?? '')) ?: date('Y-m-01', strtotime('first day of -2 months'));
    $to = $ok((string)($in['to'] ?? '')) ?: date('Y-m-t', strtotime('first day of +1 month'));
    if ($to < $from) $to = $from;
    $max = date('Y-m-d', strtotime($from . ' +1 year -1 day')); if ($to > $max) $to = $max;
    $status = (string)($in['status'] ?? ''); $report = (string)($in['report'] ?? '');
    return ['from' => $from, 'to' => $to, 'department' => max(0, (int)($in['department'] ?? 0)),
        'status' => in_array($status, OPR_STATUSES, true) ? $status : '', 'report' => in_array($report, OPR_REPORTS, true) ? $report : ''];
}

/** The days a request covers: what the decision approved, or what was asked while it is not decided. [days, start, end] */
function opr_days(array $r): array {
    if ((string)$r['status'] === OP_ST_APPROVED) { [$a, $b] = op_approved_range($r); return [(int)($r['ras_days'] ?: ($r['hos_days'] ?: $r['days_requested'])), $a, $b]; }
    return [(int)$r['days_requested'], (string)$r['start_date'], (string)$r['end_date']];
}

/** Who made the final decision and when: [name, date], empty while undecided. */
function opr_decider(array $r): array {
    if ($r['ras_decision']) return [(string)$r['ras_name'], (string)$r['ras_at']];
    if ($r['hos_decision'] && in_array((string)$r['status'], [OP_ST_APPROVED, OP_ST_REFUSED], true)) return [(string)$r['hos_name'], (string)$r['hos_at']];
    return ['', ''];
}

/** A report that is still owed: approved, and not accepted (nor approved before reports were needed). */
function opr_report_owed(array $r): bool {
    return (string)$r['status'] === OP_ST_APPROVED && !in_array($r['report_status'], [OP_RP_ACCEPTED, OP_RP_NOT_NEEDED], true);
}

/** Requests whose days fall in the period (and section/unit, status, report), their counts and the summary per section/unit. */
function opr_data(PDO $pdo, array $o, int $userId, string $order = 'd.name, p.start_date, p.id'): array {
    // the approved days when decided, else the days asked, overlap the period; employees of the user's work station only
    $where = "p.status<>'" . OP_ST_DRAFT . "' AND COALESCE(p.ras_start, p.hos_start, p.start_date) <= ? AND COALESCE(p.ras_end, p.hos_end, p.end_date) >= ? AND " . ws_scope_sql($pdo, $userId);
    $args = [$o['to'], $o['from']];
    if ($o['department'] > 0) { $where .= ' AND e.department=?'; $args[] = $o['department']; }
    if ($o['status'] !== '') { $where .= ' AND p.status=?'; $args[] = $o['status']; }
    $rows = op_rows($pdo, $where, $args, $order);
    if ($o['report'] !== '') $rows = array_values(array_filter($rows, fn($r) => op_report_label($r)[0] === $o['report']));   // worked out per row
    $c = ['total' => count($rows), 'waiting' => 0, 'approved' => 0, 'refused' => 0, 'owed' => 0];
    $byDept = [];
    foreach ($rows as $r) {
        $st = (string)$r['status']; $ok = $st === OP_ST_APPROVED; $days = $ok ? opr_days($r)[0] : 0;
        if (in_array($st, [OP_ST_HOS, OP_ST_RAS], true)) $c['waiting']++;
        if ($ok) $c['approved']++;
        if ($st === OP_ST_REFUSED) $c['refused']++;
        if (opr_report_owed($r)) $c['owed']++;
        $k = (string)($r['department_abbr'] ?: $r['department_name'] ?: '-');
        $byDept[$k] ??= ['abbr' => $k, 'name' => (string)($r['department_name'] ?: '-'), 'n' => 0, 'approved' => 0, 'days' => 0, 'owed' => 0, 'staff' => []];
        $byDept[$k]['n']++; $byDept[$k]['staff'][(int)$r['employee_id']] = true; $byDept[$k]['days'] += $days;
        if ($ok) $byDept[$k]['approved']++;
        if (opr_report_owed($r)) $byDept[$k]['owed']++;
    }
    ksort($byDept);
    $mf = date('d M Y', strtotime($o['from'])); $mt = date('d M Y', strtotime($o['to']));
    return ['rows' => $rows, 'c' => $c, 'by_dept' => $byDept, 'staff' => count(array_unique(array_column($rows, 'employee_id'))), 'period' => $mf === $mt ? $mf : "$mf to $mt"];
}

/** Report parameters. $short: the section/unit by its abbreviation (PDF). */
function opr_labels(PDO $pdo, array $o, array $x, bool $short = false): array {
    $dept = 'All sections/units';
    if ($o['department'] > 0) { $q = $pdo->prepare('SELECT name, abbreviation FROM departments WHERE id=?'); $q->execute([$o['department']]); $d = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        $dept = (string)(($short ? ($d['abbreviation'] ?? '') : '') ?: ($d['name'] ?? '-')); }
    return ['Report' => 'Official Permission Register', 'Out of office' => $x['period'], 'Section/Unit' => $dept,
        'Status' => $o['status'] !== '' ? $o['status'] : 'All statuses', 'Trip report' => $o['report'] !== '' ? $o['report'] : 'All'];
}

/** Summary cards (label, value), the same as on the page. */
function opr_kpis(array $x): array {
    $c = $x['c'];
    return [['Requests', $c['total']], ['Staff who requested', $x['staff']], ['Waiting for a decision', $c['waiting']], ['Approved', $c['approved']],
            ['Not approved', $c['refused']], ['Reports not yet accepted', $c['owed']]];
}

function opr_filename(array $o): string { return 'Official_Permission_Register_' . $o['from'] . '_to_' . $o['to'] . '_' . date('Ymd_His'); }
function opr_date($v, string $f = 'd M Y'): string { return $v ? date($f, strtotime((string)$v)) : '-'; }
function opr_range(string $a, string $b): string { return $a === '' ? '-' : ($a === $b ? opr_date($a) : opr_date($a, 'd M') . ' - ' . opr_date($b)); }

/* ------------------------------------------------------------------ PDF (A4 landscape, 277 mm wide) */
function opr_pdf(array $labels, array $x, array $signer): string {
    $pdf = new PrimisPdfReport('Official Permission Register', $signer, 'Pwani Regional Secretariat', 'Staff Permissions');
    $pdf->AddPage(); $pdf->filterBox($labels);
    foreach (array_chunk(opr_kpis($x), 3) as $k) $pdf->kpis($k);   // two rows of three, so the labels fit
    if (count($x['by_dept']) > 1) {
        $pdf->sectionTitle('Summary per section/unit (' . count($x['by_dept']) . ')');
        $pdf->setTable(['#', 'Section/Unit', 'Requests', 'Staff', 'Approved', 'Days approved', 'Reports not yet accepted'], [8, 129, 28, 28, 28, 28, 28], ['C', 'L', 'C', 'C', 'C', 'C', 'C']);
        $pdf->tableStart(); $i = 0;
        foreach ($x['by_dept'] as $d) { $pdf->tableRow([$i + 1, $d['abbr'], $d['n'], count($d['staff']), $d['approved'], $d['days'], $d['owed']], $i % 2 === 1); $i++; }
        $pdf->Ln(4);
    }
    $pdf->sectionTitle('Official permissions - details (' . count($x['rows']) . ')');
    $pdf->setTable(['#', 'Ref. No.', 'Employee', 'Section/Unit', 'Purpose', 'Going to', 'Days', 'Status', 'Decided by', 'Report'], [8, 24, 40, 18, 50, 30, 36, 22, 27, 22], ['C', 'L', 'L', 'L', 'L', 'L', 'L', 'L', 'L', 'L']);
    $pdf->tableStart();
    if (!$x['rows']) { $pdf->SetFont('Helvetica', 'I', 9); $pdf->Cell(277, 9, 'No official permission falls in this period.', 1, 1, 'C'); }
    foreach ($x['rows'] as $i => $r) {
        [$n, $a, $b] = opr_days($r); [$by, $at] = opr_decider($r); $rp = op_report_label($r)[0];
        $pdf->tableRow([$i + 1, $r['ref_no'], $r['employee_name'] . ' (' . $r['check_no'] . ')', (string)($r['department_abbr'] ?: $r['department_name'] ?: '-'), $r['purpose'], $r['place_to_go'],
            $n . ' day' . ($n === 1 ? '' : 's') . ', ' . opr_range($a, $b), (string)$r['status'], $by !== '' ? $by . ', ' . opr_date($at) : '-', $rp !== '' ? $rp : '-'], $i % 2 === 1);
    }
    $pdf->signOff();
    return $pdf->Output('S');
}

/* ------------------------------------------------------------------ Excel */
function opr_xlsx(string $path, array $labels, array $x, array $signer): void {
    $X = 'XlsxWriter'; $N = 20; $last = chr(64 + $N); $now = date('d M Y, H:i'); $t = []; $merges = [];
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
    $head = static function (array $heads) use (&$t, $X): void { $t[] = ['_h' => 30] + array_map(fn($h) => ['v' => $h, 's' => $X::S_HEAD], $heads); };
    $add(['A' => ['UNITED REPUBLIC OF TANZANIA', $X::S_ORG, "A:$last"]], 22);
    $add(['A' => ['Pwani Regional Secretariat  |  PRIMIS - Staff Permissions', $X::S_NOTE, "A:$last"]], 16);
    $add(['A' => ['OFFICIAL PERMISSION REGISTER', $X::S_RTITLE, "A:$last"]], 26); $blank();
    $add(['A' => ['REPORT PARAMETERS', $X::S_HEAD, "A:$last"]], 20);
    foreach (array_chunk($labels, 2, true) as $pr) { $keys = array_keys($pr); $spec = ['A' => [$keys[0], $X::S_LABEL, 'A:C'], 'D' => [$pr[$keys[0]], $X::S_VALUE, 'D:H']];
        if (isset($keys[1])) { $spec['I'] = [$keys[1], $X::S_LABEL, 'I:K']; $spec['L'] = [$pr[$keys[1]], $X::S_VALUE, "L:$last"]; } $add($spec, 18); }
    $blank();
    // summary cards: 6 cards over 20 columns
    $k = opr_kpis($x); $spans = [['A', 'C'], ['D', 'F'], ['G', 'J'], ['K', 'M'], ['N', 'P'], ['Q', 'T']];
    $v = []; $l = []; foreach ($k as $i => [$lab, $val]) { [$a, $b] = $spans[$i]; $v[$a] = [(string)$val, $X::S_KPI, "$a:$b"]; $l[$a] = [$lab, $X::S_KPILAB, "$a:$b"]; }
    $add($v, 30); $add($l, 30); $blank();
    if (count($x['by_dept']) > 1) {
        $add(['A' => ['SUMMARY PER SECTION/UNIT (' . count($x['by_dept']) . ')', $X::S_SUB, "A:$last"]], 22);
        $head(['#', 'Section/Unit', 'Requests', 'Staff', 'Approved', 'Days approved', 'Reports not yet accepted']); $i = 0;
        foreach ($x['by_dept'] as $d) { $z = $i % 2 === 1; $c = $z ? $X::S_CELL_Z : $X::S_CELL; $cc = $z ? $X::S_CELL_CZ : $X::S_CELL_C;
            $t[] = [['v' => ++$i, 's' => $cc], ['v' => $d['name'], 's' => $c], ['v' => $d['n'], 's' => $cc], ['v' => count($d['staff']), 's' => $cc], ['v' => $d['approved'], 's' => $cc], ['v' => $d['days'], 's' => $cc], ['v' => $d['owed'], 's' => $cc]]; }
        $blank();
    }
    $add(['A' => ['OFFICIAL PERMISSIONS - DETAILS (' . count($x['rows']) . ')', $X::S_SUB, "A:$last"]], 22);
    $hRow = count($t) + 1;
    $head(['#', 'Ref. No.', 'Employee', 'Check No.', 'Designation', 'Section/Unit', 'Purpose', 'Going to', 'Sponsor', 'Office vehicle', 'Handed over to', 'Sent on', 'Days asked', 'Dates asked', 'Status', 'Decided by', 'Decided on', 'Days approved', 'Dates approved', 'Report']);
    $i = 0;
    foreach ($x['rows'] as $r) {
        $z = $i % 2 === 1; $c = $z ? $X::S_CELL_Z : $X::S_CELL; $cc = $z ? $X::S_CELL_CZ : $X::S_CELL_C; $i++;
        $ok = (string)$r['status'] === OP_ST_APPROVED; [$n, $a, $b] = opr_days($r); [$by, $at] = opr_decider($r); $rp = op_report_label($r)[0];
        $t[] = [['v' => $i, 's' => $cc], ['v' => $r['ref_no'], 's' => $cc], ['v' => $r['employee_name'], 's' => $c], ['v' => (string)$r['check_no'], 's' => $cc],
            ['v' => (string)$r['title_name'], 's' => $c], ['v' => (string)$r['department_name'], 's' => $c], ['v' => $r['purpose'], 's' => $c], ['v' => $r['place_to_go'], 's' => $c],
            ['v' => (string)$r['sponsor'], 's' => $c], ['v' => (int)$r['uses_car'] === 1 ? 'Yes, ' . $r['car_number'] : 'No', 's' => $cc], ['v' => $r['handover_name'] . ' (' . $r['handover_title'] . ')', 's' => $c],
            ['v' => opr_date($r['sent_at'], 'd M Y, H:i'), 's' => $cc], ['v' => (int)$r['days_requested'], 's' => $cc], ['v' => opr_range((string)$r['start_date'], (string)$r['end_date']), 's' => $cc],
            ['v' => (string)$r['status'], 's' => $c], ['v' => $by !== '' ? $by : '-', 's' => $c], ['v' => opr_date($at), 's' => $cc],
            ['v' => $ok ? $n : '', 's' => $cc], ['v' => $ok ? opr_range($a, $b) : '', 's' => $cc], ['v' => $rp !== '' ? $rp : '-', 's' => $c]];
    }
    $lastData = count($t);
    if (!$x['rows']) { $add(['A' => ['No official permission falls in this period.', $X::S_CELL_C, "A:$last"]], 22); $lastData = count($t); }
    $blank();
    $add(['A' => ['REPORT DOWNLOADED AND CERTIFIED BY', $X::S_HEAD, "A:$last"]], 20);
    foreach ([['Name', $signer['name']], ['Title', $signer['title'] !== '' ? $signer['title'] : $signer['role']], ['Section/Unit', $signer['department'] ?: '-'], ['Date & time', $now]] as [$lab, $val]) $add(['A' => [$lab, $X::S_LABEL, 'A:C'], 'D' => [$val, $X::S_VALUE, 'D:H']], 18);
    $sigRow = $add(['A' => ['Signature', $X::S_LABEL, 'A:C'], 'D' => ['', $X::S_VALUE, 'D:H']], 46);
    $img = $signer['signature'] ? ['path' => $signer['signature'], 'col' => 3, 'row' => $sigRow - 1, 'w' => 150, 'h' => 56] : null;
    $w = new XlsxWriter();
    $w->addSheet('Official permissions', $t, ['widths' => [5, 15, 26, 12, 28, 30, 36, 20, 20, 14, 26, 16, 8, 18, 14, 22, 12, 9, 18, 16], 'merges' => $merges,
        'filter' => 'A' . $hRow . ':' . $last . max($hRow, $lastData), 'repeat' => $hRow, 'landscape' => true,
        'header' => 'PRIMIS - Official Permission Register', 'footer' => 'Downloaded by ' . $who . ' | ' . $now, 'image' => $img]);
    $w->save($path);
}
