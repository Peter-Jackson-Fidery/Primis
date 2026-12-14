<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/tasks_mail.php';
require_login();

$canView    = user_can_any(['view_fund_requests_awaiting_review']);
$canReview  = user_can_any(['review_fund_requests']);
$canReturn  = user_can_any(['return_fund_requests_to_budget_officer']);
$canForward = user_can_any(['forward_reviewed_fund_request_to_aas_pc']);
if (!$canView && !$canReview && !$canReturn && !$canForward) {
    http_response_code(403); require __DIR__ . '/access-denied.php'; exit;
}
$canDecide = $canReview && ($canReturn || $canForward);

$userId = (int)(current_user_id() ?? 0);
$deptStmt = $pdo->prepare('SELECT e.department, d.name AS department_name FROM users u JOIN employees e ON e.id=u.employee_id LEFT JOIN departments d ON d.id=e.department WHERE u.id=? LIMIT 1');
$deptStmt->execute([$userId]);
$userDepartment = $deptStmt->fetch() ?: ['department'=>null,'department_name'=>''];
$departmentId = (int)($userDepartment['department'] ?? 0);
$departmentName = (string)($userDepartment['department_name'] ?? '');

function task_review_money($value): string { return number_format((float)$value, 0, '.', ','); }
function task_review_month_label(?array $month, string $fallback): string {
    if (!$month) return $fallback;
    $name = (string)($month['month_name'] ?? '');
    if ($name === '') $name = date('F', mktime(0, 0, 0, (int)$month['month'], 1));
    return $name . ', ' . (int)$month['year'];
}
/**
 * One HoS/HoU decision on one request (inside a transaction). Status moves:
 *   save             Under Review (2)       -> Reviewed . to forward (3)   [Save Review]
 *   review_forward   Under Review (2)       -> Under Analysis (4)          [Review & forward to AAS PC]
 *   forward_reviewed Reviewed . to forward (3) -> Under Analysis (4)       [Forward reviewed to AAS PC]
 *   return           Under Review (2) / Reviewed . to forward (3) -> Draft (1)   [Return to Budget Officer]
 * analyzed_fund is never touched here: it is written only by AAS PC.
 */
function task_review_process(PDO $pdo, string $code, string $mode, int $departmentId, int $userId, string $comment): void {
    $lock = $pdo->prepare('SELECT t.id, t.department, t.request_status FROM tasksmis_tasks t WHERE t.task_code=? FOR UPDATE');
    $lock->execute([$code]); $rows = $lock->fetchAll();
    if (!$rows) throw new RuntimeException('Invalid fund request: ' . $code . '.');
    $sid = (int)$rows[0]['request_status'];
    foreach ($rows as $r) {
        if ((int)$r['department'] !== $departmentId) throw new RuntimeException('Fund request ' . $code . ' does not belong to your department.');
        if ((int)$r['request_status'] !== $sid) throw new RuntimeException('Fund request ' . $code . ' has lines in different workflow stages. Contact the administrator.');
    }
    if (!in_array($sid, [TASK_ST_UNDER_REVIEW, TASK_ST_REVIEWED], true)) throw new RuntimeException('Fund request ' . $code . ' is not with HoS/HoU for review (Under Review / Reviewed . to forward).');
    $reviewed = $sid === TASK_ST_REVIEWED;
    if ($mode === 'save' && $reviewed) throw new RuntimeException('Fund request ' . $code . ' has already been reviewed. Forward it to AAS PC or return it to the Budget Officer.');
    if ($mode === 'review_forward' && $reviewed) throw new RuntimeException('Fund request ' . $code . ' has already been reviewed. Use Forward reviewed to AAS PC instead.');
    if ($mode === 'forward_reviewed' && !$reviewed) throw new RuntimeException('Fund request ' . $code . ' must be reviewed (Save Review) before it is forwarded.');
    $newStatus = ['save' => TASK_ST_REVIEWED, 'review_forward' => TASK_ST_UNDER_ANALYSIS, 'forward_reviewed' => TASK_ST_UNDER_ANALYSIS, 'return' => TASK_ST_DRAFT][$mode];
    $action = ['save' => 'Reviewed', 'review_forward' => 'Forwarded', 'forward_reviewed' => 'Forwarded', 'return' => 'Returned'][$mode];
    $pdo->prepare('UPDATE tasksmis_tasks SET request_status=? WHERE task_code=? AND department=? AND request_status=?')->execute([$newStatus, $code, $departmentId, $sid]);
    $pdo->prepare('INSERT INTO tasksmis_task_comments (task_code, commented_by, action, comment) VALUES (?,?,?,?)')->execute([$code, $userId > 0 ? $userId : null, $action, $comment]);
}

