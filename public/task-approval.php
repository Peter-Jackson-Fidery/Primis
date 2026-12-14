<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/tasks_mail.php';
require_login();

$canView    = user_can_any(['view_fund_requests_pending_approval']);
$canApprove = user_can_any(['approve_fund_requests']);
$canReturn  = user_can_any(['return_fund_requests_to_aas_pc']);
$canForward = user_can_any(['forward_approved_fund_requests_to_ca']);
if (!$canView && !$canApprove && !$canReturn && !$canForward) {
    http_response_code(403); require __DIR__ . '/access-denied.php'; exit;
}
$canDecide = $canApprove || $canReturn || $canForward;
$userId = (int)(current_user_id() ?? 0);

function task_approval_money($value): string { return number_format((float)$value, 0, '.', ','); }
function task_approval_month_label(?array $month, string $fallback): string {
    if (!$month) return $fallback;
    $name = (string)($month['month_name'] ?? '');
    if ($name === '') $name = date('F', mktime(0, 0, 0, (int)$month['month'], 1));
    return $name . ', ' . (int)$month['year'];
}
/**
 * RAS decision on ONE fund request (must run inside a transaction). RAS does not edit amounts. Status moves:
 *   approve          Pending Approval (6)          -> Approved . to forward (7)   [Save Approval]   approved_fund := analysed fund
 *   approve_forward  Pending Approval (6)          -> Under Payment (8)           [Approve & forward to CA]   approved_fund := analysed fund
 *   forward_ca       Approved . to forward (7)     -> Under Payment (8)           [Forward approved to CA]
 *   return           Pending Approval (6) / Approved . to forward (7) -> Under Analysis (4)   [Return to AAS PC]   approved_fund cleared, analysed amounts kept
 * Under Payment (8) is also when the Budget Officer can start the implementation report.
 */
function task_approval_process(PDO $pdo, string $code, string $mode, int $userId, string $comment): void {
    $q = $pdo->prepare('SELECT t.id, t.request_status FROM tasksmis_tasks t WHERE t.task_code=? FOR UPDATE');
    $q->execute([$code]); $rows = $q->fetchAll();
    if (!$rows) throw new RuntimeException('Invalid fund request: ' . $code . '.');
    $sid = (int)$rows[0]['request_status'];
    foreach ($rows as $r) { if ((int)$r['request_status'] !== $sid) throw new RuntimeException('Fund request ' . $code . ' has lines in different workflow stages. Contact the administrator.'); }
    if (!in_array($sid, [TASK_ST_PENDING_APPROVAL, TASK_ST_APPROVED], true)) throw new RuntimeException('Fund request ' . $code . ' is not with RAS (Pending Approval / Approved . to forward).');
    $approved = $sid === TASK_ST_APPROVED;
    if ($mode === 'approve' && $approved) throw new RuntimeException('Fund request ' . $code . ' is already approved. Forward it to the Chief Accountant.');
    if ($mode === 'approve_forward' && $approved) throw new RuntimeException('Fund request ' . $code . ' is already approved. Use Forward approved to CA instead.');
    if ($mode === 'forward_ca' && !$approved) throw new RuntimeException('Fund request ' . $code . ' must be approved (Save Approval) before it is forwarded to the Chief Accountant.');
    $to = ['approve' => TASK_ST_APPROVED, 'approve_forward' => TASK_ST_UNDER_PAYMENT, 'forward_ca' => TASK_ST_UNDER_PAYMENT, 'return' => TASK_ST_UNDER_ANALYSIS][$mode];
    // Implementation reporting starts once the request is Under Payment; its status lives only on the report (tasksmis_implementation_reports.status_id)
    if ($mode === 'approve') { $pdo->prepare('UPDATE tasksmis_tasks SET approved_fund=analyzed_fund, request_status=? WHERE task_code=? AND request_status=?')->execute([$to, $code, $sid]); $action = 'Approved'; }
    elseif ($mode === 'approve_forward') { $pdo->prepare('UPDATE tasksmis_tasks SET approved_fund=analyzed_fund, request_status=? WHERE task_code=? AND request_status=?')->execute([$to, $code, $sid]); $action = 'Approved & forwarded to CA'; }
    elseif ($mode === 'forward_ca') { $pdo->prepare('UPDATE tasksmis_tasks SET request_status=? WHERE task_code=? AND request_status=?')->execute([$to, $code, $sid]); $action = 'Forwarded to CA'; }
    else { $pdo->prepare('UPDATE tasksmis_tasks SET request_status=?, approved_fund=0 WHERE task_code=? AND request_status=?')->execute([$to, $code, $sid]); $action = 'Returned to AAS PC'; }
    $pdo->prepare('INSERT INTO tasksmis_task_comments (task_code, commented_by, action, comment) VALUES (?,?,?,?)')->execute([$code, $userId > 0 ? $userId : null, $action, $comment]);
}
/** E-mail whoever acts next after a RAS action: forwarded to CA -> Chief Accountant + Budget Officer, returned -> AAS PC; "save approval" e-mails no one. */
function task_approval_notify(PDO $pdo, string $mode, array $codes, int $userId, string $comment): void {
    if ($mode === 'approve') return;
    tm_notify($pdo, 'request', $mode === 'return' ? 'returned' : 'approved', $mode === 'return' ? TASK_ST_UNDER_ANALYSIS : TASK_ST_UNDER_PAYMENT, $codes, $userId, $comment);
}

$activeFY = $pdo->query("SELECT fy.id, fy.financial_year FROM financial_years fy JOIN activity_statuses s ON s.id=fy.is_active WHERE s.status='Active' ORDER BY fy.id DESC LIMIT 1")->fetch() ?: null;
$activeFYId = (int)($activeFY['id'] ?? 0);
$activeTaskMonth = $pdo->query("SELECT tm.id, tm.month, tm.year, m.month_name FROM tasksmis_month tm JOIN activity_statuses s ON s.id=tm.is_active AND s.status='Active' LEFT JOIN months m ON m.id=tm.month ORDER BY tm.year DESC, tm.month DESC, tm.id DESC LIMIT 1")->fetch() ?: null;
$activeCashflowMonth = $pdo->query("SELECT cm.id, cm.month, cm.year, m.month_name FROM tasksmis_monthly_cashflow cm JOIN activity_statuses s ON s.id=cm.is_active AND s.status='Active' LEFT JOIN months m ON m.id=cm.month ORDER BY cm.year DESC, cm.month DESC, cm.id DESC LIMIT 1")->fetch() ?: null;
$taskMonthLabel = task_approval_month_label($activeTaskMonth, 'No active Tasks Month configured');
$cashflowMonthLabel = task_approval_month_label($activeCashflowMonth, 'No active Cashflow Month configured');
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $modes = ['approve_request'=>'approve','approve_forward_request'=>'approve_forward','forward_ca_request'=>'forward_ca','return_request'=>'return',
              'bulk_approve'=>'approve','bulk_approve_forward'=>'approve_forward','bulk_forward_ca'=>'forward_ca',
              'dept_approve'=>'approve','dept_approve_forward'=>'approve_forward','dept_forward_ca'=>'forward_ca','dept_return'=>'return'];
    try {
        if (!isset($modes[$action])) throw new RuntimeException('Unsupported action.');
        $mode = $modes[$action];
        if (in_array($mode, ['approve', 'approve_forward'], true) && !$canApprove) throw new RuntimeException('You do not have permission to approve fund requests.');
        if (in_array($mode, ['approve_forward', 'forward_ca'], true) && !$canForward) throw new RuntimeException('You do not have permission to forward approved fund requests to the Chief Accountant.');
        if ($mode === 'return' && !$canReturn) throw new RuntimeException('You do not have permission to return fund requests to AAS PC.');
        $comment = trim((string)($_POST['comment'] ?? ''));
        if ($comment === '') throw new RuntimeException('A comment is required.');
        if (mb_strlen($comment) > 1000) throw new RuntimeException('The comment cannot exceed 1,000 characters.');
        if (str_starts_with($action, 'dept_')) {   // one, several or ALL departments at once
            if (!$activeFYId || !$activeTaskMonth) throw new RuntimeException('An active financial year and Tasks Month are required.');
            $deptIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['departments'] ?? [])), static fn($v) => $v > 0)));
            if (!$deptIds) throw new RuntimeException('Select at least one department.');
            $marks = implode(',', array_fill(0, count($deptIds), '?'));
            $sel = $pdo->prepare("SELECT t.task_code, MIN(t.request_status) AS sid FROM tasksmis_tasks t WHERE t.request_status IN (" . TASK_ST_PENDING_APPROVAL . "," . TASK_ST_APPROVED . ") AND t.month=? AND t.year=? AND t.financial_year=? AND t.department IN ($marks) GROUP BY t.task_code");
            $sel->execute(array_merge([(int)$activeTaskMonth['month'], (int)$activeTaskMonth['year'], $activeFYId], $deptIds));
            $codes = []; $skipped = 0;
            foreach ($sel->fetchAll() as $c) {
                $isApproved = (int)$c['sid'] === TASK_ST_APPROVED;
                if ((in_array($mode, ['approve', 'approve_forward'], true) && $isApproved) || ($mode === 'forward_ca' && !$isApproved)) { $skipped++; continue; }
                $codes[] = (string)$c['task_code'];
            }
            if (!$codes) throw new RuntimeException('The selected departments have no fund requests that this action can be applied to.');
            sort($codes);
            $pdo->beginTransaction();
            foreach ($codes as $code) task_approval_process($pdo, $code, $mode, $userId, $comment);
            $pdo->commit();
            task_approval_notify($pdo, $mode, $codes, $userId, $comment);
            $done = ['approve'=>'approved','approve_forward'=>'approved and forwarded to the Chief Accountant','forward_ca'=>'forwarded to the Chief Accountant','return'=>'returned to AAS PC'][$mode];
            flash('success', count($codes) . ' fund request(s) from ' . count($deptIds) . ' department(s) were ' . $done . '.' . ($skipped ? ' ' . $skipped . ' request(s) were not eligible for this action and were left unchanged.' : ''));
            redirect('task-approval.php');
        }
        $isBulk = str_starts_with($action, 'bulk_');
        $codes = $isBulk ? array_values(array_unique(array_filter(array_map('trim', (array)($_POST['task_codes'] ?? [])), 'strlen'))) : [trim((string)($_POST['task_code'] ?? ''))];
        if (!$codes || $codes[0] === '') throw new RuntimeException('Select at least one fund request.');
        if (count($codes) > 300) throw new RuntimeException('Select at most 300 fund requests at a time.');
        sort($codes);
        $pdo->beginTransaction();
        foreach ($codes as $code) task_approval_process($pdo, $code, $mode, $userId, $comment);
        $pdo->commit();
        task_approval_notify($pdo, $mode, $codes, $userId, $comment);
        $done = ['approve'=>'approved','approve_forward'=>'approved and forwarded to the Chief Accountant','forward_ca'=>'forwarded to the Chief Accountant','return'=>'returned to AAS PC'][$mode];
        flash('success', count($codes) === 1 ? 'Fund request ' . $codes[0] . ' was ' . $done . '.' : count($codes) . ' fund requests were ' . $done . '.');
        redirect('task-approval.php');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'The action could not be completed. Please try again.';
    }
}

