<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/tasks_mail.php';
require_login();

$canCreate = user_can_any(['create_fund_requests']);
$canView = user_can_any(['view_fund_requests']);
$canEdit = user_can_any(['edit_fund_request']);
$canDelete = user_can_any(['delete_fund_requests']);
$canSubmit = user_can_any(['submit_fund_requests_to_hos']);
if (!$canCreate && !$canView && !$canEdit && !$canDelete && !$canSubmit) {
    http_response_code(403); require __DIR__ . '/access-denied.php'; exit;
}

$userId = (int)(current_user_id() ?? 0);
$deptStmt = $pdo->prepare('SELECT e.department, d.name AS department_name FROM users u JOIN employees e ON e.id=u.employee_id LEFT JOIN departments d ON d.id=e.department WHERE u.id=? LIMIT 1');
$deptStmt->execute([$userId]);
$userDepartment = $deptStmt->fetch() ?: ['department'=>null,'department_name'=>''];
$departmentId = (int)($userDepartment['department'] ?? 0);
$departmentName = (string)($userDepartment['department_name'] ?? '');

function task_creation_active_financial_year(PDO $pdo): ?array {
    $sql = "SELECT fy.id, fy.financial_year FROM financial_years fy JOIN activity_statuses s ON s.id=fy.is_active WHERE s.status='Active' ORDER BY fy.id DESC LIMIT 1";
    $row = $pdo->query($sql)->fetch(); return $row ?: null;
}
function task_creation_active_task_month(PDO $pdo): ?array {
    $sql = "SELECT tm.id, tm.month, tm.year, tm.task_deadline, m.month_name FROM tasksmis_month tm JOIN activity_statuses s ON s.id=tm.is_active AND s.status='Active' LEFT JOIN months m ON m.id=tm.month ORDER BY tm.year DESC, tm.month DESC, tm.id DESC LIMIT 1";
    $row = $pdo->query($sql)->fetch(); return $row ?: null;
}
function task_creation_active_cashflow_month(PDO $pdo): ?array {
    $sql = "SELECT cm.id, cm.month, cm.year, m.month_name FROM tasksmis_monthly_cashflow cm JOIN activity_statuses s ON s.id=cm.is_active AND s.status='Active' LEFT JOIN months m ON m.id=cm.month ORDER BY cm.year DESC, cm.month DESC, cm.id DESC LIMIT 1";
    $row = $pdo->query($sql)->fetch(); return $row ?: null;
}
function task_creation_money($value): string { return number_format((float)$value, 0, '.', ','); }
function task_creation_month_label(?array $month): string {
    if (!$month) return 'No active Cashflow Month configured';
    $name = (string)($month['month_name'] ?? '');
    if ($name === '') $name = date('F', mktime(0,0,0,(int)$month['month'],1));
    return $name . ', ' . (int)$month['year'];
}

/* ---- Budget balance + request-line helpers (all must run inside a DB transaction) ---- */
function task_creation_insert_lines(PDO $pdo, array $b, array $lines): void {
    $insert = $pdo->prepare('INSERT INTO tasksmis_tasks (task_code,task,weekstart,weekend,month,year,financial_year,objective_id,target_id,activity_id,resource_type,budget_id,amount_requested,balance_before,analyzed_fund,approved_fund,disbursed_fund,department,request_status) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,0,0,?,?)');
    foreach ($lines as $l) {
        $insert->execute([$b['task_code'],$b['task'],$b['weekstart'],$b['weekend'],$b['month'],$b['year'],$b['financial_year'],$b['objective_id'],$b['target_id'],$b['activity_id'],$b['resource_type'],$l['budget_id'],$l['amount'],$l['balance_before'] ?? null,$b['department'],$b['request_status']]);
    }
}
/** Deduct requested funds from each GFS budget balance (locks the budget rows first). */
function task_creation_debit_budgets(PDO $pdo, array &$lines): void {
    $sum = [];
    foreach ($lines as $l) { if (!empty($l['budget_id']) && (float)$l['amount'] > 0) $sum[(int)$l['budget_id']] = ($sum[(int)$l['budget_id']] ?? 0.0) + (float)$l['amount']; }
    ksort($sum);
    $lock = $pdo->prepare('SELECT balance FROM tasksmis_budgets WHERE id=? FOR UPDATE');
    $upd = $pdo->prepare('UPDATE tasksmis_budgets SET balance=balance-? WHERE id=?');
    $before = [];
    foreach ($sum as $budgetId => $amount) {
        $lock->execute([$budgetId]); $balance = (float)$lock->fetchColumn(); $before[$budgetId] = $balance;   // balance BEFORE this request
        if ($amount > $balance) throw new RuntimeException('The requested amount for one GFS Code exceeds its available budget balance of Tsh ' . task_creation_money($balance) . '/=.');
        $upd->execute([$amount, $budgetId]);
    }
    foreach ($lines as $k => $l) { if (!empty($l['budget_id']) && isset($before[(int)$l['budget_id']])) $lines[$k]['balance_before'] = $before[(int)$l['budget_id']]; }
}
/** Return funds to the GFS budget balances for existing task rows (used on delete and before re-saving an edit). */
function task_creation_credit_budgets(PDO $pdo, array $rows): void {
    $sum = [];
    foreach ($rows as $r) { if (!empty($r['budget_id']) && (float)$r['amount_requested'] > 0) $sum[(int)$r['budget_id']] = ($sum[(int)$r['budget_id']] ?? 0.0) + (float)$r['amount_requested']; }
    ksort($sum);
    $lock = $pdo->prepare('SELECT id FROM tasksmis_budgets WHERE id=? FOR UPDATE');
    $upd = $pdo->prepare('UPDATE tasksmis_budgets SET balance=balance+? WHERE id=?');
    foreach ($sum as $budgetId => $amount) { $lock->execute([$budgetId]); $upd->execute([$amount, $budgetId]); }
}
/** Lock every line of a request and make sure it is the user's own Draft request. */
function task_creation_lock_draft(PDO $pdo, string $taskCode, int $departmentId): array {
    $q = $pdo->prepare('SELECT t.*, rs.status AS status_label FROM tasksmis_tasks t JOIN tasksmis_request_statuses rs ON rs.id=t.request_status WHERE t.task_code=? FOR UPDATE');
    $q->execute([$taskCode]); $rows = $q->fetchAll();
    if (!$rows) throw new RuntimeException('Invalid fund request.');
    foreach ($rows as $r) { if ((int)$r['department'] !== $departmentId || (int)$r['request_status'] !== TASK_ST_DRAFT) throw new RuntimeException('Only your own Draft fund requests can be changed.'); }
    return $rows;
}

$activeFY = task_creation_active_financial_year($pdo);
$activeTaskMonth = task_creation_active_task_month($pdo);
$activeCashflowMonth = task_creation_active_cashflow_month($pdo);
$activeFYId = (int)($activeFY['id'] ?? 0);
$monthNo = (int)($activeTaskMonth['month'] ?? 0);
$yearNo = (int)($activeTaskMonth['year'] ?? 0);
$taskMonthLabel = task_creation_month_label($activeTaskMonth);
$cashflowMonthNo = (int)($activeCashflowMonth['month'] ?? 0);
$cashflowYearNo = (int)($activeCashflowMonth['year'] ?? 0);
$cashflowMonthLabel = task_creation_month_label($activeCashflowMonth);
$errors = [];
$success = '';

// The allocation is the department's Cashflow for the active Cashflow Month and active financial year.
$monthlyCashflow = 0.0;
$totalRequested = 0.0;
if ($departmentId > 0 && $activeFY && $activeCashflowMonth) {
    $allocationStmt = $pdo->prepare('SELECT COALESCE(SUM(cashflow_amount),0) FROM tasksmis_cashflow WHERE department=? AND month=? AND year=? AND financial_year=?');
    $allocationStmt->execute([$departmentId, $cashflowMonthNo, $cashflowYearNo, (string)$activeFY['financial_year']]);
    $monthlyCashflow = (float)$allocationStmt->fetchColumn();
    if ($activeTaskMonth) {
        $requestedStmt = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN t.request_status>=4 AND t.analyzed_fund>0 THEN t.analyzed_fund ELSE t.amount_requested END),0) FROM tasksmis_tasks t WHERE t.department=? AND t.month=? AND t.year=? AND t.financial_year=?");
        $requestedStmt->execute([$departmentId, $monthNo, $yearNo, $activeFYId]);
        $totalRequested = (float)$requestedStmt->fetchColumn();
    }
}
$availableBalance = max(0, $monthlyCashflow - $totalRequested);
// fund the department has already submitted to HoS/HoU (status Under Review or later) vs everything it has created for the task month
$requestedAllStatuses = 0.0; $submittedFund = 0.0;
if ($departmentId > 0 && $activeFYId > 0 && $activeTaskMonth) {
    $sf = $pdo->prepare('SELECT COALESCE(SUM(t.amount_requested),0), COALESCE(SUM(CASE WHEN t.request_status>=2 THEN t.amount_requested ELSE 0 END),0) FROM tasksmis_tasks t WHERE t.department=? AND t.month=? AND t.year=? AND t.financial_year=?');
    $sf->execute([$departmentId, (int)$activeTaskMonth['month'], (int)$activeTaskMonth['year'], $activeFYId]);
    [$requestedAllStatuses, $submittedFund] = array_map('floatval', $sf->fetch(PDO::FETCH_NUM) ?: [0, 0]);
}
$notSubmittedFund = max(0.0, $requestedAllStatuses - $submittedFund);
$stNotSubmitted = fund_card_state($submittedFund, $requestedAllStatuses, ['none' => 'No tasks created yet', 'danger' => 'Awaiting submission', 'warning' => 'Partly submitted', 'success' => 'All submitted']);
$stSubmitted = fund_card_state($submittedFund, $requestedAllStatuses, ['none' => 'No tasks created yet', 'danger' => 'Nothing submitted yet', 'warning' => 'Partly submitted', 'success' => 'All submitted']);

