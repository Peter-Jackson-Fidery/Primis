<?php
declare(strict_types=1);
/**
 * TasksMIS reports over a range of dates.
 *
 *   Every fund report lists the same requests: all requests of the period that reached Under Review or later.
 *   The tab decides which amounts are shown - its own stage and the earlier ones; a stage not reached yet is 0:
 *   requested       Fund requested        - Requested
 *   analysed        Fund analysed         - Requested, Analysed
 *   approved        Fund approved         - Requested, Analysed, Approved
 *   paid            Fund paid             - Requested, Analysed, Approved, Paid
 *   received        Fund received         - Requested, Analysed, Approved, Paid, Received
 *   implementation  Implementation reports at every level (Draft ... Approved)
 *
 * Permissions: 'view_task_reports' opens the page; 'download_own_departmental_report' downloads the user's department;
 * 'download_all_departmental_report' (AAS PC, RAS, Chief Accountant) also lets the user choose any / all departments.
 */
require_once __DIR__ . '/helpdesk_reports.php';   // hr_signer()
require_once __DIR__ . '/xlsx_writer.php';
require_once __DIR__ . '/pdf_report.php';

const TRP_TYPES = [
    // [title, description, lowest request status listed] - every fund report lists the requests from Under Review (2) on
    'requested'      => ['Fund requested',       'Requested fund of every request',                                              2],
    'analysed'       => ['Fund analysed',        'Requested and analysed fund of every request (0 where not analysed yet)',       2],
    'approved'       => ['Fund approved',        'Requested, analysed and approved fund of every request (0 where not approved yet)', 2],
    'paid'           => ['Fund paid',            'Requested, analysed, approved and paid fund of every request (0 where not paid yet)', 2],
    'received'       => ['Fund received',        'All amounts of every request, up to the fund received (0 where not received yet)', 2],
    'implementation' => ['Implementation',       'Implementation reports at the selected level',                    0],
];
/** Column of the primary amount of each fund report. */
const TRP_PRIMARY = ['requested' => 'req', 'analysed' => 'ana', 'approved' => 'app', 'paid' => 'paid', 'received' => 'rec'];

/** Cumulative amount columns of a report: Requested; + Analysed; + Approved; + Paid; + Received. [key, label, line key] */
function trp_amount_cols(string $type): array {
    $all = [['req', 'Requested', 'l_req'], ['ana', 'Analysed', 'l_ana'], ['app', 'Approved', 'l_app'], ['paid', 'Paid', 'l_paid'], ['rec', 'Received', 'l_rec']];
    $n = ['requested' => 1, 'analysed' => 2, 'approved' => 3, 'paid' => 4, 'received' => 5, 'implementation' => 5][$type] ?? 5;
    return array_slice($all, 0, $n);
}
function trp_money($v): string { return number_format((float)$v, 0, '.', ','); }
function trp_title(): string { return 'Tasks Management Report'; }
/** 'YYYY-MM' (a full 'YYYY-MM-DD' is accepted and cut to its month), or '' when invalid. */
function trp_ok_month(string $m): string { $m = substr($m, 0, 7); return preg_match('/^(\d{4})-(\d{2})$/', $m, $p) && (int)$p[2] >= 1 && (int)$p[2] <= 12 ? $m : ''; }
/** 'YYYY-MM' -> 202610, the value compared with tasksmis_tasks.year*100 + month */
function trp_ym_int(string $m): int { return (int)substr($m, 0, 4) * 100 + (int)substr($m, 5, 2); }
/** Month name + year of a task row (tasksmis_tasks.month / .year). */
function trp_month_name($month): string { $m = (int)$month; return $m >= 1 && $m <= 12 ? date('F', mktime(0, 0, 0, $m, 1, 2000)) : '-'; }

