<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/budget_control.php';
require_once __DIR__ . '/../includes/dashboard_widgets.php';
require_login();
if (!user_can_any(['view_tasks_dashboard', 'manage_tasks'])) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$user = auth_user();
$userId = (int)(current_user_id() ?? 0);
$firstName = explode(' ', trim((string)($user['full_name'] ?? 'User')))[0] ?: 'User';

/* ---- scope: oversight roles see every department, everybody else only their own ---- */
$scopeAll = user_can_any(['manage_tasks', 'view_fund_requests_awaiting_analysis', 'view_fund_requests_pending_approval', 'view_approved_fund_requests_for_payment', 'view_budget_progress', 'view_task_creation_progress', 'view_task_reporting_progress']);
$departmentId = 0; $departmentName = '';
if (!$scopeAll) {
    $d = $pdo->prepare('SELECT e.department, dp.name FROM users u JOIN employees e ON e.id=u.employee_id LEFT JOIN departments dp ON dp.id=e.department WHERE u.id=? LIMIT 1');
    $d->execute([$userId]); $row = $d->fetch();
    $departmentId = (int)($row['department'] ?? 0); $departmentName = (string)($row['name'] ?? '');
}
$tDept = $scopeAll ? '' : ' AND t.department=?';            // appended to queries on tasksmis_tasks t
$pDept = $scopeAll ? [] : [$departmentId];

$fy = bc_active_fy($pdo);
$taskMonth = $pdo->query("SELECT tm.month, tm.year, tm.task_deadline, m.month_name FROM tasksmis_month tm JOIN activity_statuses s ON s.id=tm.is_active AND s.status='Active' LEFT JOIN months m ON m.id=tm.month ORDER BY tm.year DESC, tm.month DESC, tm.id DESC LIMIT 1")->fetch() ?: null;
$cashMonth = $pdo->query("SELECT cm.month, cm.year, m.month_name FROM tasksmis_monthly_cashflow cm JOIN activity_statuses s ON s.id=cm.is_active AND s.status='Active' LEFT JOIN months m ON m.id=cm.month ORDER BY cm.year DESC, cm.month DESC, cm.id DESC LIMIT 1")->fetch() ?: null;
$monthLabel = static fn(?array $m): string => $m ? ((($m['month_name'] ?? '') !== '' ? $m['month_name'] : date('F', mktime(0, 0, 0, (int)$m['month'], 1))) . ', ' . (int)$m['year']) : 'not configured';

$statusNames = [];
foreach ($pdo->query('SELECT id, status FROM tasksmis_request_statuses ORDER BY id ASC') as $r) $statusNames[(int)$r['id']] = (string)$r['status'];
$committed = 'CASE WHEN t.request_status>=4 AND t.analyzed_fund>0 THEN t.analyzed_fund ELSE t.amount_requested END';

$byStatus = array_fill_keys(array_keys($statusNames), ['n' => 0, 'fund' => 0.0]);
$fundRequested = $fundApproved = $fundPaid = $fundReceived = $monthlyCash = 0.0; $totalRequests = 0;
$deptRows = [];
$ready = $fy && $taskMonth;
if ($ready) {
    $q = $pdo->prepare("SELECT t.request_status AS sid, COUNT(DISTINCT t.task_code) AS n, COALESCE(SUM($committed),0) AS fund, COALESCE(SUM(t.approved_fund),0) AS approved, COALESCE(SUM(t.disbursed_fund),0) AS paid, COALESCE(SUM(t.received_fund),0) AS received FROM tasksmis_tasks t WHERE t.financial_year=? AND t.month=? AND t.year=?$tDept GROUP BY t.request_status");
    $q->execute(array_merge([(int)$fy['id'], (int)$taskMonth['month'], (int)$taskMonth['year']], $pDept));
    foreach ($q->fetchAll() as $r) {
        $sid = (int)$r['sid']; $byStatus[$sid] = ['n' => (int)$r['n'], 'fund' => (float)$r['fund'], 'approved' => (float)$r['approved']];
        $totalRequests += (int)$r['n']; $fundRequested += (float)$r['fund']; $fundApproved += (float)$r['approved']; $fundPaid += (float)$r['paid']; $fundReceived += (float)$r['received'];
    }
    if ($cashMonth) {
        $cq = $pdo->prepare('SELECT department, COALESCE(SUM(cashflow_amount),0) FROM tasksmis_cashflow WHERE month=? AND year=? AND financial_year=?' . ($scopeAll ? '' : ' AND department=?') . ' GROUP BY department');
        $cq->execute(array_merge([(int)$cashMonth['month'], (int)$cashMonth['year'], (string)$fy['financial_year']], $pDept));
        $cash = []; foreach ($cq->fetchAll(PDO::FETCH_NUM) as [$dd, $aa]) { $cash[(int)$dd] = (float)$aa; $monthlyCash += (float)$aa; }
        if ($scopeAll) {   // departments with the highest requested fund
            $rq = $pdo->prepare("SELECT t.department, dp.name, COALESCE(SUM($committed),0) AS fund FROM tasksmis_tasks t LEFT JOIN departments dp ON dp.id=t.department WHERE t.financial_year=? AND t.month=? AND t.year=? GROUP BY t.department, dp.name ORDER BY fund DESC LIMIT 8");
            $rq->execute([(int)$fy['id'], (int)$taskMonth['month'], (int)$taskMonth['year']]);
            foreach ($rq->fetchAll() as $r) { $c = $cash[(int)$r['department']] ?? 0.0; $deptRows[] = ['name' => $r['name'] ?: '—', 'cash' => $c, 'fund' => (float)$r['fund'], 'pct' => pm_percent((float)$r['fund'], $c)]; }
        }
    }
}
$availableCash = max(0.0, $monthlyCash - $fundRequested);