// Implementation reports that have not yet reached the RAS level block the creation of new tasks
$pendingImpl = $canCreate ? implementation_pending_reports($pdo, $departmentId) : [];
$implRestricted = count($pendingImpl) > 0;
if (($_GET['restriction_check'] ?? '') === '1') { header('Content-Type: application/json'); header('Cache-Control: no-store'); echo json_encode(['pending' => count($pendingImpl)]); exit; }

$deadlineInfo = $activeTaskMonth ? task_deadline_status((string)($activeTaskMonth['task_deadline'] ?? '')) : null;
$deadlinePassed = $deadlineInfo !== null && $deadlineInfo['passed'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'create_request') {
            if (!$canCreate) throw new RuntimeException('You do not have permission to create fund requests.');
            if ($departmentId < 1) throw new RuntimeException('Your user account is not linked to a department. Please contact the system administrator.');
            if (!$activeFY || !$activeTaskMonth) throw new RuntimeException('An active financial year and active Tasks Month must be configured before creating a request.');
            task_deadline_assert_open($pdo, (int)$activeTaskMonth['month'], (int)$activeTaskMonth['year']);   // deadline enforcement
            task_creation_assert_no_pending_implementation($pdo, $departmentId);   // pending implementation reports
            if (!$activeCashflowMonth) throw new RuntimeException('An active Cashflow Month must be configured to calculate the department Cashflow allocation and available balance.');
            $startDate = trim((string)($_POST['weekstart'] ?? ''));
            $endDate = trim((string)($_POST['weekend'] ?? ''));
            $taskText = trim((string)($_POST['task'] ?? ''));
            $objectiveId = (int)($_POST['objective_id'] ?? 0);
            $targetId = (int)($_POST['target_id'] ?? 0);
            $activityId = (int)($_POST['activity_id'] ?? 0);
            $resourceTypeId = (int)($_POST['resource_type'] ?? 0);
            $budgetIds = $_POST['budget_id'] ?? [];
            $requestedAmounts = $_POST['amount_requested'] ?? [];
            if ($startDate === '' || $endDate === '' || $taskText === '') throw new RuntimeException('Start date, End date and Task are required.');
            $start = DateTimeImmutable::createFromFormat('!Y-m-d', $startDate);
            $end = DateTimeImmutable::createFromFormat('!Y-m-d', $endDate);
            if (!$start || $start->format('Y-m-d') !== $startDate || !$end || $end->format('Y-m-d') !== $endDate) throw new RuntimeException('Enter valid dates in yyyy-mm-dd format.');
            if ($end < $start) throw new RuntimeException('End date cannot be earlier than Start date.');
            if ((int)$start->format('n') !== $monthNo || (int)$start->format('Y') !== $yearNo || (int)$end->format('n') !== $monthNo || (int)$end->format('Y') !== $yearNo) throw new RuntimeException('Start date and End date must fall within the active Tasks Month (' . $taskMonthLabel . ').');
            if (mb_strlen($taskText) > 1000) throw new RuntimeException('Task description cannot exceed 1,000 characters.');

            $statusStmt = $pdo->prepare("SELECT id FROM tasksmis_request_statuses WHERE id=" . TASK_ST_DRAFT . " AND is_active=1 ORDER BY id LIMIT 1");
            $statusStmt->execute(); $draftStatusId = (int)$statusStmt->fetchColumn();
            if ($draftStatusId < 1) throw new RuntimeException('The Draft request status is not configured.');
            $resourceStmt = $pdo->prepare('SELECT id, recource_type FROM tasksmis_resources_types WHERE id=? AND is_active=1 LIMIT 1');
            $resourceStmt->execute([$resourceTypeId]); $resource = $resourceStmt->fetch();
            if (!$resource) throw new RuntimeException('Select a valid resource type.');
            $resourceLabel = strtolower((string)$resource['recource_type']);
            $needsFinancialLines = str_contains($resourceLabel, 'financial') || str_contains($resourceLabel, 'both');

            $validSelection = $pdo->prepare("SELECT COUNT(*) FROM tasksmis_activities a JOIN tasksmis_targets t ON t.id=a.target_id JOIN tasksmis_objectives o ON o.id=a.objective_id AND o.id=t.objective_id JOIN financial_years fy ON fy.id=o.financial_year JOIN activity_statuses os ON os.id=o.is_active JOIN activity_statuses fs ON fs.id=fy.is_active JOIN activity_statuses ts ON ts.id=t.is_active JOIN activity_statuses ast ON ast.id=a.is_active WHERE o.id=? AND t.id=? AND a.id=? AND t.department_id=? AND fy.id=? AND os.status='Active' AND fs.status='Active' AND ts.status='Active' AND ast.status='Active'");
            $validSelection->execute([$objectiveId,$targetId,$activityId,$departmentId,$activeFYId]);
            if ((int)$validSelection->fetchColumn() !== 1) throw new RuntimeException('Select an active Objective, Target and Activity belonging to your department and the active financial year.');

            $lineIds = is_array($budgetIds) ? $budgetIds : [];
            $lineAmounts = is_array($requestedAmounts) ? $requestedAmounts : [];
            if ($needsFinancialLines && (count($lineIds) < 1 || count($lineIds) !== count($lineAmounts))) throw new RuntimeException('Add at least one GFS Code description and Fund requested amount for financial resources.');
            $lines = [];
            $totalNewRequested = 0.0;
            $sumByBudget = [];
            if ($needsFinancialLines) {
                foreach ($lineIds as $index => $rawBudgetId) {
                    $budgetId = (int)$rawBudgetId;
                    $rawAmount = str_replace([',',' '], '', (string)($lineAmounts[$index] ?? ''));
                    if ($budgetId < 1 || $rawAmount === '' || !preg_match('/^\d+$/', $rawAmount)) throw new RuntimeException('Each GFS line must have a valid description and non-negative fund amount.');
                    if (isset($sumByBudget[$budgetId])) throw new RuntimeException('A GFS Code description can only be requested once per task. Remove the duplicate line.');
                    $amount = (float)$rawAmount;
                    if ($amount <= 0) throw new RuntimeException('Fund requested must be greater than zero.');
                    $budgetStmt = $pdo->prepare("SELECT b.id,b.description,b.balance,b.activity_id,b.target_id,b.objective_id FROM tasksmis_budgets b JOIN activity_statuses st ON st.id=b.is_active AND st.status='Active' WHERE b.id=? AND b.activity_id=? AND b.target_id=? AND b.objective_id=? LIMIT 1");
                    $budgetStmt->execute([$budgetId,$activityId,$targetId,$objectiveId]);
                    $budget = $budgetStmt->fetch();
                    if (!$budget) throw new RuntimeException('One of the selected GFS Code descriptions is no longer available for the selected activity. Refresh and try again.');
                    $lines[] = ['budget_id'=>$budgetId,'amount'=>$amount];
                    $totalNewRequested += $amount;
                    $sumByBudget[$budgetId] = ($sumByBudget[$budgetId] ?? 0) + $amount;
                }
                foreach ($sumByBudget as $budgetId => $amountForBudget) {
                    $bal = $pdo->prepare('SELECT balance FROM tasksmis_budgets WHERE id=?'); $bal->execute([$budgetId]); $budgetBalance = (float)$bal->fetchColumn();
                    if ($amountForBudget > $budgetBalance) throw new RuntimeException('The requested amount for one GFS Code exceeds its available budget balance of Tsh ' . task_creation_money($budgetBalance) . '/=.');
                }
                if ($totalNewRequested > $availableBalance) throw new RuntimeException('The total requested amount (Tsh ' . task_creation_money($totalNewRequested) . '/=) exceeds the available monthly OC Cashflow balance of Tsh ' . task_creation_money($availableBalance) . '/=.');
            } else {
                $lines[] = ['budget_id'=>null,'amount'=>0.0];
            }

            // Format: TR-<year><month>-<department id>-<running no per department & month>, e.g. TR-202611-9-001
            $prefix = 'TR-' . $start->format('Ym') . '-' . $departmentId . '-';
            $taskCodeStmt = $pdo->prepare('SELECT COALESCE(MAX(CAST(SUBSTRING(task_code, ' . (strlen($prefix) + 1) . ') AS UNSIGNED)),0) FROM tasksmis_tasks WHERE task_code LIKE ?');
            $taskCodeStmt->execute([$prefix . '%']);
            $taskCode = $prefix . str_pad((string)((int)$taskCodeStmt->fetchColumn() + 1), 3, '0', STR_PAD_LEFT);
            $pdo->beginTransaction();
            task_creation_debit_budgets($pdo, $lines);
            task_creation_insert_lines($pdo, ['task_code'=>$taskCode,'task'=>$taskText,'weekstart'=>$startDate,'weekend'=>$endDate,'month'=>$monthNo,'year'=>$yearNo,'financial_year'=>$activeFYId,'objective_id'=>$objectiveId,'target_id'=>$targetId,'activity_id'=>$activityId,'resource_type'=>$resourceTypeId,'department'=>$departmentId,'request_status'=>$draftStatusId], $lines);
            $pdo->commit();
            flash('success', 'Fund request ' . $taskCode . ' was saved as Draft.');
            redirect('task-creation.php');
        }
        if ($action === 'delete_request') {
            if (!$canDelete) throw new RuntimeException('You do not have permission to delete fund requests.');
            $taskCode = trim((string)($_POST['task_code'] ?? ''));
            if ($taskCode === '') throw new RuntimeException('Invalid fund request.');
            $pdo->beginTransaction();
            $rows = task_creation_lock_draft($pdo, $taskCode, $departmentId);
            task_creation_credit_budgets($pdo, $rows);   // funds go back to the GFS budget balances
            $del = $pdo->prepare('DELETE FROM tasksmis_tasks WHERE task_code=?'); $del->execute([$taskCode]);
            $pdo->commit();
            flash('success', 'Draft fund request ' . $taskCode . ' was deleted and its funds were returned to the budget balances.');
            redirect('task-creation.php');
        }
        if ($action === 'submit_request') {
            if (!$canSubmit) throw new RuntimeException('You do not have permission to submit fund requests.');
            $taskCode = trim((string)($_POST['task_code'] ?? ''));
            $st = $pdo->prepare("SELECT id FROM tasksmis_request_statuses WHERE id=" . TASK_ST_UNDER_REVIEW . " AND is_active=1 LIMIT 1"); $st->execute(); $reviewId = (int)$st->fetchColumn();
            if ($reviewId < 1) throw new RuntimeException('The Under Review request status is not configured.');
            $comment = trim((string)($_POST['comment'] ?? ''));
            if ($comment === '') throw new RuntimeException('A comment is required when submitting a fund request.');
            if (mb_strlen($comment) > 1000) throw new RuntimeException('The comment cannot exceed 1,000 characters.');
            $pdo->beginTransaction();
            $lockedRows = task_creation_lock_draft($pdo, $taskCode, $departmentId);
            task_deadline_assert_open($pdo, (int)$lockedRows[0]['month'], (int)$lockedRows[0]['year']);   // deadline enforcement
            $pdo->prepare("INSERT INTO tasksmis_task_comments (task_code, commented_by, action, comment) VALUES (?,?,'Submitted',?)")->execute([$taskCode, $userId > 0 ? $userId : null, $comment]);
            $up = $pdo->prepare('UPDATE tasksmis_tasks SET request_status=? WHERE task_code=? AND department=?'); $up->execute([$reviewId, $taskCode, $departmentId]);
            $pdo->commit();
            tm_notify($pdo, 'request', 'submitted', TASK_ST_UNDER_REVIEW, [$taskCode], $userId, $comment);   // e-mail the HoS/HoU (sent after the page)
            flash('success', 'Fund request ' . $taskCode . ' was submitted to HoS/HoU for review.');
            redirect('task-creation.php');
        }
        if ($action === 'update_request') {
            if (!$canEdit) throw new RuntimeException('You do not have permission to edit fund requests.');
            if (!$activeFY || !$activeTaskMonth) throw new RuntimeException('An active financial year and active Tasks Month must be configured before editing a request.');
            $taskCode = trim((string)($_POST['task_code'] ?? ''));
            $startDate = trim((string)($_POST['weekstart'] ?? '')); $endDate = trim((string)($_POST['weekend'] ?? '')); $taskText = trim((string)($_POST['task'] ?? ''));
            if ($startDate === '' || $endDate === '' || $taskText === '') throw new RuntimeException('Start date, End date and Task are required.');
            $start = DateTimeImmutable::createFromFormat('!Y-m-d', $startDate); $end = DateTimeImmutable::createFromFormat('!Y-m-d', $endDate);
            if (!$start || $start->format('Y-m-d') !== $startDate || !$end || $end->format('Y-m-d') !== $endDate) throw new RuntimeException('Enter valid dates in yyyy-mm-dd format.');
            if ($end < $start) throw new RuntimeException('End date cannot be earlier than Start date.');
            if ((int)$start->format('n') !== $monthNo || (int)$start->format('Y') !== $yearNo || (int)$end->format('n') !== $monthNo || (int)$end->format('Y') !== $yearNo) throw new RuntimeException('Start date and End date must fall within the active Tasks Month (' . $taskMonthLabel . ').');
            if (mb_strlen($taskText) > 1000) throw new RuntimeException('Task description cannot exceed 1,000 characters.');
            $pdo->beginTransaction();
            $rows = task_creation_lock_draft($pdo, $taskCode, $departmentId);
            $first = $rows[0]; $oldTotal = 0.0; $financial = false;
            task_deadline_assert_open($pdo, (int)$first['month'], (int)$first['year']);   // deadline enforcement
            foreach ($rows as $r) { $oldTotal += (float)$r['amount_requested']; if (!empty($r['budget_id'])) $financial = true; }
            $newLines = [['budget_id'=>null,'amount'=>0.0]];
            if ($financial) {
                task_creation_credit_budgets($pdo, $rows);   // refund the old amounts, then apply the edited ones
                $ids = is_array($_POST['budget_id'] ?? null) ? $_POST['budget_id'] : []; $amts = is_array($_POST['amount_requested'] ?? null) ? $_POST['amount_requested'] : [];
                if (count($ids) < 1 || count($ids) !== count($amts)) throw new RuntimeException('Add at least one GFS Code description and Fund requested amount.');
                $newLines = []; $newTotal = 0.0;
                $valid = $pdo->prepare("SELECT COUNT(*) FROM tasksmis_budgets b JOIN activity_statuses st ON st.id=b.is_active AND st.status='Active' WHERE b.id=? AND b.activity_id=? AND b.target_id=? AND b.objective_id=?");
                foreach ($ids as $i => $rawId) {
                    $budgetId = (int)$rawId; $raw = str_replace([',',' '], '', (string)($amts[$i] ?? ''));
                    if ($budgetId < 1 || $raw === '' || !preg_match('/^\d+$/', $raw)) throw new RuntimeException('Each GFS line must have a valid description and non-negative fund amount.');
                    $amount = (float)$raw; if ($amount <= 0) throw new RuntimeException('Fund requested must be greater than zero.');
                    if (in_array($budgetId, array_column($newLines,'budget_id'), true)) throw new RuntimeException('A GFS Code description can only be requested once per task. Remove the duplicate line.');
                    $valid->execute([$budgetId,(int)$first['activity_id'],(int)$first['target_id'],(int)$first['objective_id']]);
                    if ((int)$valid->fetchColumn() !== 1) throw new RuntimeException('One of the selected GFS Code descriptions is no longer available for this activity.');
                    $newLines[] = ['budget_id'=>$budgetId,'amount'=>$amount]; $newTotal += $amount;
                }
                if ($newTotal > $availableBalance + $oldTotal) throw new RuntimeException('The total requested amount (Tsh ' . task_creation_money($newTotal) . '/=) exceeds the available monthly OC Cashflow balance of Tsh ' . task_creation_money($availableBalance + $oldTotal) . '/=.');
                task_creation_debit_budgets($pdo, $newLines);
            }
            $pdo->prepare('DELETE FROM tasksmis_tasks WHERE task_code=?')->execute([$taskCode]);
            task_creation_insert_lines($pdo, ['task_code'=>$taskCode,'task'=>$taskText,'weekstart'=>$startDate,'weekend'=>$endDate,'month'=>$first['month'],'year'=>$first['year'],'financial_year'=>$first['financial_year'],'objective_id'=>$first['objective_id'],'target_id'=>$first['target_id'],'activity_id'=>$first['activity_id'],'resource_type'=>$first['resource_type'],'department'=>$first['department'],'request_status'=>$first['request_status']], $newLines);
            $pdo->commit();
            flash('success', 'Fund request ' . $taskCode . ' was updated.');
            redirect('task-creation.php');
        }
        throw new RuntimeException('Unsupported action.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'The request could not be saved. Check the selected values and try again.';
    }
}