/** Own department id of the user (0 = not linked). */
function trp_user_dept(PDO $pdo, int $userId): int {
    $q = $pdo->prepare('SELECT e.department FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=? LIMIT 1');
    $q->execute([$userId]); return (int)($q->fetchColumn() ?: 0);
}
/** What the user may see and download. */
function trp_scope(PDO $pdo, int $userId): array {
    $all = user_can('download_all_departmental_report');
    return ['all' => $all, 'own_dept' => trp_user_dept($pdo, $userId), 'can_download' => $all || user_can('download_own_departmental_report')];
}
/** Normalise request parameters against the user's scope. */
function trp_options(array $in, array $scope): array {
    $type = (string)($in['type'] ?? 'requested'); if (!isset(TRP_TYPES[$type])) $type = 'requested';
    // From / To are months (YYYY-MM) matched against the task's own month and year (tasksmis_tasks.month / .year)
    $from = trp_ok_month((string)($in['from'] ?? '')) ?: date('Y-m');
    $to = trp_ok_month((string)($in['to'] ?? '')) ?: $from;
    if ($to < $from) $to = $from;
    $max = date('Y-m', strtotime($from . '-01 +11 months'));      // at most 12 months
    if ($to > $max) $to = $max;
    $dept = $scope['all'] ? (int)($in['department'] ?? 0) : (int)$scope['own_dept'];
    if (!$scope['all'] && $dept < 1) $dept = -1;                 // no department on the account: nothing to show
    $level = (int)($in['level'] ?? 0);
    return ['type' => $type, 'from' => $from, 'to' => $to, 'department' => $dept, 'level' => $level];
}

