<?php
declare(strict_types=1);
/**
 * Import old fund requests (tasks) from a CSV into tasksmis_tasks.
 *
 * The CSV has no header and the 23 columns of tasksmis_tasks in table order:
 *   id, task_code, task, weekstart, weekend, month, year, financial_year, objective_id, target_id, activity_id,
 *   resource_type, budget_id, amount_requested, balance_before, analyzed_fund, approved_fund, disbursed_fund,
 *   received_fund, department, request_status, created_at, updated_at
 *
 * Usage (command line only):
 *   php tasks/import-old-tasks.php "C:\path\tasks.csv"            dry run: checks every row, changes nothing
 *   php tasks/import-old-tasks.php "C:\path\tasks.csv" --commit   imports
 *
 * What it does:
 *  - cleans amounts ("5,000,000" -> 5000000), empty links -> NULL, "2021-11-29 9:43" -> "2021-11-29 09:43:00"
 *  - keeps the old id when it is free (task_code is what implementation reports and comments use, so a new id is harmless)
 *  - required links (financial year, department, resource type, request status) missing in PRIMIS -> the row is skipped
 *  - optional links (objective, target, activity, budget line) missing in PRIMIS -> left empty (NULL), reported
 *  - skips rows already imported (same task_code + budget line + amount + created_at)
 *  - the deadline trigger trg_tasksmis_tasks_deadline_bi blocks old months, so it is removed for the import and always
 *    recreated afterwards with its exact original definition, even if the import fails
 *  - everything is inserted in one transaction: on any error nothing is kept
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require __DIR__ . '/../config/database.php';
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$file = $argv[1] ?? '';
$commit = in_array('--commit', $argv, true);
if ($file === '' || !is_file($file)) { fwrite(STDERR, "Give the CSV path. Example: php tasks/import-old-tasks.php \"C:\\data\\tasks.csv\" [--commit]\n"); exit(2); }

$cols = ['id', 'task_code', 'task', 'weekstart', 'weekend', 'month', 'year', 'financial_year', 'objective_id', 'target_id', 'activity_id',
    'resource_type', 'budget_id', 'amount_requested', 'balance_before', 'analyzed_fund', 'approved_fund', 'disbursed_fund', 'received_fund',
    'department', 'request_status', 'created_at', 'updated_at'];
$money = ['amount_requested', 'balance_before', 'analyzed_fund', 'approved_fund', 'disbursed_fund', 'received_fund'];
$required = ['financial_year' => 'financial_years', 'department' => 'departments', 'resource_type' => 'tasksmis_resources_types', 'request_status' => 'tasksmis_request_statuses'];
$optional = ['objective_id' => 'tasksmis_objectives', 'target_id' => 'tasksmis_targets', 'activity_id' => 'tasksmis_activities', 'budget_id' => 'tasksmis_budgets'];

// ids that exist in each referenced table
$exists = [];
foreach ($required + $optional as $col => $table) $exists[$col] = array_flip(array_map('intval', $pdo->query("SELECT id FROM `$table`")->fetchAll(PDO::FETCH_COLUMN)));
$usedIds = array_flip(array_map('intval', $pdo->query('SELECT id FROM tasksmis_tasks')->fetchAll(PDO::FETCH_COLUMN)));
// resource type written as text in the old system (Swahili or English) -> PRIMIS id
$rtText = [];
foreach ($pdo->query('SELECT id, recource_type FROM tasksmis_resources_types')->fetchAll(PDO::FETCH_NUM) as [$rid, $rname]) $rtText[mb_strtolower(trim((string)$rname))] = (int)$rid;
$rtText += ['rasilimali watu tu' => 2, 'rasilimali watu' => 2, 'rasilimali fedha tu' => 1, 'rasilimali fedha' => 1, 'rasilimali fedha na watu' => 3, 'rasilimali watu na fedha' => 3];
// rows already in PRIMIS (from an earlier import); lines that look alike inside the CSV are different lines and are all kept
$already = array_flip($pdo->query("SELECT CONCAT(task_code,'|',COALESCE(budget_id,''),'|',amount_requested,'|',created_at) FROM tasksmis_tasks")->fetchAll(PDO::FETCH_COLUMN));

$num = static function (string $v, bool &$bad): ?float { $v = trim(str_replace([',', ' '], '', $v)); if ($v === '') return 0.0; if (!preg_match('/^-?\d+(\.\d+)?$/', $v)) { $bad = true; return 0.0; } return (float)$v; };
$dt = static function (string $v, bool $withTime): ?string {
    $v = trim($v); if ($v === '') return null;
    foreach ($withTime ? ['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d G:i', 'd/m/Y H:i', 'd/m/Y G:i', 'Y-m-d'] : ['Y-m-d', 'd/m/Y'] as $f) {
        $d = DateTime::createFromFormat('!' . $f, $v); if ($d && $d->format($f) === $v) return $d->format($withTime ? 'Y-m-d H:i:s' : 'Y-m-d');
    }
    $t = strtotime($v); return $t ? date($withTime ? 'Y-m-d H:i:s' : 'Y-m-d', $t) : null;
};

$h = fopen($file, 'r'); $line = 0;
$ok = []; $skip = []; $note = ['money_cleaned' => 0, 'money_not_number' => 0, 'link_emptied' => [], 'new_id' => 0, 'task_truncated' => 0, 'duplicate' => 0, 'resource_text' => 0, 'approved_gt_requested' => 0, 'paid_approved_zero' => 0];
while (($r = fgetcsv($h, 0, ',', '"', '\\')) !== false) {
    $line++;
    if ($r === [null] || (count($r) === 1 && trim((string)$r[0]) === '')) continue;
    if ($line === 1) $r[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$r[0]);   // Excel/UTF-8 files often start with a byte-order mark
    if ($line === 1 && strtolower(trim((string)$r[0], " \"")) === 'id') continue;   // header row, if any
    if (count($r) !== 23) { $skip[] = "row $line: " . count($r) . ' columns instead of 23'; continue; }
    $x = array_combine($cols, array_map(static fn($v) => (string)$v, $r));
    $why = [];
    foreach ($money as $m) { $bad = false; if (str_contains($x[$m], ',')) $note['money_cleaned']++; $x[$m] = $num($x[$m], $bad); if ($bad) $note['money_not_number']++; }
    foreach (['weekstart', 'weekend'] as $c) { $x[$c] = $dt($x[$c], false); if ($x[$c] === null) $why[] = "$c is not a date"; }
    foreach (['created_at', 'updated_at'] as $c) $x[$c] = $dt($x[$c], true) ?? date('Y-m-d H:i:s');
    foreach (['month', 'year'] as $c) { if (!ctype_digit(trim($x[$c]))) $why[] = "$c is not a number"; $x[$c] = (int)$x[$c]; }
    if ($x['month'] < 1 || $x['month'] > 12) $why[] = 'month out of range';
    $x['task_code'] = trim($x['task_code']); if ($x['task_code'] === '') $why[] = 'empty task_code';
    $x['task'] = trim(str_replace("\r\n", "\n", $x['task'])); if (mb_strlen($x['task']) > 1000) { $x['task'] = mb_substr($x['task'], 0, 1000); $note['task_truncated']++; }
    $rt = mb_strtolower(trim($x['resource_type']));
    if ($rt !== '' && !ctype_digit($rt)) { if (isset($rtText[$rt])) { $x['resource_type'] = (string)$rtText[$rt]; $note['resource_text']++; } }
    foreach ($required as $c => $t) { $v = trim($x[$c]); if ($v === '' || !isset($exists[$c][(int)$v])) $why[] = "$c " . ($v === '' ? '(empty)' : $v) . " not in $t"; $x[$c] = (int)$v; }
    foreach ($optional as $c => $t) {
        $v = trim($x[$c]);
        if ($v === '' || $v === '0') { $x[$c] = null; continue; }
        if (!isset($exists[$c][(int)$v])) { $note['link_emptied'][$c] = ($note['link_emptied'][$c] ?? 0) + 1; $x[$c] = null; continue; }
        $x[$c] = (int)$v;
    }
    if ($why) { $skip[] = "row $line (" . $x['task_code'] . '): ' . implode('; ', $why); continue; }
    $key = $x['task_code'] . '|' . ($x['budget_id'] ?? '') . '|' . number_format($x['amount_requested'], 0, '.', '') . '|' . $x['created_at'];
    if (isset($already[$key])) { $note['duplicate']++; continue; }
    $id = (int)$x['id'];
    if ($id < 1 || isset($usedIds[$id])) { $x['id'] = null; $note['new_id']++; } else { $x['id'] = $id; $usedIds[$id] = 1; }
    if ($x['approved_fund'] > $x['amount_requested']) $note['approved_gt_requested']++;
    if ($x['request_status'] === 9 && $x['approved_fund'] == 0.0) $note['paid_approved_zero']++;
    $ok[] = $x;
}
fclose($h);

// ---- report
$years = []; foreach ($ok as $x) $years[$x['year']] = ($years[$x['year']] ?? 0) + 1; ksort($years);
echo ($commit ? 'IMPORT' : 'DRY RUN (nothing changed)') . " - $file\n";
echo '  rows ready to import : ' . count($ok) . '  by year ' . json_encode($years) . "\n";
echo '  rows skipped         : ' . count($skip) . "\n";
echo '  already in PRIMIS    : ' . $note['duplicate'] . "\n";
echo '  amounts with commas cleaned: ' . $note['money_cleaned'] . ', amounts that were not numbers (set to 0): ' . $note['money_not_number'] . "\n";
echo '  resource type written as text, converted (e.g. "Rasilimali watu tu" -> Human resources): ' . $note['resource_text'] . "\n";
echo '  links not found in PRIMIS, left empty: ' . ($note['link_emptied'] ? json_encode($note['link_emptied']) : 'none') . "\n";
echo '  rows given a new id (old id 0 or taken): ' . $note['new_id'] . ', task text cut to 1000 characters: ' . $note['task_truncated'] . "\n";
echo '  check later (imported as they are): approved > requested: ' . $note['approved_gt_requested'] . ', Paid with approved = 0: ' . $note['paid_approved_zero'] . "\n";
foreach (array_slice($skip, 0, 25) as $s) echo "    skipped $s\n";
if (count($skip) > 25) echo '    ... and ' . (count($skip) - 25) . " more\n";
if (!$commit) { echo "\nRun again with --commit to import.\n"; exit(0); }
if (!$ok) { echo "Nothing to import.\n"; exit(0); }

// ---- import: remove the deadline trigger, insert in one transaction, always put the trigger back
$trg = $pdo->query("SELECT ACTION_TIMING, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_tasksmis_tasks_deadline_bi'")->fetch(PDO::FETCH_ASSOC);
$recreate = $trg ? "CREATE TRIGGER trg_tasksmis_tasks_deadline_bi {$trg['ACTION_TIMING']} {$trg['EVENT_MANIPULATION']} ON `{$trg['EVENT_OBJECT_TABLE']}` FOR EACH ROW {$trg['ACTION_STATEMENT']}" : null;
if ($recreate) file_put_contents(__DIR__ . '/../storage/trg_tasksmis_tasks_deadline_bi.sql', "DELIMITER \$\$\n$recreate\$\$\nDELIMITER ;\n");   // copy in case the server stops mid-way
$sql = 'INSERT INTO tasksmis_tasks (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')';
$done = 0;
try {
    if ($recreate) $pdo->exec('DROP TRIGGER IF EXISTS trg_tasksmis_tasks_deadline_bi');
    $pdo->beginTransaction();
    $ins = $pdo->prepare($sql);
    foreach ($ok as $x) { $ins->execute(array_map(static fn($c) => $x[$c], $cols)); $done++; }
    $pdo->prepare('INSERT INTO audit_logs(user_id,target_user_id,event_type,description,ip_address,user_agent) VALUES(?,?,?,?,?,?)')
        ->execute([null, null, 'tasks.imported', 'Imported ' . $done . ' old fund request lines from ' . basename($file), 'cli', 'import-old-tasks.php']);
    $pdo->commit();
    echo "\nImported $done rows.\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo "\nIMPORT FAILED at row " . ($done + 1) . ' (task ' . ($ok[$done]['task_code'] ?? '?') . '): ' . $e->getMessage() . "\nNothing was imported.\n";
} finally {
    if ($recreate) {
        $pdo->exec('DROP TRIGGER IF EXISTS trg_tasksmis_tasks_deadline_bi');
        $pdo->exec($recreate);
        $back = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME='trg_tasksmis_tasks_deadline_bi'")->fetchColumn();
        echo $back ? "Deadline trigger restored.\n" : "WARNING: the deadline trigger could not be restored - run storage/trg_tasksmis_tasks_deadline_bi.sql in phpMyAdmin.\n";
    }
}