$objectives = [];
$targets = [];
$activities = [];
$resourceTypes = [];
$gfsRows = [];
if ($activeFY && $departmentId > 0) {
    $q = $pdo->prepare("SELECT o.id,o.objective_code,o.objective_name FROM tasksmis_objectives o JOIN activity_statuses s ON s.id=o.is_active AND s.status='Active' WHERE o.financial_year=? ORDER BY o.objective_code,o.id");
    $q->execute([$activeFYId]); $objectives = $q->fetchAll();
    $q = $pdo->prepare("SELECT t.id,t.target_code,t.target_name,t.objective_id FROM tasksmis_targets t JOIN activity_statuses s ON s.id=t.is_active AND s.status='Active' WHERE t.department_id=? ORDER BY t.target_code,t.id");
    $q->execute([$departmentId]); $targets = $q->fetchAll();
    $q = $pdo->prepare("SELECT a.id,a.activity_code,a.activity_name,a.target_id,a.objective_id FROM tasksmis_activities a JOIN activity_statuses s ON s.id=a.is_active AND s.status='Active' ORDER BY a.activity_code,a.id");
    $activities = $q->fetchAll();
}
$resourceTypes = $pdo->query('SELECT id,recource_type FROM tasksmis_resources_types WHERE is_active=1 ORDER BY id')->fetchAll();
if ($departmentId > 0 && $activeFY) {
    $q = $pdo->prepare("SELECT b.id,b.description,b.balance,b.objective_id,b.target_id,b.activity_id FROM tasksmis_budgets b JOIN activity_statuses s ON s.id=b.is_active AND s.status='Active' WHERE EXISTS (SELECT 1 FROM tasksmis_targets t WHERE t.id=b.target_id AND t.department_id=?) ORDER BY b.description,b.id");
    $q->execute([$departmentId]); $gfsRows = $q->fetchAll();
}