/* ---- the user's own stage: the first workflow status that is seen by one of the user's roles (tasksmis_request_statuses.seen_by_role).
 *      "Total fund requested" and "Fund approved" count the requests at that stage and every later stage - e.g. an HoS/HoU sees the fund
 *      of requests submitted to them and of those already forwarded further (analysis, approval, payment ...). Roles seen at no stage = all. ---- */
$myRoles = array_map('mb_strtolower', user_role_names($userId));
$myStageId = 0; $myStageName = '';
foreach ($pdo->query('SELECT id, status, seen_by_role FROM tasksmis_request_statuses ORDER BY id ASC') as $r) {
    $seen = array_map(static fn($x) => mb_strtolower(trim($x)), explode(',', (string)$r['seen_by_role']));
    if (array_intersect($seen, $myRoles)) { $myStageId = (int)$r['id']; $myStageName = (string)$r['status']; break; }
}
$stageRequested = $stageApproved = 0.0;
foreach ($byStatus as $sid => $b) if ($myStageId === 0 || $sid >= $myStageId) { $stageRequested += (float)$b['fund']; $stageApproved += (float)($b['approved'] ?? 0); }
$stageNote = $myStageId > 1 ? 'From ' . $myStageName . ' onwards' : 'Every stage, draft to paid';

/* ---- budget (active financial year) ---- */
$budgetTotal = $budgetBalance = 0.0; $ceilingTotal = $ceilingCreated = 0.0; $hasCeiling = false;
if ($fy) {
    $bq = $pdo->prepare("SELECT COALESCE(SUM(b.budget),0), COALESCE(SUM(b.balance),0) FROM tasksmis_budgets b JOIN tasksmis_targets tg ON tg.id=b.target_id JOIN tasksmis_objectives o ON o.id=b.objective_id JOIN activity_statuses bs ON bs.id=b.is_active WHERE o.financial_year=? AND bs.status='Active'" . ($scopeAll ? '' : ' AND tg.department_id=?'));
    $bq->execute(array_merge([(int)$fy['id']], $pDept));
    [$budgetTotal, $budgetBalance] = array_map('floatval', $bq->fetch(PDO::FETCH_NUM) ?: [0, 0]);
    try {
        $cq = $pdo->prepare('SELECT department_id, budget FROM tasksmis_departmental_ceiling WHERE financial_year_id=?' . ($scopeAll ? '' : ' AND department_id=?'));
        $cq->execute(array_merge([(int)$fy['id']], $pDept));
        foreach ($cq->fetchAll() as $c) { $hasCeiling = true; $ceilingTotal += (float)$c['budget']; $ceilingCreated += bc_department_total($pdo, (int)$c['department_id'], (int)$fy['id']); }
    } catch (Throwable $e) { /* budget control tables not installed yet */ }
}
$budgetUsed = max(0.0, $budgetTotal - $budgetBalance);
$budgetStatus = ($fy && !$scopeAll && $departmentId > 0) ? bc_status($pdo, $departmentId, (int)$fy['id']) : null;
$budgetDeadline = ($fy) ? bc_deadline($pdo, (int)$fy['id']) : null;
$budgetDl = $budgetDeadline !== null ? task_deadline_status($budgetDeadline) : null;
$taskDl = $taskMonth ? task_deadline_status((string)($taskMonth['task_deadline'] ?? '')) : null;