function trp_status_names(PDO $pdo, string $table): array {
    $o = []; foreach ($pdo->query("SELECT id, status FROM $table ORDER BY id") as $r) $o[(int)$r['id']] = (string)$r['status']; return $o;
}
function trp_departments(PDO $pdo): array { return $pdo->query('SELECT id, name, abbreviation FROM departments WHERE is_active=1 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC); }

/**
 * Report data. Returns ['rows'=>[], 'totals'=>[], 'by_dept'=>[], 'by_level'=>[], 'kind'=>'fund'|'impl'].
 * Fund rows are one per request (task code); implementation rows one per report.
 */
function trp_data(PDO $pdo, array $o): array {
    $kind = $o['type'] === 'implementation' ? 'impl' : 'fund';
    // the task's own month and year decide whether it is in the From / To months
    $ymSql = '(t.year * 100 + t.month) BETWEEN ? AND ?'; $ymArgs = [trp_ym_int($o['from']), trp_ym_int($o['to'])];
    $deptSql = $o['department'] !== 0 ? ' AND t.department=?' : '';
    $out = ['kind' => $kind, 'rows' => [], 'by_dept' => [], 'by_level' => [], 'totals' => []];
    if ($o['department'] === -1) return $out + ['empty_reason' => 'Your account is not linked to a department.'];
    if ($kind === 'fund') {
        $st = trp_status_names($pdo, 'tasksmis_request_statuses');
        $min = TRP_TYPES[$o['type']][2];
        $having = "MAX(t.request_status) >= $min";   // the same requests on every fund tab; a stage not reached shows 0
        $sql = "SELECT t.task_code, MAX(t.task) AS task, t.department, MAX(d.name) AS dep, MAX(d.abbreviation) AS abbr, MIN(t.weekstart) AS ws, MAX(t.weekend) AS we, MIN(DATE(t.created_at)) AS created, MAX(t.month) AS m, MAX(t.year) AS y,
                       SUM(t.amount_requested) AS req, SUM(t.analyzed_fund) AS ana, SUM(t.approved_fund) AS app, SUM(t.disbursed_fund) AS paid, SUM(t.received_fund) AS rec, MAX(t.request_status) AS st
                FROM tasksmis_tasks t LEFT JOIN departments d ON d.id=t.department
                WHERE $ymSql$deptSql
                GROUP BY t.task_code, t.department HAVING $having ORDER BY dep, MAX(t.year), MAX(t.month), MIN(t.weekstart), t.task_code";
        $q = $pdo->prepare($sql); $q->execute(array_merge($ymArgs, $o['department'] !== 0 ? [$o['department']] : []));
        $tot = ['n' => 0, 'req' => 0.0, 'ana' => 0.0, 'app' => 0.0, 'paid' => 0.0, 'rec' => 0.0];
        // only the amounts of the selected report count: Requested -> requested; Analysed -> + analysed; ... Received -> all five. The rest is 0.
        $keep = array_column(trp_amount_cols($o['type']), 0);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            foreach (['req', 'ana', 'app', 'paid', 'rec'] as $k) if (!in_array($k, $keep, true)) $r[$k] = 0;
            $r['status'] = $st[(int)$r['st']] ?? '-';
            $out['rows'][] = $r;
            $tot['n']++; foreach (['req', 'ana', 'app', 'paid', 'rec'] as $k) $tot[$k] += (float)$r[$k];
            $d = (int)$r['department'];
            $out['by_dept'][$d] ??= ['name' => (string)$r['dep'], 'abbr' => (string)$r['abbr'], 'n' => 0, 'req' => 0.0, 'ana' => 0.0, 'app' => 0.0, 'paid' => 0.0, 'rec' => 0.0];
            $out['by_dept'][$d]['n']++; foreach (['req', 'ana', 'app', 'paid', 'rec'] as $k) $out['by_dept'][$d][$k] += (float)$r[$k];
        }
        $out['totals'] = $tot;
    } else {
        $ist = trp_status_names($pdo, 'tasksmis_imp_statuses');
        $lvl = $o['level'] > 0 ? ' AND r.status_id=?' : '';
        $sql = "SELECT r.id, r.task_code, MAX(t.task) AS task, t.department, MAX(d.name) AS dep, MAX(d.abbreviation) AS abbr, r.status_id, r.percentage, DATE(r.created_at) AS reported, r.implementation_report, r.challenges, r.measures, MIN(t.weekstart) AS ws, MIN(DATE(t.created_at)) AS created, MAX(t.month) AS m, MAX(t.year) AS y,
                       SUM(t.amount_requested) AS req, SUM(t.analyzed_fund) AS ana, SUM(t.approved_fund) AS app, SUM(t.disbursed_fund) AS paid, SUM(t.received_fund) AS rec
                FROM tasksmis_implementation_reports r JOIN tasksmis_tasks t ON t.task_code=r.task_code LEFT JOIN departments d ON d.id=t.department
                WHERE $ymSql$deptSql$lvl
                GROUP BY r.id, r.task_code, t.department, r.status_id, r.percentage, r.created_at, r.implementation_report, r.challenges, r.measures ORDER BY dep, MAX(t.year), MAX(t.month), r.task_code";
        $args = $ymArgs; if ($o['department'] !== 0) $args[] = $o['department']; if ($o['level'] > 0) $args[] = $o['level'];
        $q = $pdo->prepare($sql); $q->execute($args);
        $tot = ['n' => 0, 'app' => 0.0, 'rec' => 0.0, 'pct_sum' => 0.0, 'avg' => 0.0];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['level'] = $ist[(int)$r['status_id']] ?? '-';
            $out['rows'][] = $r;
            $tot['n']++; $tot['app'] += (float)$r['app']; $tot['rec'] += (float)$r['rec']; $tot['pct_sum'] += (float)$r['percentage'];
            $d = (int)$r['department'];
            $out['by_dept'][$d] ??= ['name' => (string)$r['dep'], 'abbr' => (string)$r['abbr'], 'n' => 0, 'pct_sum' => 0.0];
            $out['by_dept'][$d]['n']++; $out['by_dept'][$d]['pct_sum'] += (float)$r['percentage'];
            $out['by_level'][$r['level']] = ($out['by_level'][$r['level']] ?? 0) + 1;
        }
        $tot['avg'] = $tot['n'] ? $tot['pct_sum'] / $tot['n'] : 0.0;
        $out['totals'] = $tot;
    }
    return $out;
}

