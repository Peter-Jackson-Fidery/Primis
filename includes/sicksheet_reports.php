<?php
declare(strict_types=1);
/**
 * Staff Permissions > Sicksheet > Register: the data of the page and its PDF / Excel downloads (one source, same figures).
 * Laid out like the Tasks Management reports (includes/task_reports.php): parameters, summary cards, summary per
 * section/unit, details, and the "downloaded and certified by" block.
 */
require_once __DIR__ . '/sicksheet.php';
require_once __DIR__ . '/helpdesk_reports.php';   // hr_signer()
require_once __DIR__ . '/xlsx_writer.php';
require_once __DIR__ . '/pdf_report.php';

/** From / To dates (YYYY-MM-DD, at most one year, default the first day of the month two months ago to today) and the section/unit (0 = all). */
function ssr_options(array $in): array {
    $ok = static function (string $d): string {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $d : '';
    };
    $from = $ok((string)($in['from'] ?? '')) ?: date('Y-m-01', strtotime('first day of -2 months'));
    $to = $ok((string)($in['to'] ?? '')) ?: date('Y-m-d');
    if ($to < $from) $to = $from;
    $max = date('Y-m-d', strtotime($from . ' +1 year -1 day')); if ($to > $max) $to = $max;
    $status = (string)($in['status'] ?? '');
    return ['from' => $from, 'to' => $to, 'department' => max(0, (int)($in['department'] ?? 0)), 'status' => in_array($status, SSR_STATUSES, true) ? $status : ''];
}

/** Statuses the register can be filtered on (as shown in the Status column; Expired = authorised but past its validity). */
const SSR_STATUSES = ['Pending Authorization', 'Authorized', 'Expired', 'Form Returned', 'Completed', 'Rejected', 'Cancelled', 'Replaced'];

/** Sheets requested in the months (and section/unit) by employees of the user's work station, their counts and the summary per section/unit. */
function ssr_data(PDO $pdo, array $o, int $userId, string $order = 'd.name, s.created_at, s.id'): array {
    $where = 's.created_at >= ? AND s.created_at < ? AND ' . ws_scope_sql($pdo, $userId); $args = [$o['from'] . ' 00:00:00', date('Y-m-d 00:00:00', strtotime($o['to'] . ' +1 day'))];
    if ($o['department'] > 0) { $where .= ' AND s.department_id=?'; $args[] = $o['department']; }
    $rows = ss_rows($pdo, $where, $args, $order);
    if ($o['status'] !== '') $rows = array_values(array_filter($rows, fn($r) => $r['effective_status'] === $o['status']));   // Expired is worked out per row, not stored
    $byDept = [];
    foreach ($rows as $r) {
        $k = (string)($r['department_abbr'] ?: $r['department_name'] ?: '-');
        $byDept[$k] ??= ['abbr' => $k, 'name' => (string)($r['department_name'] ?: '-'), 'n' => 0, 'completed' => 0, 'ed_days' => 0, 'staff' => []];
        $byDept[$k]['n']++; $byDept[$k]['staff'][(int)$r['employee_id']] = true;
        if ((int)$r['status_id'] === SS_ST_COMPLETED) $byDept[$k]['completed']++;
        if ($r['ed_type'] === 'excuse') $byDept[$k]['ed_days'] += (int)$r['ed_days'];
        foreach ($r['followups'] ?? [] as $v) if ($v['ed_type'] === 'excuse') $byDept[$k]['ed_days'] += (int)$v['ed_days'];
    }
    ksort($byDept);
    // changes of facility by what happened to them: approved (the old sheet is now Replaced), still waiting, or rejected/cancelled
    $chg = ['total' => 0, 'approved' => 0, 'waiting' => 0, 'stopped' => 0];
    foreach ($rows as $r) {
        if (empty($r['replaces_id'])) continue;
        $chg['total']++; $sid = (int)$r['status_id'];
        $chg[$sid === SS_ST_PENDING ? 'waiting' : (in_array($sid, [SS_ST_REJECTED, SS_ST_CANCELLED], true) ? 'stopped' : 'approved')]++;
    }
    $mf = date('d M Y', strtotime($o['from'])); $mt = date('d M Y', strtotime($o['to']));
    return ['rows' => $rows, 'c' => ss_counts($rows), 'by_dept' => $byDept, 'chg' => $chg, 'staff' => count(array_unique(array_column($rows, 'employee_id'))), 'period' => $mf === $mt ? $mf : "$mf to $mt"];
}