/* ---- implementation reporting ---- */
$impRaw = []; foreach ($pdo->query('SELECT id, status FROM tasksmis_imp_statuses') as $r) $impRaw[(int)$r['id']] = (string)$r['status'];
/* workflow order: Draft, Under Review, Reviewed, Under Analysis, Analysed, Pending Approval, Approved */
$impNames = []; foreach ([IMP_ST_DRAFT, IMP_ST_UNDER_REVIEW, IMP_ST_REVIEWED, IMP_ST_UNDER_ANALYSIS, IMP_ST_ANALYSED, IMP_ST_PENDING_APPROVAL, IMP_ST_APPROVED] as $iid) if (isset($impRaw[$iid])) $impNames[$iid] = $impRaw[$iid];
foreach ($impRaw as $iid => $nm) if (!isset($impNames[$iid])) $impNames[$iid] = $nm;
$impCount = array_fill_keys(array_keys($impNames), 0); $toReport = 0; $reported = 0;
if ($fy) {
    $iq = $pdo->prepare('SELECT r.status_id, COUNT(*) FROM tasksmis_implementation_reports r WHERE EXISTS (SELECT 1 FROM tasksmis_tasks t WHERE t.task_code COLLATE utf8mb4_unicode_ci = r.task_code COLLATE utf8mb4_unicode_ci AND t.financial_year=?' . $tDept . ') GROUP BY r.status_id');
    $iq->execute(array_merge([(int)$fy['id']], $pDept));
    foreach ($iq->fetchAll(PDO::FETCH_NUM) as [$sid, $n]) { $impCount[(int)$sid] = (int)$n; if ((int)$sid !== IMP_ST_DRAFT) $reported += (int)$n; }
    $tq = $pdo->prepare('SELECT COUNT(DISTINCT t.task_code) FROM tasksmis_tasks t WHERE t.financial_year=? AND t.request_status>=8' . $tDept);
    $tq->execute(array_merge([(int)$fy['id']], $pDept)); $toReport = (int)$tq->fetchColumn();
}
$receivedCount = 0;
if ($fy && $taskMonth) {
    $rc = $pdo->prepare('SELECT COUNT(DISTINCT t.task_code) FROM tasksmis_tasks t WHERE t.financial_year=? AND t.month=? AND t.year=? AND t.received_fund>0' . $tDept);
    $rc->execute(array_merge([(int)$fy['id'], (int)$taskMonth['month'], (int)$taskMonth['year']], $pDept)); $receivedCount = (int)$rc->fetchColumn();
}
$reportPct = pm_percent((float)$reported, (float)$toReport);

/* ---- prolata (departmental budget ceiling) against cashflow (previous month) against fund requested, 12 months of the financial year ---- */
$fyMonths = $fy ? dash_fy_months((string)$fy['financial_year']) : [];
$mcProlata = $mcCashflow = $mcRequested = $mcApproved = [];
$prolataMonthly = 0.0;
if ($fy) {
    // Prolata = total departmental budget (departmental ceiling) of the financial year, divided by 12 for each month.
    $pc = $pdo->prepare('SELECT COALESCE(SUM(budget),0) FROM tasksmis_departmental_ceiling WHERE financial_year_id=?' . ($scopeAll ? '' : ' AND department_id=?'));
    $pc->execute(array_merge([(int)$fy['id']], $pDept));
    $prolataMonthly = round((float)$pc->fetchColumn() / 12, -3);   // one twelfth of the departmental budget, rounded to the nearest thousand (12,897,768 -> 12,898,000)
    // Cashflow is that of the month BEFORE the task month (tasks of September use August's cashflow); for July this is June of the previous financial year.
    $prevOf = static function (int $yy, int $mm): array { return $mm === 1 ? [$yy - 1, 12] : [$yy, $mm - 1]; };
    $pq = $pdo->prepare('SELECT year, month, COALESCE(SUM(cashflow_amount),0) FROM tasksmis_cashflow WHERE (year*100+month) BETWEEN ? AND ?' . ($scopeAll ? '' : ' AND department=?') . ' GROUP BY year, month');
    [$py0, $pm0] = $prevOf((int)$fyMonths[0][0], (int)$fyMonths[0][1]);
    $pq->execute(array_merge([$py0 * 100 + $pm0, (int)$fyMonths[11][0] * 100 + (int)$fyMonths[11][1]], $pDept));
    $rawCash = [];
    foreach ($pq->fetchAll(PDO::FETCH_NUM) as [$yy, $mm, $aa]) $rawCash[(int)$yy . '-' . (int)$mm] = (float)$aa;
    foreach ($fyMonths as [$yy, $mm]) { [$py, $pm] = $prevOf((int)$yy, (int)$mm); $mcCashflow[(int)$yy . '-' . (int)$mm] = $rawCash[$py . '-' . $pm] ?? 0.0; $mcProlata[(int)$yy . '-' . (int)$mm] = $prolataMonthly; }
    $rq2 = $pdo->prepare("SELECT t.year, t.month, COALESCE(SUM($committed),0), COALESCE(SUM(t.approved_fund),0) FROM tasksmis_tasks t WHERE t.financial_year=?" . $tDept . ' GROUP BY t.year, t.month');
    $rq2->execute(array_merge([(int)$fy['id']], $pDept));
    foreach ($rq2->fetchAll(PDO::FETCH_NUM) as [$yy, $mm, $aa, $bb]) { $mcRequested[(int)$yy . '-' . (int)$mm] = (float)$aa; $mcApproved[(int)$yy . '-' . (int)$mm] = (float)$bb; }
}