$activeFY = $pdo->query("SELECT fy.id, fy.financial_year FROM financial_years fy JOIN activity_statuses s ON s.id=fy.is_active WHERE s.status='Active' ORDER BY fy.id DESC LIMIT 1")->fetch() ?: null;
$activeFYId = (int)($activeFY['id'] ?? 0);
$activeTaskMonth = $pdo->query("SELECT tm.id, tm.month, tm.year, m.month_name FROM tasksmis_month tm JOIN activity_statuses s ON s.id=tm.is_active AND s.status='Active' LEFT JOIN months m ON m.id=tm.month ORDER BY tm.year DESC, tm.month DESC, tm.id DESC LIMIT 1")->fetch() ?: null;
$activeCashflowMonth = $pdo->query("SELECT cm.id, cm.month, cm.year, m.month_name FROM tasksmis_monthly_cashflow cm JOIN activity_statuses s ON s.id=cm.is_active AND s.status='Active' LEFT JOIN months m ON m.id=cm.month ORDER BY cm.year DESC, cm.month DESC, cm.id DESC LIMIT 1")->fetch() ?: null;
$taskMonthLabel = task_review_month_label($activeTaskMonth, 'No active Tasks Month configured');
$cashflowMonthLabel = task_review_month_label($activeCashflowMonth, 'No active Cashflow Month configured');
$monthlyCashflow = 0.0; $totalRequested = 0.0;
if ($departmentId > 0 && $activeFY && $activeCashflowMonth) {
    $al = $pdo->prepare('SELECT COALESCE(SUM(cashflow_amount),0) FROM tasksmis_cashflow WHERE department=? AND month=? AND year=? AND financial_year=?');
    $al->execute([$departmentId, (int)$activeCashflowMonth['month'], (int)$activeCashflowMonth['year'], (string)$activeFY['financial_year']]);
    $monthlyCashflow = (float)$al->fetchColumn();
}
if ($departmentId > 0 && $activeFYId > 0 && $activeTaskMonth) {
    $rq = $pdo->prepare('SELECT COALESCE(SUM(t.amount_requested),0) FROM tasksmis_tasks t WHERE t.department=? AND t.month=? AND t.year=? AND t.financial_year=? AND t.request_status>=2');   // reached HoS/HoU or later
    $rq->execute([$departmentId, (int)$activeTaskMonth['month'], (int)$activeTaskMonth['year'], $activeFYId]);
    $totalRequested = (float)$rq->fetchColumn();
}
$availableBalance = $monthlyCashflow - $totalRequested;   // actual remaining cash flow (can be negative)
// Short department name for the heading (departments.abbreviation, otherwise initials of the name)
$deptShort = '';
try { $sn = $pdo->prepare('SELECT abbreviation FROM departments WHERE id=?'); $sn->execute([$departmentId]); $deptShort = trim((string)$sn->fetchColumn()); } catch (Throwable $e) { /* column not migrated yet */ }
if ($deptShort === '') { foreach (preg_split('/\s+/', $departmentName) ?: [] as $w) { if ($w !== '' && !in_array(strtolower($w), ['and','of','the','for','&'], true)) $deptShort .= mb_strtoupper(mb_substr($w, 0, 1)); } }
if ($deptShort === '') $deptShort = 'Department';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $modeMap = ['save_review' => 'save', 'review_forward_request' => 'review_forward', 'forward_request' => 'review_forward', 'forward_reviewed_request' => 'forward_reviewed', 'return_request' => 'return',
                'bulk_save_review' => 'save', 'bulk_review_forward' => 'review_forward', 'bulk_forward_reviewed' => 'forward_reviewed', 'bulk_return_request' => 'return'];
    try {
        if (!isset($modeMap[$action])) throw new RuntimeException('Unsupported action.');
        $mode = $modeMap[$action];
        if (in_array($mode, ['save', 'review_forward'], true) && !$canReview) throw new RuntimeException('You do not have permission to review fund requests.');
        if (in_array($mode, ['review_forward', 'forward_reviewed'], true) && !$canForward) throw new RuntimeException('You do not have permission to forward fund requests to AAS PC.');
        if ($mode === 'return' && !$canReturn) throw new RuntimeException('You do not have permission to return fund requests to the Budget Officer.');
        if ($departmentId < 1) throw new RuntimeException('Your account is not linked to a department.');
        $comment = trim((string)($_POST['comment'] ?? ''));
        if ($comment === '') throw new RuntimeException('A comment is required.');
        if (mb_strlen($comment) > 1000) throw new RuntimeException('The comment cannot exceed 1,000 characters.');
        $isBulk = str_starts_with($action, 'bulk_');
        $codes = $isBulk ? array_values(array_unique(array_filter(array_map('trim', (array)($_POST['task_codes'] ?? [])), 'strlen'))) : [trim((string)($_POST['task_code'] ?? ''))];
        if (!$codes || $codes[0] === '') throw new RuntimeException('Select at least one fund request.');
        if (count($codes) > 300) throw new RuntimeException('Select at most 300 fund requests at a time.');
        sort($codes);
        $pdo->beginTransaction();
        foreach ($codes as $code) task_review_process($pdo, $code, $mode, $departmentId, $userId, $comment);
        $pdo->commit();
        // e-mail whoever acts next (forwarded -> AAS PC, returned -> Budget Officer); "save review" e-mails no one
        if ($mode !== 'save') tm_notify($pdo, 'request', $mode === 'return' ? 'returned' : 'forwarded', $mode === 'return' ? TASK_ST_DRAFT : TASK_ST_UNDER_ANALYSIS, $codes, $userId, $comment);
        $done = ['save' => 'saved as reviewed', 'review_forward' => 'reviewed and forwarded to AAS PC', 'forward_reviewed' => 'forwarded to AAS PC', 'return' => 'returned to the Budget Officer'][$mode];
        flash('success', count($codes) === 1 ? 'Fund request ' . $codes[0] . ' was ' . $done . '.' : count($codes) . ' fund requests were ' . $done . '.');
        redirect('task-review.php');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'The review action could not be completed. Please try again.';
    }
}