/** Report parameters. $short: the section/unit by its abbreviation (PDF). */
function ssr_labels(PDO $pdo, array $o, array $x, bool $short = false): array {
    $dept = 'All sections/units';
    if ($o['department'] > 0) { $q = $pdo->prepare('SELECT name, abbreviation FROM departments WHERE id=?'); $q->execute([$o['department']]); $d = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        $dept = (string)(($short ? ($d['abbreviation'] ?? '') : '') ?: ($d['name'] ?? '-')); }
    return ['Report' => 'Sick Sheet Register', 'Requested (date)' => $x['period'], 'Section/Unit' => $dept, 'Status' => $o['status'] !== '' ? $o['status'] : 'All statuses'];
}

/** What happened to the changes of facility, e.g. "1 approved, 1 waiting" ("none" when there was no change). */
function ssr_change_note(array $chg): string {
    if (!$chg['total']) return 'none';
    $p = [$chg['approved'] . ' approved'];
    if ($chg['waiting']) $p[] = $chg['waiting'] . ' waiting';
    if ($chg['stopped']) $p[] = $chg['stopped'] . ' rejected/cancelled';
    return implode(', ', $p);
}

/** Summary cards (label, value), the same as on the page. */
function ssr_kpis(array $x): array {
    $c = $x['c'];
    return [['Sick sheets', $c['total']], ['Staff who requested', $x['staff']], ['Waiting for authorisation', $c['Pending Authorization']], ['Authorised and valid', $c['Authorized']],
            ['Returned, excuse duty to record', $c['Form Returned']], ['Completed', $c['Completed']], ['Excuse duty days granted', $c['ed_days']],
            ['Changes of facility (' . ssr_change_note($x['chg']) . ')', $x['chg']['total']]];
}

function ssr_filename(array $o): string { return 'Sick_Sheet_Register_' . $o['from'] . '_to_' . $o['to'] . '_' . date('Ymd_His'); }
function ssr_date($v, string $f = 'd M Y'): string { return $v ? date($f, strtotime((string)$v)) : '-'; }

/* ------------------------------------------------------------------ PDF (A4 landscape, 277 mm wide) */
function ssr_pdf(array $labels, array $x, array $signer): string {
    $pdf = new PrimisPdfReport('Sick Sheet Register', $signer, 'Pwani Regional Secretariat', 'Staff Permissions');
    $pdf->AddPage(); $pdf->filterBox($labels);
    foreach (array_chunk(ssr_kpis($x), 4) as $k) $pdf->kpis($k);   // two rows of four, so the labels fit
    if (count($x['by_dept']) > 1) {
        $pdf->sectionTitle('Summary per section/unit (' . count($x['by_dept']) . ')');
        $pdf->setTable(['#', 'Section/Unit', 'Sick sheets', 'Staff', 'Completed', 'Excuse duty days'], [8, 149, 30, 30, 30, 30], ['C', 'L', 'C', 'C', 'C', 'C']);
        $pdf->tableStart(); $i = 0;
        foreach ($x['by_dept'] as $d) { $pdf->tableRow([$i + 1, $d['abbr'], $d['n'], count($d['staff']), $d['completed'], $d['ed_days']], $i % 2 === 1); $i++; }
        $pdf->Ln(4);
    }
    $pdf->sectionTitle('Sick sheets - details (' . count($x['rows']) . ')');
    $pdf->setTable(['#', 'Sheet No.', 'Employee', 'Check No.', 'Section/Unit', 'Health facility', 'Requested', 'Status', 'Authorized', 'Excuse duty'], [8, 25, 42, 20, 20, 42, 20, 27, 30, 43], ['C', 'L', 'L', 'C', 'L', 'L', 'C', 'L', 'L', 'L']);
    $pdf->tableStart();
    if (!$x['rows']) { $pdf->SetFont('Helvetica', 'I', 9); $pdf->Cell(277, 9, 'No sick sheet was requested in this period.', 1, 1, 'C'); }
    foreach ($x['rows'] as $i => $r) {
        $fac = $r['facility_name'] . ' (' . $r['facility_type'] . ')' . ($r['replaces_no'] ? ' - replaces ' . $r['replaces_no'] : '');
        $auth = $r['authorized_at'] ? ssr_date($r['authorized_at']) . ' - ' . $r['authorized_by_name'] : '-';
        $pdf->tableRow([$i + 1, $r['sheet_no'], $r['patient_title'] . ' ' . $r['employee_name'], (string)$r['check_no'], (string)($r['department_abbr'] ?: $r['department_name'] ?: '-'), $fac,
            ssr_date($r['created_at']), $r['effective_status'], $auth, ss_ed_text_all($r)], $i % 2 === 1);
    }
    $pdf->signOff();
    return $pdf->Output('S');
}