/* ---- recent workflow activity ---- */
$activity = [];
try {
    $aq = $pdo->prepare("SELECT c.task_code, c.action, c.created_at, TRIM(CONCAT(COALESCE(e.firstname,''),' ',COALESCE(e.surname,''))) AS by_name, (SELECT t.task FROM tasksmis_tasks t WHERE t.task_code COLLATE utf8mb4_unicode_ci = c.task_code COLLATE utf8mb4_unicode_ci LIMIT 1) AS task FROM tasksmis_task_comments c LEFT JOIN users u ON u.id=c.commented_by LEFT JOIN employees e ON e.id=u.employee_id" . ($scopeAll ? '' : ' WHERE EXISTS (SELECT 1 FROM tasksmis_tasks t WHERE t.task_code COLLATE utf8mb4_unicode_ci = c.task_code COLLATE utf8mb4_unicode_ci AND t.department=?)') . ' ORDER BY c.id DESC LIMIT 8');
    $aq->execute($pDept); $activity = $aq->fetchAll();
} catch (Throwable $e) { /* comments not available */ }

/* ---- fund by workflow stage (donut) ---- */
$stageGroups = ['Creation' => [1], 'HoS/HoU' => [2, 3], 'AAS PC' => [4, 5], 'RAS' => [6, 7], 'Payment' => [8, 9]];
$stageColors = ['Creation' => '#94a3b8', 'HoS/HoU' => '#f59e0b', 'AAS PC' => '#2e7bf4', 'RAS' => '#8b5cf6', 'Payment' => '#4caf50'];
$stageFund = []; foreach ($stageGroups as $g => $ids) { $stageFund[$g] = array_sum(array_map(static fn($i) => $byStatus[$i]['fund'] ?? 0.0, $ids)); }
$stageTotal = array_sum($stageFund); $parts = []; $off = 0.0;
foreach ($stageFund as $g => $v) { if ($stageTotal <= 0 || $v <= 0) continue; $deg = $v / $stageTotal * 360; $parts[] = $stageColors[$g] . ' ' . round($off, 2) . 'deg ' . round($off + $deg, 2) . 'deg'; $off += $deg; }
$donut = $parts ? 'conic-gradient(' . implode(', ', $parts) . ')' : '#e7edf5';

$statusPage = [1 => 'task-creation.php', 2 => 'task-review.php', 3 => 'task-review.php', 4 => 'task-analysis.php', 5 => 'task-analysis.php', 6 => 'task-approval.php', 7 => 'task-approval.php', 8 => 'task-payment.php', 9 => 'task-payment.php'];
$statusIcon = [1 => 'fa-pencil-square-o', 2 => 'fa-eye', 3 => 'fa-check-square-o', 4 => 'fa-search', 5 => 'fa-check-circle-o', 6 => 'fa-hourglass-half', 7 => 'fa-thumbs-o-up', 8 => 'fa-money', 9 => 'fa-flag-checkered'];
$maxCount = max(1, max(array_column($byStatus, 'n') ?: [1]));
$heroLinks = [];
foreach ([['task-creation.php', 'fa-plus-circle', 'Fund Requests'], ['task-review.php', 'fa-eye', 'Review'], ['task-approval.php', 'fa-check-square-o', 'Approval'], ['task-payment.php', 'fa-money', 'Payment']] as $l) if (nav_href_allowed($l[0])) $heroLinks[] = $l;
$heroLinks = array_slice($heroLinks, 0, 3);