/** Lines (objective, target, activity, GFS code and description) of the given requests, grouped by task code. */
function trp_lines(PDO $pdo, array $codes): array {
    $out = [];
    foreach (array_chunk(array_values(array_unique($codes)), 400) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $q = $pdo->prepare("SELECT t.id, t.task_code, o.objective_code, o.objective_name, tg.target_code, tg.target_name, a.activity_code, a.activity_name, b.gfs_code, b.description AS gfs_desc,
                t.amount_requested AS req, t.analyzed_fund AS ana, t.approved_fund AS app, t.disbursed_fund AS paid, t.received_fund AS rec
            FROM tasksmis_tasks t
            LEFT JOIN tasksmis_objectives o ON o.id=t.objective_id
            LEFT JOIN tasksmis_targets tg ON tg.id=t.target_id
            LEFT JOIN tasksmis_budgets b ON b.id=t.budget_id
            LEFT JOIN tasksmis_activities a ON a.id=COALESCE(t.activity_id, b.activity_id)
            WHERE t.task_code IN ($in) ORDER BY t.task_code, t.id");
        $q->execute($chunk);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['task_code']][] = $r;
    }
    return $out;
}
/** Flatten the request / report rows into line rows (one per budget line) for the Excel report. */
function trp_line_rows(PDO $pdo, array $rows): array {
    $by = trp_lines($pdo, array_column($rows, 'task_code')); $out = [];
    foreach ($rows as $r) {
        foreach ($by[(string)$r['task_code']] ?? [[]] as $l) {
            $out[] = $r + ['obj' => isset($l['objective_code']) ? trim($l['objective_code'] . ' - ' . $l['objective_name'], ' -') : '', 'tgt' => isset($l['target_code']) ? trim($l['target_code'] . ' - ' . $l['target_name'], ' -') : '',
                'act' => isset($l['activity_code']) ? trim($l['activity_code'] . ' - ' . $l['activity_name'], ' -') : '', 'gfs' => trim(trim((string)($l['activity_code'] ?? '')) . '-' . trim((string)($l['gfs_code'] ?? '')), '-'), 'gfs_desc' => (string)($l['gfs_desc'] ?? ''),
                'l_req' => (float)($l['req'] ?? 0), 'l_ana' => (float)($l['ana'] ?? 0), 'l_app' => (float)($l['app'] ?? 0), 'l_paid' => (float)($l['paid'] ?? 0), 'l_rec' => (float)($l['rec'] ?? 0)];
        }
    }
    return $out;
}

/** Report parameters. $short: the section/unit by its abbreviation (the PDF), else by its full name. */
function trp_labels(PDO $pdo, array $o, bool $short = false): array {
    $dept = 'All sections/units';
    if ($o['department'] > 0) { $q = $pdo->prepare('SELECT name, abbreviation FROM departments WHERE id=?'); $q->execute([$o['department']]); $dr = $q->fetch(PDO::FETCH_ASSOC) ?: [];
        $dept = (string)(($short ? ($dr['abbreviation'] ?? '') : '') ?: ($dr['name'] ?? '') ?: '-'); }
    elseif ($o['department'] === -1) $dept = '-';
    $mf = date('F Y', strtotime($o['from'] . '-01')); $mt = date('F Y', strtotime($o['to'] . '-01'));
    $l = ['Report' => TRP_TYPES[$o['type']][0], 'Period' => $mf === $mt ? $mf : $mf . ' to ' . $mt, 'Section/Unit' => $dept];
    if ($o['type'] === 'implementation') { $ist = trp_status_names($pdo, 'tasksmis_imp_statuses'); $l['Level'] = $o['level'] > 0 ? ($ist[$o['level']] ?? '-') : 'All levels'; }
    return $l;
}

function trp_filename(array $o): string { return 'Tasks_' . ucfirst($o['type']) . '_Report_' . $o['from'] . '_to_' . $o['to'] . '_' . date('Ymd_His'); }

