<?php
declare(strict_types=1);
/**
 * Department Budget Breakdown: shared data for the page (public/budget-breakdown.php) and its Excel/PDF downloads
 * (public/budget-breakdown-export.php). Read only. Active budget lines of one department for the active financial year,
 * grouped objective > target > activity, with budget, consumed (budget - balance = fund committed by saved fund requests)
 * and balance at every level.
 */
require_once __DIR__ . '/budget_control.php';
require_once __DIR__ . '/helpdesk_reports.php';   // hr_signer()
require_once __DIR__ . '/xlsx_writer.php';
require_once __DIR__ . '/pdf_report.php';

/** Departments with at least one active budget line in the financial year, keyed by id, with their totals. */
function bb_departments(PDO $pdo, int $fyId): array {
    $q = $pdo->prepare("SELECT d.id, d.name, d.abbreviation, COALESCE(SUM(b.budget),0) AS budget, COALESCE(SUM(b.balance),0) AS balance
        FROM departments d JOIN tasksmis_targets t ON t.department_id=d.id JOIN tasksmis_budgets b ON b.target_id=t.id
        JOIN tasksmis_objectives o ON o.id=b.objective_id JOIN activity_statuses bs ON bs.id=b.is_active
        WHERE d.is_active=1 AND o.financial_year=? AND bs.status='Active' GROUP BY d.id, d.name, d.abbreviation ORDER BY d.name");
    $q->execute([$fyId]);
    $out = []; foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $d) $out[(int)$d['id']] = $d;
    return $out;
}

/**
 * Everything the page and the downloads show for one department:
 * ['dept','fy','ceiling','lines','tree','budget','used','balance'].
 */