$title = 'Tasks Management Dashboard';
require __DIR__ . '/../includes/header.php';
echo pm_css();
?>
<style>
.tm-stat-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:14px}
.tm-stat-grid .dashboard-stat-card{height:100%;min-width:0;padding:15px 13px;display:block}
.tm-stat-grid .stat-label{font-size:11px;white-space:normal;line-height:1.25;min-height:2.5em}
.tm-stat-grid .stat-value.tm-money{font-size:1.05rem;overflow-wrap:anywhere}
.tm-bars{display:flex;align-items:flex-end;gap:.5rem;height:240px;padding:.5rem 0}
.tm-bars .dashboard-bar-item{flex:1 1 0;min-width:0;display:flex;flex-direction:column;align-items:center;height:100%}
.tm-bars .dashboard-bar-track{flex:1 1 auto;width:100%;max-width:46px}
.tm-bars .dashboard-bar-label{font-size:10px;text-align:center;line-height:1.2;margin-top:.35rem;word-break:break-word}
.tm-list{list-style:none;margin:0;padding:0}.tm-list li{display:flex;justify-content:space-between;gap:.75rem;padding:.45rem 0;border-bottom:1px solid #edf1f6;font-size:.88rem}.tm-list li:last-child{border-bottom:0}
.tm-act{padding:.55rem 0;border-bottom:1px solid #edf1f6}.tm-act:last-child{border-bottom:0}.tm-act small{color:#6b7c93}
.tm-dl{border-radius:12px;padding:.7rem .85rem;margin-bottom:.6rem;font-size:.86rem}
@media(max-width:575.98px){.tm-bars{height:200px;gap:.25rem}}
</style>
<div class="dashboard-modern">
    <section class="dashboard-hero dashboard-hero-modern">
        <div class="dashboard-hero-content">
            <div class="dashboard-eyebrow"><i class="fa fa-dashboard" aria-hidden="true"></i> TASKS MANAGEMENT OVERVIEW</div>
            <h2>Good day, <?= e($firstName) ?>.</h2>
            <p><?= $scopeAll ? 'All departments' : e($departmentName !== '' ? $departmentName : 'Your department') ?> · financial year <?= $fy ? e((string)$fy['financial_year']) : 'not configured' ?> · tasks <?= e($monthLabel($taskMonth)) ?> · cashflow <?= e($monthLabel($cashMonth)) ?></p>
            <div class="dashboard-hero-actions"><?php foreach ($heroLinks as $i => $l): ?><a class="btn <?= $i === 0 ? 'btn-primary' : 'dashboard-hero-secondary' ?>" href="<?= e($l[0]) ?>"><i class="fa <?= e($l[1]) ?> me-1" aria-hidden="true"></i> <?= e($l[2]) ?></a><?php endforeach; ?></div>
        </div>
        <div class="dashboard-hero-art" aria-hidden="true"><span><i class="fa fa-tasks"></i></span><span><i class="fa fa-money"></i></span><span><i class="fa fa-line-chart"></i></span></div>
    </section>

<?php if (!$ready): ?>
    <div class="alert alert-warning mt-3">An active financial year and an active Tasks Month must be configured to show task statistics.</div>
<?php else: ?>
    <div class="section-heading dashboard-section-title mt-4"><div><h2>Funds</h2><p>Prolata, cashflow and the fund requested and approved for <?= e($monthLabel($taskMonth)) ?>.</p></div></div>
    <div class="tm-stat-grid">
        <div class="dashboard-stat-card" style="--tone:#8b5cf6"><div class="dashboard-stat-icon"><i class="fa fa-pie-chart"></i></div><div class="stat-label">Monthly prolata</div><div class="stat-value tm-money">Tsh <?= bc_money($prolataMonthly) ?></div><div class="dashboard-stat-foot">Departmental budget ÷ 12</div></div>
        <div class="dashboard-stat-card" style="--tone:#0ea5e9"><div class="dashboard-stat-icon"><i class="fa fa-university"></i></div><div class="stat-label">Monthly cashflow</div><div class="stat-value tm-money">Tsh <?= bc_money($monthlyCash) ?></div><div class="dashboard-stat-foot"><?= e($monthLabel($cashMonth)) ?></div></div>
        <div class="dashboard-stat-card" style="--tone:#14b8a6"><div class="dashboard-stat-icon"><i class="fa fa-balance-scale"></i></div><div class="stat-label">Available cashflow balance</div><div class="stat-value tm-money">Tsh <?= bc_money($availableCash) ?></div><div class="dashboard-stat-foot">Cashflow − fund requested</div></div>
        <div class="dashboard-stat-card" style="--tone:#2563eb"><div class="dashboard-stat-icon"><i class="fa fa-file-text-o"></i></div><div class="stat-label">Total fund requested</div><div class="stat-value tm-money">Tsh <?= bc_money($stageRequested) ?></div><div class="dashboard-stat-foot"><?= e($stageNote) ?></div></div>
        <div class="dashboard-stat-card" style="--tone:#16a34a"><div class="dashboard-stat-icon"><i class="fa fa-thumbs-o-up"></i></div><div class="stat-label">Fund approved</div><div class="stat-value tm-money">Tsh <?= bc_money($stageApproved) ?></div><div class="dashboard-stat-foot"><?= $myStageId > 1 ? e($stageNote) : 'Approved by RAS' ?></div></div>
    </div>

<?php endif; ?>

<?php if ($fy): ?>
    <div class="row g-4 mt-1">
        <div class="col-12"><div class="dashboard-panel h-100">
            <div class="dashboard-panel-header"><div><div class="dashboard-panel-kicker"><i class="fa fa-bar-chart"></i> CASHFLOW</div><h3>Prolata against Cashflow against Fund Requested and Approved</h3><p>The twelve months of financial year <?= e((string)($fy['financial_year'] ?? '')) ?>: prolata (total departmental budget ÷ 12), the cashflow of the previous month, and the fund requested and approved for each task month.</p></div><span class="dashboard-panel-icon"><i class="fa fa-bar-chart"></i></span></div>
            <?= dash_month_chart($fyMonths, [['name' => 'Prolata (budget ÷ 12)', 'color' => '#8b5cf6', 'data' => $mcProlata], ['name' => 'Cashflow (previous month)', 'color' => '#2563eb', 'data' => $mcCashflow], ['name' => 'Fund requested', 'color' => '#f59e0b', 'data' => $mcRequested], ['name' => 'Fund approved', 'color' => '#16a34a', 'data' => $mcApproved]], $taskMonth ? ((int)$taskMonth['year'] . '-' . (int)$taskMonth['month']) : null) ?>
        </div></div>
    </div>
<?php endif; ?>
<?php if ($ready): ?>
    <div class="section-heading dashboard-section-title mt-4"><div><h2>Fund Requests</h2><p>Requests of <?= e($monthLabel($taskMonth)) ?> by workflow status.</p></div><span class="dashboard-total-pill"><i class="fa fa-file-text-o"></i> <?= (int)$totalRequests ?> requests</span></div>
    <div class="tm-stat-grid">
    <?php foreach ($statusNames as $sid => $name): $href = $statusPage[$sid] ?? ''; $tag = ($href !== '' && nav_href_allowed($href)) ? 'a' : 'div'; $tone = DASH_REQUEST_TONES[$sid] ?? '#2563eb'; ?>
        <<?= $tag ?> class="dashboard-stat-card <?= $tag === 'a' ? 'dashboard-stat-card-link' : '' ?>" style="--tone:<?= e($tone) ?>" <?= $tag === 'a' ? 'href="' . e($href) . '"' : '' ?>>
            <div class="dashboard-stat-icon"><i class="fa <?= e($statusIcon[$sid] ?? 'fa-circle-o') ?>" aria-hidden="true"></i></div>
            <div class="stat-label"><?= e($name) ?></div>
            <div class="stat-value"><?= (int)$byStatus[$sid]['n'] ?></div>
            <div class="dashboard-stat-foot">Tsh <?= bc_money($byStatus[$sid]['fund']) ?></div>
            <div class="dash-card-meter" aria-hidden="true"><span style="width:<?= $totalRequests > 0 ? max($byStatus[$sid]['n'] ? 6 : 0, (int)round($byStatus[$sid]['n'] / $totalRequests * 100)) : 0 ?>%"></span></div>
        </<?= $tag ?>>
    <?php endforeach; ?>
        <div class="dashboard-stat-card" style="--tone:#f59e0b"><div class="dashboard-stat-icon"><i class="fa fa-download" aria-hidden="true"></i></div><div class="stat-label">Received</div><div class="stat-value"><?= (int)$receivedCount ?></div><div class="dashboard-stat-foot">Tsh <?= bc_money($fundReceived) ?></div><div class="dash-card-meter" aria-hidden="true"><span style="width:<?= $totalRequests > 0 ? max($receivedCount ? 6 : 0, (int)round($receivedCount / $totalRequests * 100)) : 0 ?>%"></span></div></div>
    </div>
<?php endif; ?>

    <div class="row g-4 mt-1 align-items-stretch">
        <div class="col-lg-4"><div class="dashboard-panel h-100">
            <div class="dashboard-panel-kicker"><i class="fa fa-calculator"></i> BUDGET</div><h3>Budget Utilisation</h3>
            <?php if (!$fy): ?><p class="text-muted">No active financial year.</p><?php else: ?>
            <p class="text-muted small mb-2">Budget used out of the total budget (<?= e((string)$fy['financial_year']) ?>).</p>
            <div class="dash-ring-row"><?= dash_ring(pm_percent($budgetUsed, $budgetTotal), '#2563eb', 'used') ?>
            <ul class="tm-list mt-0"><li><span>Total budget</span><strong>Tsh <?= bc_money($budgetTotal) ?></strong></li><li><span>Budget used</span><strong>Tsh <?= bc_money($budgetUsed) ?></strong></li><li><span>Balance</span><strong>Tsh <?= bc_money($budgetBalance) ?></strong></li>
            <?php if ($hasCeiling): ?><li><span>Ceiling created</span><strong><?= e(rtrim(rtrim(number_format(pm_percent($ceilingCreated, $ceilingTotal), 1), '0'), '.')) ?>% of Tsh <?= bc_money($ceilingTotal) ?></strong></li><?php endif; ?></ul></div>
            <?php if (nav_href_allowed('progress-department-budget.php')): ?><a class="btn btn-sm btn-outline-primary mt-2" href="progress-department-budget.php"><i class="fa fa-external-link"></i> Departmental Budget Utilisation</a><?php endif; ?>
            <?php endif; ?>
        </div></div>
        <div class="col-lg-4"><div class="dashboard-panel h-100">
            <div class="dashboard-panel-kicker"><i class="fa fa-file-text-o"></i> REPORTING</div><h3>Task Reporting</h3>
            <p class="text-muted small mb-2">Implementation reports submitted out of the tasks that reached Under Payment.</p>
            <div class="dash-ring-row"><?= dash_ring($reportPct, '#16a34a', 'submitted') ?>
            <ul class="tm-list mt-0"><li><span>Tasks to report</span><strong><?= (int)$toReport ?></strong></li><li><span>Reports submitted</span><strong><?= (int)$reported ?></strong></li>
            <?php foreach ($impNames as $iid => $iname): ?><li><span><?= e($iname) ?></span><strong><?= (int)($impCount[$iid] ?? 0) ?></strong></li><?php endforeach; ?></ul></div>
            <?php if (nav_href_allowed('progress-task-reporting.php')): ?><a class="btn btn-sm btn-outline-primary mt-2" href="progress-task-reporting.php"><i class="fa fa-external-link"></i> Task reporting progress</a><?php endif; ?>
        </div></div>
        <div class="col-lg-4"><div class="dashboard-panel h-100">
            <div class="dashboard-panel-kicker"><i class="fa fa-clock-o"></i> DEADLINES</div><h3>Deadlines</h3>
            <?php if ($taskDl !== null && $taskDl['configured']): ?><div class="tm-dl alert-<?= $taskDl['passed'] ? 'danger' : ($taskDl['seconds_left'] <= 86400 ? 'warning' : 'info') ?> alert mb-2"><strong>Task creation</strong> (<?= e($monthLabel($taskMonth)) ?>)<br><?= $taskDl['passed'] ? 'Closed on ' : 'Open until ' ?><?= e($taskDl['label']) ?></div><?php else: ?><div class="tm-dl alert alert-secondary mb-2"><strong>Task creation</strong><br>No deadline configured.</div><?php endif; ?>
            <?php if ($budgetDl !== null): ?><div class="tm-dl alert-<?= $budgetDl['passed'] ? 'danger' : ($budgetDl['seconds_left'] <= 86400 ? 'warning' : 'info') ?> alert mb-2"><strong>Budget creation</strong> (<?= e((string)($fy['financial_year'] ?? '')) ?>)<br><?= $budgetDl['passed'] ? 'Locked since ' : 'Open until ' ?><?= e($budgetDl['label']) ?></div><?php else: ?><div class="tm-dl alert alert-secondary mb-2"><strong>Budget creation</strong><br>No deadline configured.</div><?php endif; ?>
            <?php if ($budgetStatus !== null && $budgetStatus['locked'] && !$budgetStatus['deadline_passed']): ?><div class="tm-dl alert alert-danger mb-0"><i class="fa fa-lock"></i> Budget creation is locked for your department.</div><?php endif; ?>
        </div></div>
    </div>

    <div class="row g-4 mt-1">
        <div class="col-xl-8"><div class="dashboard-panel h-100">
            <div class="dashboard-panel-header"><div><div class="dashboard-panel-kicker"><i class="fa fa-bar-chart"></i> WORKFLOW</div><h3>Requests by Status</h3><p>Number of fund requests at each stage of the workflow.</p></div><span class="dashboard-panel-icon"><i class="fa fa-line-chart"></i></span></div>
            <div class="tm-bars" role="img" aria-label="Fund requests by status">
            <?php foreach ($statusNames as $sid => $name): $n = $byStatus[$sid]['n']; $h = $n ? max(8, round($n / $maxCount * 100)) : 4; ?>
                <div class="dashboard-bar-item"><div class="dashboard-bar-value"><?= (int)$n ?></div><div class="dashboard-bar-track"><div class="dashboard-bar-fill" style="height: <?= (int)$h ?>%;background:<?= e(DASH_REQUEST_TONES[$sid] ?? '#2563eb') ?>;"></div></div><div class="dashboard-bar-label"><?= e($name) ?></div></div>
            <?php endforeach; ?>
            </div>
        </div></div>
        <div class="col-xl-4"><div class="dashboard-panel h-100">
            <div class="dashboard-panel-header"><div><div class="dashboard-panel-kicker"><i class="fa fa-pie-chart"></i> REQUESTS</div><h3>Requests by Status</h3><p>Share of the month's requests at each workflow status.</p></div><span class="dashboard-panel-icon"><i class="fa fa-pie-chart"></i></span></div>
            <?php $segs = []; foreach ($statusNames as $sid => $name) $segs[$name] = ['v' => $byStatus[$sid]['n'], 'c' => DASH_REQUEST_TONES[$sid] ?? '#94a3b8']; ?>
            <?= dash_donut($segs, (string)$totalRequests, 'requests') ?>
        </div></div>
    </div>

    <div class="row g-4 mt-1 align-items-stretch">
<?php if ($scopeAll): ?>
        <div class="col-lg-8"><div class="dashboard-panel h-100">
            <div class="dashboard-panel-header"><div><div class="dashboard-panel-kicker"><i class="fa fa-building-o"></i> DEPARTMENTS</div><h3>Fund Requested out of Cashflow</h3><p>The eight departments with the highest requested fund.</p></div><?php if (nav_href_allowed('progress-task-creation.php')): ?><a class="btn btn-sm btn-outline-primary" href="progress-task-creation.php"><i class="fa fa-external-link"></i> All departments</a><?php endif; ?></div>
            <?= pm_legend() ?>
            <div class="table-responsive"><table data-export="Task creation by department" class="table align-middle pm-table mb-0"><thead><tr><th>Department</th><th class="text-end">Cashflow</th><th class="text-end">Requested</th><th>Progress</th></tr></thead><tbody>
            <?php foreach ($deptRows as $r): ?><tr><td><?= e($r['name']) ?></td><td class="pm-num"><?= bc_money($r['cash']) ?></td><td class="pm-num"><?= bc_money($r['fund']) ?></td><td><?= $r['cash'] > 0 ? pm_bar($r['pct']) : '<span class="text-muted small">No cashflow</span>' ?></td></tr><?php endforeach; ?>
            <?php if (!$deptRows): ?><tr><td colspan="4" class="text-center text-muted py-4">No fund requests yet.</td></tr><?php endif; ?></tbody></table></div>
        </div></div>
<?php endif; ?>
        <div class="<?= $scopeAll ? 'col-lg-4' : 'col-12' ?>"><div class="dashboard-panel h-100">
            <div class="dashboard-panel-kicker"><i class="fa fa-history"></i> ACTIVITY</div><h3>Recent Workflow Activity</h3>
            <?php foreach ($activity as $a): ?><div class="tm-act"><strong><?= e((string)$a['action']) ?></strong> · <?= e((string)$a['task_code']) ?><div class="small text-truncate"><?= e((string)($a['task'] ?? '')) ?></div><small><?= e(trim((string)$a['by_name']) !== '' ? (string)$a['by_name'] : '—') ?> · <?= e(substr((string)$a['created_at'], 0, 16)) ?></small></div><?php endforeach; ?>
            <?php if (!$activity): ?><p class="text-muted mb-0">No recent activity.</p><?php endif; ?>
        </div></div>
    </div>
</div>
<?= pm_countdown_js() ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