$requests = [];
if ($departmentId > 0 && $activeFY && $activeTaskMonth) {
    $q = $pdo->prepare("SELECT t.*, rs.status AS request_status_label, rt.recource_type, b.gfs_code, b.description AS gfs_description, b.balance AS gfs_balance, o.objective_code, o.objective_name, tg.target_code, tg.target_name, a.activity_code, a.activity_name FROM tasksmis_tasks t JOIN tasksmis_request_statuses rs ON rs.id=t.request_status JOIN tasksmis_resources_types rt ON rt.id=t.resource_type LEFT JOIN tasksmis_budgets b ON b.id=t.budget_id LEFT JOIN tasksmis_objectives o ON o.id=COALESCE(t.objective_id,b.objective_id) LEFT JOIN tasksmis_targets tg ON tg.id=COALESCE(t.target_id,b.target_id) LEFT JOIN tasksmis_activities a ON a.id=COALESCE(t.activity_id,b.activity_id) WHERE t.department=? AND t.month=? AND t.year=? AND t.financial_year=? ORDER BY t.created_at DESC,t.task_code,t.id");
    $q->execute([$departmentId,$monthNo,$yearNo,$activeFYId]);
    foreach ($q->fetchAll() as $r) { $code = (string)$r['task_code']; if (!isset($requests[$code])) $requests[$code] = ['task_code'=>$code,'task'=>$r['task'],'weekstart'=>$r['weekstart'],'weekend'=>$r['weekend'],'request_status_label'=>$r['request_status_label'],'request_status_id'=>(int)$r['request_status'],'resource_type'=>$r['recource_type'],'objective_label'=>trim((string)($r['objective_code'] ?? '') . ' - ' . (string)($r['objective_name'] ?? '—'), ' -'),'target_label'=>trim((string)($r['target_code'] ?? '') . ' - ' . (string)($r['target_name'] ?? '—'), ' -'),'activity_label'=>trim((string)($r['activity_code'] ?? '') . ' - ' . (string)($r['activity_name'] ?? '—'), ' -'),'objective_name'=>$r['objective_name'] ?? '—','target_name'=>$r['target_name'] ?? '—','activity_name'=>$r['activity_name'] ?? '—','objective_id'=>(int)$r['objective_id'],'target_id'=>(int)$r['target_id'],'activity_id'=>(int)$r['activity_id'],'lines'=>[],'total'=>0.0,'days'=>0]; $requests[$code]['lines'][] = ['budget_id'=>$r['budget_id']?(int)$r['budget_id']:null,'description'=>$r['gfs_description'] ?: 'No financial GFS line','gfs_code'=>$r['gfs_code'] ?? '','gfs_label'=>($r['gfs_code'] ?? '') === '' ? '—' : trim((string)($r['activity_code'] ?? '') . ' - ' . $r['gfs_code'], ' -'), 'amount'=>(float)$r['amount_requested'],'balance'=>(float)($r['balance_before'] ?? $r['gfs_balance'] ?? 0)]; $requests[$code]['total'] += (float)$r['amount_requested']; $start= new DateTimeImmutable((string)$r['weekstart']); $end= new DateTimeImmutable((string)$r['weekend']); $requests[$code]['days'] = (int)$start->diff($end)->format('%a') + 1; }
    if ($requests) {
        try {
            $marks = implode(',', array_fill(0, count($requests), '?'));
            $cq = $pdo->prepare("SELECT c.task_code, c.action, c.comment, c.created_at, TRIM(CONCAT(COALESCE(e.firstname,''),' ',COALESCE(e.surname,''))) AS by_name FROM tasksmis_task_comments c LEFT JOIN users u ON u.id=c.commented_by LEFT JOIN employees e ON e.id=u.employee_id WHERE c.task_code IN ($marks) ORDER BY c.id ASC");
            $cq->execute(array_keys($requests));
            foreach ($cq->fetchAll() as $c) { if (isset($requests[$c['task_code']])) $requests[$c['task_code']]['history'][] = ['action'=>$c['action'],'comment'=>$c['comment'],'by'=>$c['by_name'] ?: '—','at'=>substr((string)$c['created_at'], 0, 16)]; }
        } catch (Throwable $e) { /* comments table not migrated yet */ }
    }
}

