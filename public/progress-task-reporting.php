<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/budget_control.php';
require_login();
if (!user_can('view_task_reporting_progress')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$fy = bc_active_fy($pdo);
/* optional month filter: tasks that reached Under Payment (the stage from which implementation reporting starts) */
$months = []; $sel = (string)($_GET['period'] ?? '');
if ($fy) {
    $mq = $pdo->prepare('SELECT DISTINCT t.year, t.month, m.month_name FROM tasksmis_tasks t LEFT JOIN months m ON m.id=t.month WHERE t.financial_year=? AND t.request_status>=8 ORDER BY t.year DESC, t.month DESC');
    $mq->execute([(int)$fy['id']]);
    foreach ($mq->fetchAll() as $m) $months[sprintf('%04d-%02d', $m['year'], $m['month'])] = (($m['month_name'] ?? '') !== '' ? $m['month_name'] : date('F', mktime(0, 0, 0, (int)$m['month'], 1))) . ', ' . (int)$m['year'];
}
if (!isset($months[$sel])) $sel = '';
$rows = []; $tTasks = $tReported = $tApproved = 0; $tFund = $tRecv = 0.0;
if ($fy) {
    $sql = 'SELECT t.department, d.name, COUNT(DISTINCT t.task_code) AS tasks, COUNT(DISTINCT CASE WHEN r.status_id IS NOT NULL AND r.status_id<>' . IMP_ST_DRAFT . ' THEN t.task_code END) AS reported, COUNT(DISTINCT CASE WHEN r.status_id=' . IMP_ST_APPROVED . ' THEN t.task_code END) AS approved_reports, COALESCE(SUM(t.approved_fund),0) AS approved_fund, COALESCE(SUM(t.received_fund),0) AS received FROM tasksmis_tasks t LEFT JOIN departments d ON d.id=t.department LEFT JOIN tasksmis_implementation_reports r ON r.task_code=t.task_code WHERE t.financial_year=? AND t.request_status>=8';
    $p = [(int)$fy['id']];
    if ($sel !== '') { $sql .= ' AND t.year=? AND t.month=?'; $p[] = (int)substr($sel, 0, 4); $p[] = (int)substr($sel, 5, 2); }
    $sql .= ' GROUP BY t.department, d.name ORDER BY d.name';
    $q = $pdo->prepare($sql); $q->execute($p);
    foreach ($q->fetchAll() as $r) {
        $rows[] = ['name' => $r['name'] ?: '—', 'tasks' => (int)$r['tasks'], 'reported' => (int)$r['reported'], 'approved' => (int)$r['approved_reports'], 'fund' => (float)$r['approved_fund'], 'recv' => (float)$r['received'], 'pct' => pm_percent((float)$r['reported'], (float)$r['tasks'])];
        $tTasks += (int)$r['tasks']; $tReported += (int)$r['reported']; $tApproved += (int)$r['approved_reports']; $tFund += (float)$r['approved_fund']; $tRecv += (float)$r['received'];
    }
}
$overall = pm_percent((float)$tReported, (float)$tTasks);
$title = 'Task Reporting Progress';
require_once __DIR__ . '/../includes/header.php';
echo pm_css();
?>
<section class="page-content management-frame">
<?php if (!$fy): ?><div class="alert alert-warning">No active financial year is configured.</div><?php else: ?>
<div class="pm-summary"><div class="pm-summary-title"><i class="fa fa-line-chart me-2" aria-hidden="true"></i>Task Reporting Summary · <?= e($sel !== '' ? $months[$sel] : 'all months') ?></div><div class="pm-grid">
<div class="pm-card"><span class="pm-lbl">Tasks to report</span><strong><?= (int)$tTasks ?></strong></div>
<div class="pm-card"><span class="pm-lbl">Reports submitted</span><strong><?= (int)$tReported ?></strong></div>
<div class="pm-card"><span class="pm-lbl">Reports approved</span><strong><?= (int)$tApproved ?></strong></div>
<div class="pm-card"><span class="pm-lbl">Overall progress</span><?= pm_bar($overall) ?></div>
<div class="pm-card"><span class="pm-lbl">Fund received out of fund approved</span><strong>Tsh <?= bc_money($tRecv) ?> / <?= bc_money($tFund) ?></strong></div></div></div>
<?= pm_legend() ?>
<form method="get" class="row g-2 mb-3"><div class="col-md-5"><input class="form-control" id="pmSearch" placeholder="Search department"></div><div class="col-md-4"><select class="form-select" name="period" onchange="this.form.submit()" aria-label="Filter by month"><option value="">All months</option><?php foreach ($months as $k => $label): ?><option value="<?= e($k) ?>"<?= $k === $sel ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div></form>
<div class="card border-0 shadow-sm"><div class="card-body"><div class="table-responsive"><table data-export="Task reporting progress" class="table table-hover align-middle pm-table" id="pmTable"><thead><tr><th>S/No.</th><th>Department</th><th class="text-end">Tasks to report</th><th class="text-end">Reports submitted</th><th class="text-end">Reports approved</th><th class="text-end">Fund approved</th><th class="text-end">Fund received</th><th>Progress</th></tr></thead><tbody>
<?php foreach ($rows as $i => $r): ?>
<tr class="pm-row"><td><?= $i + 1 ?></td><td><?= e($r['name']) ?></td><td class="pm-num"><?= (int)$r['tasks'] ?></td><td class="pm-num"><?= (int)$r['reported'] ?></td><td class="pm-num"><?= (int)$r['approved'] ?></td><td class="pm-num"><?= bc_money($r['fund']) ?></td><td class="pm-num"><?= bc_money($r['recv']) ?></td><td><?= pm_bar($r['pct']) ?></td></tr>
<?php endforeach; ?><?php if (!$rows): ?><tr><td colspan="8" class="text-center text-muted py-4">No tasks have reached the reporting stage yet.</td></tr><?php endif; ?>
</tbody></table></div></div></div><?php endif; ?></section>
<?= pm_filter_js('pmSearch', 'pmTable') ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