/* ---- Submitted requests of the user's department, grouped by task code ---- */
$requests = [];
if ($departmentId > 0 && $activeFYId > 0 && $activeTaskMonth) {
    $q = $pdo->prepare("SELECT t.*, rs.status AS request_status_label, rt.recource_type, b.gfs_code, b.description AS gfs_description, b.balance AS gfs_balance, o.objective_code, o.objective_name, tg.target_code, tg.target_name, a.activity_code, a.activity_name FROM tasksmis_tasks t JOIN tasksmis_request_statuses rs ON rs.id=t.request_status JOIN tasksmis_resources_types rt ON rt.id=t.resource_type LEFT JOIN tasksmis_budgets b ON b.id=t.budget_id LEFT JOIN tasksmis_objectives o ON o.id=COALESCE(t.objective_id,b.objective_id) LEFT JOIN tasksmis_targets tg ON tg.id=COALESCE(t.target_id,b.target_id) LEFT JOIN tasksmis_activities a ON a.id=COALESCE(t.activity_id,b.activity_id) WHERE t.department=? AND t.month=? AND t.year=? AND t.financial_year=? AND t.request_status<>1 ORDER BY t.created_at DESC,t.task_code,t.id");
    $q->execute([$departmentId, (int)$activeTaskMonth['month'], (int)$activeTaskMonth['year'], $activeFYId]);
    foreach ($q->fetchAll() as $r) {
        $code = (string)$r['task_code'];
        if (!isset($requests[$code])) {
            $requests[$code] = ['task_code'=>$code,'task'=>$r['task'],'weekstart'=>$r['weekstart'],'weekend'=>$r['weekend'],'status'=>$r['request_status_label'],'sid'=>(int)$r['request_status'],'resource_type'=>$r['recource_type'],
                'objective_label'=>trim((string)($r['objective_code'] ?? '') . ' - ' . (string)($r['objective_name'] ?? '—'), ' -'),
                'target_label'=>trim((string)($r['target_code'] ?? '') . ' - ' . (string)($r['target_name'] ?? '—'), ' -'),
                'activity_label'=>trim((string)($r['activity_code'] ?? '') . ' - ' . (string)($r['activity_name'] ?? '—'), ' -'),
                'lines'=>[],'history'=>[],'total'=>0.0,'days'=>0];
        }
        $requests[$code]['lines'][] = ['description'=>$r['gfs_description'] ?: 'No financial GFS line','gfs_label'=>($r['gfs_code'] ?? '') === '' ? '—' : trim((string)($r['activity_code'] ?? '') . ' - ' . $r['gfs_code'], ' -'),'amount'=>(float)$r['amount_requested'],'balance'=>(float)($r['balance_before'] ?? $r['gfs_balance'] ?? 0)];
        $requests[$code]['total'] += (float)$r['amount_requested'];
        $requests[$code]['days'] = (int)(new DateTimeImmutable((string)$r['weekstart']))->diff(new DateTimeImmutable((string)$r['weekend']))->format('%a') + 1;
    }
    if ($requests) {
        try {
            $marks = implode(',', array_fill(0, count($requests), '?'));
            $cq = $pdo->prepare("SELECT c.task_code, c.action, c.comment, c.created_at, TRIM(CONCAT(COALESCE(e.firstname,''),' ',COALESCE(e.surname,''))) AS by_name FROM tasksmis_task_comments c LEFT JOIN users u ON u.id=c.commented_by LEFT JOIN employees e ON e.id=u.employee_id WHERE c.task_code IN ($marks) ORDER BY c.id ASC");
            $cq->execute(array_keys($requests));
            foreach ($cq->fetchAll() as $c) { if (isset($requests[$c['task_code']])) $requests[$c['task_code']]['history'][] = ['action'=>$c['action'],'comment'=>$c['comment'],'by'=>$c['by_name'] ?: '—','at'=>substr((string)$c['created_at'], 0, 16)]; }
        } catch (Throwable $e) { /* comments table not migrated yet */ }
    }
    // requests awaiting review first
    uasort($requests, static fn($a, $b) => (in_array($a['sid'], [TASK_ST_UNDER_REVIEW, TASK_ST_REVIEWED], true) ? 0 : 1) <=> (in_array($b['sid'], [TASK_ST_UNDER_REVIEW, TASK_ST_REVIEWED], true) ? 0 : 1));
}
$awaitingCount = 0; $awaitingTotal = 0.0; $processedCount = 0;
$forwardedTotal = 0.0; $savedTotal = 0.0;
foreach ($requests as $code => $r) {
    // every request is counted in exactly ONE bucket, taken from its workflow status (no double counting)
    $requests[$code]['reviewed'] = $r['sid'] === TASK_ST_REVIEWED;
    if ($r['sid'] === TASK_ST_UNDER_REVIEW) { $awaitingCount++; $awaitingTotal += $r['total']; }                 // awaiting review
    elseif ($r['sid'] === TASK_ST_REVIEWED) { $awaitingCount++; $savedTotal += $r['total']; }                     // reviewed, to forward
    elseif ($r['sid'] >= TASK_ST_UNDER_ANALYSIS) { $processedCount++; $forwardedTotal += $r['total']; }           // forwarded to AAS PC (or later)
}
// reviewed = forwarded to AAS PC + returned to the Budget Officer (still a draft)
$returnedTotal = 0.0;
if ($departmentId > 0 && $activeFYId > 0 && $activeTaskMonth) {
    try {
        $rt = $pdo->prepare("SELECT COALESCE(SUM(t.amount_requested),0) FROM tasksmis_tasks t WHERE t.department=? AND t.month=? AND t.year=? AND t.financial_year=? AND t.request_status=1 AND EXISTS (SELECT 1 FROM tasksmis_task_comments c WHERE c.task_code=t.task_code AND c.action='Returned')");
        $rt->execute([$departmentId, (int)$activeTaskMonth['month'], (int)$activeTaskMonth['year'], $activeFYId]);
        $returnedTotal = (float)$rt->fetchColumn();
    } catch (Throwable $e) { /* comments table not migrated yet */ }
}
$reviewedTotal = $forwardedTotal + $returnedTotal + $savedTotal;
$stAwaiting = fund_card_state($reviewedTotal, $reviewedTotal + $awaitingTotal, ['none' => 'Nothing to review', 'danger' => 'Awaiting your review', 'warning' => 'Partly reviewed', 'success' => 'All reviewed']);
$stReviewed = fund_card_state($reviewedTotal, $reviewedTotal + $awaitingTotal, ['none' => 'Nothing reviewed', 'danger' => 'Nothing reviewed yet', 'warning' => 'Partly reviewed', 'success' => 'All reviewed']);
$stForwarded = fund_card_state($forwardedTotal, $reviewedTotal, ['none' => 'Nothing to forward', 'danger' => 'Not forwarded yet', 'warning' => 'Partly forwarded', 'success' => 'All forwarded']);