$title = 'Task Requests — Creation';
require_once __DIR__ . '/../includes/header.php';
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame task-requests-frame task-creation-page">
    <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end"><?php if ($canCreate): ?><div class="page-actions"><button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createRequestModal" <?= ($deadlinePassed || $implRestricted || !$activeFY || !$activeTaskMonth || !$activeCashflowMonth || $departmentId < 1) ? 'disabled' : '' ?>><i class="fa fa-plus me-1"></i>Create New Request</button></div><?php endif; ?></div>
    <?php foreach (flashes() as $flash): ?><div class="alert alert-<?= e((string)$flash['type']) ?> alert-dismissible fade show" role="alert"><?= e((string)$flash['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endforeach; ?>
    <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endforeach; ?>
    <?php if (!$activeFY): ?><div class="alert alert-warning">No active financial year is configured. Activate a financial year before creating task requests.</div><?php endif; ?>
    <?php if (!$activeTaskMonth): ?><div class="alert alert-warning">No active Tasks Month is configured. Configure the active month and year under Task Management → Configurations → Tasks Month.</div><?php endif; ?>
    <?php if (!$activeCashflowMonth): ?><div class="alert alert-warning">No active Cashflow Month is configured. Configure the active month and year under Task Management → Configurations → Cashflow Month.</div><?php endif; ?>
    <?php if ($departmentId < 1): ?><div class="alert alert-warning">Your account is not linked to a department. Contact the system administrator.</div><?php endif; ?>
    <?php if ($deadlineInfo !== null): ?>
        <?php if ($deadlinePassed): ?>
            <div class="alert alert-danger task-deadline-alert" role="alert"><i class="fa fa-lock me-2" aria-hidden="true"></i><strong>Deadline passed.</strong> The deadline for creating and submitting tasks for <?= e($taskMonthLabel) ?> was <strong><?= e($deadlineInfo['label']) ?></strong>. New tasks can no longer be created, edited or submitted for this task month and year.</div>
        <?php else: $soon = $deadlineInfo['seconds_left'] <= 86400; ?>
            <div class="alert alert-<?= $soon ? 'warning' : 'info' ?> task-deadline-alert" role="status"><i class="fa fa-clock-o me-2" aria-hidden="true"></i><strong>Deadline not yet reached.</strong> Tasks for <?= e($taskMonthLabel) ?> can be created and submitted until <strong><?= e($deadlineInfo['label']) ?></strong>. Time remaining: <strong id="deadlineCountdown" data-seconds-left="<?= (int)$deadlineInfo['seconds_left'] ?>"></strong></div>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($implRestricted): $stageCounts = []; foreach ($pendingImpl as $p) { $stageCounts[$p['stage_label'] . ' · ' . $p['owner']] = ($stageCounts[$p['stage_label'] . ' · ' . $p['owner']] ?? 0) + 1; } ?>
    <div class="alert impl-restriction-alert" role="alert" id="implRestriction">
        <div class="impl-restriction-title"><i class="fa fa-ban" aria-hidden="true"></i><span><strong>Task creation is blocked.</strong> You have <strong><?= count($pendingImpl) ?></strong> implementation report(s) that have not yet reached the RAS level.</span></div>
        <div class="small mt-1">New tasks can be created again once every report below has reached RAS. This alert disappears automatically.</div>
        <div class="impl-stage-chips"><?php foreach ($stageCounts as $label => $n): ?><span class="impl-chip"><?= e($label) ?> <b><?= (int)$n ?></b></span><?php endforeach; ?></div>
        <div class="impl-pending-list"><?php foreach ($pendingImpl as $p): ?><div class="impl-pending-item"><span class="impl-p-code"><?= e($p['task_code']) ?></span><span class="impl-p-task" title="<?= e($p['task']) ?>"><?= e($p['task']) ?></span><span class="impl-p-stage stage-<?= (int)$p['stage'] ?>"><?= e($p['stage_label']) ?> — <?= e($p['owner']) ?></span></div><?php endforeach; ?></div>
        <a class="btn btn-sm btn-outline-dark mt-2" href="implementation-creation.php"><i class="fa fa-tasks me-1"></i>Open implementation reports</a>
    </div>
    <?php endif; ?>

    <div class="task-request-summary alert mb-3 text-center" role="status">
        <div class="task-summary-title"><i class="fa fa-line-chart me-2" aria-hidden="true"></i>Request Summary · <?= e($taskMonthLabel) ?></div>
        <div class="task-summary-grid">
            <div class="task-summary-item"><span class="task-summary-label">Total Fund Requested · <?= e($taskMonthLabel) ?></span><strong>Tsh <?= task_creation_money($totalRequested) ?>/=</strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Monthly OC Cashflow · <?= e($cashflowMonthLabel) ?></span><strong>Tsh <?= task_creation_money($monthlyCashflow) ?>/=</strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Available OC Cashflow Balance</span><strong>Tsh <?= task_creation_money($availableBalance) ?>/=</strong></div>
            <div class="task-summary-item <?= $stNotSubmitted['class'] ?>"><span class="task-summary-label">Total fund not submitted to HoS/HoU</span><strong>Tsh <?= task_creation_money($notSubmittedFund) ?>/=</strong></div>
            <div class="task-summary-item <?= $stSubmitted['class'] ?>"><span class="task-summary-label">Total fund submitted to HoS/HoU</span><strong>Tsh <?= task_creation_money($submittedFund) ?>/=</strong></div>
        </div>
    </div>

        <div class="dt-toolbar d-flex justify-content-between align-items-center gap-3 flex-wrap mb-2"><div class="dt-buttons"><button type="button" class="dt-btn" onclick="primisTaskExport('copy')">Copy</button><button type="button" class="dt-btn" onclick="primisTaskExport('csv')">CSV</button><button type="button" class="dt-btn" onclick="primisTaskExport('excel')">Excel</button><button type="button" class="dt-btn" onclick="primisTaskExport('pdf')">PDF</button><button type="button" class="dt-btn" onclick="primisTaskExport('print')">Print</button></div></div>
        <div class="row g-2 mb-3"><div class="col-12"><input class="form-control" id="taskSearch" placeholder="Search"></div></div>
        <div class="table-responsive user-table-responsive task-table-scroll">
            <table class="table align-middle table-hover task-grouped-table" id="taskRequestsTable">
                <colgroup><col class="tg-sn"><col class="tg-task"><col class="tg-date"><col class="tg-date"><col class="tg-days"><col class="tg-desc"><col class="tg-amt"><col class="tg-amt"><col class="tg-action"></colgroup>
                <thead><tr><th>S/No.</th><th>Task</th><th>Start date</th><th>End date</th><th>No of days</th><th>GFS code description</th><th class="text-end">Fund requested</th><th class="text-end">Balance</th><th class="text-center">Action</th></tr></thead>
                <tbody>
                <?php foreach ($requests as $request): $isDraft = (int)$request['request_status_id'] === TASK_ST_DRAFT; $statusClass = $isDraft ? 'is-draft' : 'is-submitted';
                    $detailAttrs = 'data-bs-toggle="modal" data-bs-target="#taskReviewModal" data-task="' . e($request['task']) . '" data-code="' . e($request['task_code']) . '" data-start="' . e($request['weekstart']) . '" data-end="' . e($request['weekend']) . '" data-days="' . (int)$request['days'] . '" data-status="' . e($request['request_status_label']) . '" data-resource="' . e($request['resource_type']) . '" data-objective="' . e($request['objective_label']) . '" data-target="' . e($request['target_label']) . '" data-activity="' . e($request['activity_label']) . '" data-total="' . task_creation_money($request['total']) . '" data-lines="' . e(json_encode($request['lines'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) . '" data-history="' . e(json_encode($request['history'] ?? [], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) . '"'; ?>
                    <tr class="task-request-row" data-code="<?= e($request['task_code']) ?>" data-status="<?= e($request['request_status_label']) ?>" data-search="<?= e(strtolower($request['task_code'].' '.$request['task'].' '.$request['request_status_label'].' '.$request['resource_type'].' '.$request['objective_name'].' '.$request['target_name'].' '.$request['activity_name'].' '.implode(' ', array_column($request['lines'],'description')))) ?>">
                        <td class="task-serial"></td>
                        <td class="task-info-cell"><div class="fw-semibold task-name"><?= e($request['task']) ?></div><div class="small text-muted task-code-line"><?= e($request['task_code']) ?></div><div class="mt-1"><span class="task-status-pill <?= $statusClass ?>"><?= e($request['request_status_label']) ?></span></div></td>
                        <td class="task-start"><?= e($request['weekstart']) ?></td><td class="task-end"><?= e($request['weekend']) ?></td><td class="task-days"><?= (int)$request['days'] ?></td>
                        <td colspan="3" class="task-stack-cell"><div class="task-stack"><?php foreach ($request['lines'] as $line): ?><div class="task-stack-line" data-desc="<?= e($line['description']) ?>" data-amount="<?= task_creation_money($line['amount']) ?>" data-balance="<?= task_creation_money($line['balance']) ?>"><div class="task-line-desc"><?= e($line['description']) ?></div><div class="task-line-amt"><?= task_creation_money($line['amount']) ?></div><div class="task-line-amt"><?= task_creation_money($line['balance']) ?></div></div><?php endforeach; ?><div class="task-stack-line task-total-line"><div class="task-line-desc text-end">Total</div><div class="task-line-amt"><?= task_creation_money($request['total']) ?></div><div class="task-line-amt"><?= task_creation_money(array_sum(array_column($request['lines'],'balance'))) ?></div></div></div></td>
                        <td class="task-action-cell">
                            <div class="dropdown task-action-dropdown">
                                <button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for <?= e($request['task_code']) ?>"><i class="fa fa-ellipsis-v"></i></button>
                                <ul class="dropdown-menu dropdown-menu-end task-action-menu">
                                    <li class="task-menu-head"><?= e($request['task_code']) ?></li>
                                    <li><button class="dropdown-item task-act-view" type="button" data-mode="view" <?= $detailAttrs ?>><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</button></li>
                                    <?php if ($isDraft && $canEdit && !$deadlinePassed): ?><li><button class="dropdown-item task-act-edit" type="button" data-bs-toggle="modal" data-bs-target="#editRequestModal" data-task="<?= e($request['task']) ?>" data-code="<?= e($request['task_code']) ?>" data-start="<?= e($request['weekstart']) ?>" data-end="<?= e($request['weekend']) ?>" data-objective="<?= e($request['objective_label']) ?>" data-target="<?= e($request['target_label']) ?>" data-activity="<?= e($request['activity_label']) ?>" data-activity-id="<?= (int)$request['activity_id'] ?>" data-resource="<?= e($request['resource_type']) ?>" data-lines="<?= e(json_encode($request['lines'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) ?>"><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Edit</button></li><?php endif; ?>
                                    <?php if ($isDraft && $canSubmit && !$deadlinePassed): ?><li><button class="dropdown-item task-act-submit" type="button" data-mode="submit" <?= $detailAttrs ?>><span class="task-act-icon"><i class="fa fa-paper-plane"></i></span>Submit</button></li><?php endif; ?>
                                    <?php if ($isDraft && $canDelete): ?><li><hr class="dropdown-divider"></li><li><button class="dropdown-item task-act-delete" type="button" data-bs-toggle="modal" data-bs-target="#taskConfirmModal" data-confirm-action="delete_request" data-code="<?= e($request['task_code']) ?>"><span class="task-act-icon"><i class="fa fa-trash"></i></span>Delete</button></li><?php endif; ?>
                                </ul>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <tr class="task-no-data" <?= $requests ? 'hidden' : '' ?>><td colspan="9" class="primis-empty-state text-center py-5">No data available in table</td></tr>
                </tbody>
                <tfoot><tr><th>S/No.</th><th>Task</th><th>Start date</th><th>End date</th><th>No of days</th><th>GFS code description</th><th class="text-end">Fund requested</th><th class="text-end">Balance</th><th class="text-center">Action</th></tr></tfoot>
            </table>
        </div>
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><small class="text-muted" id="taskTableInfo"></small><div class="btn-group" id="taskTablePages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="taskTableSize"><option>10</option><option>25</option><option>50</option><option>100</option></select> entries</label></div>
    </div>
</div>

<?php if ($canCreate): ?>
<div class="modal fade" id="createRequestModal" tabindex="-1" aria-labelledby="createRequestModalLabel" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable task-request-modal-dialog"><div class="modal-content"><form method="post" id="createRequestForm" class="task-request-modal-form"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="create_request"><div class="modal-header"><div><h2 class="modal-title fs-5" id="createRequestModalLabel">Create New Fund Request</h2><div class="small text-muted">Tasks Month: <?= e($taskMonthLabel) ?> · Cashflow Month: <?= e($cashflowMonthLabel) ?> · <?= e($activeFY['financial_year'] ?? '') ?></div></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body">
    <div class="task-modal-notice alert text-center"><i class="fa fa-info-circle me-2" aria-hidden="true"></i><strong>Important:</strong> Requests must be created within the active Tasks Month (<?= e($taskMonthLabel) ?>). Cashflow and monthly cashflow are taken from the active Cashflow Month (<?= e($cashflowMonthLabel) ?>). Available balance: <strong>Tsh <?= task_creation_money($availableBalance) ?>/=</strong>.</div>
    <div class="row g-3 mb-3"><div class="col-md-4"><label for="requestStartDate" class="form-label">Start date <span class="text-danger">*</span></label><input id="requestStartDate" name="weekstart" type="date" class="form-control" min="<?= $activeTaskMonth ? sprintf('%04d-%02d-01',$yearNo,$monthNo) : '' ?>" max="<?= $activeTaskMonth ? date('Y-m-t',strtotime(sprintf('%04d-%02d-01',$yearNo,$monthNo))) : '' ?>" required></div><div class="col-md-4"><label for="requestEndDate" class="form-label">End date <span class="text-danger">*</span></label><input id="requestEndDate" name="weekend" type="date" class="form-control" min="<?= $activeTaskMonth ? sprintf('%04d-%02d-01',$yearNo,$monthNo) : '' ?>" max="<?= $activeTaskMonth ? date('Y-m-t',strtotime(sprintf('%04d-%02d-01',$yearNo,$monthNo))) : '' ?>" required></div><div class="col-md-4"><label class="form-label">Department</label><input type="text" class="form-control" value="<?= e($departmentName) ?>" readonly></div></div>
    <div class="mb-3"><label for="requestTask" class="form-label">Task <span class="text-danger">*</span></label><textarea id="requestTask" name="task" class="form-control" rows="3" maxlength="1000" required placeholder="Describe the task to be implemented"></textarea></div>
    <div class="mb-3"><label for="requestObjective" class="form-label">Objective <span class="text-danger">*</span></label><select id="requestObjective" name="objective_id" class="form-select" required><option value="">----- Select Objective -----</option><?php foreach ($objectives as $o): ?><option value="<?= (int)$o['id'] ?>"><?= e($o['objective_code'].' — '.$o['objective_name']) ?></option><?php endforeach; ?></select></div>
    <div class="mb-3"><label for="requestTarget" class="form-label">Target <span class="text-danger">*</span></label><select id="requestTarget" name="target_id" class="form-select" required disabled><option value="">----- Select Target -----</option></select></div>
    <div class="mb-3"><label for="requestActivity" class="form-label">Activity <span class="text-danger">*</span></label><select id="requestActivity" name="activity_id" class="form-select" required disabled><option value="">----- Select Activity -----</option></select></div>
    <div class="mb-3"><label for="requestResourceType" class="form-label">Resources required <span class="text-danger">*</span></label><select id="requestResourceType" name="resource_type" class="form-select" required><option value="">----- Select type of resource -----</option><?php foreach ($resourceTypes as $rt): ?><option value="<?= (int)$rt['id'] ?>"><?= e($rt['recource_type']) ?></option><?php endforeach; ?></select></div>
    <div id="financialResourcesSection" class="border rounded p-3 d-none"><div class="d-flex align-items-center justify-content-end gap-2 mb-2"><button class="btn btn-sm btn-outline-primary" type="button" id="addGfsLine"><i class="fa fa-plus me-1"></i>Add GFS line</button></div><div id="gfsLines"><div class="row g-2 align-items-end gfs-line mb-2"><div class="col-md-8"><label class="form-label">GFS Code description <span class="text-danger">*</span></label><select name="budget_id[]" class="form-select gfs-select"><option value="">----- Select GFS Code description -----</option></select></div><div class="col-md-3"><label class="form-label">Fund requested <span class="text-danger">*</span></label><input name="amount_requested[]" type="text" inputmode="numeric" autocomplete="off" class="form-control amount-input" placeholder="0" required></div><div class="col-md-1 text-end"><button class="btn btn-outline-danger remove-gfs-line" type="button" title="Remove GFS line" disabled><i class="fa fa-trash"></i></button></div></div></div></div>
</div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="fa fa-save me-1"></i>Save as Draft</button></div></form></div></div></div>
<?php endif; ?>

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
<?php if ($canSubmit): ?>
<div id="reviewDecision" class="review-decision d-none"><div class="review-decision-title"><i class="fa fa-paper-plane me-2"></i>Submit to HoS/HoU</div>
<p class="small text-muted mb-2">Check that the details above are correct. Once submitted, the request goes to HoS/HoU for review and can no longer be edited or deleted. A comment is required.</p>
<label for="reviewComment" class="form-label fw-semibold">Submission comment <span class="text-danger">*</span></label><textarea class="form-control" id="reviewComment" name="comment" rows="3" maxlength="1000" placeholder="Write your comment for the reviewer..."></textarea><div class="invalid-feedback">A comment is required.</div></div>
<?php endif; ?>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Close</button>
<?php if ($canSubmit): ?><button type="submit" name="action" value="submit_request" class="btn btn-success px-4 d-none" id="reviewSubmitBtn"><i class="fa fa-paper-plane me-1"></i>Submit to HoS/HoU</button><?php endif; ?></div>
</form></div></div></div>

<?php if ($canEdit): ?>
<div class="modal fade" id="editRequestModal" tabindex="-1" aria-labelledby="editRequestModalLabel" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable task-request-modal-dialog"><div class="modal-content"><form method="post" id="editRequestForm" class="task-request-modal-form"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="update_request"><input type="hidden" name="task_code" id="editTaskCode">
<div class="modal-header"><div><h2 class="modal-title fs-5" id="editRequestModalLabel">Edit Fund Request</h2><div class="small text-muted" id="editRequestSub"></div></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
<div class="task-modal-notice alert text-center"><i class="fa fa-info-circle me-2" aria-hidden="true"></i>Saving returns the previously requested funds to the GFS balances and deducts the new amounts.</div>
<div class="row g-3 mb-3"><div class="col-md-6"><label for="editStartDate" class="form-label">Start date <span class="text-danger">*</span></label><input id="editStartDate" name="weekstart" type="date" class="form-control" min="<?= $activeTaskMonth ? sprintf('%04d-%02d-01',$yearNo,$monthNo) : '' ?>" max="<?= $activeTaskMonth ? date('Y-m-t',strtotime(sprintf('%04d-%02d-01',$yearNo,$monthNo))) : '' ?>" required></div><div class="col-md-6"><label for="editEndDate" class="form-label">End date <span class="text-danger">*</span></label><input id="editEndDate" name="weekend" type="date" class="form-control" min="<?= $activeTaskMonth ? sprintf('%04d-%02d-01',$yearNo,$monthNo) : '' ?>" max="<?= $activeTaskMonth ? date('Y-m-t',strtotime(sprintf('%04d-%02d-01',$yearNo,$monthNo))) : '' ?>" required></div></div>
<div class="mb-3"><label for="editTaskText" class="form-label">Task <span class="text-danger">*</span></label><textarea id="editTaskText" name="task" class="form-control" rows="3" maxlength="1000" required></textarea></div>
<div class="row g-3 mb-3"><div class="col-12"><label class="form-label" for="editObjective">Objective</label><input type="text" class="form-control" id="editObjective" readonly></div><div class="col-12"><label class="form-label" for="editTarget">Target</label><input type="text" class="form-control" id="editTarget" readonly></div><div class="col-12"><label class="form-label" for="editActivity">Activity</label><input type="text" class="form-control" id="editActivity" readonly></div></div>
<div id="editFinancialSection" class="border rounded p-3 d-none"><div class="d-flex align-items-center justify-content-end gap-2 mb-2"><button class="btn btn-sm btn-outline-primary" type="button" id="editAddGfsLine"><i class="fa fa-plus me-1"></i>Add GFS line</button></div><div id="editGfsLines"></div></div>
</div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="fa fa-save me-1"></i>Save changes</button></div></form></div></div></div>
<?php endif; ?>

<div class="modal fade" id="taskConfirmModal" tabindex="-1" aria-labelledby="taskConfirmTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content task-confirm-content"><form method="post" id="taskConfirmForm"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" id="taskConfirmAction"><input type="hidden" name="task_code" id="taskConfirmCode">
<div class="modal-body text-center p-4"><div class="task-confirm-icon" id="taskConfirmIcon"><i class="fa fa-question"></i></div><h2 class="h5 mb-2" id="taskConfirmTitle"></h2><p class="text-muted mb-0" id="taskConfirmText"></p><div class="text-start mt-3 d-none" id="taskConfirmCommentWrap"><label for="taskConfirmComment" class="form-label fw-semibold">Comment <span class="text-danger">*</span></label><textarea class="form-control" id="taskConfirmComment" name="comment" rows="3" maxlength="1000" placeholder="Add a comment for the reviewer (required)" disabled></textarea></div></div>
<div class="modal-footer justify-content-center border-0 pt-0 pb-4"><button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn px-4" id="taskConfirmBtn">Confirm</button></div></form></div></div></div>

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
</style>
<script>
const requestTargets = <?= json_encode($targets, JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP) ?>;
const requestGfsRows = <?= json_encode($gfsRows, JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_TAG|JSON_HEX_AMP) ?>;
function fillRequestSelect(select, rows, placeholder) { select.replaceChildren(); const first=document.createElement('option'); first.value=''; first.textContent=placeholder; select.appendChild(first); rows.forEach(row=>{const o=document.createElement('option');o.value=row.id;o.textContent=row.label;select.appendChild(o)});select.disabled=rows.length===0; }
const requestObjective=document.getElementById('requestObjective'), requestTarget=document.getElementById('requestTarget'), requestActivity=document.getElementById('requestActivity');
requestObjective?.addEventListener('change',()=>{activityLookupSequence++;const list=requestTargets.filter(t=>String(t.objective_id)===requestObjective.value).map(t=>({id:t.id,label:t.target_code+' — '+t.target_name}));fillRequestSelect(requestTarget,list,list.length?'----- Select Target -----':'No active targets for this objective');fillRequestSelect(requestActivity,[],'Select target first');updateGfsOptions()});
let activityLookupSequence = 0;
async function loadActivitiesForSelectedTarget(){
    const targetId = requestTarget?.value || '';
    const objectiveId = requestObjective?.value || '';
    const sequence = ++activityLookupSequence;
    fillRequestSelect(requestActivity, [], targetId ? 'Loading activities…' : 'Select target first');
    updateGfsOptions();
    if (!targetId || !objectiveId) return;
    requestActivity.disabled = true;
    const loadingOption = requestActivity.options[0];
    if (loadingOption) loadingOption.textContent = 'Loading activities…';
    try {
        const url = new URL('api/task-creation-activities.php', window.location.href);
        url.searchParams.set('target_id', targetId);
        url.searchParams.set('objective_id', objectiveId);
        url.searchParams.set('_', String(Date.now()));
        const response = await fetch(url.toString(), {credentials:'same-origin', headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest'}, cache:'no-store'});
        const payload = await response.json();
        if (sequence !== activityLookupSequence || targetId !== requestTarget.value || objectiveId !== requestObjective.value) return;
        if (!response.ok || !payload.success) throw new Error(payload.message || 'Activities could not be loaded.');
        const rows = Array.isArray(payload.activities) ? payload.activities : [];
        fillRequestSelect(requestActivity, rows, rows.length ? '----- Select Activity -----' : (payload.message || 'No active activities for this target'));
    } catch (error) {
        if (sequence !== activityLookupSequence) return;
        fillRequestSelect(requestActivity, [], error.message || 'Could not load activities. Try again.');
        console.error('Task request activity lookup failed:', error);
    }
    updateGfsOptions();
}
requestTarget?.addEventListener('change', loadActivitiesForSelectedTarget);
requestActivity?.addEventListener('change',updateGfsOptions);
function updateGfsOptions(){document.querySelectorAll('.gfs-select').forEach(select=>{const current=select.value;select.replaceChildren();const placeholder=document.createElement('option');placeholder.value='';placeholder.textContent='----- Select GFS Code description -----';select.appendChild(placeholder);requestGfsRows.filter(b=>String(b.objective_id)===requestObjective?.value&&String(b.target_id)===requestTarget?.value&&String(b.activity_id)===requestActivity?.value).forEach(b=>{const o=document.createElement('option');o.value=b.id;o.textContent=b.description+' ---> Balance = '+Number(b.balance).toLocaleString('en-US',{maximumFractionDigits:0});select.appendChild(o)});if([...select.options].some(o=>o.value===current))select.value=current;});syncUniqueGfs(document.getElementById('gfsLines'));}
/* A GFS line already chosen in this task is hidden from the other lines' lists */
function syncUniqueGfs(c){if(!c)return;const sels=[...c.querySelectorAll('select[name="budget_id[]"]')],chosen=sels.map(x=>x.value).filter(Boolean);sels.forEach(sel=>{[...sel.options].forEach(o=>{if(!o.value)return;const taken=chosen.includes(o.value)&&sel.value!==o.value;o.disabled=taken;o.hidden=taken;})});}
const resourceSelect=document.getElementById('requestResourceType'), financialSection=document.getElementById('financialResourcesSection');
function updateResourceSection(){const selected=resourceSelect?.selectedOptions[0]?.textContent.toLowerCase()||'';const show=selected.includes('financial')||selected.includes('both');financialSection?.classList.toggle('d-none',!show);document.querySelectorAll('.gfs-select,.amount-input').forEach(el=>{el.required=show;});if(!show){document.querySelectorAll('.gfs-select').forEach(el=>el.value='');document.querySelectorAll('.amount-input').forEach(el=>el.value='');}}
resourceSelect?.addEventListener('change',updateResourceSection);
const gfsLines=document.getElementById('gfsLines');
document.getElementById('addGfsLine')?.addEventListener('click',()=>{const source=gfsLines.querySelector('.gfs-line');if(!source)return;const clone=source.cloneNode(true);clone.querySelector('.gfs-select').value='';clone.querySelector('.amount-input').value='';clone.querySelector('.remove-gfs-line').disabled=false;gfsLines.appendChild(clone);updateGfsOptions();});
gfsLines?.addEventListener('click',event=>{const button=event.target.closest('.remove-gfs-line');if(!button||button.disabled)return;button.closest('.gfs-line').remove();const buttons=gfsLines.querySelectorAll('.remove-gfs-line');if(buttons.length===1)buttons[0].disabled=true;syncUniqueGfs(gfsLines);});
gfsLines?.addEventListener('change',event=>{if(event.target.matches('select'))syncUniqueGfs(gfsLines)});
function formatAmount(input){const raw=input.value.replace(/,/g,'').replace(/[^0-9]/g,'');input.value=raw.replace(/\B(?=(\d{3})+(?!\d))/g,',');}
document.addEventListener('input',event=>{if(event.target.matches('.amount-input'))formatAmount(event.target)});
document.getElementById('createRequestForm')?.addEventListener('submit',event=>{const start=document.getElementById('requestStartDate'),end=document.getElementById('requestEndDate');if(start.value&&end.value&&end.value<start.value){event.preventDefault();primisAlert('End date cannot be earlier than Start date.');return;}document.querySelectorAll('#createRequestForm .amount-input').forEach(input=>input.value=input.value.replace(/,/g,''));});


(function(){
let page=1;
const esc=t=>String(t).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#39;');
const money=n=>Number(n).toLocaleString('en-US',{maximumFractionDigits:0});
const rowsAll=()=>{const t=document.getElementById('taskRequestsTable');return t?[...t.tBodies[0].querySelectorAll('tr.task-request-row')]:[]};
const filtered=()=>{const q=(document.getElementById('taskSearch')?.value||'').toLowerCase().trim();return rowsAll().filter(r=>!q||(r.dataset.search+' '+r.textContent.toLowerCase()).includes(q))};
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
 if(kind==='print'||kind==='pdf'){const w=window.open('','_blank');if(!w)return;w.document.write('<!doctype html><html><head><title>Fund Requests</title><style>body{font:12px Arial;padding:20px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:6px;text-align:left}th{background:#f1f4f8}</style></head><body><h2>Fund Requests</h2><table>'+data.map((r,i)=>'<tr>'+r.map(c=>i===0?'<th>'+esc(c)+'</th>':'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>');w.document.close();w.focus();setTimeout(()=>w.print(),300);return}
 const csv=data.map(r=>r.map(c=>'"'+c.replaceAll('"','""')+'"').join(',')).join('\n');
 const html='<html><head><meta charset="UTF-8"></head><body><table>'+data.map(r=>'<tr>'+r.map(c=>'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>';
 const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([kind==='excel'?html:'\ufeff'+csv],{type:kind==='excel'?'application/vnd.ms-excel':'text/csv;charset=utf-8'}));a.download=kind==='excel'?'fund-requests.xls':'fund-requests.csv';a.click();URL.revokeObjectURL(a.href);
};

/* Edit modal */
const editLines=document.getElementById('editGfsLines');
function editOptions(activityId,lines){
 const own={};lines.forEach(l=>{if(l.budget_id)own[l.budget_id]=(own[l.budget_id]||0)+Number(l.amount)});
 return requestGfsRows.filter(b=>String(b.activity_id)===String(activityId)).map(b=>{const bal=Number(b.balance)+(own[b.id]||0);return {id:b.id,balance:bal,label:b.description+' ---> Balance = '+money(bal)}});
}
function setHint(row){const sel=row.querySelector('select'),hint=row.querySelector('.gfs-balance-hint'),o=sel.selectedOptions[0];hint.textContent=(o&&o.value)?('Balance available for this line: '+money(o.dataset.bal||0)):''}
function addEditLine(options,budgetId,amount,removable){
 const row=document.createElement('div');row.className='row g-2 align-items-start gfs-line mb-2';
 row.innerHTML='<div class="col-md-8"><label class="form-label">GFS Code description <span class="text-danger">*</span></label><select name="budget_id[]" class="form-select" required></select><div class="form-text gfs-balance-hint"></div></div><div class="col-md-3"><label class="form-label">Fund requested <span class="text-danger">*</span></label><input name="amount_requested[]" type="text" inputmode="numeric" autocomplete="off" class="form-control amount-input" required></div><div class="col-md-1 text-end pt-4"><button class="btn btn-outline-danger edit-remove-line mt-1" type="button" title="Remove GFS line"><i class="fa fa-trash"></i></button></div>';
 const sel=row.querySelector('select');const ph=document.createElement('option');ph.value='';ph.textContent='----- Select GFS Code description -----';sel.appendChild(ph);
 options.forEach(o=>{const op=document.createElement('option');op.value=o.id;op.textContent=o.label;op.dataset.bal=o.balance;sel.appendChild(op)});
 if(budgetId)sel.value=String(budgetId);
 row.querySelector('input').value=amount?money(amount):'';
 row.querySelector('.edit-remove-line').disabled=!removable;
 editLines.appendChild(row);setHint(row);
}
function refreshRemove(){const b=editLines.querySelectorAll('.edit-remove-line');b.forEach(x=>x.disabled=b.length===1)}
document.getElementById('editRequestModal')?.addEventListener('show.bs.modal',ev=>{
 const b=ev.relatedTarget;if(!b)return;
 document.getElementById('editTaskCode').value=b.dataset.code||'';
 document.getElementById('editRequestSub').textContent=(b.dataset.code||'')+' · '+(b.dataset.resource||'');
 document.getElementById('editStartDate').value=b.dataset.start||'';document.getElementById('editEndDate').value=b.dataset.end||'';
 document.getElementById('editTaskText').value=b.dataset.task||'';
 document.getElementById('editObjective').value=b.dataset.objective||'';document.getElementById('editTarget').value=b.dataset.target||'';document.getElementById('editActivity').value=b.dataset.activity||'';
 let lines=[];try{lines=JSON.parse(b.dataset.lines||'[]')}catch(_e){}
 const fin=lines.filter(l=>l.budget_id);const sec=document.getElementById('editFinancialSection');
 sec.classList.toggle('d-none',fin.length===0);editLines.replaceChildren();
 const opts=editOptions(b.dataset.activityId,lines);editLines.dataset.activityId=b.dataset.activityId;editLines._lines=lines;
 fin.forEach(l=>addEditLine(opts,l.budget_id,l.amount,true));refreshRemove();syncUniqueGfs(editLines);
});
document.getElementById('editAddGfsLine')?.addEventListener('click',()=>{addEditLine(editOptions(editLines.dataset.activityId,editLines._lines||[]),'',0,true);refreshRemove();syncUniqueGfs(editLines)});
editLines?.addEventListener('click',ev=>{const x=ev.target.closest('.edit-remove-line');if(!x||x.disabled)return;x.closest('.gfs-line').remove();refreshRemove();syncUniqueGfs(editLines)});
editLines?.addEventListener('change',ev=>{if(ev.target.matches('select')){setHint(ev.target.closest('.gfs-line'));syncUniqueGfs(editLines)}});
document.addEventListener('input',ev=>{if(ev.target.closest('#editRequestForm')&&ev.target.matches('.amount-input'))formatAmount(ev.target)});
document.getElementById('editRequestForm')?.addEventListener('submit',ev=>{const s=document.getElementById('editStartDate'),e=document.getElementById('editEndDate');if(s.value&&e.value&&e.value<s.value){ev.preventDefault();primisAlert('End date cannot be earlier than Start date.');return}document.querySelectorAll('#editRequestForm .amount-input').forEach(i=>i.value=i.value.replace(/,/g,''))});

/* View / Review modal */
document.getElementById('taskReviewModal')?.addEventListener('show.bs.modal',ev=>{
 const b=ev.relatedTarget;if(!b)return;const set=(id,v)=>{document.getElementById(id).textContent=v};
 const review=b.dataset.mode==='submit';
 set('taskReviewModalLabel',review?'Submit Fund Request':'Fund Request Details');
 set('reviewTaskCode',b.dataset.code||'');document.getElementById('reviewTaskCodeField').value=b.dataset.code||'';
 set('reviewTaskText',b.dataset.task||'');set('reviewStart',b.dataset.start||'');set('reviewEnd',b.dataset.end||'');set('reviewDays',(b.dataset.days||'')+' day(s)');set('reviewResource',b.dataset.resource||'');set('reviewTotal',b.dataset.total||'0');
 document.getElementById('reviewObjective').value=b.dataset.objective||'';document.getElementById('reviewTarget').value=b.dataset.target||'';document.getElementById('reviewActivity').value=b.dataset.activity||'';
 const st=document.getElementById('reviewStatus');st.textContent=b.dataset.status||'';st.className='task-status-pill '+((b.dataset.status||'')==='Draft'?'is-draft':'is-submitted');
 const body=document.getElementById('reviewLines');body.replaceChildren();let lines=[];try{lines=JSON.parse(b.dataset.lines||'[]')}catch(_e){}
 lines.forEach((line,i)=>{const tr=document.createElement('tr');[String(i+1),line.gfs_label||'—',line.description,Number(line.amount).toLocaleString('en-US'),Number(line.balance).toLocaleString('en-US')].forEach((v,k)=>{const td=document.createElement('td');td.textContent=v;if(k>2)td.className='text-end task-num';if(k===1)td.className='task-num';tr.appendChild(td)});body.appendChild(tr)});
 const hist=document.getElementById('reviewHistory');hist.replaceChildren();let h=[];try{h=JSON.parse(b.dataset.history||'[]')}catch(_e){}
 h.forEach(x=>{const d=document.createElement('div');d.className='review-timeline-item is-'+String(x.action).toLowerCase().split(' ')[0];const m=document.createElement('div');m.className='review-timeline-meta';const s=document.createElement('strong');s.textContent=x.action;m.appendChild(s);m.appendChild(document.createTextNode(' · '+x.by+' · '+x.at));const t=document.createElement('div');t.className='review-timeline-text';t.textContent=x.comment;d.appendChild(m);d.appendChild(t);hist.appendChild(d)});
 document.getElementById('reviewHistoryWrap').classList.toggle('d-none',h.length===0);
 document.getElementById('reviewDecision')?.classList.toggle('d-none',!review);
 document.getElementById('reviewSubmitBtn')?.classList.toggle('d-none',!review);
 const c=document.getElementById('reviewComment');if(c){c.value='';c.classList.remove('is-invalid')}
});
document.getElementById('reviewComment')?.addEventListener('input',e=>e.target.classList.remove('is-invalid'));
['reviewSubmitBtn'].forEach(id=>document.getElementById(id)?.addEventListener('click',ev=>{const c=document.getElementById('reviewComment');if(c.value.trim()===''){ev.preventDefault();c.classList.add('is-invalid');c.focus()}}));


/* Delete / Submit confirmation */
document.getElementById('taskConfirmModal')?.addEventListener('show.bs.modal',ev=>{
 const b=ev.relatedTarget;if(!b)return;const del=b.dataset.confirmAction==='delete_request',code=b.dataset.code||'';
 document.getElementById('taskConfirmAction').value=b.dataset.confirmAction;document.getElementById('taskConfirmCode').value=code;
 document.getElementById('taskConfirmTitle').textContent=del?'Delete draft fund request?':'Submit fund request?';
 document.getElementById('taskConfirmText').textContent=del?('Fund request '+code+' and all its GFS lines will be deleted. The requested funds will be returned to the budget balances.'):('Fund request '+code+' will be sent to HoS/HoU for review and can no longer be edited or deleted.');
 const icon=document.getElementById('taskConfirmIcon');icon.className='task-confirm-icon '+(del?'is-danger':'is-success');icon.innerHTML=del?'<i class="fa fa-trash"></i>':'<i class="fa fa-paper-plane"></i>';
 const cw=document.getElementById('taskConfirmCommentWrap'),ct=document.getElementById('taskConfirmComment');cw.classList.toggle('d-none',del);ct.disabled=del;ct.required=!del;ct.value='';
 const cb=document.getElementById('taskConfirmBtn');cb.className='btn px-4 '+(del?'btn-danger':'btn-success');cb.textContent=del?'Yes, delete':'Yes, submit';
});

document.getElementById('taskConfirmForm')?.addEventListener('submit',ev=>{const ct=document.getElementById('taskConfirmComment');if(!ct.disabled&&ct.value.trim()===''){ev.preventDefault();ct.classList.add('is-invalid');ct.focus()}});
document.getElementById('taskConfirmComment')?.addEventListener('input',e=>e.target.classList.remove('is-invalid'));

/* Floating action menus so the table scroll area never clips them */
document.addEventListener('DOMContentLoaded',()=>{
 document.getElementById('taskSearch')?.addEventListener('input',()=>{page=1;render()});
 document.getElementById('taskTableSize')?.addEventListener('change',()=>{page=1;render()});
 render();
 document.querySelectorAll('.task-action-dropdown').forEach(dd=>{const btn=dd.querySelector('[data-bs-toggle="dropdown"]'),menu=dd.querySelector('.dropdown-menu');if(!btn||!menu)return;
  const place=()=>{if(!menu.classList.contains('task-floating'))return;const r=btn.getBoundingClientRect();menu.style.position='fixed';menu.style.zIndex='1090';menu.style.display='block';menu.style.margin='0';menu.style.transform='none';menu.style.inset='auto';const w=Math.max(200,menu.offsetWidth),h=menu.offsetHeight||160,left=Math.max(8,Math.min(innerWidth-w-8,r.right-w)),top=(innerHeight-r.bottom>=h+8)?r.bottom+4:Math.max(8,r.top-h-4);menu.style.left=Math.round(left)+'px';menu.style.top=Math.round(top)+'px'};
  dd.addEventListener('show.bs.dropdown',()=>{document.body.appendChild(menu);menu.classList.add('task-floating');place()});
  dd.addEventListener('shown.bs.dropdown',place);
  dd.addEventListener('hidden.bs.dropdown',()=>{menu.classList.remove('task-floating');menu.style.cssText='';dd.appendChild(menu)});
  window.addEventListener('scroll',place,true);window.addEventListener('resize',place)});
});
})();

(function(){const el=document.getElementById('deadlineCountdown');if(!el)return;const left=Number(el.dataset.secondsLeft||0),t0=performance.now(),pad=n=>String(n).padStart(2,'0');
 (function tick(){const sec=Math.max(0,Math.floor(left-(performance.now()-t0)/1000)),d=Math.floor(sec/86400),h=Math.floor(sec%86400/3600),m=Math.floor(sec%3600/60);
  el.textContent=(d>0?d+' day(s) ':'')+pad(h)+':'+pad(m)+':'+pad(sec%60);
  if(sec<=0){el.textContent='deadline reached';setTimeout(()=>location.reload(),1500);return}setTimeout(tick,1000)})();
})();

/* Restriction alert: disappears automatically once every implementation report has reached RAS */
(function(){if(!document.getElementById('implRestriction'))return;
 setInterval(()=>{fetch('task-creation.php?restriction_check=1',{credentials:'same-origin',cache:'no-store'}).then(r=>r.ok?r.json():null).then(d=>{if(d&&Number(d.pending)===0)location.reload()}).catch(()=>{})},60000);
})();
</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
