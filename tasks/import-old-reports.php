<?php
declare(strict_types=1);
/**
 * Import old implementation reports from a CSV into tasksmis_implementation_reports (one report per task_code).
 *
 * CSV (header row): task_id, task_code, implementation, challenges, measures, percentage, status, created_by, updated_by, created_at, updated_at
 *   The old system wrote one row per task LINE; lines of the same task carry the same text, so they become one report.
 *
 * Status given to every report:
 *   - tasks of the --draft-month (default 2026-11) -> Draft (IMP_ST_DRAFT): the Budget Officer can still edit and submit them
 *   - every other task                             -> Approved (IMP_ST_APPROVED)
 *
 * Usage (command line only):
 *   php tasks/import-old-reports.php "C:\path\weekly_tasks.csv"                         dry run, changes nothing
 *   php tasks/import-old-reports.php "C:\path\weekly_tasks.csv" --commit                imports
 *   php tasks/import-old-reports.php "C:\path\weekly_tasks.csv" --draft-month=2026-11   another month as Draft
 *
 * Tasks must already be in tasksmis_tasks (tasks/import-old-tasks.php). Tasks that already have a report are left untouched.
 * Everything is inserted in one transaction.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';   // IMP_ST_* constants
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$file = $argv[1] ?? '';
$commit = in_array('--commit', $argv, true);
$draftMonth = '2026-11';
foreach ($argv as $a) if (preg_match('/^--draft-month=(\d{4})-(\d{1,2})$/', $a, $m)) $draftMonth = $m[1] . '-' . str_pad($m[2], 2, '0', STR_PAD_LEFT);
[$dy, $dm] = array_map('intval', explode('-', $draftMonth));
if ($file === '' || !is_file($file)) { fwrite(STDERR, "Give the CSV path. Example: php tasks/import-old-reports.php \"C:\\data\\weekly_tasks.csv\" [--commit]\n"); exit(2); }

// task month/year of each task code, and the codes that already have a report
$tasks = $pdo->query('SELECT task_code, MIN(month) m, MIN(year) y FROM tasksmis_tasks GROUP BY task_code')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
$hasReport = array_flip($pdo->query('SELECT task_code FROM tasksmis_implementation_reports')->fetchAll(PDO::FETCH_COLUMN));

$dt = static function (string $v): ?string {
    $v = trim($v); if ($v === '') return null;
    foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d G:i', 'd/m/Y H:i', 'd/m/Y G:i', 'Y-m-d'] as $f) { $d = DateTime::createFromFormat('!' . $f, $v); if ($d && $d->format($f) === $v) return $d->format('Y-m-d H:i:s'); }
    $t = strtotime($v); return $t ? date('Y-m-d H:i:s', $t) : null;
};
$clean = static fn(?string $s): ?string => ($s = trim(str_replace("\r\n", "\n", (string)$s))) === '' ? null : $s;

$h = fopen($file, 'r'); $line = 0; $reports = []; $skip = []; $note = ['lines' => 0, 'merged' => 0, 'text_differs' => 0, 'pct_blank' => 0, 'pct_clamped' => 0, 'already' => 0];
while (($r = fgetcsv($h, 0, ',', '"', '\\')) !== false) {
    $line++;
    if ($line === 1) { $r[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$r[0]); if (strtolower(trim((string)$r[0])) === 'task_id') continue; }
    if ($r === [null]) continue;
    if (count($r) !== 11) { $skip[] = "row $line: " . count($r) . ' columns instead of 11'; continue; }
    $note['lines']++;
    $code = trim((string)$r[1]);
    if (!isset($tasks[$code])) { $skip[] = "row $line: task $code is not in tasksmis_tasks"; continue; }
    if (isset($hasReport[$code])) { $note['already']++; continue; }
    $text = $clean($r[2]); $ch = $clean($r[3]); $me = $clean($r[4]);
    $p = trim((string)$r[5]); if ($p === '') { $note['pct_blank']++; $p = '0'; }
    $pct = (float)str_replace(',', '.', $p); if ($pct < 0 || $pct > 100) { $note['pct_clamped']++; $pct = max(0.0, min(100.0, $pct)); }
    if (isset($reports[$code])) {   // another line of the same task: keep one report
        $note['merged']++;
        if ($text !== null && $text !== $reports[$code]['implementation_report']) { $note['text_differs']++; $reports[$code]['implementation_report'] .= "\n" . $text; }
        $reports[$code]['percentage'] = max($reports[$code]['percentage'], $pct);
        continue;
    }
    $isDraft = (int)$tasks[$code]['m'] === $dm && (int)$tasks[$code]['y'] === $dy;
    $reports[$code] = ['task_code' => $code, 'implementation_report' => $text, 'challenges' => $ch, 'measures' => $me, 'percentage' => $pct,
        'status_id' => $isDraft ? IMP_ST_DRAFT : IMP_ST_APPROVED, 'created_by' => null, 'updated_by' => null,
        'created_at' => $dt((string)$r[9]) ?? date('Y-m-d H:i:s'), 'updated_at' => $dt((string)$r[10]) ?? date('Y-m-d H:i:s')];
}
fclose($h);

$byStatus = array_count_values(array_column($reports, 'status_id'));
echo ($commit ? 'IMPORT' : 'DRY RUN (nothing changed)') . " - $file\n";
echo "  CSV lines read            : {$note['lines']}\n";
echo '  reports to create         : ' . count($reports) . '  (Draft for ' . $draftMonth . ': ' . ($byStatus[IMP_ST_DRAFT] ?? 0) . ', Approved: ' . ($byStatus[IMP_ST_APPROVED] ?? 0) . ")\n";
echo "  lines merged into a task  : {$note['merged']} (with a different text, joined: {$note['text_differs']})\n";
echo "  tasks that already had a report (left untouched): {$note['already']}\n";
echo "  blank percentage -> 0     : {$note['pct_blank']}, percentage outside 0-100 corrected: {$note['pct_clamped']}\n";
echo '  rows skipped              : ' . count($skip) . "\n";
foreach (array_slice($skip, 0, 20) as $s) echo "    $s\n";
if (!$commit) { echo "\nRun again with --commit to import.\n"; exit(0); }
if (!$reports) { echo "Nothing to import.\n"; exit(0); }

$cols = ['task_code', 'implementation_report', 'challenges', 'measures', 'percentage', 'status_id', 'created_by', 'updated_by', 'created_at', 'updated_at'];
$ins = $pdo->prepare('INSERT INTO tasksmis_implementation_reports (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
$done = 0;
try {
    $pdo->beginTransaction();
    foreach ($reports as $x) { $ins->execute(array_map(static fn($c) => $x[$c], $cols)); $done++; }
    $pdo->prepare('INSERT INTO audit_logs(user_id,target_user_id,event_type,description,ip_address,user_agent) VALUES(?,?,?,?,?,?)')
        ->execute([null, null, 'implementation_reports.imported', 'Imported ' . $done . ' old implementation reports from ' . basename($file) . ' (' . $draftMonth . ' as Draft, others Approved)', 'cli', 'import-old-reports.php']);
    $pdo->commit();
    echo "\nImported $done implementation reports.\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    echo "\nIMPORT FAILED at report " . ($done + 1) . ': ' . $e->getMessage() . "\nNothing was imported.\n";
}