/* ------------------------------------------------------------------ Excel */
function ssr_xlsx(string $path, array $labels, array $x, array $signer): void {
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
    $add(['A' => ['SICK SHEET REGISTER', $X::S_RTITLE, "A:$last"]], 26); $blank();
    $add(['A' => ['REPORT PARAMETERS', $X::S_HEAD, "A:$last"]], 20);
    foreach (array_chunk($labels, 2, true) as $pr) { $keys = array_keys($pr); $spec = ['A' => [$keys[0], $X::S_LABEL, 'A:C'], 'D' => [$pr[$keys[0]], $X::S_VALUE, 'D:H']];
        if (isset($keys[1])) { $spec['I'] = [$keys[1], $X::S_LABEL, 'I:K']; $spec['L'] = [$pr[$keys[1]], $X::S_VALUE, "L:$last"]; } $add($spec, 18); }
    $blank();
    // summary cards: 8 cards over 20 columns
    $k = ssr_kpis($x); $spans = [['A', 'B'], ['C', 'D'], ['E', 'G'], ['H', 'I'], ['J', 'L'], ['M', 'N'], ['O', 'Q'], ['R', 'T']];
    $v = []; $l = []; foreach ($k as $i => [$lab, $val]) { [$a, $b] = $spans[$i]; $v[$a] = [(string)$val, $X::S_KPI, "$a:$b"]; $l[$a] = [$lab, $X::S_KPILAB, "$a:$b"]; }
    $add($v, 30); $add($l, 30); $blank();
    if (count($x['by_dept']) > 1) {
        $add(['A' => ['SUMMARY PER SECTION/UNIT (' . count($x['by_dept']) . ')', $X::S_SUB, "A:$last"]], 22);
        $head(['#', 'Section/Unit', 'Sick sheets', 'Staff', 'Completed', 'Excuse duty days']); $i = 0;
        foreach ($x['by_dept'] as $d) { $z = $i % 2 === 1; $c = $z ? $X::S_CELL_Z : $X::S_CELL; $cc = $z ? $X::S_CELL_CZ : $X::S_CELL_C;
            $t[] = [['v' => ++$i, 's' => $cc], ['v' => $d['name'], 's' => $c], ['v' => $d['n'], 's' => $cc], ['v' => count($d['staff']), 's' => $cc], ['v' => $d['completed'], 's' => $cc], ['v' => $d['ed_days'], 's' => $cc]]; }
        $blank();
    }
    $add(['A' => ['SICK SHEETS - DETAILS (' . count($x['rows']) . ')', $X::S_SUB, "A:$last"]], 22);
    $hRow = count($t) + 1;
    $head(['#', 'Sheet No.', 'Title', 'Employee', 'Check No.', 'Designation', 'Section/Unit', 'Health facility', 'Facility type', 'Requested', 'Status', 'Authorized on', 'Authorized by', 'Valid until', 'Form returned', 'Outcome', 'Days', 'Start date', 'End date', 'Change of facility']);
    $i = 0;
    foreach ($x['rows'] as $r) {
        $z = $i % 2 === 1; $c = $z ? $X::S_CELL_Z : $X::S_CELL; $cc = $z ? $X::S_CELL_CZ : $X::S_CELL_C; $i++;
        // excuse duty in separate columns: what was granted, how many days, from and to (no repetition)
        $ed = ['excuse' => 'Excuse duty', 'light' => 'Light duty', 'none' => 'Fit to resume'][(string)$r['ed_type']] ?? '-';
        foreach ($r['followups'] as $v) if (!empty($v['ed_type'])) $ed .= '; follow-up ' . ssr_date($v['attended_date'] ?: $v['visit_date'], 'd M') . ': ' . ss_followup_outcome($v);   // later visits, in the same cell
        $hasDays = in_array($r['ed_type'], ['excuse', 'light'], true);
        $chg = $r['replaces_no'] ? 'Replaces ' . $r['replaces_no'] : ((int)$r['status_id'] === SS_ST_REPLACED && $r['replaced_by_no'] ? 'Replaced by ' . $r['replaced_by_no'] : '');
        $t[] = [['v' => $i, 's' => $cc], ['v' => $r['sheet_no'], 's' => $cc], ['v' => $r['patient_title'], 's' => $cc], ['v' => $r['employee_name'], 's' => $c], ['v' => (string)$r['check_no'], 's' => $cc],
            ['v' => (string)$r['title_name'], 's' => $c], ['v' => (string)$r['department_name'], 's' => $c], ['v' => $r['facility_name'], 's' => $c], ['v' => $r['facility_type'], 's' => $c],
            ['v' => ssr_date($r['created_at'], 'd M Y, H:i'), 's' => $cc], ['v' => $r['effective_status'], 's' => $c], ['v' => ssr_date($r['authorized_at'], 'd M Y, H:i'), 's' => $cc],
            ['v' => (string)($r['authorized_by_name'] ?: '-'), 's' => $c], ['v' => ssr_date($r['valid_until']), 's' => $cc], ['v' => ssr_date($r['form_returned_at']), 's' => $cc],
            ['v' => $ed, 's' => $c], ['v' => $hasDays ? (int)$r['ed_days'] : '', 's' => $cc],
            ['v' => $r['ed_type'] ? ssr_date($r['ed_start']) : '', 's' => $cc], ['v' => $hasDays ? ssr_date($r['ed_end']) : '', 's' => $cc], ['v' => $chg, 's' => $c]];
    }
    $lastData = count($t);
    if (!$x['rows']) { $add(['A' => ['No sick sheet was requested in this period.', $X::S_CELL_C, "A:$last"]], 22); $lastData = count($t); }
    $blank();
    $add(['A' => ['REPORT DOWNLOADED AND CERTIFIED BY', $X::S_HEAD, "A:$last"]], 20);
    foreach ([['Name', $signer['name']], ['Title', $signer['title'] !== '' ? $signer['title'] : $signer['role']], ['Section/Unit', $signer['department'] ?: '-'], ['Date & time', $now]] as [$lab, $val]) $add(['A' => [$lab, $X::S_LABEL, 'A:C'], 'D' => [$val, $X::S_VALUE, 'D:H']], 18);
    $sigRow = $add(['A' => ['Signature', $X::S_LABEL, 'A:C'], 'D' => ['', $X::S_VALUE, 'D:H']], 46);
    $img = $signer['signature'] ? ['path' => $signer['signature'], 'col' => 3, 'row' => $sigRow - 1, 'w' => 150, 'h' => 56] : null;
    $w = new XlsxWriter();
    $w->addSheet('Sick sheets', $t, ['widths' => [5, 15, 7, 26, 12, 28, 30, 22, 16, 16, 18, 16, 22, 12, 12, 14, 7, 12, 12, 18], 'merges' => $merges,
        'filter' => 'A' . $hRow . ':' . $last . max($hRow, $lastData), 'repeat' => $hRow, 'landscape' => true,
        'header' => 'PRIMIS - Sick Sheet Register', 'footer' => 'Downloaded by ' . $who . ' | ' . $now, 'image' => $img]);
    $w->save($path);
}
