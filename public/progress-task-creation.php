<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/budget_control.php';
require_login();
if (!user_can('view_task_creation_progress')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$fy = bc_active_fy($pdo);
$taskMonth = $pdo->query("SELECT tm.month, tm.year, tm.task_deadline, m.month_name FROM tasksmis_month tm JOIN activity_statuses s ON s.id=tm.is_active AND s.status='Active' LEFT JOIN months m ON m.id=tm.month ORDER BY tm.year DESC, tm.month DESC, tm.id DESC LIMIT 1")->fetch() ?: null;
$cashMonth = $pdo->query("SELECT cm.month, cm.year, m.month_name FROM tasksmis_monthly_cashflow cm JOIN activity_statuses s ON s.id=cm.is_active AND s.status='Active' LEFT JOIN months m ON m.id=cm.month ORDER BY cm.year DESC, cm.month DESC, cm.id DESC LIMIT 1")->fetch() ?: null;
$monthLabel = static fn(?array $m): string => $m ? (((string)($m['month_name'] ?? '')) !== '' ? $m['month_name'] : date('F', mktime(0, 0, 0, (int)$m['month'], 1))) . ', ' . (int)$m['year'] : 'not configured';
$rows = []; $sumCash = $sumReq = 0.0; $over = 0;
if ($fy && $taskMonth && $cashMonth) {
    $cash = [];
    $cq = $pdo->prepare('SELECT department, COALESCE(SUM(cashflow_amount),0) FROM tasksmis_cashflow WHERE month=? AND year=? AND financial_year=? GROUP BY department');
    $cq->execute([(int)$cashMonth['month'], (int)$cashMonth['year'], (string)$fy['financial_year']]);
    foreach ($cq->fetchAll(PDO::FETCH_NUM) as [$d, $a]) $cash[(int)$d] = (float)$a;
    // fund requested = same measure as the task creation page: analysed fund once AAS PC analysed it, otherwise the requested amount
    $req = []; $cnt = [];
    $rq = $pdo->prepare('SELECT t.department, COALESCE(SUM(CASE WHEN t.request_status>=4 AND t.analyzed_fund>0 THEN t.analyzed_fund ELSE t.amount_requested END),0) AS fund, COUNT(DISTINCT t.task_code) AS tasks FROM tasksmis_tasks t WHERE t.month=? AND t.year=? AND t.financial_year=? GROUP BY t.department');
    $rq->execute([(int)$taskMonth['month'], (int)$taskMonth['year'], (int)$fy['id']]);
    foreach ($rq->fetchAll() as $r) { $req[(int)$r['department']] = (float)$r['fund']; $cnt[(int)$r['department']] = (int)$r['tasks']; }
    foreach ($pdo->query('SELECT id, name FROM departments WHERE is_active=1 ORDER BY name')->fetchAll() as $d) {
        $id = (int)$d['id']; $c = $cash[$id] ?? 0.0; $r = $req[$id] ?? 0.0;
        if ($c <= 0 && $r <= 0) continue;
        $rows[] = ['name' => $d['name'], 'cash' => $c, 'req' => $r, 'tasks' => $cnt[$id] ?? 0, 'pct' => pm_percent($r, $c)];
        $sumCash += $c; $sumReq += $r; if ($r > $c) $over++;
    }
}
$overall = pm_percent($sumReq, $sumCash);
$dl = $taskMonth ? task_deadline_status((string)($taskMonth['task_deadline'] ?? '')) : null;
$title = 'Task Creation Progress';
require_once __DIR__ . '/../includes/header.php';
echo pm_css();
?>
<section class="page-content management-frame">
<?php if (!$fy || !$taskMonth || !$cashMonth): ?><div class="alert alert-warning">An active financial year, Tasks Month and Cashflow Month must be configured to show this page.</div><?php else: ?>
<?php if ($dl !== null && $dl['configured']): ?><?php if ($dl['passed']): ?><div class="alert alert-danger task-deadline-alert" role="alert"><i class="fa fa-lock me-2" aria-hidden="true"></i><strong>Deadline passed.</strong> The deadline for creating and submitting tasks for <?= e($monthLabel($taskMonth)) ?> was <strong><?= e($dl['label']) ?></strong>.</div><?php else: $soon = $dl['seconds_left'] <= 86400; ?><div class="alert alert-<?= $soon ? 'warning' : 'info' ?> task-deadline-alert" role="status"><i class="fa fa-clock-o me-2" aria-hidden="true"></i><strong>Deadline not yet reached.</strong> Tasks for <?= e($monthLabel($taskMonth)) ?> can be created and submitted until <strong><?= e($dl['label']) ?></strong>. Time remaining: <strong id="deadlineCountdown" data-seconds-left="<?= (int)$dl['seconds_left'] ?>"></strong></div><?php endif; ?><?php endif; ?>
<div class="pm-summary"><div class="pm-summary-title"><i class="fa fa-line-chart me-2" aria-hidden="true"></i>Task Creation Summary · tasks <?= e($monthLabel($taskMonth)) ?> · cashflow <?= e($monthLabel($cashMonth)) ?></div><div class="pm-grid">
<div class="pm-card"><span class="pm-lbl">Total active cashflow</span><strong>Tsh <?= bc_money($sumCash) ?>/=</strong></div>
<div class="pm-card"><span class="pm-lbl">Total fund requested</span><strong>Tsh <?= bc_money($sumReq) ?>/=</strong></div>
<div class="pm-card"><span class="pm-lbl">Overall progress</span><?= pm_bar($overall) ?></div>
<div class="pm-card"><span class="pm-lbl">Departments over cashflow</span><strong><?= (int)$over ?> of <?= count($rows) ?></strong></div></div></div>
<?= pm_legend() ?>
<div class="row g-2 mb-3"><div class="col-md-6"><input class="form-control" id="pmSearch" placeholder="Search department"></div></div>
<div class="card border-0 shadow-sm"><div class="card-body"><div class="table-responsive"><table data-export="Task creation progress" class="table table-hover align-middle pm-table" id="pmTable"><thead><tr><th>S/No.</th><th>Department</th><th class="text-end">Tasks</th><th class="text-end">Active cashflow</th><th class="text-end">Fund requested</th><th class="text-end">Balance</th><th>Progress</th></tr></thead><tbody>
<?php foreach ($rows as $i => $r): ?>
<tr class="pm-row"><td><?= $i + 1 ?></td><td><?= e($r['name']) ?></td><td class="pm-num"><?= (int)$r['tasks'] ?></td><td class="pm-num"><?= bc_money($r['cash']) ?></td><td class="pm-num"><?= bc_money($r['req']) ?></td><td class="pm-num <?= $r['req'] > $r['cash'] ? 'text-danger fw-semibold' : '' ?>"><?= ($r['req'] > $r['cash'] ? '-' : '') . bc_money(abs($r['cash'] - $r['req'])) ?></td>
<td><?php if ($r['cash'] > 0): ?><?= pm_bar($r['pct']) ?><?php if ($r['req'] > $r['cash']): ?><span class="badge text-bg-danger mt-1">Over cashflow</span><?php endif; ?><?php else: ?><span class="text-muted small">No cashflow allocated</span><?php endif; ?></td></tr>
<?php endforeach; ?><?php if (!$rows): ?><tr><td colspan="7" class="text-center text-muted py-4">No cashflow or task requests for the active months.</td></tr><?php endif; ?>
</tbody></table></div></div></div><?php endif; ?></section>
<?= pm_filter_js('pmSearch', 'pmTable') ?><?= pm_countdown_js() ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