$title = 'Task Requests — Review';
require_once __DIR__ . '/../includes/header.php';
$th = '<th>S/No.</th><th>Task</th><th>Start date</th><th>End date</th><th>No of days</th><th>GFS code description</th><th class="text-end">Fund requested</th><th class="text-end">Balance</th><th class="text-center">Action</th>';
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame task-requests-frame task-creation-page task-review-page">
        <?php foreach (flashes() as $flash): ?><div class="alert alert-<?= e((string)$flash['type']) ?> alert-dismissible fade show" role="alert"><?= e((string)$flash['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endforeach; ?>
    <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endforeach; ?>
    <?php if (!$activeFY): ?><div class="alert alert-warning">No active financial year is configured.</div><?php endif; ?>
    <?php if (!$activeTaskMonth): ?><div class="alert alert-warning">No active Tasks Month is configured. Configure the active month and year under Task Management → Configurations → Tasks Month.</div><?php endif; ?>
    <?php if ($departmentId < 1): ?><div class="alert alert-warning">Your account is not linked to a department. Contact the system administrator.</div><?php endif; ?>

    <?php if ($canDecide): ?><div class="d-flex justify-content-end mb-3"><button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#deptForwardModal"<?= $awaitingCount ? '' : ' disabled' ?>><i class="fa fa-tasks me-1"></i>Bulk Action</button></div><?php endif; ?>
    <div class="task-request-summary alert mb-3 text-center" role="status">
        <div class="task-summary-title"><i class="fa fa-check-square-o me-2" aria-hidden="true"></i>Review Summary · <?= e($taskMonthLabel) ?></div>
        <div class="task-summary-grid">
            <div class="task-summary-item"><span class="task-summary-label">Total Fund Requested · <?= e($taskMonthLabel) ?></span><strong>Tsh <?= task_review_money($totalRequested) ?>/=</strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Monthly OC Cashflow · <?= e($cashflowMonthLabel) ?></span><strong>Tsh <?= task_review_money($monthlyCashflow) ?>/=</strong></div>
            <div class="task-summary-item <?= $availableBalance < 0 ? 'fund-danger' : '' ?>"><span class="task-summary-label">Available OC Cashflow Balance</span><strong>Tsh <?= task_review_money($availableBalance) ?>/=</strong></div>
            <div class="task-summary-item <?= $stAwaiting['class'] ?>"><span class="task-summary-label">Total fund awaiting review</span><strong>Tsh <?= task_review_money($awaitingTotal) ?>/=</strong></div>
            <div class="task-summary-item <?= $stReviewed['class'] ?>"><span class="task-summary-label">Total fund reviewed</span><strong>Tsh <?= task_review_money($reviewedTotal) ?>/=</strong></div>
            <div class="task-summary-item <?= $stForwarded['class'] ?>"><span class="task-summary-label">Total fund forwarded to AAS PC</span><strong>Tsh <?= task_review_money($forwardedTotal) ?>/=</strong></div>
        </div>
    </div>

    <div class="dt-toolbar d-flex justify-content-between align-items-center gap-3 flex-wrap mb-2"><div class="dt-buttons"><button type="button" class="dt-btn" onclick="primisTaskExport('copy')">Copy</button><button type="button" class="dt-btn" onclick="primisTaskExport('csv')">CSV</button><button type="button" class="dt-btn" onclick="primisTaskExport('excel')">Excel</button><button type="button" class="dt-btn" onclick="primisTaskExport('pdf')">PDF</button><button type="button" class="dt-btn" onclick="primisTaskExport('print')">Print</button></div></div>
    <div class="row g-2 mb-3"><div class="col-md-8"><input class="form-control" id="taskSearch" placeholder="Search"></div><div class="col-md-4"><select class="form-select" id="taskStatusFilter" aria-label="Filter by status"><option value="awaiting" selected>Awaiting review</option><option value="processed">Already processed</option><option value="all">All submitted requests</option></select></div></div>
    <div class="table-responsive user-table-responsive task-table-scroll">
        <table class="table align-middle table-hover task-grouped-table" id="taskRequestsTable">
            <colgroup><col class="tg-sn"><col class="tg-task"><col class="tg-date"><col class="tg-date"><col class="tg-days"><col class="tg-desc"><col class="tg-amt"><col class="tg-amt"><col class="tg-action"></colgroup>
            <thead><tr><?= $th ?></tr></thead>
            <tbody>
            <?php foreach ($requests as $request): $awaiting = in_array($request['sid'], [TASK_ST_UNDER_REVIEW, TASK_ST_REVIEWED], true); $json = e(json_encode($request['lines'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)); $hist = e(json_encode($request['history'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
                $attrs = 'data-bs-toggle="modal" data-bs-target="#taskReviewModal" data-task="' . e($request['task']) . '" data-code="' . e($request['task_code']) . '" data-start="' . e($request['weekstart']) . '" data-end="' . e($request['weekend']) . '" data-days="' . (int)$request['days'] . '" data-status="' . e($request['status']) . '" data-group="' . ($awaiting ? (!empty($request['reviewed']) ? 'reviewed' : 'pending') : 'forwarded') . '" data-resource="' . e($request['resource_type']) . '" data-objective="' . e($request['objective_label']) . '" data-target="' . e($request['target_label']) . '" data-activity="' . e($request['activity_label']) . '" data-total="' . task_review_money($request['total']) . '" data-lines="' . $json . '" data-history="' . $hist . '"'; ?>
                <tr class="task-request-row" data-code="<?= e($request['task_code']) ?>" data-status="<?= e($request['status']) ?>" data-group="<?= $awaiting ? 'awaiting' : 'processed' ?>" data-search="<?= e(strtolower($request['task_code'].' '.$request['task'].' '.$request['status'].' '.$request['resource_type'].' '.$request['objective_label'].' '.$request['target_label'].' '.$request['activity_label'].' '.implode(' ', array_column($request['lines'],'description')))) ?>">
                    <td class="task-serial"></td>
                    <td class="task-info-cell"><div class="fw-semibold task-name"><?= e($request['task']) ?></div><div class="small text-muted task-code-line"><?= e($request['task_code']) ?></div><div class="mt-1"><?php $rv = !empty($request['reviewed']); ?><span class="task-status-pill <?= $awaiting ? ($rv ? 'is-analysed' : 'is-draft') : 'is-submitted' ?>"><?= e($request['status']) ?></span></div></td>
                    <td class="task-start"><?= e($request['weekstart']) ?></td><td class="task-end"><?= e($request['weekend']) ?></td><td class="task-days"><?= (int)$request['days'] ?></td>
                    <td colspan="3" class="task-stack-cell"><div class="task-stack"><?php foreach ($request['lines'] as $line): ?><div class="task-stack-line" data-desc="<?= e($line['description']) ?>" data-amount="<?= task_review_money($line['amount']) ?>" data-balance="<?= task_review_money($line['balance']) ?>"><div class="task-line-desc"><?= e($line['description']) ?></div><div class="task-line-amt"><?= task_review_money($line['amount']) ?></div><div class="task-line-amt"><?= task_review_money($line['balance']) ?></div></div><?php endforeach; ?><div class="task-stack-line task-total-line"><div class="task-line-desc text-end">Total</div><div class="task-line-amt"><?= task_review_money($request['total']) ?></div><div class="task-line-amt"><?= task_review_money(array_sum(array_column($request['lines'],'balance'))) ?></div></div></div></td>
                    <td class="task-action-cell">
                        <div class="dropdown task-action-dropdown">
                            <button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for <?= e($request['task_code']) ?>"><i class="fa fa-ellipsis-v"></i></button>
                            <ul class="dropdown-menu dropdown-menu-end task-action-menu">
                                <li class="task-menu-head"><?= e($request['task_code']) ?></li>
                                <li><button class="dropdown-item task-act-view" type="button" data-mode="view" <?= $attrs ?>><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</button></li>
                                <?php if ($awaiting && $canDecide): ?><li><button class="dropdown-item task-act-review" type="button" data-mode="review" <?= $attrs ?>><span class="task-act-icon"><i class="fa fa-check-square-o"></i></span>Review</button></li><?php endif; ?>
                            </ul>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <tr class="task-no-data" <?= $requests ? 'hidden' : '' ?>><td colspan="9" class="primis-empty-state text-center py-5">No data available in table</td></tr>
            </tbody>
            <tfoot><tr><?= $th ?></tr></tfoot>
        </table>
    </div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><small class="text-muted" id="taskTableInfo"></small><div class="btn-group" id="taskTablePages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="taskTableSize"><option>10</option><option>25</option><option>50</option><option>100</option></select> entries</label></div>
</div></div>

<div class="modal fade" id="taskReviewModal" tabindex="-1" aria-labelledby="taskReviewModalLabel" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable task-request-modal-dialog"><div class="modal-content task-view-content"><form method="post" id="taskReviewForm"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="task_code" id="reviewTaskCodeField">
<div class="modal-header task-view-header"><div class="task-view-heading"><span class="task-view-icon"><i class="fa fa-check-square-o"></i></span><div><h2 class="modal-title fs-5 mb-1" id="taskReviewModalLabel">Fund Request Details</h2><div class="task-view-code" id="reviewTaskCode"></div></div></div><div class="d-flex align-items-center gap-2"><span class="task-status-pill" id="reviewStatus"></span><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div></div>
<div class="modal-body">
<div class="task-view-task"><div class="task-view-label">Task</div><div id="reviewTaskText"></div></div>
<div class="task-view-grid">
<div class="task-view-card"><i class="fa fa-calendar-o"></i><div><span>Start date</span><strong id="reviewStart"></strong></div></div>
<div class="task-view-card"><i class="fa fa-calendar-check-o"></i><div><span>End date</span><strong id="reviewEnd"></strong></div></div>
<div class="task-view-card"><i class="fa fa-hourglass-half"></i><div><span>Duration</span><strong id="reviewDays"></strong></div></div>
<div class="task-view-card"><i class="fa fa-cubes"></i><div><span>Resources</span><strong id="reviewResource"></strong></div></div>
</div>
<div class="task-view-label mt-3 mb-2">Planning reference</div>
<div class="task-view-ref"><label class="task-view-ref-label" for="reviewObjective">Objective</label><input type="text" class="form-control" id="reviewObjective" readonly></div>
<div class="task-view-ref"><label class="task-view-ref-label" for="reviewTarget">Target</label><input type="text" class="form-control" id="reviewTarget" readonly></div>
<div class="task-view-ref"><label class="task-view-ref-label" for="reviewActivity">Activity</label><input type="text" class="form-control" id="reviewActivity" readonly></div>
<div class="task-view-label mt-3 mb-2">GFS Code descriptions</div>
<div class="table-responsive task-view-table-wrap"><table class="table align-middle mb-0 task-view-table"><thead><tr><th style="width:44px">#</th><th>GFS Code</th><th>GFS Code description</th><th class="text-end">Fund requested</th><th class="text-end">Balance</th></tr></thead><tbody id="reviewLines"></tbody><tfoot><tr><th colspan="3" class="text-end">Total</th><th class="text-end" id="reviewTotal"></th><th></th></tr></tfoot></table></div>
<div class="small text-muted mt-2">Balance is the GFS budget balance before this fund was requested.</div>
<div id="reviewHistoryWrap" class="mt-3 d-none"><div class="task-view-label mb-2">Comments &amp; history</div><div class="review-timeline" id="reviewHistory"></div></div>
<?php if ($canDecide): ?>
<div id="reviewDecision" class="review-decision d-none"><div class="review-decision-title"><i class="fa fa-gavel me-2"></i>Your review decision</div>
<div class="dept-action-switch dept-action-switch-4" id="reviewActionSwitch" role="group" aria-label="Choose the action">
<?php if ($canReview): ?><button type="button" class="dept-switch-btn approve" data-action="save_review"><i class="fa fa-save me-1"></i>Save review</button><?php endif; ?>
<?php if ($canReview && $canForward): ?><button type="button" class="dept-switch-btn forward" data-action="review_forward_request"><i class="fa fa-paper-plane me-1"></i>Review &amp; forward to AAS PC</button><?php endif; ?>
<?php if ($canForward): ?><button type="button" class="dept-switch-btn forward" data-action="forward_reviewed_request"><i class="fa fa-share me-1"></i>Forward reviewed to AAS PC</button><?php endif; ?>
<?php if ($canReturn): ?><button type="button" class="dept-switch-btn return" data-action="return_request"><i class="fa fa-rotate-left me-1"></i>Return to Budget officer</button><?php endif; ?>
</div>
<input type="hidden" name="action" id="reviewActionField" value="">
<p class="small text-muted mb-2" id="reviewActionHelp"></p>
<label for="reviewComment" class="form-label fw-semibold">Review comment <span class="text-danger">*</span></label><textarea class="form-control" id="reviewComment" name="comment" rows="3" maxlength="1000" placeholder="Write your review comment..."></textarea><div class="invalid-feedback">A review comment is required.</div></div>
<?php endif; ?>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Close</button>
<?php if ($canDecide): ?><button type="submit" class="btn btn-primary px-4 d-none" id="reviewSubmitBtn">Confirm</button><?php endif; ?></div>
</form></div></div></div>

<?php if ($canDecide): ?>
<div class="modal fade" id="deptForwardModal" tabindex="-1" aria-labelledby="deptForwardTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content task-confirm-content"><form method="post" id="deptForwardForm"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" id="deptActionField" value=""><div id="deptCodes"></div>
<div class="modal-header border-0 pb-0"><div><h2 class="h5 mb-1" id="deptForwardTitle"><i class="fa fa-tasks me-2 text-primary"></i>Bulk Actions</h2><div class="small text-muted">Choose the action, tick the tasks it applies to, then confirm. Applies to tasks that are Under Review in <?= e($taskMonthLabel) ?>.</div></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
<div class="dept-action-switch dept-action-switch-4" role="group" aria-label="Choose the action">
<?php if ($canReview): ?><button type="button" class="dept-switch-btn approve" data-action="bulk_save_review"><i class="fa fa-save me-1"></i>Save review</button><?php endif; ?>
<?php if ($canReview && $canForward): ?><button type="button" class="dept-switch-btn forward" data-action="bulk_review_forward"><i class="fa fa-paper-plane me-1"></i>Review &amp; forward to AAS PC</button><?php endif; ?>
<?php if ($canForward): ?><button type="button" class="dept-switch-btn forward" data-action="bulk_forward_reviewed"><i class="fa fa-share me-1"></i>Forward reviewed to AAS PC</button><?php endif; ?>
<?php if ($canReturn): ?><button type="button" class="dept-switch-btn return" data-action="bulk_return_request"><i class="fa fa-rotate-left me-1"></i>Return to Budget officer</button><?php endif; ?>
</div>
<p class="small text-muted mb-2" id="deptActionHelp"></p>
<div class="row g-2 align-items-center mb-2"><div class="col-sm-7"><input type="text" class="form-control form-control-sm" id="bulkSearch" placeholder="Search"></div><div class="col-sm-5 text-sm-end small text-muted" id="deptForwardTotals"></div></div>
<div class="bulk-task-scroll"><table class="table table-sm align-middle mb-0 bulk-task-table"><thead><tr><th style="width:44px" class="text-center"><input type="checkbox" class="form-check-input" id="deptSelectAll" checked aria-label="Select all tasks"></th><th>Task</th><th class="text-end">Requested fund</th><th class="text-end">Reviewed fund</th></tr></thead><tbody>
<?php foreach ($requests as $request): if (!in_array($request['sid'], [TASK_ST_UNDER_REVIEW, TASK_ST_REVIEWED], true)) continue; $rv = !empty($request['reviewed']); ?>
<tr class="bulk-task-row" data-group="<?= $rv ? 'reviewed' : 'pending' ?>" data-requested="<?= (float)$request['total'] ?>" data-reviewed="<?= $rv ? (float)$request['total'] : 0 ?>" data-search="<?= e(strtolower($request['task_code'].' '.$request['task'])) ?>"><td class="text-center"><input type="checkbox" class="form-check-input bulk-check" value="<?= e($request['task_code']) ?>" checked></td><td><div class="fw-semibold bulk-task-name"><?= e($request['task']) ?></div><div class="small text-muted"><?= e($request['task_code']) ?> · <span class="task-status-pill <?= $rv ? 'is-analysed' : 'is-draft' ?>"><?= $rv ? 'Reviewed' : 'Under review' ?></span></div></td><td class="text-end task-num"><?= task_review_money($request['total']) ?></td><td class="text-end task-num"><?= $rv ? task_review_money($request['total']) : '—' ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<label for="deptComment" class="form-label fw-semibold mt-3">Comment <span class="text-danger">*</span></label><textarea class="form-control" id="deptComment" name="comment" rows="3" maxlength="1000" placeholder="Comment (applies to every selected task)" required></textarea></div>
<div class="modal-footer"><button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary px-4" id="deptForwardSubmit">Confirm</button></div></form></div></div></div>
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

.task-review-page #taskRequestsTable .task-code-line{font-variant-numeric:tabular-nums}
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

.dept-action-switch-3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr))}
.dept-switch-btn.is-active.approve{background:#1d63c4;color:#fff}
@media(max-width:575.98px){.dept-action-switch-3{grid-template-columns:1fr}}
#deptForwardModal .modal-dialog{max-width:min(860px,calc(100vw - 1rem))}
.bulk-task-scroll{max-height:min(40vh,340px);overflow:auto!important;border:1px solid #e0e8f2;border-radius:12px;scrollbar-width:thin}
.bulk-task-table thead th{position:sticky;top:0;background:#eef3fa;z-index:1;font-size:.72rem;letter-spacing:.04em;text-transform:uppercase;color:#41546f}
.bulk-task-table .task-num{font-variant-numeric:tabular-nums;white-space:nowrap}
.dept-switch-btn:disabled{opacity:.4;cursor:not-allowed;background:transparent!important;color:#8a97ab!important}
</style>
<script>
(function(){
let page=1;
const money=n=>Number(n).toLocaleString('en-US',{maximumFractionDigits:0});
const esc=t=>String(t).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#39;');
const rowsAll=()=>{const t=document.getElementById('taskRequestsTable');return t?[...t.tBodies[0].querySelectorAll('tr.task-request-row')]:[]};
const filtered=()=>{const q=(document.getElementById('taskSearch')?.value||'').toLowerCase().trim(),g=document.getElementById('taskStatusFilter')?.value||'all';return rowsAll().filter(r=>(g==='all'||r.dataset.group===g)&&(!q||(r.dataset.search+' '+r.textContent.toLowerCase()).includes(q)))};
// header/footer click-to-sort (app.js) reorders the rows: show the first page in the new order
document.getElementById('taskRequestsTable')?.addEventListener('primis:table-sorted',()=>{page=1;render()});
function render(){
 const t=document.getElementById('taskRequestsTable');if(!t)return;
 const size=Number(document.getElementById('taskTableSize')?.value)||10,all=rowsAll(),f=filtered(),pages=Math.max(1,Math.ceil(f.length/size));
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
 const data=[['S/No.','Task code','Task','Status','Start date','End date','No of days','GFS code description','Fund requested','Balance (before request)']];
 filtered().forEach((r,i)=>{
  const code=r.dataset.code||'',name=r.querySelector('.task-name').textContent.trim(),status=r.dataset.status||'',s=r.querySelector('.task-start').textContent.trim(),e=r.querySelector('.task-end').textContent.trim(),d=r.querySelector('.task-days').textContent.trim();
  r.querySelectorAll('.task-stack-line[data-desc]').forEach((l,j)=>data.push([j===0?String(i+1):'',j===0?code:'',j===0?name:'',j===0?status:'',j===0?s:'',j===0?e:'',j===0?d:'',l.dataset.desc,l.dataset.amount,l.dataset.balance]));
 });
 if(kind==='copy'){navigator.clipboard?.writeText(data.map(r=>r.join('\t')).join('\n'));return}
 if(kind==='print'||kind==='pdf'){const w=window.open('','_blank');if(!w)return;w.document.write('<!doctype html><html><head><title>Fund Requests Review</title><style>body{font:12px Arial;padding:20px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:6px;text-align:left}th{background:#f1f4f8}</style></head><body><h2>Fund Requests Review</h2><table>'+data.map((r,i)=>'<tr>'+r.map(c=>i===0?'<th>'+esc(c)+'</th>':'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>');w.document.close();w.focus();setTimeout(()=>w.print(),300);return}
 const csv=data.map(r=>r.map(c=>'"'+c.replaceAll('"','""')+'"').join(',')).join('\n');
 const html='<html><head><meta charset="UTF-8"></head><body><table>'+data.map(r=>'<tr>'+r.map(c=>'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>';
 const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([kind==='excel'?html:'\ufeff'+csv],{type:kind==='excel'?'application/vnd.ms-excel':'text/csv;charset=utf-8'}));a.download=kind==='excel'?'fund-requests-review.xls':'fund-requests-review.csv';a.click();URL.revokeObjectURL(a.href);
};

/* Four decision buttons on top (same arrangement as the RAS and AAS PC modals); buttons that do not fit the request's state are disabled */
let reviewState='pending';
const reviewCfg={
 save_review:{label:'Save review',icon:'fa-save',cls:'btn-primary',help:'Record your review comment. The request moves to Reviewed . to forward so you can forward it to AAS PC later.',ok:s=>s==='pending'},
 review_forward_request:{label:'Review & forward to AAS PC',icon:'fa-paper-plane',cls:'btn-success',help:'Review the request and forward it to AAS PC with its requested amounts pre-filled.',ok:s=>s==='pending'},
 forward_reviewed_request:{label:'Forward reviewed to AAS PC',icon:'fa-share',cls:'btn-success',help:'This request has already been reviewed. Forward it to AAS PC.',ok:s=>s==='reviewed'},
 return_request:{label:'Return to Budget officer',icon:'fa-rotate-left',cls:'btn-danger',help:'The request goes back to the Budget Officer as a Draft for correction.',ok:()=>true}};
function setReviewAction(a){const cfg=reviewCfg[a],f=document.getElementById('reviewActionField'),sub=document.getElementById('reviewSubmitBtn');if(!cfg||!f||!sub)return;
 f.value=a;document.getElementById('reviewActionHelp').textContent=cfg.help;
 document.querySelectorAll('#reviewActionSwitch .dept-switch-btn').forEach(b=>b.classList.toggle('is-active',b.dataset.action===a));
 sub.className='btn px-4 '+cfg.cls;sub.innerHTML='<i class="fa '+cfg.icon+' me-1"></i>'+cfg.label}
function applyReviewState(){let first=null;
 document.querySelectorAll('#reviewActionSwitch .dept-switch-btn').forEach(b=>{const ok=reviewCfg[b.dataset.action].ok(reviewState);b.disabled=!ok;b.title=ok?'':'Not available for this request';if(ok&&!first)first=b});
 if(first)setReviewAction(first.dataset.action)}
document.querySelectorAll('#reviewActionSwitch .dept-switch-btn').forEach(b=>b.addEventListener('click',()=>setReviewAction(b.dataset.action)));

/* View / Review modal */
document.getElementById('taskReviewModal')?.addEventListener('show.bs.modal',ev=>{
 const b=ev.relatedTarget;if(!b)return;const set=(id,v)=>{document.getElementById(id).textContent=v};
 const review=b.dataset.mode==='review';
 set('taskReviewModalLabel',review?'Review Fund Request':'Fund Request Details');
 set('reviewTaskCode',b.dataset.code||'');document.getElementById('reviewTaskCodeField').value=b.dataset.code||'';
 set('reviewTaskText',b.dataset.task||'');set('reviewStart',b.dataset.start||'');set('reviewEnd',b.dataset.end||'');set('reviewDays',(b.dataset.days||'')+' day(s)');set('reviewResource',b.dataset.resource||'');set('reviewTotal',b.dataset.total||'0');
 document.getElementById('reviewObjective').value=b.dataset.objective||'';document.getElementById('reviewTarget').value=b.dataset.target||'';document.getElementById('reviewActivity').value=b.dataset.activity||'';
 const st=document.getElementById('reviewStatus');st.textContent=b.dataset.status||'';st.className='task-status-pill '+(b.dataset.group==='pending'?'is-draft':(b.dataset.group==='reviewed'?'is-analysed':'is-submitted'));
 const body=document.getElementById('reviewLines');body.replaceChildren();let lines=[];try{lines=JSON.parse(b.dataset.lines||'[]')}catch(_e){}
 lines.forEach((line,i)=>{const tr=document.createElement('tr');[String(i+1),line.gfs_label||'—',line.description,Number(line.amount).toLocaleString('en-US'),Number(line.balance).toLocaleString('en-US')].forEach((v,k)=>{const td=document.createElement('td');td.textContent=v;if(k>2)td.className='text-end task-num';if(k===1)td.className='task-num';tr.appendChild(td)});body.appendChild(tr)});
 const hist=document.getElementById('reviewHistory');hist.replaceChildren();let h=[];try{h=JSON.parse(b.dataset.history||'[]')}catch(_e){}
 h.forEach(x=>{const d=document.createElement('div');d.className='review-timeline-item is-'+String(x.action).toLowerCase().split(' ')[0];const m=document.createElement('div');m.className='review-timeline-meta';const s=document.createElement('strong');s.textContent=x.action;m.appendChild(s);m.appendChild(document.createTextNode(' · '+x.by+' · '+x.at));const t=document.createElement('div');t.className='review-timeline-text';t.textContent=x.comment;d.appendChild(m);d.appendChild(t);hist.appendChild(d)});
 document.getElementById('reviewHistoryWrap').classList.toggle('d-none',h.length===0);
 document.getElementById('reviewDecision')?.classList.toggle('d-none',!review);
 document.getElementById('reviewSubmitBtn')?.classList.toggle('d-none',!review);if(review){reviewState=b.dataset.group||'pending';applyReviewState()}
 const c=document.getElementById('reviewComment');if(c){c.value='';c.classList.remove('is-invalid')}
});
document.getElementById('reviewComment')?.addEventListener('input',e=>e.target.classList.remove('is-invalid'));
['reviewSubmitBtn'].forEach(id=>document.getElementById(id)?.addEventListener('click',ev=>{const c=document.getElementById('reviewComment');if(c.value.trim()===''){ev.preventDefault();c.classList.add('is-invalid');c.focus()}}));

/* Bulk Action modal: choose one of the four actions, pick the tasks it applies to, confirm */
const bulkCfg={
 bulk_save_review:{label:'Save review',icon:'fa-save',cls:'btn-success',help:'A review comment is recorded for every ticked task that has not been reviewed yet. They move to Reviewed . to forward.',ok:['pending']},
 bulk_review_forward:{label:'Review & forward to AAS PC',icon:'fa-paper-plane',cls:'btn-success',help:'Every ticked task is reviewed and forwarded to AAS PC with its requested amounts pre-filled. Tasks that have already been reviewed cannot be ticked.',ok:['pending']},
 bulk_forward_reviewed:{label:'Forward reviewed to AAS PC',icon:'fa-share',cls:'btn-success',help:'Only tasks that have already been reviewed can be ticked. They are forwarded to AAS PC.',ok:['reviewed']},
 bulk_return_request:{label:'Return to Budget officer',icon:'fa-rotate-left',cls:'btn-danger',help:'Every ticked task goes back to the Budget Officer as a Draft for correction.',ok:['pending','reviewed']}};
const bulkRows=()=>[...document.querySelectorAll('.bulk-task-row')];
function bulkRefresh(){
 const rows=bulkRows(),sel=rows.filter(r=>{const c=r.querySelector('.bulk-check');return c.checked&&!c.disabled});let req=0,rev=0;sel.forEach(r=>{req+=Number(r.dataset.requested);rev+=Number(r.dataset.reviewed)});
 const t=document.getElementById('deptForwardTotals');if(t)t.textContent=sel.length+' task(s) · requested Tsh '+money(req)+'/= · reviewed Tsh '+money(rev)+'/=';
 const vis=rows.filter(r=>!r.hidden&&!r.querySelector('.bulk-check').disabled),all=document.getElementById('deptSelectAll');
 if(all){all.checked=vis.length>0&&vis.every(r=>r.querySelector('.bulk-check').checked);all.indeterminate=!all.checked&&vis.some(r=>r.querySelector('.bulk-check').checked);all.disabled=vis.length===0}
 const b=document.getElementById('deptForwardSubmit');if(b)b.disabled=sel.length===0}
function setBulkAction(a){const cfg=bulkCfg[a];if(!cfg)return;
 document.getElementById('deptActionField').value=a;document.getElementById('deptActionHelp').textContent=cfg.help;
 document.querySelectorAll('#deptForwardModal .dept-switch-btn').forEach(b=>b.classList.toggle('is-active',b.dataset.action===a));
 bulkRows().forEach(r=>{const ok=cfg.ok.includes(r.dataset.group),c=r.querySelector('.bulk-check');c.disabled=!ok;c.checked=ok;r.classList.toggle('is-empty',!ok)});
 const sub=document.getElementById('deptForwardSubmit');sub.className='btn px-4 '+cfg.cls;sub.innerHTML='<i class="fa '+cfg.icon+' me-1"></i>'+cfg.label;bulkRefresh()}
document.querySelectorAll('#deptForwardModal .dept-switch-btn').forEach(b=>b.addEventListener('click',()=>setBulkAction(b.dataset.action)));
document.getElementById('deptSelectAll')?.addEventListener('change',ev=>{bulkRows().filter(r=>!r.hidden).forEach(r=>{const c=r.querySelector('.bulk-check');if(!c.disabled)c.checked=ev.target.checked});bulkRefresh()});
document.querySelector('.bulk-task-table')?.addEventListener('change',ev=>{if(ev.target.matches('.bulk-check'))bulkRefresh()});
document.getElementById('bulkSearch')?.addEventListener('input',ev=>{const q=ev.target.value.toLowerCase().trim();bulkRows().forEach(r=>r.hidden=!!q&&!(r.dataset.search+' '+r.textContent.toLowerCase()).includes(q));bulkRefresh()});
document.getElementById('deptForwardModal')?.addEventListener('show.bs.modal',()=>{bulkRows().forEach(r=>{r.hidden=false});const s=document.getElementById('bulkSearch');if(s)s.value='';document.getElementById('deptComment').value='';
 // an action with no task it can apply to is disabled (and never coloured); the first available one is selected
 const btns=[...document.querySelectorAll('#deptForwardModal .dept-switch-btn')];btns.forEach(b=>{const ok=bulkRows().some(r=>(bulkCfg[b.dataset.action]?.ok||[]).includes(r.dataset.group));b.disabled=!ok;b.title=ok?'':'No task this action can be applied to';if(!ok)b.classList.remove('is-active')});
 const first=btns.find(b=>!b.disabled);if(first)setBulkAction(first.dataset.action)});
document.getElementById('deptForwardForm')?.addEventListener('submit',()=>{const box=document.getElementById('deptCodes');box.replaceChildren();bulkRows().forEach(r=>{const c=r.querySelector('.bulk-check');if(c.checked&&!c.disabled){const i=document.createElement('input');i.type='hidden';i.name='task_codes[]';i.value=c.value;box.appendChild(i)}})});

document.addEventListener('DOMContentLoaded',()=>{
 document.getElementById('taskSearch')?.addEventListener('input',()=>{page=1;render()});
 document.getElementById('taskStatusFilter')?.addEventListener('change',()=>{page=1;render()});
 document.getElementById('taskTableSize')?.addEventListener('change',()=>{page=1;render()});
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