/* ------------------------------------------------------------------ PDF */
function trp_pdf(array $labels, array $o, array $x, array $signer, ?PDO $pdo = null): string
{
    $pdf = new PrimisPdfReport(trp_title() . ' - ' . TRP_TYPES[$o['type']][0], $signer, 'Pwani Regional Secretariat', 'Tasks MIS');
    $pdf->AddPage(); $pdf->filterBox($labels); $t = $x['totals'];
    if ($x['kind'] === 'fund') {
        $cols = trp_amount_cols($o['type']); $nc = count($cols);
        $k = [['Requests', $t['n'] ?? 0]]; foreach ($cols as [$ck, $cl]) $k[] = [$cl . ' (Tsh)', trp_money($t[$ck] ?? 0)];
        $pdf->kpis($k);
        $aw = [1 => 40, 2 => 34, 3 => 30, 4 => 28, 5 => 25][$nc]; $al = array_fill(0, $nc, 'R'); $aws = array_fill(0, $nc, $aw);
        if (count($x['by_dept']) > 1) {
            $pdf->sectionTitle('Summary per section/unit (' . count($x['by_dept']) . ')');
            $pdf->setTable(array_merge(['#', 'Section/Unit', 'Requests'], array_column($cols, 1)), array_merge([8, 277 - 8 - 20 - $aw * $nc, 20], $aws), array_merge(['C', 'L', 'C'], $al));
            $pdf->tableStart(); $i = 0;
            foreach ($x['by_dept'] as $d) { $row = [$i + 1, $d['abbr'] ?: $d['name'], $d['n']]; foreach ($cols as [$ck]) $row[] = trp_money($d[$ck]); $pdf->tableRow($row, $i % 2 === 1); $i++; }
            $pdf->Ln(4);
        }
        // details: one row per budget line (a request can use several GFS codes), as in the Excel file; amounts are the line's own
        $lineRows = $pdo ? trp_line_rows($pdo, $x['rows']) : [];
        $pdf->sectionTitle(TRP_TYPES[$o['type']][0] . ' - details (' . count($x['rows']) . ' requests, ' . count($lineRows) . ' lines)');
        $dw = [1 => 34, 2 => 30, 3 => 26, 4 => 23, 5 => 21][$nc]; $dws = array_fill(0, $nc, $dw);
        $pdf->setTable(array_merge(['#', 'Section/Unit', 'Task', 'Date requested', 'Status', 'GFS code', 'Code description'], array_column($cols, 1)),
            array_merge([8, 20, 277 - 8 - 20 - 20 - 24 - 28 - 36 - $dw * $nc, 20, 24, 28, 36], $dws), array_merge(['C', 'L', 'L', 'C', 'L', 'C', 'L'], $al));
        $pdf->tableStart();
        if (!$lineRows) { $pdf->SetFont('Helvetica', 'I', 9); $pdf->Cell(277, 9, 'No records for the selected period.', 1, 1, 'C'); }
        $sub = array_fill_keys(array_column($cols, 0), 0.0); $cd = null; $cn = '';
        $flush = function () use (&$sub, &$cn, $pdf, $cols) { $pdf->subtotalRow('Subtotal - ' . $cn, array_map(fn($c) => trp_money($sub[$c[0]]), $cols)); $sub = array_fill_keys(array_column($cols, 0), 0.0); };
        foreach ($lineRows as $i => $r) {
            if ($cd !== null && (int)$r['department'] !== $cd) $flush();
            $cd = (int)$r['department']; $cn = (string)($r['abbr'] ?: $r['dep']);
            $row = [$i + 1, $r['abbr'] ?: $r['dep'], $r['task'], date('d M Y', strtotime((string)$r['created'])), $r['status'], $r['gfs'] !== '' ? $r['gfs'] : '-', $r['gfs_desc'] !== '' ? $r['gfs_desc'] : '-'];
            foreach ($cols as [$ck, , $lk]) { $row[] = trp_money($r[$lk]); $sub[$ck] += (float)$r[$lk]; }
            $pdf->tableRow($row, $i % 2 === 1);
        }
        $x['rows'] = $lineRows ?: $x['rows'];   // the subtotal / total below are shown when there are lines
        if ($x['rows']) $flush();
        if ($x['rows'] && count($x['by_dept']) > 1) $pdf->subtotalRow('TOTAL', array_map(fn($c) => trp_money($t[$c[0]]), $cols));
    } else {
        $k = [['Tasks', $t['n'] ?? 0], ['Average completion', number_format((float)($t['avg'] ?? 0), 1) . '%'], ['Fund approved (Tsh)', trp_money($t['app'] ?? 0)], ['Fund received (Tsh)', trp_money($t['rec'] ?? 0)]];
        $pdf->kpis($k);
        if ($x['by_level']) {
            $pdf->sectionTitle('Tasks per level');
            $pdf->setTable(['Level', 'Tasks'], [120, 40], ['L', 'C']); $pdf->tableStart(); $i = 0;
            foreach ($x['by_level'] as $lv => $n) { $pdf->tableRow([$lv, $n], $i % 2 === 1); $i++; }
            $pdf->Ln(4);
        }
        if (count($x['by_dept']) > 1) {
            $pdf->sectionTitle('Summary per section/unit (' . count($x['by_dept']) . ')');
            $pdf->setTable(['#', 'Section/Unit', 'Tasks', 'Average completion'], [8, 150, 40, 50], ['C', 'L', 'C', 'C']); $pdf->tableStart(); $i = 0;
            foreach ($x['by_dept'] as $d) { $pdf->tableRow([$i + 1, $d['abbr'] ?: $d['name'], $d['n'], number_format($d['n'] ? $d['pct_sum'] / $d['n'] : 0, 1) . '%'], $i % 2 === 1); $i++; }
            $pdf->Ln(4);
        }
        $pdf->sectionTitle('Implementation - details (' . count($x['rows']) . ' tasks)');
        $pdf->setTable(['#', 'Section/Unit', 'Task', 'Month', 'Year', 'Fund requested', 'Fund approved', 'Fund received', 'Implementation', 'Level'], [8, 26, 52, 18, 11, 25, 25, 25, 61, 26], ['C', 'L', 'L', 'L', 'C', 'R', 'R', 'R', 'L', 'L']);
        $pdf->tableStart();
        if (!$x['rows']) { $pdf->SetFont('Helvetica', 'I', 9); $pdf->Cell(277, 9, 'No records for the selected period.', 1, 1, 'C'); }
        foreach ($x['rows'] as $i => $r) {
            // a very long text would make one row taller than the page: the PDF shows the first 600 characters, the Excel file the full text
            $impl = trim(preg_replace('/\s+/u', ' ', (string)$r['implementation_report']));
            if (mb_strlen($impl) > 600) $impl = rtrim(mb_substr($impl, 0, 600)) . '...';
            $pdf->tableRow([$i + 1, $r['abbr'] ?: $r['dep'], $r['task'], trp_month_name($r['m']), (string)$r['y'], trp_money($r['req']), trp_money($r['app']), trp_money($r['rec']), $impl !== '' ? $impl : '-', $r['level']], $i % 2 === 1);
        }
    }
    $pdf->signOff();
    return $pdf->Output('S');
}