/* ---- Requests of ALL departments that reached RAS (Pending Approval onwards) for the active task month ---- */
$requests = [];
if ($activeFYId > 0 && $activeTaskMonth) {
    $q = $pdo->prepare("SELECT t.*, rs.status AS request_status_label, rt.recource_type, d.name AS department_name, b.gfs_code, b.description AS gfs_description, b.balance AS gfs_balance, o.objective_code, o.objective_name, tg.target_code, tg.target_name, a.activity_code, a.activity_name FROM tasksmis_tasks t JOIN tasksmis_request_statuses rs ON rs.id=t.request_status JOIN tasksmis_resources_types rt ON rt.id=t.resource_type LEFT JOIN departments d ON d.id=t.department LEFT JOIN tasksmis_budgets b ON b.id=t.budget_id LEFT JOIN tasksmis_objectives o ON o.id=COALESCE(t.objective_id,b.objective_id) LEFT JOIN tasksmis_targets tg ON tg.id=COALESCE(t.target_id,b.target_id) LEFT JOIN tasksmis_activities a ON a.id=COALESCE(t.activity_id,b.activity_id) WHERE t.month=? AND t.year=? AND t.financial_year=? AND t.request_status>=6 ORDER BY d.name, t.created_at DESC, t.task_code, t.id");
    $q->execute([(int)$activeTaskMonth['month'], (int)$activeTaskMonth['year'], $activeFYId]);
    foreach ($q->fetchAll() as $r) {
        $code = (string)$r['task_code'];
        if (!isset($requests[$code])) {
            $requests[$code] = ['task_code'=>$code,'task'=>$r['task'],'weekstart'=>$r['weekstart'],'weekend'=>$r['weekend'],'status'=>$r['request_status_label'],'sid'=>(int)$r['request_status'],'resource_type'=>$r['recource_type'],
                'department_id'=>(int)$r['department'],'department'=>$r['department_name'] ?: '—',
                'objective_label'=>trim((string)($r['objective_code'] ?? '') . ' - ' . (string)($r['objective_name'] ?? '—'), ' -'),
                'target_label'=>trim((string)($r['target_code'] ?? '') . ' - ' . (string)($r['target_name'] ?? '—'), ' -'),
                'activity_label'=>trim((string)($r['activity_code'] ?? '') . ' - ' . (string)($r['activity_name'] ?? '—'), ' -'),
                'lines'=>[],'history'=>[],'total'=>0.0,'analysed_total'=>0.0,'approved_total'=>0.0,'days'=>0];
        }
        $requests[$code]['lines'][] = ['description'=>$r['gfs_description'] ?: 'No financial GFS line','gfs_label'=>($r['gfs_code'] ?? '') === '' ? '—' : trim((string)($r['activity_code'] ?? '') . ' - ' . $r['gfs_code'], ' -'),'amount'=>(float)$r['amount_requested'],'analyzed'=>(float)$r['analyzed_fund'],'approved'=>(float)$r['approved_fund'],'balance'=>(float)($r['balance_before'] ?? $r['gfs_balance'] ?? 0)];
        $requests[$code]['total'] += (float)$r['amount_requested'];
        $requests[$code]['analysed_total'] += (float)$r['analyzed_fund'];
        $requests[$code]['approved_total'] += (float)$r['approved_fund'];
        $requests[$code]['days'] = (int)(new DateTimeImmutable((string)$r['weekstart']))->diff(new DateTimeImmutable((string)$r['weekend']))->format('%a') + 1;
    }
    foreach (array_chunk(array_keys($requests), 500) as $chunk) {
        try {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $cq = $pdo->prepare("SELECT c.task_code, c.action, c.comment, c.created_at, TRIM(CONCAT(COALESCE(e.firstname,''),' ',COALESCE(e.surname,''))) AS by_name FROM tasksmis_task_comments c LEFT JOIN users u ON u.id=c.commented_by LEFT JOIN employees e ON e.id=u.employee_id WHERE c.task_code IN ($marks) ORDER BY c.id ASC");
            $cq->execute($chunk);
            foreach ($cq->fetchAll() as $c) { if (isset($requests[$c['task_code']])) $requests[$c['task_code']]['history'][] = ['action'=>$c['action'],'comment'=>$c['comment'],'by'=>$c['by_name'] ?: '—','at'=>substr((string)$c['created_at'], 0, 16)]; }
        } catch (Throwable $e) { /* comments table not migrated yet */ }
    }
}