function bb_data(PDO $pdo, array $fy, array $dept): array {
    $q = $pdo->prepare("SELECT UPPER(TRIM(o.objective_code)) AS obj_code, TRIM(o.objective_name) AS obj_name,
            UPPER(TRIM(t.target_code)) AS tgt_code, TRIM(t.target_name) AS tgt_name,
            UPPER(TRIM(COALESCE(a.activity_code,''))) AS act_code, TRIM(COALESCE(a.activity_name,'')) AS act_name,
            TRIM(b.gfs_code) AS gfs, TRIM(b.description) AS descr, b.budget, b.balance
        FROM tasksmis_budgets b JOIN tasksmis_targets t ON t.id=b.target_id JOIN tasksmis_objectives o ON o.id=b.objective_id
        LEFT JOIN tasksmis_activities a ON a.id=b.activity_id JOIN activity_statuses bs ON bs.id=b.is_active
        WHERE t.department_id=? AND o.financial_year=? AND bs.status='Active'
        ORDER BY obj_code, tgt_code, act_code, gfs, b.id");
    $q->execute([(int)$dept['id'], (int)$fy['id']]);
    $lines = $q->fetchAll(PDO::FETCH_ASSOC);
    $tree = []; $tb = $tbal = 0.0;
    foreach ($lines as $l) {
        $b = (float)$l['budget']; $bal = (float)$l['balance'];
        $o = &$tree[$l['obj_code']]; $o['name'] = $l['obj_name']; $o['budget'] = ($o['budget'] ?? 0) + $b; $o['balance'] = ($o['balance'] ?? 0) + $bal;
        $t = &$o['targets'][$l['tgt_code']]; $t['name'] = $l['tgt_name']; $t['budget'] = ($t['budget'] ?? 0) + $b; $t['balance'] = ($t['balance'] ?? 0) + $bal;
        $a = &$t['activities'][$l['act_code']]; $a['name'] = $l['act_name']; $a['budget'] = ($a['budget'] ?? 0) + $b; $a['balance'] = ($a['balance'] ?? 0) + $bal;
        $a['lines'][] = $l;
        unset($o, $t, $a);
        $tb += $b; $tbal += $bal;
    }
    return ['dept' => $dept, 'fy' => $fy, 'ceiling' => bc_ceiling($pdo, (int)$dept['id'], (int)$fy['id']), 'lines' => $lines, 'tree' => $tree,
        'budget' => $tb, 'used' => max(0.0, $tb - $tbal), 'balance' => $tbal];
}

function bb_used(array $x): float { return max(0.0, (float)$x['budget'] - (float)$x['balance']); }
function bb_pct(float $part, float $whole): string { return $whole > 0 ? rtrim(rtrim(number_format($part / $whole * 100, 1), '0'), '.') . '%' : '—'; }

/**
 * The table exactly as the page shows it, flattened in display order:
 * [level, code, text, budget, consumed, balance, % consumed] where level is obj | tgt | act | line | total.
 */
function bb_rows(array $x): array {
    $r = [];
    foreach ($x['tree'] as $oc => $o) {
        $r[] = ['obj', (string)$oc, (string)$o['name'], (float)$o['budget'], bb_used($o), (float)$o['balance'], bb_pct(bb_used($o), (float)$o['budget'])];
        foreach ($o['targets'] as $tc => $t) {
            $r[] = ['tgt', (string)$tc, (string)$t['name'], (float)$t['budget'], bb_used($t), (float)$t['balance'], bb_pct(bb_used($t), (float)$t['budget'])];
            foreach ($t['activities'] as $ac => $a) {
                $r[] = ['act', $ac !== '' ? (string)$ac : '-', (string)$a['name'], (float)$a['budget'], bb_used($a), (float)$a['balance'], bb_pct(bb_used($a), (float)$a['budget'])];
                foreach ($a['lines'] as $l) { $lb = (float)$l['budget']; $lbal = (float)$l['balance']; $lu = max(0.0, $lb - $lbal);
                    $r[] = ['line', (string)$l['gfs'], (string)$l['descr'], $lb, $lu, $lbal, bb_pct($lu, $lb)]; }
            }
        }
    }
    $r[] = ['total', '', 'Total - ' . $x['dept']['name'], $x['budget'], $x['used'], $x['balance'], bb_pct($x['used'], $x['budget'])];
    return $r;
}

/** Summary cards, the same four as on the page. */
function bb_kpis(array $x): array {
    return [['Ceiling', $x['ceiling'] !== null ? 'Tsh ' . bc_money($x['ceiling']) : 'Not set'],
        ['Total budget' . ($x['ceiling'] ? ' (' . bb_pct($x['budget'], (float)$x['ceiling']) . ' of ceiling)' : ''), 'Tsh ' . bc_money($x['budget'])],
        ['Consumed (' . bb_pct($x['used'], $x['budget']) . ' of budget)', 'Tsh ' . bc_money($x['used'])],
        ['Balance (' . bb_pct($x['balance'], $x['budget']) . ' remaining)', 'Tsh ' . bc_money($x['balance'])]];
}

function bb_labels(array $x): array {
    return ['Report' => 'Department Budget Breakdown', 'Section/Unit' => (string)$x['dept']['name'], 'Financial year' => (string)$x['fy']['financial_year']];
}

function bb_filename(array $x): string {
    $d = preg_replace('/[^A-Za-z0-9]+/', '_', (string)($x['dept']['abbreviation'] ?: $x['dept']['name'])) ?? 'Department';
    return 'Budget_Breakdown_' . trim($d, '_') . '_' . str_replace('/', '-', (string)$x['fy']['financial_year']) . '_' . date('Ymd_His');
}

/* ------------------------------------------------------------------ PDF (A4 landscape, 277 mm wide) */
function bb_pdf(array $x, array $signer): string {
    $pdf = new PrimisPdfReport('Department Budget Breakdown', $signer, 'Pwani Regional Secretariat', 'Tasks Management');
    $pdf->AddPage(); $pdf->filterBox(bb_labels($x)); $pdf->kpis(bb_kpis($x));
    $pdf->sectionTitle('Budget lines (' . count($x['lines']) . ')');
    $pdf->setTable(['Code / Item', 'Budget (Tsh)', 'Consumed (Tsh)', 'Balance (Tsh)', '% Consumed'], [147, 36, 36, 36, 22], ['L', 'R', 'R', 'R', 'R']);
    $pdf->tableStart();
    // Same colours and indentation as the page: objective, target, activity, line, total.
    $look = ['obj' => [[207, 224, 247], 'B', 9.5, 0], 'tgt' => [[232, 240, 251], 'B', 9, 4], 'act' => [[245, 248, 252], 'B', 8.5, 8], 'line' => [[255, 255, 255], '', 8, 12], 'total' => [[226, 232, 240], 'B', 9.5, 0]];
    foreach (bb_rows($x) as [$lvl, $code, $text, $b, $u, $bal, $p]) {
        [$fill, $style, $size, $indent] = $look[$lvl];
        $label = $lvl === 'total' ? $text : ($code !== '' ? $code . '   ' . $text : $text);
        $pdf->styledRow([$label, bc_money($b), bc_money($u), bc_money($bal), $p], $fill, $style, $size, $indent, $lvl === 'obj', ($lvl === 'act' || $lvl === 'line') && $bal <= 0 ? 3 : -1);
    }
    $pdf->signOff();
    return $pdf->Output('S');
}

/* ------------------------------------------------------------------ Excel */
function bb_xlsx(string $path, array $x, array $signer): void {
    $X = 'XlsxWriter'; $N = 7; $last = 'G'; $now = date('d M Y, H:i'); $t = []; $merges = [];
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
    $add(['A' => ['UNITED REPUBLIC OF TANZANIA', $X::S_ORG, "A:$last"]], 22);
    $add(['A' => ['Shinyanga Regional Secretariat  |  PRIMIS - Tasks Management', $X::S_NOTE, "A:$last"]], 16);
    $add(['A' => ['DEPARTMENT BUDGET BREAKDOWN', $X::S_RTITLE, "A:$last"]], 26); $blank();
    $add(['A' => ['REPORT PARAMETERS', $X::S_HEAD, "A:$last"]], 20);
    foreach (bb_labels($x) as $k => $v) $add(['A' => [$k, $X::S_LABEL, 'A:B'], 'C' => [$v, $X::S_VALUE, "C:$last"]], 18);
    $blank();
    // the four summary cards: value row over label row
    $spans = [['A', 'B'], ['C', 'D'], ['E', 'E'], ['F', 'G']]; $v = []; $l = [];
    foreach (bb_kpis($x) as $i => [$lab, $val]) { [$a, $b] = $spans[$i]; $v[$a] = [$val, $X::S_KPI, "$a:$b"]; $l[$a] = [$lab, $X::S_KPILAB, "$a:$b"]; }
    $add($v, 30); $add($l, 30); $blank();
    $add(['A' => ['BUDGET LINES (' . count($x['lines']) . ')', $X::S_SUB, "A:$last"]], 22);
    $hRow = count($t) + 1;
    $t[] = ['_h' => 30] + array_map(fn($h) => ['v' => $h, 's' => $X::S_HEAD], ['Code', 'Item', 'Budget (Tsh)', 'Consumed (Tsh)', 'Balance (Tsh)', '% Consumed', 'Level']);
    $st = ['obj' => [$X::S_L1, $X::S_L1N, 'Objective'], 'tgt' => [$X::S_L2, $X::S_L2N, 'Target'], 'act' => [$X::S_L3, $X::S_L3N, 'Activity'],
           'line' => [$X::S_LINE, $X::S_NUM, 'Budget line'], 'total' => [$X::S_SUBT, $X::S_SUBN, 'Total']];
    foreach (bb_rows($x) as [$lvl, $code, $text, $b, $u, $bal, $p]) {
        [$s, $n, $name] = $st[$lvl];
        if ($lvl === 'total') { $add(['A' => [$text, $s, 'A:B'], 'C' => [$b, $n], 'D' => [$u, $n], 'E' => [$bal, $n], 'F' => [$p, $n], 'G' => ['', $s]], 22); continue; }
        $row = [['v' => $code, 's' => $s], ['v' => $text, 's' => $s], ['v' => $b, 's' => $n], ['v' => $u, 's' => $n],
            ['v' => $bal, 's' => ($lvl === 'line' || $lvl === 'act') && $bal <= 0 ? $X::S_NUMRED : $n], ['v' => $p, 's' => $n], ['v' => $name, 's' => $s]];
        $t[] = $lvl === 'line' ? $row : ['_h' => 20] + $row;
    }
    $lastData = count($t);
    $blank();
    $add(['A' => ['REPORT DOWNLOADED AND CERTIFIED BY', $X::S_HEAD, "A:$last"]], 20);
    foreach ([['Name', $signer['name']], ['Title', $signer['title'] !== '' ? $signer['title'] : $signer['role']], ['Section/Unit', $signer['department'] ?: '-'], ['Date & time', $now]] as [$lab, $val])
        $add(['A' => [$lab, $X::S_LABEL, 'A:B'], 'C' => [$val, $X::S_VALUE, 'C:E']], 18);
    $sigRow = $add(['A' => ['Signature', $X::S_LABEL, 'A:B'], 'C' => ['', $X::S_VALUE, 'C:E']], 46);
    $img = $signer['signature'] ? ['path' => $signer['signature'], 'col' => 2, 'row' => $sigRow - 1, 'w' => 150, 'h' => 56] : null;
    $w = new XlsxWriter();
    $w->addSheet('Budget breakdown', $t, ['widths' => [14, 70, 18, 18, 18, 13, 13], 'merges' => $merges,
        'filter' => 'A' . $hRow . ':' . $last . max($hRow, $lastData), 'repeat' => $hRow, 'landscape' => true,
        'header' => 'PRIMIS - Department Budget Breakdown', 'footer' => 'Downloaded by ' . $who . ' | ' . $now, 'image' => $img]);
    $w->save($path);
}