/* ------------------------------------------------------------------ Excel */
function trp_xlsx(PDO $pdo, string $path, array $labels, array $o, array $x, array $signer): void
{
    $X = 'XlsxWriter'; $fund = $x['kind'] === 'fund'; $cols = trp_amount_cols($o['type']); $NM = count($cols); $N = 12 + $NM + ($fund ? 0 : 4); $now = date('d M Y, H:i'); $t = []; $merges = [];
    $who = $signer['name'] . ($signer['title'] !== '' ? ', ' . $signer['title'] : '');
    $last = chr(64 + $N);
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
    $title = trp_title() . ' - ' . TRP_TYPES[$o['type']][0];
    $add(['A' => ['UNITED REPUBLIC OF TANZANIA', $X::S_ORG, "A:$last"]], 22);
    $add(['A' => ['Pwani Regional Secretariat  |  PRIMIS - Tasks MIS', $X::S_NOTE, "A:$last"]], 16);
    $add(['A' => [mb_strtoupper($title), $X::S_RTITLE, "A:$last"]], 26); $blank();
    $add(['A' => ['REPORT PARAMETERS', $X::S_HEAD, "A:$last"]], 20);
    foreach (array_chunk($labels, 2, true) as $pr) { $keys = array_keys($pr); $spec = ['A' => [$keys[0], $X::S_LABEL, 'A:B'], 'C' => [$pr[$keys[0]], $X::S_VALUE, 'C:E']];
        if (isset($keys[1])) { $spec['F'] = [$keys[1], $X::S_LABEL, 'F:G']; $spec['H'] = [$pr[$keys[1]], $X::S_VALUE, "H:$last"]; } $add($spec, 18); }
    $blank();
    $tt = $x['totals'];
    $k = [[$fund ? 'Requests' : 'Tasks', $tt['n'] ?? 0]];
    foreach ($cols as [$ck, $cl]) $k[] = [$cl . ' (Tsh)', trp_money($tt[$ck] ?? 0)];
    if (!$fund) $k[] = ['Average completion', number_format((float)($tt['avg'] ?? 0), 1) . '%'];
    $kw = intdiv($N, count($k)); $kx = 0;
    foreach ($k as $ki => &$kk) { $from = chr(65 + $kx); $to = chr(65 + ($ki === count($k) - 1 ? $N - 1 : $kx + $kw - 1)); $kk = [$kk[0], $kk[1], $from, "$from:$to"]; $kx += $kw; } unset($kk);
    $v = []; $l = []; foreach ($k as [$lab, $val, $c, $rg]) { $v[$c] = [$val, $X::S_KPI, $rg]; $l[$c] = [$lab, $X::S_KPILAB, $rg]; }
    $add($v, 30); $add($l, 18); $blank();
    $head = static function (array $heads) use (&$t, $X): void { $t[] = ['_h' => 30] + array_map(fn($h) => ['v' => $h, 's' => $X::S_HEAD], $heads); };
    if (count($x['by_dept']) > 1) {
        $add(['A' => ['SUMMARY PER SECTION/UNIT (' . count($x['by_dept']) . ')', $X::S_SUB, "A:$last"]], 22);
        if ($fund) {
            $head(array_merge(['#', 'Section/Unit', 'Requests'], array_column($cols, 1))); $i = 0;
            foreach ($x['by_dept'] as $d) { $z = $i % 2 === 1; $c = $z ? $X::S_CELL_Z : $X::S_CELL; $cc = $z ? $X::S_CELL_CZ : $X::S_CELL_C;
                $row = [['v' => ++$i, 's' => $cc], ['v' => $d['name'], 's' => $c], ['v' => $d['n'], 's' => $cc]];
                foreach ($cols as [$ck]) $row[] = ['v' => (float)$d[$ck], 's' => $X::S_NUM];
                $t[] = $row; }
        } else {
            $head(['#', 'Section/Unit', 'Tasks', 'Average completion']); $i = 0;
            foreach ($x['by_dept'] as $d) { $z = $i % 2 === 1; $c = $z ? $X::S_CELL_Z : $X::S_CELL; $cc = $z ? $X::S_CELL_CZ : $X::S_CELL_C;
                $t[] = [['v' => ++$i, 's' => $cc], ['v' => $d['name'], 's' => $c], ['v' => $d['n'], 's' => $cc], ['v' => number_format($d['n'] ? $d['pct_sum'] / $d['n'] : 0, 1) . '%', 's' => $cc]]; }
        }
        $blank();
    }
    // ---- details: one row per budget line, with a subtotal after each section/unit and a grand total
    $lineRows = trp_line_rows($pdo, $x['rows']);
    $add(['A' => [mb_strtoupper($fund ? TRP_TYPES[$o['type']][0] : 'Implementation') . ' - DETAILS (' . count($x['rows']) . ' ' . ($fund ? 'requests' : 'tasks') . ', ' . count($lineRows) . ' lines)', $X::S_SUB, "A:$last"]], 22);
    $hRow = count($t) + 1;
    $heads = ['#', 'Section/Unit', 'Objective', 'Target', 'Activity', 'Task', 'Date requested', 'Month', 'Year', 'Status', 'GFS code', 'Code description'];
    foreach ($cols as [, $cl]) $heads[] = $cl;
    if (!$fund) array_push($heads, 'Implementation report', 'Challenges encountered', 'Measures used to overcome the challenges', 'Percentage of completion');
    $head($heads);
    $mc = array_column($cols, 2);   // money columns, in order
    $firstMoney = 12; $sum = array_fill_keys($mc, 0.0); $grand = $sum; $cur = null; $curName = ''; $i = 0; $n = 0;
    $subtotal = function (string $name, array $vals, bool $isGrand) use (&$t, &$merges, $X, $N, $firstMoney, $mc): void {
        $r = count($t) + 1; $row = array_fill(0, $N, ['s' => $X::S_SUBT]);
        $row[0] = ['v' => ($isGrand ? 'TOTAL' : 'Subtotal - ' . $name), 's' => $X::S_SUBT];
        foreach ($mc as $j => $key) $row[$firstMoney + $j] = ['v' => $vals[$key], 's' => $X::S_SUBN];
        $merges[] = 'A' . $r . ':' . chr(64 + $firstMoney) . $r; $row[$firstMoney - 1] = ['s' => $X::S_SUBT];
        $t[] = ['_h' => 26] + $row;
    };
    foreach ($lineRows as $r) {
        $dpt = (int)$r['department'];
        if ($cur !== null && $dpt !== $cur) { $subtotal($curName, $sum, false); $sum = array_fill_keys($mc, 0.0); }
        $cur = $dpt; $curName = (string)($r['dep'] ?: $r['abbr']);
        $z = $i % 2 === 1; $c = $z ? $X::S_CELL_Z : $X::S_CELL; $cc = $z ? $X::S_CELL_CZ : $X::S_CELL_C; $i++;
        $dateReq = date('d M Y', strtotime((string)$r['created']));
        $row = [['v' => $i, 's' => $cc], ['v' => $r['abbr'] ?: $r['dep'], 's' => $c], ['v' => $r['obj'], 's' => $c], ['v' => $r['tgt'], 's' => $c], ['v' => $r['act'], 's' => $c], ['v' => $r['task'], 's' => $c],
                ['v' => $dateReq, 's' => $cc], ['v' => trp_month_name($r['m']), 's' => $c], ['v' => (string)$r['y'], 's' => $cc], ['v' => $fund ? $r['status'] : $r['level'], 's' => $c], ['v' => $r['gfs'], 's' => $cc], ['v' => $r['gfs_desc'], 's' => $c]];
        foreach ($mc as $key) { $row[] = ['v' => $r[$key], 's' => $X::S_NUM]; $sum[$key] += $r[$key]; $grand[$key] += $r[$key]; }
        if (!$fund) array_push($row, ['v' => (string)$r['implementation_report'], 's' => $c], ['v' => (string)$r['challenges'], 's' => $c], ['v' => (string)$r['measures'], 's' => $c], ['v' => number_format((float)$r['percentage'], 0) . '%', 's' => $cc]);
        $t[] = $row;
    }
    $lastData = count($t);
    if ($lineRows) { $subtotal($curName, $sum, false); if (count($x['by_dept']) > 1) $subtotal('', $grand, true); $lastData = count($t); }
    else $add(['A' => ['No records for the selected period.', $X::S_CELL_C, "A:$last"]], 22);
    $blank();
    $add(['A' => ['REPORT DOWNLOADED AND CERTIFIED BY', $X::S_HEAD, "A:$last"]], 20);
    foreach ([['Name', $signer['name']], ['Title', $signer['title'] !== '' ? $signer['title'] : $signer['role']], ['Section/Unit', $signer['department'] ?: '-'], ['Date & time', $now]] as [$lab, $val]) $add(['A' => [$lab, $X::S_LABEL, 'A:B'], 'C' => [$val, $X::S_VALUE, 'C:F']], 18);
    $sigRow = $add(['A' => ['Signature', $X::S_LABEL, 'A:B'], 'C' => ['', $X::S_VALUE, 'C:F']], 46);
    $img = $signer['signature'] ? ['path' => $signer['signature'], 'col' => 2, 'row' => $sigRow - 1, 'w' => 150, 'h' => 56] : null;
    $widths = array_merge([5, 16, 28, 28, 28, 34, 13, 12, 7, 18, 14, 34], array_fill(0, $NM, 14), $fund ? [] : [40, 32, 32, 12]);
    $w = new XlsxWriter();
    $w->addSheet('Tasks report', $t, ['widths' => $widths, 'merges' => $merges, 'filter' => 'A' . $hRow . ':' . $last . max($hRow, $lastData), 'repeat' => $hRow, 'landscape' => true, 'header' => 'PRIMIS - ' . $title, 'footer' => 'Downloaded by ' . $who . ' | ' . $now, 'image' => $img]);
    $w->save($path);
}