/* ---- Group each request: pending decision / approved (to forward) / already with the Chief Accountant ---- */
$pendingFund = $approvedFund = $forwardedFund = 0.0; $departments = [];
foreach ($requests as $code => $r) {
    $group = $r['sid'] >= TASK_ST_UNDER_PAYMENT ? 'forwarded' : ($r['sid'] === TASK_ST_APPROVED ? 'approved' : 'pending');   // status-based: one bucket per request
    $requests[$code]['group'] = $group;
    if ($group === 'pending') $pendingFund += $r['analysed_total'];
    $approvedFund += $r['approved_total'];
    if ($group === 'forwarded') $forwardedFund += $r['approved_total'];
    $did = $r['department_id'];
    if (!isset($departments[$did])) $departments[$did] = ['id'=>$did,'name'=>$r['department'],'pending'=>0,'analysed'=>0.0,'approved'=>0.0,'approved_cnt'=>0,'pending_fund'=>0.0,'approved_group_fund'=>0.0,'cashflow'=>0.0,'requested'=>0.0,'committed'=>0.0,'analysed_all'=>0.0,'approved_all'=>0.0];
    if ($group === 'pending') { $departments[$did]['pending']++; $departments[$did]['pending_fund'] += $r['analysed_total']; }
    if ($group === 'approved') { $departments[$did]['approved_cnt']++; $departments[$did]['approved_group_fund'] += $r['analysed_total']; }
    $departments[$did]['analysed'] += $r['analysed_total']; $departments[$did]['approved'] += $r['approved_total'];
}
if ($activeFYId > 0 && $activeTaskMonth && $departments) {
    $dq = $pdo->prepare('SELECT t.department, COALESCE(SUM(CASE WHEN t.request_status>=6 THEN t.amount_requested ELSE 0 END),0) AS requested, COALESCE(SUM(CASE WHEN t.request_status>=6 THEN (CASE WHEN t.analyzed_fund>0 THEN t.analyzed_fund ELSE t.amount_requested END) ELSE 0 END),0) AS committed, COALESCE(SUM(CASE WHEN t.request_status>=6 THEN t.analyzed_fund ELSE 0 END),0) AS analysed, COALESCE(SUM(CASE WHEN t.request_status>=6 THEN t.approved_fund ELSE 0 END),0) AS approved FROM tasksmis_tasks t WHERE t.month=? AND t.year=? AND t.financial_year=? GROUP BY t.department');
    $dq->execute([(int)$activeTaskMonth['month'], (int)$activeTaskMonth['year'], $activeFYId]);
    foreach ($dq->fetchAll() as $r) { $did = (int)$r['department']; if (isset($departments[$did])) { $departments[$did]['requested'] = (float)$r['requested']; $departments[$did]['committed'] = (float)$r['committed']; $departments[$did]['analysed_all'] = (float)$r['analysed']; $departments[$did]['approved_all'] = (float)$r['approved']; } }
}
if ($activeFY && $activeCashflowMonth && $departments) {
    $cq2 = $pdo->prepare('SELECT department, COALESCE(SUM(cashflow_amount),0) AS total FROM tasksmis_cashflow WHERE month=? AND year=? AND financial_year=? GROUP BY department');
    $cq2->execute([(int)$activeCashflowMonth['month'], (int)$activeCashflowMonth['year'], (string)$activeFY['financial_year']]);
    foreach ($cq2->fetchAll() as $r) { $did = (int)$r['department']; if (isset($departments[$did])) $departments[$did]['cashflow'] = (float)$r['total']; }
}
uasort($departments, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
uasort($requests, static fn($a, $b) => ($a['group'] === 'forwarded' ? 1 : 0) <=> ($b['group'] === 'forwarded' ? 1 : 0));

/* ---- Cash flow cards (all departments) ---- */
$monthlyCashflowAll = 0.0; $committedAll = 0.0;
if ($activeFY && $activeCashflowMonth) {
    $cf = $pdo->prepare('SELECT COALESCE(SUM(cashflow_amount),0) FROM tasksmis_cashflow WHERE month=? AND year=? AND financial_year=?');
    $cf->execute([(int)$activeCashflowMonth['month'], (int)$activeCashflowMonth['year'], (string)$activeFY['financial_year']]);
    $monthlyCashflowAll = (float)$cf->fetchColumn();
}
if ($activeFYId > 0 && $activeTaskMonth) {
    $ca = $pdo->prepare('SELECT COALESCE(SUM(CASE WHEN request_status>=6 AND analyzed_fund>0 THEN analyzed_fund ELSE amount_requested END),0) FROM tasksmis_tasks WHERE month=? AND year=? AND financial_year=? AND request_status>=6');
    $ca->execute([(int)$activeTaskMonth['month'], (int)$activeTaskMonth['year'], $activeFYId]);
    $committedAll = (float)$ca->fetchColumn();
}
$stPendingAp = fund_card_state($approvedFund, $approvedFund + $pendingFund, ['none' => 'No fund to approve', 'danger' => 'Awaiting approval', 'warning' => 'Partly approved', 'success' => 'All approved']);
$stApproved = fund_card_state($approvedFund, $approvedFund + $pendingFund, ['none' => 'No fund approved', 'danger' => 'Nothing approved yet', 'warning' => 'Partly approved', 'success' => 'All approved']);
$stFwdCa = fund_card_state($forwardedFund, $approvedFund, ['none' => 'Nothing to forward', 'danger' => 'Not forwarded to CA yet', 'warning' => 'Partly forwarded to CA', 'success' => 'All forwarded to CA']);
$totalRequestedAll = 0.0; $totalAnalysedAll = 0.0;
if ($activeFYId > 0 && $activeTaskMonth) {
    $ta = $pdo->prepare('SELECT COALESCE(SUM(CASE WHEN request_status>=6 THEN amount_requested ELSE 0 END),0), COALESCE(SUM(CASE WHEN request_status>=6 THEN analyzed_fund ELSE 0 END),0) FROM tasksmis_tasks WHERE month=? AND year=? AND financial_year=? AND request_status>=4');
    $ta->execute([(int)$activeTaskMonth['month'], (int)$activeTaskMonth['year'], $activeFYId]);
    [$totalRequestedAll, $totalAnalysedAll] = array_map('floatval', $ta->fetch(PDO::FETCH_NUM) ?: [0, 0]);   // Total analysed fund = analysed fund of requests at RAS (Pending Approval) or any later stage
    // analysed by AAS PC but not yet forwarded to RAS (Analyzed . to forward): excluded from the figure, used only for the alert colour
    $an = $pdo->prepare('SELECT COALESCE(SUM(analyzed_fund),0) FROM tasksmis_tasks WHERE month=? AND year=? AND financial_year=? AND request_status=' . TASK_ST_ANALYSED);
    $an->execute([(int)$activeTaskMonth['month'], (int)$activeTaskMonth['year'], $activeFYId]);
    $analysedNotAtRas = (float)$an->fetchColumn();
}
$stAnalysedAll = fund_card_state($totalAnalysedAll, $totalAnalysedAll + ($analysedNotAtRas ?? 0.0), ['none' => '', 'danger' => '', 'warning' => '', 'success' => '']);
$availableCashflowAll = $monthlyCashflowAll - $totalRequestedAll;   // Monthly OC Cashflow - Total Fund Requested (RAS stage or later); can be negative

$title = 'Task Requests — Approval';
require_once __DIR__ . '/../includes/header.php';
$th = '<th>S/No.</th><th>Department</th><th>Task</th><th>Period</th><th>GFS code description</th><th class="text-end">Requested</th><th class="text-end">Analysed</th><th class="text-end">Approved</th><th class="text-end">Balance</th><th class="text-center">Action</th>';
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame task-requests-frame task-creation-page task-review-page task-analysis-page task-approval-page">
    <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end">
    <?php if ($canApprove || $canForward || $canReturn): ?><div class="page-actions d-flex flex-wrap gap-2"><button type="button" class="btn btn-primary" id="deptForwardOpen" data-bs-toggle="modal" data-bs-target="#deptForwardModal"<?= ($pendingFund > 0 || array_sum(array_column($departments, 'approved_cnt')) > 0) ? '' : ' disabled' ?>><i class="fa fa-tasks me-1"></i>Bulk Actions</button></div><?php endif; ?></div>
    <?php foreach (flashes() as $flash): ?><div class="alert alert-<?= e((string)$flash['type']) ?> alert-dismissible fade show" role="alert"><?= e((string)$flash['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endforeach; ?>
    <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endforeach; ?>
    <?php if (!$activeFY): ?><div class="alert alert-warning">No active financial year is configured.</div><?php endif; ?>
    <?php if (!$activeTaskMonth): ?><div class="alert alert-warning">No active Tasks Month is configured. Configure the active month and year under Task Management → Configurations → Tasks Month.</div><?php endif; ?>

    <div class="task-request-summary alert mb-3 text-center" role="status">
        <div class="task-summary-title"><i class="fa fa-check-square-o me-2" aria-hidden="true"></i>Approval Summary · <?= e($taskMonthLabel) ?></div>
        <div class="task-summary-grid">
            <div class="task-summary-item"><span class="task-summary-label">Total Fund Requested · <?= e($taskMonthLabel) ?></span><strong>Tsh <?= task_approval_money($totalRequestedAll) ?>/=</strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Monthly OC Cashflow · <?= e($cashflowMonthLabel) ?></span><strong>Tsh <?= task_approval_money($monthlyCashflowAll) ?>/=</strong></div>
            <div class="task-summary-item <?= $availableCashflowAll < 0 ? 'fund-danger' : '' ?>"><span class="task-summary-label">Available OC Cashflow Balance</span><strong>Tsh <?= task_approval_money($availableCashflowAll) ?>/=</strong></div>
            <div class="task-summary-item <?= $stAnalysedAll['class'] ?>"><span class="task-summary-label">Total analysed fund</span><strong>Tsh <?= task_approval_money($totalAnalysedAll) ?>/=</strong></div>
            <div class="task-summary-item <?= $stPendingAp['class'] ?>"><span class="task-summary-label">Total fund pending approval</span><strong>Tsh <?= task_approval_money($pendingFund) ?>/=</strong></div>
            <div class="task-summary-item <?= $stApproved['class'] ?>"><span class="task-summary-label">Total approved fund</span><strong>Tsh <?= task_approval_money($approvedFund) ?>/=</strong></div>
            <div class="task-summary-item <?= $stFwdCa['class'] ?>"><span class="task-summary-label">Total fund forwarded to CA</span><strong>Tsh <?= task_approval_money($forwardedFund) ?>/=</strong></div>
        </div>
    </div>

    <?php if ($departments): ?>
    <div class="analysis-dept-card mb-3">
        <button class="analysis-dept-toggle" type="button" data-bs-toggle="collapse" data-bs-target="#approvalDeptBody" aria-expanded="true" aria-controls="approvalDeptBody"><span><i class="fa fa-building-o me-2"></i>Department summary <span class="text-muted fw-normal">(<?= count($departments) ?> departments)</span></span><i class="fa fa-chevron-down"></i></button>
        <div class="collapse show" id="approvalDeptBody"><div class="analysis-dept-scroll" tabindex="0" aria-label="Department summary, scrollable"><table class="table table-sm align-middle mb-0 analysis-dept-table"><thead><tr><th style="width:60px">S/NO</th><th>Department</th><th class="text-end">Cashflow</th><th class="text-end">Fund requested</th><th class="text-end">Available Cashflow Balance</th><th class="text-end">Analysed Fund</th><th class="text-end">Approved fund</th><th class="text-center">Show</th></tr></thead><tbody>
        <?php $dn = 0; foreach ($departments as $dp): $dn++; $avail = $dp['cashflow'] - $dp['requested']; ?>
            <tr><td><?= $dn ?></td><td><?= e($dp['name']) ?></td><td class="text-end task-num"><?= task_approval_money($dp['cashflow']) ?></td><td class="text-end task-num"><?= task_approval_money($dp['requested']) ?></td><td class="text-end task-num<?= $avail < 0 ? ' num-negative' : '' ?>"><?= task_approval_money($avail) ?></td><td class="text-end task-num"><?= task_approval_money($dp['analysed_all']) ?></td><td class="text-end task-num"><?= task_approval_money($dp['approved_all']) ?></td><td class="text-center"><button type="button" class="btn btn-sm btn-outline-primary analysis-dept-filter" data-dept="<?= (int)$dp['id'] ?>" title="Show only this department's requests"><i class="fa fa-filter"></i></button></td></tr>
        <?php endforeach; ?>
        </tbody></table></div></div>
    </div>
    <?php endif; ?>

    <div class="dt-toolbar d-flex justify-content-between align-items-center gap-3 flex-wrap mb-2"><div class="dt-buttons"><button type="button" class="dt-btn" onclick="primisTaskExport('copy')">Copy</button><button type="button" class="dt-btn" onclick="primisTaskExport('csv')">CSV</button><button type="button" class="dt-btn" onclick="primisTaskExport('excel')">Excel</button><button type="button" class="dt-btn" onclick="primisTaskExport('pdf')">PDF</button><button type="button" class="dt-btn" onclick="primisTaskExport('print')">Print</button></div></div>
    <div class="row g-2 mb-3"><div class="col-lg-5"><input class="form-control" id="taskSearch" placeholder="Search"></div><div class="col-lg-4"><select class="form-select" id="taskDeptFilter" aria-label="Filter by department"><option value="">All departments</option><?php foreach ($departments as $dp): ?><option value="<?= (int)$dp['id'] ?>"><?= e($dp['name']) ?></option><?php endforeach; ?></select></div><div class="col-lg-3"><select class="form-select" id="taskStatusFilter" aria-label="Filter by status"><option value="open" selected>Awaiting RAS action</option><option value="pending">Pending decision</option><option value="approved">Approved — to forward to CA</option><option value="forwarded">Forwarded to CA</option><option value="all">All requests</option></select></div></div>
    <div class="table-responsive user-table-responsive task-table-scroll">
        <table class="table align-middle table-hover task-grouped-table" id="taskRequestsTable">
            <colgroup><col class="tg-sn"><col class="tg-dept"><col class="tg-task"><col class="tg-period"><col class="tg-desc"><col class="tg-amt"><col class="tg-amt"><col class="tg-amt"><col class="tg-amt"><col class="tg-action"></colgroup>
            <thead><tr><?= $th ?></tr></thead>
            <tbody>
            <?php foreach ($requests as $request): $group = $request['group'];
                $pillClass = $group === 'forwarded' ? 'is-submitted' : ($group === 'approved' ? 'is-analysed' : 'is-draft');
                $pillText = $request['status'];
                $diff = abs($request['analysed_total'] - $request['total']) > 0.001;
                $attrs = 'data-bs-toggle="modal" data-bs-target="#taskReviewModal" data-task="' . e($request['task']) . '" data-code="' . e($request['task_code']) . '" data-department="' . e($request['department']) . '" data-start="' . e($request['weekstart']) . '" data-end="' . e($request['weekend']) . '" data-days="' . (int)$request['days'] . '" data-status="' . e($request['status']) . '" data-group="' . e($group) . '" data-resource="' . e($request['resource_type']) . '" data-objective="' . e($request['objective_label']) . '" data-target="' . e($request['target_label']) . '" data-activity="' . e($request['activity_label']) . '" data-total="' . task_approval_money($request['total']) . '" data-analysed-total="' . task_approval_money($request['analysed_total']) . '" data-approved-total="' . task_approval_money($request['approved_total']) . '" data-lines="' . e(json_encode($request['lines'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) . '" data-history="' . e(json_encode($request['history'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) . '"'; ?>
                <tr class="task-request-row" data-code="<?= e($request['task_code']) ?>" data-status="<?= e($request['status']) ?>" data-group="<?= e($group) ?>" data-dept="<?= (int)$request['department_id'] ?>" data-dept-name="<?= e($request['department']) ?>" data-search="<?= e(strtolower($request['task_code'].' '.$request['task'].' '.$request['department'].' '.$request['status'].' '.$request['resource_type'].' '.$request['objective_label'].' '.$request['target_label'].' '.$request['activity_label'].' '.implode(' ', array_column($request['lines'],'description')))) ?>">
                    <td class="task-serial"></td>
                    <td class="task-dept-cell"><?= e($request['department']) ?></td>
                    <td class="task-info-cell"><div class="fw-semibold task-name"><?= e($request['task']) ?></div><div class="small text-muted task-code-line"><?= e($request['task_code']) ?></div><div class="mt-1"><span class="task-status-pill <?= $pillClass ?>"><?= e($pillText) ?></span></div></td>
                    <td class="task-period"><span class="task-start"><?= e($request['weekstart']) ?></span><br><span class="task-end"><?= e($request['weekend']) ?></span><div class="small text-muted"><span class="task-days"><?= (int)$request['days'] ?></span> day(s)</div></td>
                    <td colspan="5" class="task-stack-cell"><div class="task-stack"><?php foreach ($request['lines'] as $line): ?><div class="task-stack-line" data-desc="<?= e($line['description']) ?>" data-amount="<?= task_approval_money($line['amount']) ?>" data-analysed="<?= task_approval_money($line['analyzed']) ?>" data-approved="<?= task_approval_money($line['approved']) ?>" data-balance="<?= task_approval_money($line['balance']) ?>"><div class="task-line-desc"><?= e($line['description']) ?></div><div class="task-line-amt"><?= task_approval_money($line['amount']) ?></div><div class="task-line-amt<?= abs($line['analyzed'] - $line['amount']) > 0.001 ? ' is-adjusted' : '' ?>"><?= task_approval_money($line['analyzed']) ?></div><div class="task-line-amt"><?= $line['approved'] > 0 ? task_approval_money($line['approved']) : '—' ?></div><div class="task-line-amt"><?= task_approval_money($line['balance']) ?></div></div><?php endforeach; ?><div class="task-stack-line task-total-line"><div class="task-line-desc text-end">Total</div><div class="task-line-amt"><?= task_approval_money($request['total']) ?></div><div class="task-line-amt<?= $diff ? ' is-adjusted' : '' ?>"><?= task_approval_money($request['analysed_total']) ?></div><div class="task-line-amt"><?= $request['approved_total'] > 0 ? task_approval_money($request['approved_total']) : '—' ?></div><div class="task-line-amt"><?= task_approval_money(array_sum(array_column($request['lines'],'balance'))) ?></div></div></div></td>
                    <td class="task-action-cell">
                        <div class="dropdown task-action-dropdown">
                            <button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for <?= e($request['task_code']) ?>"><i class="fa fa-ellipsis-v"></i></button>
                            <ul class="dropdown-menu dropdown-menu-end task-action-menu">
                                <li class="task-menu-head"><?= e($request['task_code']) ?></li>
                                <li><button class="dropdown-item task-act-view" type="button" data-mode="view" <?= $attrs ?>><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</button></li>
                                <?php if ($group !== 'forwarded' && $canDecide): ?><li><button class="dropdown-item task-act-review" type="button" data-mode="decide" <?= $attrs ?>><span class="task-act-icon"><i class="fa fa-gavel"></i></span>Decide</button></li><?php endif; ?>
                            </ul>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <tr class="task-no-data" <?= $requests ? 'hidden' : '' ?>><td colspan="10" class="primis-empty-state text-center py-5">No data available in table</td></tr>
            </tbody>
            <tfoot><tr><?= $th ?></tr></tfoot>
        </table>
    </div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><small class="text-muted" id="taskTableInfo"></small><div class="btn-group" id="taskTablePages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="taskTableSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div></div>

<div class="modal fade" id="taskReviewModal" tabindex="-1" aria-labelledby="taskReviewModalLabel" aria-hidden="true"><div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable task-request-modal-dialog"><div class="modal-content task-view-content"><form method="post" id="taskReviewForm"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="task_code" id="reviewTaskCodeField">
<div class="modal-header task-view-header"><div class="task-view-heading"><span class="task-view-icon"><i class="fa fa-gavel"></i></span><div><h2 class="modal-title fs-5 mb-1" id="taskReviewModalLabel">Fund Request Details</h2><div class="task-view-code" id="reviewTaskCode"></div></div></div><div class="d-flex align-items-center gap-2"><span class="task-status-pill" id="reviewStatus"></span><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div></div>
<div class="modal-body">
<div class="task-view-task"><div class="task-view-label">Task</div><div id="reviewTaskText"></div></div>
<div class="task-view-grid">
<div class="task-view-card"><i class="fa fa-calendar-o"></i><div><span>Start date</span><strong id="reviewStart"></strong></div></div>
<div class="task-view-card"><i class="fa fa-calendar-check-o"></i><div><span>End date</span><strong id="reviewEnd"></strong></div></div>
<div class="task-view-card"><i class="fa fa-hourglass-half"></i><div><span>Duration</span><strong id="reviewDays"></strong></div></div>
<div class="task-view-card"><i class="fa fa-cubes"></i><div><span>Resources</span><strong id="reviewResource"></strong></div></div>
</div>
<div class="task-view-label mt-3 mb-2">Planning reference</div>
<div class="task-view-ref"><label class="task-view-ref-label" for="reviewDepartment">Department</label><input type="text" class="form-control" id="reviewDepartment" readonly></div>
<div class="task-view-ref"><label class="task-view-ref-label" for="reviewObjective">Objective</label><input type="text" class="form-control" id="reviewObjective" readonly></div>
<div class="task-view-ref"><label class="task-view-ref-label" for="reviewTarget">Target</label><input type="text" class="form-control" id="reviewTarget" readonly></div>
<div class="task-view-ref"><label class="task-view-ref-label" for="reviewActivity">Activity</label><input type="text" class="form-control" id="reviewActivity" readonly></div>
<div class="task-view-label mt-3 mb-2">Fund requested, analysed and approved</div>
<div class="table-responsive task-view-table-wrap"><table class="table align-middle mb-0 task-view-table"><thead><tr><th style="width:44px">#</th><th>GFS Code</th><th>GFS Code description</th><th class="text-end">Requested</th><th class="text-end">Analysed (AAS PC)</th><th class="text-end">Approved</th></tr></thead><tbody id="reviewLines"></tbody><tfoot><tr><th colspan="3" class="text-end">Total</th><th class="text-end" id="reviewTotal"></th><th class="text-end" id="reviewAnalysedTotal"></th><th class="text-end" id="reviewApprovedTotal"></th></tr></tfoot></table></div>
<div id="approvalDiffInfo" class="review-cash-info d-none"></div>
<div id="reviewHistoryWrap" class="mt-3 d-none"><div class="task-view-label mb-2">Comments &amp; history</div><div class="review-timeline" id="reviewHistory"></div></div>
<?php if ($canDecide): ?>
<div id="reviewDecision" class="review-decision d-none"><div class="review-decision-title"><i class="fa fa-gavel me-2"></i>Your approval decision</div>
<div class="dept-action-switch dept-action-switch-4" id="reviewActionSwitch" role="group" aria-label="Choose the action">
<?php if ($canApprove): ?><button type="button" class="dept-switch-btn approve" data-action="approve_request"><i class="fa fa-check me-1"></i>Save Approval</button><?php endif; ?>
<?php if ($canApprove && $canForward): ?><button type="button" class="dept-switch-btn forward" data-action="approve_forward_request"><i class="fa fa-paper-plane me-1"></i>Approve &amp; forward to CA</button><?php endif; ?>
<?php if ($canForward): ?><button type="button" class="dept-switch-btn forward" data-action="forward_ca_request"><i class="fa fa-share me-1"></i>Forward approved to CA</button><?php endif; ?>
<?php if ($canReturn): ?><button type="button" class="dept-switch-btn return" data-action="return_request"><i class="fa fa-rotate-left me-1"></i>Return to AAS PC</button><?php endif; ?>
</div>
<input type="hidden" name="action" id="reviewActionField" value="">
<p class="small text-muted mb-2" id="reviewDecisionHelp"></p>
<label for="reviewComment" class="form-label fw-semibold">Decision comment <span class="text-danger">*</span></label><textarea class="form-control" id="reviewComment" name="comment" rows="3" maxlength="1000" placeholder="Write your decision comment..."></textarea><div class="invalid-feedback">A decision comment is required.</div></div>
<?php endif; ?>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Close</button>
<?php if ($canDecide): ?><button type="submit" class="btn btn-primary px-4 d-none" id="reviewSubmitBtn">Confirm</button><?php endif; ?></div>
</form></div></div></div>

<?php if ($canApprove || $canForward || $canReturn): ?>
<div class="modal fade" id="deptForwardModal" tabindex="-1" aria-labelledby="deptForwardTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content task-confirm-content" id="deptModalContent"><form method="post" id="deptForwardForm"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" id="deptActionField" value="">
<div class="modal-header border-0 pb-0"><div><h2 class="h5 mb-1" id="deptForwardTitle"><i class="fa fa-tasks me-2 text-primary"></i>Bulk Actions</h2><div class="small text-muted">Applies to the requests that are Pending Approval for the selected departments in <?= e($taskMonthLabel) ?>.</div></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
<div class="dept-action-switch dept-action-switch-4" role="group" aria-label="Choose the action">
<?php if ($canApprove): ?><button type="button" class="dept-switch-btn approve" data-action="dept_approve"><i class="fa fa-check me-1"></i>Save Approval</button><?php endif; ?>
<?php if ($canApprove && $canForward): ?><button type="button" class="dept-switch-btn forward" data-action="dept_approve_forward"><i class="fa fa-paper-plane me-1"></i>Approve &amp; forward to CA</button><?php endif; ?>
<?php if ($canForward): ?><button type="button" class="dept-switch-btn forward" data-action="dept_forward_ca"><i class="fa fa-share me-1"></i>Forward approved to CA</button><?php endif; ?>
<?php if ($canReturn): ?><button type="button" class="dept-switch-btn return" data-action="dept_return"><i class="fa fa-rotate-left me-1"></i>Return to AAS PC</button><?php endif; ?>
</div>
<p class="small text-muted mb-2" id="deptActionHelp"></p>
<div class="dept-forward-all"><label class="d-flex align-items-center gap-2 mb-0"><input type="checkbox" class="form-check-input mt-0" id="deptSelectAll" checked><span class="fw-semibold">All departments</span></label><span class="small text-muted" id="deptForwardTotals"></span></div>
<div class="dept-forward-list">
<?php foreach ($departments as $dp): if ($dp['pending'] < 1 && $dp['approved_cnt'] < 1) continue; ?>
<label class="dept-forward-item"><input type="checkbox" class="form-check-input dept-forward-check" name="departments[]" value="<?= (int)$dp['id'] ?>" data-pending="<?= (int)$dp['pending'] ?>" data-approved="<?= (int)$dp['approved_cnt'] ?>" data-pending-fund="<?= (float)$dp['pending_fund'] ?>" data-approved-fund="<?= (float)$dp['approved_group_fund'] ?>" checked><span class="dept-forward-name"><?= e($dp['name']) ?></span><span class="dept-forward-meta"></span></label>
<?php endforeach; ?>
</div>
<label for="deptComment" class="form-label fw-semibold mt-3">Comment <span class="text-danger">*</span></label><textarea class="form-control" id="deptComment" name="comment" rows="3" maxlength="1000" placeholder="Comment (applies to every request processed)" required></textarea></div>
<div class="modal-footer"><button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success px-4" id="deptForwardSubmit">Confirm</button></div></form></div></div></div>
<?php endif; ?>


<style>
.task-creation-page .gfs-line .form-label{font-size:.875rem}.task-creation-page .amount-input{text-align:right;font-variant-numeric:tabular-nums}.task-creation-page>.alert,.task-creation-page>.task-request-summary{margin:.75rem 1rem!important}
.task-request-summary{border:1px solid #cfe0f8;background:linear-gradient(135deg,#f4f8ff 0%,#eef7ff 50%,#f5fbff 100%);color:#17345b;border-radius:14px;padding:1.25rem;box-shadow:0 5px 18px rgba(26,69,120,.08)}.task-summary-title{font-size:1.05rem;font-weight:800;margin-bottom:1rem;color:#173b68}.task-summary-grid{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:.8rem;margin-bottom:.85rem}.task-summary-item{background:#fff;border:1px solid #dce8f7;border-radius:10px;padding:.85rem .7rem;display:flex;flex-direction:column;gap:.35rem}.task-summary-label{font-size:.78rem;color:#63748d;font-weight:700}.task-summary-item strong{font-size:1.15rem;color:#0f5c8d;font-variant-numeric:tabular-nums}.task-request-summary small{color:#64748b}.task-modal-notice{background:#eef7ff;border:1px solid #b9dcff;color:#214e79;border-radius:10px;padding:1rem}.task-request-modal-dialog{width:calc(100% - 1rem);max-width:850px;max-height:calc(100dvh - 1rem);margin:.5rem auto}.task-request-modal-dialog .modal-content{display:flex;flex-direction:column;max-height:calc(100dvh - 1rem);overflow:hidden}.task-request-modal-form{display:flex;flex:1 1 auto;flex-direction:column;min-height:0;overflow:hidden}.task-request-modal-dialog .modal-header,.task-request-modal-dialog .modal-footer{flex:0 0 auto;background:#fff;z-index:3}.task-request-modal-dialog .modal-body{flex:1 1 auto;min-height:0;overflow-y:auto;overscroll-behavior:contain}.task-request-modal-dialog .modal-footer{padding-bottom:max(.75rem,env(safe-area-inset-bottom));border-top:1px solid #e4eaf2}.task-request-modal-dialog .form-label{font-weight:600;color:#344760}.task-request-modal-dialog .form-select,.task-request-modal-dialog .form-control{min-height:42px}@media(max-width:575.98px){.task-summary-grid{grid-template-columns:1fr}.task-request-modal-dialog{width:calc(100% - .5rem);max-width:none;max-height:calc(100dvh - .5rem);margin:.25rem auto}.task-request-modal-dialog .modal-content{max-height:calc(100dvh - .5rem)}.task-request-modal-dialog .modal-header,.task-request-modal-dialog .modal-body{padding:.75rem}.task-request-modal-dialog .modal-footer{padding:.65rem .75rem max(.65rem,env(safe-area-inset-bottom));gap:.5rem}}

#taskRequestsTable{table-layout:fixed;width:100%;margin-bottom:0}
#taskRequestsTable .tg-sn{width:5%}#taskRequestsTable .tg-task{width:21%}#taskRequestsTable .tg-date{width:9%}#taskRequestsTable .tg-days{width:6%}
#taskRequestsTable .tg-desc{width:23%}#taskRequestsTable .tg-amt{width:10%}#taskRequestsTable .tg-action{width:8%}
#taskRequestsTable thead th,#taskRequestsTable tfoot th{white-space:normal}
#taskRequestsTable tbody tr.task-request-row>td{vertical-align:middle;border-top:0;border-bottom:1px solid var(--bs-border-color,#dee2e6);transition:background-color .12s ease}
#taskRequestsTable tbody tr.task-request-row:hover>td{background-color:var(--bs-table-hover-bg,rgba(0,0,0,.045))}
#taskRequestsTable .task-name{overflow-wrap:anywhere}
#taskRequestsTable td.task-stack-cell{padding:0}
#taskRequestsTable .task-stack{padding:.45rem 0}
#taskRequestsTable .task-stack-line{display:grid;grid-template-columns:23fr 10fr 10fr;align-items:start}
#taskRequestsTable .task-stack-line>div{padding:.3rem .75rem;overflow-wrap:anywhere}
#taskRequestsTable .task-line-amt{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
#taskRequestsTable .task-total-line{font-weight:700}#taskRequestsTable .task-total-line .task-line-amt{white-space:normal}#taskRequestsTable td.task-action-cell{padding-left:.25rem;padding-right:.25rem}#taskRequestsTable thead th.text-end,#taskRequestsTable tfoot th.text-end{text-align:right!important}
.task-status-pill{display:inline-block;padding:.12rem .55rem;border-radius:999px;font-size:.72rem;font-weight:700}
.task-status-pill.is-draft{background:#fff4d6;color:#8a5b00}.task-status-pill.is-submitted{background:#dff3e6;color:#17663a}
#taskRequestsTable .task-action-cell{text-align:center;white-space:nowrap}
.task-action-dropdown{position:relative;display:inline-block}
.task-action-trigger{width:34px;height:34px;border-radius:10px;border:1px solid #d6deea;background:#fff;color:#4a5b73;display:inline-flex;align-items:center;justify-content:center}
.task-action-trigger:hover,.task-action-trigger.show{background:#eef4fb;color:#0b5ea8;border-color:#b9d2ee}
.task-action-menu{min-width:200px;padding:.4rem;border:1px solid #d6deea;border-radius:14px;box-shadow:0 16px 34px rgba(16,29,53,.20);z-index:1090}
.task-action-menu .task-menu-head{padding:.35rem .7rem .45rem;font-size:.68rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#7a8aa3}
.task-action-menu .dropdown-item{display:flex;align-items:center;gap:.65rem;border-radius:9px;padding:.5rem .7rem;font-weight:600;font-size:.9rem;color:#1f2d44}
.task-action-menu .task-act-icon{width:28px;height:28px;border-radius:8px;display:inline-flex;align-items:center;justify-content:center;font-size:.8rem}
.task-act-view .task-act-icon{background:#e6f0fd;color:#1d63c4}.task-act-edit .task-act-icon{background:#fff2da;color:#b06b00}.task-act-submit .task-act-icon{background:#e0f5ea;color:#17803f}.task-act-delete .task-act-icon{background:#fde6e6;color:#c23030}
.task-act-view:hover{background:#eef4fd}.task-act-edit:hover{background:#fff8ea}.task-act-submit:hover{background:#eefaf3}.task-act-delete{color:#b32424!important}.task-act-delete:hover{background:#fdeeee}
.task-action-menu .dropdown-divider{margin:.3rem .4rem}
.task-confirm-icon{width:60px;height:60px;border-radius:50%;margin:0 auto 1rem;display:flex;align-items:center;justify-content:center;font-size:1.4rem}
.task-confirm-icon.is-danger{background:#fde6e6;color:#c23030}.task-confirm-icon.is-success{background:#e0f5ea;color:#17803f}
.task-confirm-content{border-radius:16px;border:0}
@media(max-width:991.98px){#taskRequestsTable{min-width:980px}.task-table-scroll{overflow-x:auto!important}}

.task-view-content{border:0;border-radius:18px;overflow:hidden}
.task-view-header{background:linear-gradient(135deg,#0f4c81 0%,#1a73b8 60%,#2b95c9 100%);color:#fff;border-bottom:0;padding:1.1rem 1.35rem}
.task-view-heading{display:flex;align-items:center;gap:.9rem}
.task-view-icon{width:46px;height:46px;border-radius:12px;background:rgba(255,255,255,.18);display:inline-flex;align-items:center;justify-content:center;font-size:1.25rem}
.task-view-code{font-size:.85rem;letter-spacing:.04em;opacity:.9;font-variant-numeric:tabular-nums}
.task-view-header .btn-close{filter:invert(1) grayscale(1) brightness(2);opacity:.85}
.task-view-task{background:#f4f8fd;border:1px solid #dbe7f5;border-left:4px solid #1a73b8;border-radius:12px;padding:.85rem 1rem;margin-bottom:1rem;overflow-wrap:anywhere}
.task-view-label{font-size:.72rem;font-weight:800;letter-spacing:.07em;text-transform:uppercase;color:#6b7c93;margin-bottom:.25rem}
.task-view-ref{display:grid;grid-template-columns:110px 1fr;align-items:center;gap:.6rem;margin-bottom:.5rem}.task-view-ref-label{font-weight:700;font-size:.85rem;color:#41546f;margin:0}.task-view-ref .form-control[readonly]{background:#f4f7fb}@media(max-width:575.98px){.task-view-ref{grid-template-columns:1fr;gap:.2rem}}
.task-view-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:.7rem}
.task-view-card{display:flex;align-items:center;gap:.7rem;border:1px solid #e0e8f2;border-radius:12px;padding:.7rem .8rem;background:#fff}
.task-view-card>i{width:34px;height:34px;border-radius:10px;background:#e6f0fd;color:#1d63c4;display:inline-flex;align-items:center;justify-content:center;flex:0 0 34px}
.task-view-card span{display:block;font-size:.7rem;font-weight:700;color:#7a8aa3;text-transform:uppercase;letter-spacing:.04em}
.task-view-card strong{display:block;font-size:.92rem;color:#1b2b44;overflow-wrap:anywhere}
.task-view-table-wrap{border:1px solid #e0e8f2;border-radius:12px;overflow:hidden}
.task-view-table thead th{background:#eef3fa;color:#41546f;font-size:.72rem;letter-spacing:.05em;text-transform:uppercase;border-bottom:1px solid #dbe5f2}
.task-view-table tbody td{padding:.65rem .75rem;border-color:#edf1f6}
.task-view-table .task-num{font-variant-numeric:tabular-nums;white-space:nowrap}
.task-view-table tfoot th{background:#eaf6ee;color:#17663a;border-top:2px solid #c9e6d3;font-variant-numeric:tabular-nums}
@media(max-width:767.98px){.task-view-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
.task-act-review .task-act-icon{background:#e0f5ea;color:#17803f}.task-act-review:hover{background:#eefaf3}
.review-decision{margin-top:1.1rem;border:1px solid #cfe0f8;border-left:4px solid #17803f;background:#f6fbf8;border-radius:12px;padding:1rem}
.review-decision-title{font-weight:800;color:#17663a;margin-bottom:.4rem}
.review-timeline{border-left:2px solid #dbe5f2;margin-left:.5rem;padding-left:1rem}
.review-timeline-item{position:relative;margin-bottom:.8rem}
.review-timeline-item::before{content:"";position:absolute;left:-1.37rem;top:.3rem;width:10px;height:10px;border-radius:50%;background:#1a73b8;border:2px solid #fff;box-shadow:0 0 0 1px #1a73b8}
.review-timeline-item.is-returned::before{background:#c23030;box-shadow:0 0 0 1px #c23030}.review-timeline-item.is-forwarded::before{background:#17803f;box-shadow:0 0 0 1px #17803f}
.review-timeline-meta{font-size:.75rem;color:#6b7c93}.review-timeline-meta strong{color:#1b2b44}
.review-timeline-text{background:#f4f8fd;border:1px solid #e0e8f2;border-radius:10px;padding:.5rem .7rem;margin-top:.25rem;overflow-wrap:anywhere}

.task-review-page .task-summary-grid{grid-template-columns:repeat(4,minmax(0,1fr))}
@media(max-width:1199.98px){.task-review-page .task-summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:575.98px){.task-review-page .task-summary-grid{grid-template-columns:1fr}}
/* Review / View modal: header and footer stay fixed, the body scrolls vertically */
#taskReviewModal .modal-dialog{max-height:calc(100vh - 2rem)}
#taskReviewModal .modal-content{max-height:100%;overflow:hidden}
#taskReviewForm{display:flex;flex-direction:column;flex:1 1 auto;min-height:0;max-height:100%;overflow:hidden}
#taskReviewForm .modal-header,#taskReviewForm .modal-footer{flex:0 0 auto}
#taskReviewForm .modal-body{flex:1 1 auto;min-height:0;overflow-y:auto;overscroll-behavior:contain;-webkit-overflow-scrolling:touch}
#taskReviewModal .task-view-table-wrap{overflow-x:auto}
#taskReviewModal .task-view-table{min-width:520px}
@media(max-width:575.98px){#taskReviewModal .modal-dialog{margin:.5rem auto;max-height:calc(100vh - 1rem);height:calc(100% - 1rem)}#taskReviewForm .modal-footer{flex-wrap:wrap}#taskReviewForm .modal-footer .btn{flex:1 1 100%}#taskReviewForm .modal-header{padding:.8rem 1rem}}
.task-act-review .task-act-icon{background:#e0f5ea;color:#17803f}.task-act-review:hover{background:#eefaf3}
.review-decision{margin-top:1.1rem;border:1px solid #cfe0f8;border-left:4px solid #17803f;background:#f6fbf8;border-radius:12px;padding:1rem}
.review-decision-title{font-weight:800;color:#17663a;margin-bottom:.4rem}
.review-timeline{border-left:2px solid #dbe5f2;margin-left:.5rem;padding-left:1rem}
.review-timeline-item{position:relative;margin-bottom:.8rem}
.review-timeline-item::before{content:"";position:absolute;left:-1.37rem;top:.3rem;width:10px;height:10px;border-radius:50%;background:#1a73b8;border:2px solid #fff;box-shadow:0 0 0 1px #1a73b8}
.review-timeline-item.is-returned::before{background:#c23030;box-shadow:0 0 0 1px #c23030}.review-timeline-item.is-forwarded::before{background:#17803f;box-shadow:0 0 0 1px #17803f}
.review-timeline-meta{font-size:.75rem;color:#6b7c93}.review-timeline-meta strong{color:#1b2b44}
.review-timeline-text{background:#f4f8fd;border:1px solid #e0e8f2;border-radius:10px;padding:.5rem .7rem;margin-top:.25rem;overflow-wrap:anywhere}

.task-review-page .task-summary-grid{grid-template-columns:repeat(4,minmax(0,1fr))}
@media(max-width:1199.98px){.task-review-page .task-summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:575.98px){.task-review-page .task-summary-grid{grid-template-columns:1fr}}
/* Review / View modal: header and footer stay fixed, the body scrolls vertically */
#taskReviewModal .modal-dialog{max-height:calc(100vh - 2rem)}
#taskReviewModal .modal-content{max-height:100%;overflow:hidden}
#taskReviewForm{display:flex;flex-direction:column;flex:1 1 auto;min-height:0;max-height:100%;overflow:hidden}
#taskReviewForm .modal-header,#taskReviewForm .modal-footer{flex:0 0 auto}
#taskReviewForm .modal-body{flex:1 1 auto;min-height:0;overflow-y:auto;overscroll-behavior:contain;-webkit-overflow-scrolling:touch}
#taskReviewModal .task-view-table-wrap{overflow-x:auto}
#taskReviewModal .task-view-table{min-width:520px}
@media(max-width:575.98px){#taskReviewModal .modal-dialog{margin:.5rem auto;max-height:calc(100vh - 1rem);height:calc(100% - 1rem)}#taskReviewForm .modal-footer{flex-wrap:wrap}#taskReviewForm .modal-footer .btn{flex:1 1 100%}#taskReviewForm .modal-header{padding:.8rem 1rem}}

.task-analysis-page .task-summary-grid{grid-template-columns:repeat(4,minmax(0,1fr))}
@media(max-width:1199.98px){.task-analysis-page .task-summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:575.98px){.task-analysis-page .task-summary-grid{grid-template-columns:1fr}}
#taskRequestsTable .tg-sn{width:4%}#taskRequestsTable .tg-dept{width:11%}#taskRequestsTable .tg-task{width:18%}#taskRequestsTable .tg-period{width:9%}#taskRequestsTable .tg-desc{width:18%}#taskRequestsTable .tg-amt{width:9%}#taskRequestsTable .tg-action{width:7%}
#taskRequestsTable .task-stack-line{grid-template-columns:18fr 9fr 9fr 9fr}
#taskRequestsTable .task-period{white-space:nowrap;font-size:.86rem}
#taskRequestsTable .task-dept-cell{overflow-wrap:anywhere;font-size:.88rem}
.task-status-pill.is-analysed{background:#dde9fb;color:#1d4f9c}
.review-timeline-item.is-analysed::before{background:#1a73b8}
.analysis-dept-card{border:1px solid #d6deea;border-radius:14px;overflow:hidden;background:#fff}
.analysis-dept-toggle{width:100%;display:flex;align-items:center;justify-content:space-between;gap:1rem;background:#f4f8fd;border:0;padding:.7rem 1rem;font-weight:700;color:#1b2b44;text-align:left}
.analysis-dept-scroll{max-height:290px;overflow:auto}
.analysis-dept-table thead th{position:sticky;top:0;background:#eef3fa;font-size:.72rem;letter-spacing:.04em;text-transform:uppercase;color:#41546f;z-index:1;white-space:normal}
.analysis-dept-table .task-num{font-variant-numeric:tabular-nums;white-space:nowrap}

.review-cash-info{margin-top:.6rem;padding:.55rem .8rem;border-radius:10px;background:#eef6ff;border:1px solid #cfe0f8;font-size:.85rem}.review-cash-info.is-over{background:#fdeeee;border-color:#f3c4c4;color:#a02323}
.analysis-limit-hint{font-size:.72rem;color:#6b7c93;text-align:right}
.task-line-amt.is-adjusted{color:#b45309;font-weight:800}
.dept-forward-all{display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;background:#f4f8fd;border:1px solid #dbe7f5;border-radius:12px;padding:.65rem .85rem;margin-bottom:.6rem}
.dept-forward-list{max-height:320px;overflow-y:auto;border:1px solid #e0e8f2;border-radius:12px}
.dept-forward-item{display:flex;align-items:center;gap:.7rem;padding:.55rem .85rem;border-bottom:1px solid #edf1f6;margin:0;cursor:pointer}
.dept-forward-item:last-child{border-bottom:0}.dept-forward-item:hover{background:#f7faff}
.dept-forward-name{flex:1 1 auto;font-weight:600;overflow-wrap:anywhere}.dept-forward-meta{font-size:.78rem;color:#6b7c93;white-space:nowrap}
@media(max-width:575.98px){.dept-forward-item{flex-wrap:wrap}.dept-forward-meta{flex:0 0 100%;padding-left:1.7rem}}
.analysis-amount-input{text-align:right;font-variant-numeric:tabular-nums;min-width:120px}
#taskReviewModal .modal-dialog{max-width:min(1140px,calc(100vw - 1rem))}
@media(max-width:991.98px){#taskRequestsTable{min-width:1150px}}

.task-approval-page .task-summary-grid{grid-template-columns:repeat(auto-fit,minmax(200px,1fr))}
#taskRequestsTable .task-stack-line{grid-template-columns:19fr 9fr 9fr 9fr}
#taskRequestsTable .tg-desc{width:19%}#taskRequestsTable .tg-task{width:19%}#taskRequestsTable .tg-amt{width:9%}
.review-timeline-item.is-approved::before{background:#17803f;box-shadow:0 0 0 1px #17803f}
#taskRequestsTable .tg-dept{width:10%}#taskRequestsTable .tg-task{width:17%}#taskRequestsTable .tg-period{width:8%}#taskRequestsTable .tg-desc{width:18%}#taskRequestsTable .tg-amt{width:8%}#taskRequestsTable .tg-action{width:8%}#taskRequestsTable .task-stack-line{grid-template-columns:18fr 8fr 8fr 8fr 8fr}
/* Department summary: its own scroll area so all departments are reachable */
.analysis-dept-scroll{max-height:min(52vh,430px);overflow-y:auto!important;overflow-x:auto!important;-webkit-overflow-scrolling:touch;overscroll-behavior:contain;scrollbar-width:thin}
.analysis-dept-scroll::-webkit-scrollbar{width:10px;height:10px}.analysis-dept-scroll::-webkit-scrollbar-thumb{background:#b7c4d8;border-radius:8px}
.analysis-dept-table{min-width:720px}
/* Department actions modal: header/footer fixed, body scrolls, always fits a laptop screen */
#deptForwardModal .modal-dialog{max-width:min(660px,calc(100vw - 1rem));max-height:calc(100vh - 1rem)}
#deptForwardModal .modal-content{max-height:100%;overflow:hidden}
#deptForwardForm{display:flex;flex-direction:column;flex:1 1 auto;min-height:0;max-height:100%;overflow:hidden}
#deptForwardForm .modal-header,#deptForwardForm .modal-footer{flex:0 0 auto}
#deptForwardForm .modal-body{flex:1 1 auto;min-height:0;overflow-y:auto;overscroll-behavior:contain}
.dept-forward-list{max-height:min(34vh,300px)}
.dept-action-switch{display:flex;gap:.35rem;background:#eef3fa;padding:.3rem;border-radius:12px;margin-bottom:.75rem}
.dept-switch-btn{flex:1 1 0;border:0;background:transparent;padding:.55rem .7rem;border-radius:9px;font-weight:700;color:#41546f;transition:background .15s,color .15s}
.dept-switch-btn:hover{background:#e1e9f5}.dept-switch-btn.is-active.forward{background:#17803f;color:#fff}.dept-switch-btn.is-active.return{background:#c23030;color:#fff}
@media(max-width:575.98px){#deptForwardModal .modal-dialog{margin:.5rem auto}#deptForwardForm .modal-footer{flex-wrap:wrap}#deptForwardForm .modal-footer .btn{flex:1 1 100%}}

.dept-action-switch-4{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))}
.dept-switch-btn.is-active.approve{background:#1d63c4;color:#fff}
.dept-forward-item.is-empty{opacity:.5;cursor:not-allowed}
@media(max-width:480px){.dept-action-switch-4{grid-template-columns:1fr}}
.dept-switch-btn:disabled{opacity:.4;cursor:not-allowed;background:transparent!important;color:#8a97ab!important}
</style>
<script>
(function(){
let page=1;
const esc=t=>String(t).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#39;');
const money=n=>Number(n).toLocaleString('en-US',{maximumFractionDigits:0});
const rowsAll=()=>{const t=document.getElementById('taskRequestsTable');return t?[...t.tBodies[0].querySelectorAll('tr.task-request-row')]:[]};
const filtered=()=>{const q=(document.getElementById('taskSearch')?.value||'').toLowerCase().trim(),g=document.getElementById('taskStatusFilter')?.value||'all',d=document.getElementById('taskDeptFilter')?.value||'';
 return rowsAll().filter(r=>(g==='all'||(g==='open'?r.dataset.group!=='forwarded':r.dataset.group===g))&&(!d||r.dataset.dept===d)&&(!q||(r.dataset.search+' '+r.textContent.toLowerCase()).includes(q)))};
// header/footer click-to-sort (app.js) reorders the rows: show the first page in the new order
document.getElementById('taskRequestsTable')?.addEventListener('primis:table-sorted',()=>{page=1;render()});
function render(){
 const t=document.getElementById('taskRequestsTable');if(!t)return;
 const size=Number(document.getElementById('taskTableSize')?.value)||25,all=rowsAll(),f=filtered(),pages=Math.max(1,Math.ceil(f.length/size));
 page=Math.min(page,pages);all.forEach(r=>r.hidden=true);
 f.slice((page-1)*size,page*size).forEach((r,i)=>{r.hidden=false;r.querySelector('.task-serial').textContent=String((page-1)*size+i+1)});
 const e=t.tBodies[0].querySelector('.task-no-data');if(e)e.hidden=f.length>0;
 document.getElementById('taskTableInfo').textContent=f.length?`Showing ${(page-1)*size+1}–${Math.min(page*size,f.length)} of ${f.length} requests`:'No matching requests';
 const nav=document.getElementById('taskTablePages');nav.replaceChildren();
 const btn=(l,d,a,fn)=>{const b=document.createElement('button');b.type='button';b.className='btn btn-sm '+(a?'btn-primary':'btn-outline-secondary');b.textContent=l;b.disabled=d;b.onclick=fn;nav.appendChild(b)};
 btn('Previous',page===1,false,()=>{page--;render()});
 const max=7,st=Math.max(1,Math.min(page-Math.floor(max/2),pages-max+1));
 for(let n=st;n<st+Math.min(max,pages);n++)btn(String(n),false,n===page,()=>{page=n;render()});
 btn('Next',page===pages,false,()=>{page++;render()});
}
window.primisTaskExport=function(kind){
 const data=[['S/No.','Department','Task code','Task','Status','Start date','End date','No of days','GFS code description','Requested','Analysed','Approved','Balance (before request)']];
 filtered().forEach((r,i)=>{
  const name=r.querySelector('.task-name').textContent.trim(),s=r.querySelector('.task-start').textContent.trim(),e=r.querySelector('.task-end').textContent.trim(),d=r.querySelector('.task-days').textContent.trim(),st=r.querySelector('.task-status-pill').textContent.trim();
  r.querySelectorAll('.task-stack-line[data-desc]').forEach((l,j)=>data.push([j===0?String(i+1):'',j===0?r.dataset.deptName:'',j===0?r.dataset.code:'',j===0?name:'',j===0?st:'',j===0?s:'',j===0?e:'',j===0?d:'',l.dataset.desc,l.dataset.amount,l.dataset.analysed,l.dataset.approved,l.dataset.balance]));
 });
 if(kind==='copy'){navigator.clipboard?.writeText(data.map(r=>r.join('\t')).join('\n'));return}
 if(kind==='print'||kind==='pdf'){const w=window.open('','_blank');if(!w)return;w.document.write('<!doctype html><html><head><title>Fund Requests Approval</title><style>body{font:11px Arial;padding:20px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:5px;text-align:left}th{background:#f1f4f8}</style></head><body><h2>Fund Requests Approval</h2><table>'+data.map((r,i)=>'<tr>'+r.map(c=>i===0?'<th>'+esc(c)+'</th>':'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>');w.document.close();w.focus();setTimeout(()=>w.print(),300);return}
 const csv=data.map(r=>r.map(c=>'"'+c.replaceAll('"','""')+'"').join(',')).join('\n');
 const html='<html><head><meta charset="UTF-8"></head><body><table>'+data.map(r=>'<tr>'+r.map(c=>'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>';
 const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([kind==='excel'?html:'\ufeff'+csv],{type:kind==='excel'?'application/vnd.ms-excel':'text/csv;charset=utf-8'}));a.download=kind==='excel'?'fund-requests-approval.xls':'fund-requests-approval.csv';a.click();URL.revokeObjectURL(a.href);
};

/* Four decision buttons on top; buttons that do not fit the request's state are disabled */
let apprState='pending';
const apCfg={
 approve_request:{label:'Save Approval',icon:'fa-check',cls:'btn-primary',help:'RAS does not change amounts: approving confirms the analysed fund of each GFS line as the approved fund. The request stays with RAS until it is forwarded.',ok:s=>s==='pending'},
 approve_forward_request:{label:'Approve & forward to CA',icon:'fa-paper-plane',cls:'btn-success',help:'Approve the request and forward it to the Chief Accountant. The Budget Officer can then fill the implementation report.',ok:s=>s==='pending'},
 forward_ca_request:{label:'Forward approved to CA',icon:'fa-share',cls:'btn-success',help:'This request is already approved. Forward it to the Chief Accountant for payment.',ok:s=>s==='approved'},
 return_request:{label:'Return to AAS PC',icon:'fa-rotate-left',cls:'btn-danger',help:'The request goes back to AAS PC for further analysis. Any approval is cleared; analysed amounts are kept.',ok:()=>true}};
function setApprovalAction(a){const cfg=apCfg[a],f=document.getElementById('reviewActionField'),sub=document.getElementById('reviewSubmitBtn');if(!cfg||!f||!sub)return;
 f.value=a;document.getElementById('reviewDecisionHelp').textContent=cfg.help;
 document.querySelectorAll('#reviewActionSwitch .dept-switch-btn').forEach(b=>b.classList.toggle('is-active',b.dataset.action===a));
 sub.className='btn px-4 '+cfg.cls;sub.innerHTML='<i class="fa '+cfg.icon+' me-1"></i>'+cfg.label}
function applyApprovalState(){let first=null;
 document.querySelectorAll('#reviewActionSwitch .dept-switch-btn').forEach(b=>{const ok=apCfg[b.dataset.action].ok(apprState);b.disabled=!ok;b.title=ok?'':'Not available for this request';if(ok&&!first)first=b});
 if(first)setApprovalAction(first.dataset.action)}
document.querySelectorAll('#reviewActionSwitch .dept-switch-btn').forEach(b=>b.addEventListener('click',()=>setApprovalAction(b.dataset.action)));

/* View / Decide modal */
document.getElementById('taskReviewModal')?.addEventListener('show.bs.modal',ev=>{
 const b=ev.relatedTarget;if(!b)return;const set=(id,v)=>{document.getElementById(id).textContent=v};
 const decide=b.dataset.mode==='decide',state=b.dataset.group||'pending';
 set('taskReviewModalLabel',decide?'Approval Decision':'Fund Request Details');
 set('reviewTaskCode',b.dataset.code||'');document.getElementById('reviewTaskCodeField').value=b.dataset.code||'';
 set('reviewTaskText',b.dataset.task||'');set('reviewStart',b.dataset.start||'');set('reviewEnd',b.dataset.end||'');set('reviewDays',(b.dataset.days||'')+' day(s)');set('reviewResource',b.dataset.resource||'');
 set('reviewTotal',b.dataset.total||'0');set('reviewAnalysedTotal',b.dataset.analysedTotal||'0');set('reviewApprovedTotal',Number(String(b.dataset.approvedTotal||'0').replace(/,/g,''))>0?b.dataset.approvedTotal:'—');
 document.getElementById('reviewDepartment').value=b.dataset.department||'';document.getElementById('reviewObjective').value=b.dataset.objective||'';document.getElementById('reviewTarget').value=b.dataset.target||'';document.getElementById('reviewActivity').value=b.dataset.activity||'';
 const st=document.getElementById('reviewStatus');st.textContent=b.dataset.status||'';st.className='task-status-pill '+(state==='forwarded'?'is-submitted':(state==='approved'?'is-analysed':'is-draft'));
 const body=document.getElementById('reviewLines');body.replaceChildren();let lines=[];try{lines=JSON.parse(b.dataset.lines||'[]')}catch(_e){}
 lines.forEach((line,i)=>{const tr=document.createElement('tr');
  [String(i+1),line.gfs_label||'—',line.description,money(line.amount),money(line.analyzed),Number(line.approved)>0?money(line.approved):'—'].forEach((v,k)=>{const td=document.createElement('td');td.textContent=v;if(k>2)td.className='text-end task-num';if(k===1)td.className='task-num';if(k===4&&Number(line.analyzed)!==Number(line.amount))td.className+=' text-warning-emphasis fw-bold';tr.appendChild(td)});body.appendChild(tr)});
 const tReq=lines.reduce((a,l)=>a+Number(l.amount),0),tAna=lines.reduce((a,l)=>a+Number(l.analyzed),0),info=document.getElementById('approvalDiffInfo');
 info.classList.toggle('d-none',Math.abs(tReq-tAna)<0.5);info.textContent='AAS PC adjusted the fund: requested Tsh '+money(tReq)+'/= → analysed Tsh '+money(tAna)+'/= ('+(tAna>tReq?'+':'')+money(tAna-tReq)+'). Approving confirms the analysed amount.';
 const hist=document.getElementById('reviewHistory');hist.replaceChildren();let h=[];try{h=JSON.parse(b.dataset.history||'[]')}catch(_e){}
 h.forEach(x=>{const d=document.createElement('div');d.className='review-timeline-item is-'+String(x.action).toLowerCase().split(' ')[0];const m=document.createElement('div');m.className='review-timeline-meta';const s=document.createElement('strong');s.textContent=x.action;m.appendChild(s);m.appendChild(document.createTextNode(' · '+x.by+' · '+x.at));const t=document.createElement('div');t.className='review-timeline-text';t.textContent=x.comment;d.appendChild(m);d.appendChild(t);hist.appendChild(d)});
 document.getElementById('reviewHistoryWrap').classList.toggle('d-none',h.length===0);
 document.getElementById('reviewDecision')?.classList.toggle('d-none',!decide);
 apprState=state;if(decide)applyApprovalState();
 document.getElementById('reviewSubmitBtn')?.classList.toggle('d-none',!decide);
 const c=document.getElementById('reviewComment');if(c){c.value='';c.classList.remove('is-invalid')}
});
document.getElementById('reviewComment')?.addEventListener('input',e=>e.target.classList.remove('is-invalid'));
['reviewSubmitBtn'].forEach(id=>document.getElementById(id)?.addEventListener('click',ev=>{const c=document.getElementById('reviewComment');if(c.value.trim()===''){ev.preventDefault();c.classList.add('is-invalid');c.focus()}}));

/* Department actions: approve / approve & forward / forward approved / return for chosen departments (or all) */
const deptChecks=()=>[...document.querySelectorAll('.dept-forward-check')];
const deptCfg={
 dept_approve:{label:'Save Approval',icon:'fa-check',cls:'btn-success',help:'The analysed fund of every pending request becomes its approved fund. Approved requests stay with RAS until they are forwarded.',n:c=>+c.dataset.pending,f:c=>+c.dataset.pendingFund},
 dept_approve_forward:{label:'Approve & forward to CA',icon:'fa-paper-plane',cls:'btn-success',help:'Pending requests are approved and forwarded to the Chief Accountant. Requests that are already approved are not included: use Forward approved to CA for them.',n:c=>+c.dataset.pending,f:c=>+c.dataset.pendingFund},
 dept_forward_ca:{label:'Forward approved to CA',icon:'fa-share',cls:'btn-success',help:'Only requests that are already approved are forwarded to the Chief Accountant.',n:c=>+c.dataset.approved,f:c=>+c.dataset.approvedFund},
 dept_return:{label:'Return to AAS PC',icon:'fa-rotate-left',cls:'btn-danger',help:'The requests go back to AAS PC for further analysis. Any approval is cleared; analysed amounts are kept.',n:c=>+c.dataset.pending+ +c.dataset.approved,f:c=>+c.dataset.pendingFund+ +c.dataset.approvedFund}};
function deptRefresh(){
 const a=document.getElementById('deptActionField').value,cfg=deptCfg[a];if(!cfg)return;let n=0,t=0,d=0;
 deptChecks().forEach(c=>{const cnt=cfg.n(c),fund=cfg.f(c),meta=c.parentElement.querySelector('.dept-forward-meta');
  meta.textContent=cnt?cnt+' request(s) · Tsh '+money(fund)+'/=':'Nothing to process';
  c.disabled=cnt===0;c.parentElement.classList.toggle('is-empty',cnt===0);if(cnt===0)c.checked=false;
  if(c.checked){d++;n+=cnt;t+=fund}});
 document.getElementById('deptForwardTotals').textContent=d+' department(s) · '+n+' request(s) · Tsh '+money(t)+'/=';
 const enabled=deptChecks().filter(c=>!c.disabled),all=document.getElementById('deptSelectAll');
 all.checked=enabled.length>0&&enabled.every(c=>c.checked);all.indeterminate=!all.checked&&enabled.some(c=>c.checked);all.disabled=enabled.length===0;
 document.getElementById('deptForwardSubmit').disabled=d===0||n===0}
function setDeptAction(a){const cfg=deptCfg[a];if(!cfg)return;
 document.getElementById('deptActionField').value=a;document.getElementById('deptActionHelp').textContent=cfg.help;
 document.querySelectorAll('.dept-switch-btn').forEach(b=>b.classList.toggle('is-active',b.dataset.action===a));
 const sub=document.getElementById('deptForwardSubmit');sub.className='btn px-4 '+cfg.cls;sub.innerHTML='<i class="fa '+cfg.icon+' me-1"></i>'+cfg.label;
 deptChecks().forEach(c=>{c.disabled=false;c.checked=true});deptRefresh()}
document.querySelectorAll('.dept-switch-btn').forEach(b=>b.addEventListener('click',()=>setDeptAction(b.dataset.action)));
document.getElementById('deptSelectAll')?.addEventListener('change',ev=>{deptChecks().forEach(c=>{if(!c.disabled)c.checked=ev.target.checked});deptRefresh()});
document.querySelector('.dept-forward-list')?.addEventListener('change',deptRefresh);
document.getElementById('deptForwardModal')?.addEventListener('show.bs.modal',()=>{document.getElementById('deptComment').value='';
 // an action with no request it can apply to is disabled (and never coloured); the first available one is selected
 const btns=[...document.querySelectorAll('#deptForwardModal .dept-switch-btn')];btns.forEach(b=>{const cfg=deptCfg[b.dataset.action],ok=!!cfg&&deptChecks().some(c=>cfg.n(c)>0);b.disabled=!ok;b.title=ok?'':'No request this action can be applied to';if(!ok)b.classList.remove('is-active')});
 const first=btns.find(b=>!b.disabled);if(first)setDeptAction(first.dataset.action)});

/* Bulk actions — only the selected requests that are eligible for the chosen action are submitted */

document.addEventListener('DOMContentLoaded',()=>{
 document.getElementById('taskSearch')?.addEventListener('input',()=>{page=1;render()});
 ['taskDeptFilter','taskStatusFilter','taskTableSize'].forEach(id=>document.getElementById(id)?.addEventListener('change',()=>{page=1;render()}));
 document.querySelectorAll('.analysis-dept-filter').forEach(b=>b.addEventListener('click',()=>{const s=document.getElementById('taskDeptFilter');s.value=b.dataset.dept;page=1;render();document.getElementById('taskRequestsTable').scrollIntoView({behavior:'smooth',block:'start'})}));
 render();
 document.querySelectorAll('.task-action-dropdown').forEach(dd=>{const btn=dd.querySelector('[data-bs-toggle="dropdown"]'),menu=dd.querySelector('.dropdown-menu');if(!btn||!menu)return;
  const place=()=>{if(!menu.classList.contains('task-floating'))return;const r=btn.getBoundingClientRect();menu.style.position='fixed';menu.style.zIndex='1090';menu.style.display='block';menu.style.margin='0';menu.style.transform='none';menu.style.inset='auto';const w=Math.max(200,menu.offsetWidth),h=menu.offsetHeight||120,left=Math.max(8,Math.min(innerWidth-w-8,r.right-w)),top=(innerHeight-r.bottom>=h+8)?r.bottom+4:Math.max(8,r.top-h-4);menu.style.left=Math.round(left)+'px';menu.style.top=Math.round(top)+'px'};
  dd.addEventListener('show.bs.dropdown',()=>{document.body.appendChild(menu);menu.classList.add('task-floating');place()});
  dd.addEventListener('shown.bs.dropdown',place);
  dd.addEventListener('hidden.bs.dropdown',()=>{menu.classList.remove('task-floating');menu.style.cssText='';dd.appendChild(menu)});
  window.addEventListener('scroll',place,true);window.addEventListener('resize',place)});
});
})();
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
