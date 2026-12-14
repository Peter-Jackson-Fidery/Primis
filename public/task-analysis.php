<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/tasks_mail.php';
require_login();

$canView    = user_can_any(['view_fund_requests_awaiting_analysis']);
$canAnalyze = user_can_any(['analyze_fund_requests']);
$canReturn  = user_can_any(['return_fund_requests_to_hos']);
$canForward = user_can_any(['forward_analyzed_fund_requests_to_ras']);
if (!$canView && !$canAnalyze && !$canReturn && !$canForward) {
    http_response_code(403); require __DIR__ . '/access-denied.php'; exit;
}
$canAct = $canAnalyze && ($canReturn || $canForward || $canAnalyze);
$userId = (int)(current_user_id() ?? 0);

function task_analysis_money($value): string { return number_format((float)$value, 0, '.', ','); }
function task_analysis_month_label(?array $month, string $fallback): string {
    if (!$month) return $fallback;
    $name = (string)($month['month_name'] ?? '');
    if ($name === '') $name = date('F', mktime(0, 0, 0, (int)$month['month'], 1));
    return $name . ', ' . (int)$month['year'];
}
/** Lock all lines of a request and make sure it is with AAS PC: Under Analysis (4) or Analyzed . to forward (5). */
function task_analysis_lock(PDO $pdo, string $taskCode): array {
    $q = $pdo->prepare('SELECT t.* FROM tasksmis_tasks t WHERE t.task_code=? ORDER BY t.id FOR UPDATE');
    $q->execute([$taskCode]); $rows = $q->fetchAll();
    if (!$rows) throw new RuntimeException('Invalid fund request: ' . $taskCode . '.');
    $sid = (int)$rows[0]['request_status'];
    foreach ($rows as $r) { if ((int)$r['request_status'] !== $sid) throw new RuntimeException('Fund request ' . $taskCode . ' has lines in different workflow stages. Contact the administrator.'); }
    if (!in_array($sid, [TASK_ST_UNDER_ANALYSIS, TASK_ST_ANALYSED], true)) throw new RuntimeException('Fund request ' . $taskCode . ' is not with AAS PC (Under Analysis / Analyzed . to forward).');
    return $rows;
}
/**
 * Save analysed amounts for every GFS line of a request. An analysed amount may be lower than, equal to or higher than the
 * requested one; it is limited only by (1) the GFS budget balance and (2) the department's available cash flow balance.
 * The GFS balance always reflects the funds reserved by the request, so the difference is debited/credited here.
 */
/** Amount a request line currently holds against its GFS budget: the analysed amount once AAS PC has analysed it, otherwise the requested amount. */
function task_analysis_reserved(array $r): float { return (float)$r['analyzed_fund'] > 0 ? (float)$r['analyzed_fund'] : (float)$r['amount_requested']; }
/** Bulk actions: record the requested amounts as the analysed amounts for lines AAS PC has not analysed yet. Budget reservation is unchanged (it already equals the requested amount). */
function task_analysis_accept_requested(PDO $pdo, array $rows): void {
    $u = $pdo->prepare('UPDATE tasksmis_tasks SET analyzed_fund=amount_requested WHERE id=? AND analyzed_fund<=0');
    foreach ($rows as $r) { if (!empty($r['budget_id'])) $u->execute([(int)$r['id']]); }
}
function task_analysis_apply_amounts(PDO $pdo, array $rows, array $posted, ?array $cashflowMonth, ?array $fy): float {
    $new = []; $newTotal = 0.0;
    foreach ($rows as $r) {
        if (empty($r['budget_id'])) continue;
        $raw = str_replace([',', ' '], '', (string)($posted[(int)$r['id']] ?? ''));
        if ($raw === '' || !preg_match('/^\d+$/', $raw)) throw new RuntimeException('Enter a valid analysed amount for every GFS line.');
        if ((float)$raw <= 0) throw new RuntimeException('The analysed amount of every GFS line must be greater than zero. Return the request to HoS/HoU if it cannot be funded.');
        $new[(int)$r['id']] = (float)$raw; $newTotal += (float)$raw;
    }
    // Lock the department's rows for the month so concurrent analyses cannot overspend the same cash flow
    $first = $rows[0];
    $pdo->prepare('SELECT id FROM tasksmis_tasks WHERE department=? AND month=? AND year=? AND financial_year=? FOR UPDATE')->execute([(int)$first['department'], (int)$first['month'], (int)$first['year'], (int)$first['financial_year']]);

    // 1) GFS budget balance (balance already excludes the amount currently reserved by this request)
    $byBudget = [];
    foreach ($rows as $r) {
        if (empty($r['budget_id'])) continue;
        $bid = (int)$r['budget_id'];
        $byBudget[$bid]['old'] = ($byBudget[$bid]['old'] ?? 0.0) + task_analysis_reserved($r);
        $byBudget[$bid]['new'] = ($byBudget[$bid]['new'] ?? 0.0) + $new[(int)$r['id']];
    }
    ksort($byBudget);
    $lock = $pdo->prepare('SELECT balance, gfs_code FROM tasksmis_budgets WHERE id=? FOR UPDATE');
    $upd = $pdo->prepare('UPDATE tasksmis_budgets SET balance=balance-? WHERE id=?');
    foreach ($byBudget as $bid => $v) {
        $lock->execute([$bid]); $b = $lock->fetch(); $balance = (float)($b['balance'] ?? 0);
        $delta = $v['new'] - $v['old'];
        if ($delta > $balance) throw new RuntimeException('The analysed amount for GFS Code ' . ($b['gfs_code'] ?? '') . ' (Tsh ' . task_analysis_money($v['new']) . '/=) exceeds the available budget balance of Tsh ' . task_analysis_money($balance + $v['old']) . '/=.');
        $byBudget[$bid]['delta'] = $delta;
    }

    // 2) Department cash flow balance for the active cash flow month and year
    if (!$cashflowMonth || !$fy) throw new RuntimeException('An active cash flow month and financial year are required to analyse fund requests.');
    $cf = $pdo->prepare('SELECT COALESCE(SUM(cashflow_amount),0) FROM tasksmis_cashflow WHERE department=? AND month=? AND year=? AND financial_year=?');
    $cf->execute([(int)$first['department'], (int)$cashflowMonth['month'], (int)$cashflowMonth['year'], (string)$fy['financial_year']]);
    $cashflow = (float)$cf->fetchColumn();
    $oc = $pdo->prepare('SELECT COALESCE(SUM(CASE WHEN request_status>=4 AND analyzed_fund>0 THEN analyzed_fund ELSE amount_requested END),0) FROM tasksmis_tasks WHERE request_status>=4 AND department=? AND month=? AND year=? AND financial_year=? AND task_code<>?');
    $oc->execute([(int)$first['department'], (int)$first['month'], (int)$first['year'], (int)$first['financial_year'], (string)$first['task_code']]);
    $availableCash = max(0.0, $cashflow - (float)$oc->fetchColumn());
    if ($newTotal > $availableCash) throw new RuntimeException('The total analysed fund (Tsh ' . task_analysis_money($newTotal) . '/=) exceeds the available cash flow balance of Tsh ' . task_analysis_money($availableCash) . '/= for the department.');

    // Apply
    $set = $pdo->prepare('UPDATE tasksmis_tasks SET analyzed_fund=? WHERE id=?');
    foreach ($new as $id => $amount) $set->execute([$amount, $id]);
    foreach ($byBudget as $bid => $v) { if (abs($v['delta']) > 0.0001) $upd->execute([$v['delta'], $bid]); }
    return $newTotal;
}
/** Returning to HoS/HoU: put the reservation back to the originally requested amounts and clear the analysis. */
function task_analysis_restore_reservation(PDO $pdo, array $rows): void {
    $byBudget = [];
    foreach ($rows as $r) {
        if (empty($r['budget_id'])) continue;
        $bid = (int)$r['budget_id'];
        $byBudget[$bid] = ($byBudget[$bid] ?? 0.0) + ((float)$r['amount_requested'] - task_analysis_reserved($r));
    }
    ksort($byBudget);
    $lock = $pdo->prepare('SELECT balance, gfs_code FROM tasksmis_budgets WHERE id=? FOR UPDATE');
    $upd = $pdo->prepare('UPDATE tasksmis_budgets SET balance=balance-? WHERE id=?');
    foreach ($byBudget as $bid => $delta) {
        $lock->execute([$bid]); $b = $lock->fetch();
        if ($delta > (float)($b['balance'] ?? 0)) throw new RuntimeException('Cannot return this request: GFS Code ' . ($b['gfs_code'] ?? '') . ' no longer has enough balance (Tsh ' . task_analysis_money((float)$b['balance']) . '/=) to restore the requested amount. Raise the analysed amount back first or free some budget.');
        if (abs($delta) > 0.0001) $upd->execute([$delta, $bid]);
    }
}
function task_analysis_comment(PDO $pdo, string $taskCode, int $userId, string $action, string $comment): void {
    $pdo->prepare('INSERT INTO tasksmis_task_comments (task_code, commented_by, action, comment) VALUES (?,?,?,?)')->execute([$taskCode, $userId > 0 ? $userId : null, $action, $comment]);
}
/**
 * One AAS PC decision on one request (inside a transaction). Status moves:
 *   analyze          Under Analysis (4)            -> Analyzed . to forward (5)   [Save Analysis]   writes analyzed_fund
 *   analyze_forward  Under Analysis (4)            -> Pending Approval (6)        [Analyze & forward to RAS]   writes analyzed_fund
 *   forward          Analyzed . to forward (5)     -> Pending Approval (6)        [Forward analyzed to RAS]
 *   return           Under Analysis (4) / Analyzed . to forward (5) -> Under Review (2)   [Return to HoS/HoU]   clears analyzed_fund
 * $amounts = amounts typed in the modal (single request); null = bulk action: the requested amounts are accepted as analysed.
 */
function task_analysis_process(PDO $pdo, string $code, string $mode, int $userId, string $comment, ?array $amounts = null, ?array $cashflowMonth = null, ?array $fy = null): void {
    $rows = task_analysis_lock($pdo, $code);
    $sid = (int)$rows[0]['request_status'];
    $analysed = $sid === TASK_ST_ANALYSED;
    if (in_array($mode, ['analyze', 'analyze_forward'], true)) {
        if ($analysed) throw new RuntimeException('Fund request ' . $code . ' has already been analysed. Forward it to RAS or return it to HoS/HoU.');
        if ($amounts !== null) task_analysis_apply_amounts($pdo, $rows, $amounts, $cashflowMonth, $fy); else task_analysis_accept_requested($pdo, $rows);
        $to = $mode === 'analyze' ? TASK_ST_ANALYSED : TASK_ST_PENDING_APPROVAL; $action = $mode === 'analyze' ? 'Analysed' : 'Forwarded to RAS';
    } elseif ($mode === 'forward') {
        if (!$analysed) throw new RuntimeException('Fund request ' . $code . ' must be analysed (Save Analysis) before it is forwarded to RAS.');
        $to = TASK_ST_PENDING_APPROVAL; $action = 'Forwarded to RAS';
    } else {   // return
        try { task_analysis_restore_reservation($pdo, $rows); } catch (RuntimeException $ex) { throw new RuntimeException('Fund request ' . $code . ': ' . $ex->getMessage()); }
        $pdo->prepare('UPDATE tasksmis_tasks SET analyzed_fund=0 WHERE task_code=?')->execute([$code]);
        $to = TASK_ST_UNDER_REVIEW; $action = 'Returned to HoS/HoU';
    }
    $pdo->prepare('UPDATE tasksmis_tasks SET request_status=? WHERE task_code=? AND request_status=?')->execute([$to, $code, $sid]);
    task_analysis_comment($pdo, $code, $userId, $action, $comment);
}

/** E-mail whoever acts next after an AAS PC action: forwarded -> RAS, returned -> HoS/HoU; "save analysis" e-mails no one. */
function task_analysis_notify(PDO $pdo, string $mode, array $codes, int $userId, string $comment): void {
    if ($mode === 'analyze') return;
    tm_notify($pdo, 'request', $mode === 'return' ? 'returned' : 'forwarded', $mode === 'return' ? TASK_ST_UNDER_REVIEW : TASK_ST_PENDING_APPROVAL, $codes, $userId, $comment);
}

$activeFY = $pdo->query("SELECT fy.id, fy.financial_year FROM financial_years fy JOIN activity_statuses s ON s.id=fy.is_active WHERE s.status='Active' ORDER BY fy.id DESC LIMIT 1")->fetch() ?: null;
$activeFYId = (int)($activeFY['id'] ?? 0);
$activeTaskMonth = $pdo->query("SELECT tm.id, tm.month, tm.year, m.month_name FROM tasksmis_month tm JOIN activity_statuses s ON s.id=tm.is_active AND s.status='Active' LEFT JOIN months m ON m.id=tm.month ORDER BY tm.year DESC, tm.month DESC, tm.id DESC LIMIT 1")->fetch() ?: null;
$activeCashflowMonth = $pdo->query("SELECT cm.id, cm.month, cm.year, m.month_name FROM tasksmis_monthly_cashflow cm JOIN activity_statuses s ON s.id=cm.is_active AND s.status='Active' LEFT JOIN months m ON m.id=cm.month ORDER BY cm.year DESC, cm.month DESC, cm.id DESC LIMIT 1")->fetch() ?: null;
$taskMonthLabel = task_analysis_month_label($activeTaskMonth, 'No active Tasks Month configured');
$cashflowMonthLabel = task_analysis_month_label($activeCashflowMonth, 'No active Cashflow Month configured');
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    // action => [workflow mode, permission needed]
    $map = ['analyze_save' => 'analyze', 'analyze_forward' => 'analyze_forward', 'forward_analyzed' => 'forward', 'analyze_return' => 'return',
            'bulk_forward' => 'forward', 'dept_analyze' => 'analyze', 'dept_analyze_forward' => 'analyze_forward', 'dept_forward_ras' => 'forward', 'dept_return' => 'return'];
    try {
        if (!isset($map[$action])) throw new RuntimeException('Unsupported action.');
        $mode = $map[$action];
        if (in_array($mode, ['analyze', 'analyze_forward'], true) && !$canAnalyze) throw new RuntimeException('You do not have permission to analyse fund requests.');
        if (in_array($mode, ['analyze_forward', 'forward'], true) && !$canForward) throw new RuntimeException('You do not have permission to forward fund requests to RAS.');
        if ($mode === 'return' && !$canReturn) throw new RuntimeException('You do not have permission to return fund requests to HoS/HoU.');
        $comment = trim((string)($_POST['comment'] ?? ''));
        if ($comment === '') throw new RuntimeException('A comment is required.');
        if (mb_strlen($comment) > 1000) throw new RuntimeException('The comment cannot exceed 1,000 characters.');
        $done = ['analyze' => 'analysed (saved)', 'analyze_forward' => 'analysed and forwarded to RAS', 'forward' => 'forwarded to RAS', 'return' => 'returned to HoS/HoU'][$mode];

        if ($action === 'bulk_forward') {   // ticked requests: only requests whose analysis has been saved can be forwarded
            $codes = array_values(array_unique(array_filter(array_map('trim', (array)($_POST['task_codes'] ?? [])), 'strlen')));
            if (!$codes) throw new RuntimeException('Select at least one analysed fund request.');
            if (count($codes) > 300) throw new RuntimeException('Select at most 300 fund requests at a time.');
            sort($codes);
            $pdo->beginTransaction();
            foreach ($codes as $code) task_analysis_process($pdo, $code, 'forward', $userId, $comment);
            $pdo->commit();
            tm_notify($pdo, 'request', 'forwarded', TASK_ST_PENDING_APPROVAL, $codes, $userId, $comment);   // e-mail RAS
            flash('success', count($codes) . ' fund request(s) were forwarded to RAS for approval.');
            redirect('task-analysis.php');
        }

        if (str_starts_with($action, 'dept_')) {   // Bulk Actions: one, several or ALL departments at once
            if (!$activeFYId || !$activeTaskMonth) throw new RuntimeException('An active financial year and Tasks Month are required.');
            $deptIds = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['departments'] ?? [])), static fn($v) => $v > 0)));
            if (!$deptIds) throw new RuntimeException('Select at least one department.');
            $marks = implode(',', array_fill(0, count($deptIds), '?'));
            $sel = $pdo->prepare("SELECT t.task_code, MIN(t.request_status) AS sid FROM tasksmis_tasks t WHERE t.request_status IN (" . TASK_ST_UNDER_ANALYSIS . "," . TASK_ST_ANALYSED . ") AND t.month=? AND t.year=? AND t.financial_year=? AND t.department IN ($marks) GROUP BY t.task_code");
            $sel->execute(array_merge([(int)$activeTaskMonth['month'], (int)$activeTaskMonth['year'], $activeFYId], $deptIds));
            $codes = []; $skipped = 0;
            foreach ($sel->fetchAll() as $c) {
                $sid = (int)$c['sid'];
                $ok = $mode === 'return' || ($mode === 'forward' ? $sid === TASK_ST_ANALYSED : $sid === TASK_ST_UNDER_ANALYSIS);
                if ($ok) $codes[] = (string)$c['task_code']; else $skipped++;
            }
            if (!$codes) throw new RuntimeException('The selected departments have no fund requests that this action can be applied to.');
            sort($codes);
            $pdo->beginTransaction();
            foreach ($codes as $code) task_analysis_process($pdo, $code, $mode, $userId, $comment);
            $pdo->commit();
            task_analysis_notify($pdo, $mode, $codes, $userId, $comment);
            flash('success', count($codes) . ' fund request(s) from ' . count($deptIds) . ' department(s) were ' . $done . '.' . ($skipped ? ' ' . $skipped . ' request(s) were not eligible for this action and were left unchanged.' : ''));
            redirect('task-analysis.php');
        }

        // single request (three-dot menu modal)
        $taskCode = trim((string)($_POST['task_code'] ?? ''));
        if ($taskCode === '') throw new RuntimeException('Select a fund request.');
        $pdo->beginTransaction();
        task_analysis_process($pdo, $taskCode, $mode, $userId, $comment, in_array($mode, ['analyze', 'analyze_forward'], true) ? (is_array($_POST['analyzed'] ?? null) ? $_POST['analyzed'] : []) : null, $activeCashflowMonth, $activeFY);
        $pdo->commit();
        task_analysis_notify($pdo, $mode, [$taskCode], $userId, $comment);
        flash('success', 'Fund request ' . $taskCode . ' was ' . $done . '.');
        redirect('task-analysis.php');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'The action could not be completed. Please try again.';
    }
}

/* ---- Requests of ALL departments for the active task month, from "Under Analysis" onwards ---- */
$requests = [];
if ($activeFYId > 0 && $activeTaskMonth) {
    $q = $pdo->prepare("SELECT t.*, rs.status AS request_status_label, rt.recource_type, d.name AS department_name, b.gfs_code, b.description AS gfs_description, b.balance AS gfs_balance, o.objective_code, o.objective_name, tg.target_code, tg.target_name, a.activity_code, a.activity_name FROM tasksmis_tasks t JOIN tasksmis_request_statuses rs ON rs.id=t.request_status JOIN tasksmis_resources_types rt ON rt.id=t.resource_type LEFT JOIN departments d ON d.id=t.department LEFT JOIN tasksmis_budgets b ON b.id=t.budget_id LEFT JOIN tasksmis_objectives o ON o.id=COALESCE(t.objective_id,b.objective_id) LEFT JOIN tasksmis_targets tg ON tg.id=COALESCE(t.target_id,b.target_id) LEFT JOIN tasksmis_activities a ON a.id=COALESCE(t.activity_id,b.activity_id) WHERE t.month=? AND t.year=? AND t.financial_year=? AND t.request_status>=4 ORDER BY d.name, t.created_at DESC, t.task_code, t.id");
    $q->execute([(int)$activeTaskMonth['month'], (int)$activeTaskMonth['year'], $activeFYId]);
    foreach ($q->fetchAll() as $r) {
        $code = (string)$r['task_code'];
        if (!isset($requests[$code])) {
            $requests[$code] = ['task_code'=>$code,'task'=>$r['task'],'weekstart'=>$r['weekstart'],'weekend'=>$r['weekend'],'status'=>$r['request_status_label'],'sid'=>(int)$r['request_status'],'resource_type'=>$r['recource_type'],
                'department_id'=>(int)$r['department'],'department'=>$r['department_name'] ?: '—',
                'objective_label'=>trim((string)($r['objective_code'] ?? '') . ' - ' . (string)($r['objective_name'] ?? '—'), ' -'),
                'target_label'=>trim((string)($r['target_code'] ?? '') . ' - ' . (string)($r['target_name'] ?? '—'), ' -'),
                'activity_label'=>trim((string)($r['activity_code'] ?? '') . ' - ' . (string)($r['activity_name'] ?? '—'), ' -'),
                'lines'=>[],'history'=>[],'total'=>0.0,'approved_total'=>0.0,'analysed_total'=>0.0,'days'=>0,'analysed'=>false];
        }
        $requests[$code]['lines'][] = ['id'=>(int)$r['id'],'has_budget'=>!empty($r['budget_id']),'description'=>$r['gfs_description'] ?: 'No financial GFS line','gfs_label'=>($r['gfs_code'] ?? '') === '' ? '—' : trim((string)($r['activity_code'] ?? '') . ' - ' . $r['gfs_code'], ' -'),'amount'=>(float)$r['amount_requested'],'analyzed'=>(float)$r['analyzed_fund'],'limit'=>!empty($r['budget_id']) ? (float)($r['gfs_balance'] ?? 0) + ((float)$r['analyzed_fund'] > 0 ? (float)$r['analyzed_fund'] : (float)$r['amount_requested']) : 0.0,'balance'=>(float)($r['balance_before'] ?? $r['gfs_balance'] ?? 0)];
        $requests[$code]['total'] += (float)$r['amount_requested'];
        $requests[$code]['analysed_total'] += (float)$r['analyzed_fund'];
        $requests[$code]['reserved_total'] = ($requests[$code]['reserved_total'] ?? 0.0) + task_analysis_reserved($r);   // what this request currently holds against cash flow
        $requests[$code]['approved_total'] += (float)$r['approved_fund'];
        $requests[$code]['days'] = (int)(new DateTimeImmutable((string)$r['weekstart']))->diff(new DateTimeImmutable((string)$r['weekend']))->format('%a') + 1;
    }
    if ($requests) {
        foreach (array_chunk(array_keys($requests), 500) as $chunk) {
            try {
                $marks = implode(',', array_fill(0, count($chunk), '?'));
                $cq = $pdo->prepare("SELECT c.task_code, c.action, c.comment, c.created_at, TRIM(CONCAT(COALESCE(e.firstname,''),' ',COALESCE(e.surname,''))) AS by_name FROM tasksmis_task_comments c LEFT JOIN users u ON u.id=c.commented_by LEFT JOIN employees e ON e.id=u.employee_id WHERE c.task_code IN ($marks) ORDER BY c.id ASC");
                $cq->execute($chunk);
                foreach ($cq->fetchAll() as $c) { if (isset($requests[$c['task_code']])) $requests[$c['task_code']]['history'][] = ['action'=>$c['action'],'comment'=>$c['comment'],'by'=>$c['by_name'] ?: '—','at'=>substr((string)$c['created_at'], 0, 16)]; }
            } catch (Throwable $e) { /* comments table not migrated yet */ }
        }
    }
}

/* ---- Summary figures + per-department summary ---- */
$awaitingCount = $analysedCount = 0; $awaitingTotal = $analysedTotal = 0.0; $departments = [];
$pendingAnalysisFund = $analysedFundSum = $forwardedCaFund = $forwardedRasFund = 0.0;
foreach ($requests as $code => $r) {
    $group = $r['sid'] >= TASK_ST_PENDING_APPROVAL ? 'forwarded' : ($r['sid'] === TASK_ST_ANALYSED ? 'analysed' : 'pending');   // status-based: one bucket per request
    $requests[$code]['group'] = $group;
    if ($group === 'pending') $pendingAnalysisFund += $r['total']; else $analysedFundSum += $r['analysed_total'];
    if ($group === 'forwarded') $forwardedRasFund += $r['analysed_total'];
    if ($r['sid'] >= TASK_ST_UNDER_PAYMENT) $forwardedCaFund += $r['approved_total'];   // forwarded to the Chief Accountant
    $did = $r['department_id'];
    if (!isset($departments[$did])) $departments[$did] = ['id'=>$did,'name'=>$r['department'],'awaiting'=>0,'awaiting_total'=>0.0,'analysed_total'=>0.0,'requested'=>0.0,'cashflow'=>0.0,'pend_cnt'=>0,'ana_cnt'=>0,'pend_fund'=>0.0,'ana_fund'=>0.0];
    if ($group !== 'forwarded') {
        $awaitingCount++; $awaitingTotal += $r['total']; $analysedTotal += $r['analysed_total']; $departments[$did]['awaiting']++; $departments[$did]['awaiting_total'] += $r['total']; $departments[$did]['analysed_total'] += $r['analysed_total'];
        if ($group === 'analysed') { $analysedCount++; $departments[$did]['ana_cnt']++; $departments[$did]['ana_fund'] += $r['analysed_total']; } else { $departments[$did]['pend_cnt']++; $departments[$did]['pend_fund'] += $r['total']; }
    }
}
foreach ($requests as $r) { $departments[$r['department_id']]['analysed_all'] = ($departments[$r['department_id']]['analysed_all'] ?? 0.0) + $r['analysed_total']; }
if ($activeFYId > 0 && $activeTaskMonth) {
    // requested = what departments asked for; committed = what is actually reserved against cash flow (analysed once with AAS PC)
    $dq = $pdo->prepare('SELECT t.department, COALESCE(SUM(CASE WHEN t.request_status>=4 THEN t.amount_requested ELSE 0 END),0) AS requested, COALESCE(SUM(CASE WHEN t.request_status>=4 THEN (CASE WHEN t.analyzed_fund>0 THEN t.analyzed_fund ELSE t.amount_requested END) ELSE 0 END),0) AS committed FROM tasksmis_tasks t WHERE t.month=? AND t.year=? AND t.financial_year=? GROUP BY t.department');
    $dq->execute([(int)$activeTaskMonth['month'], (int)$activeTaskMonth['year'], $activeFYId]);
    foreach ($dq->fetchAll() as $r) { $did = (int)$r['department']; if (isset($departments[$did])) { $departments[$did]['requested'] = (float)$r['requested']; $departments[$did]['committed'] = (float)$r['committed']; } }
}
if ($activeFY && $activeCashflowMonth && $departments) {
    $cq = $pdo->prepare('SELECT department, COALESCE(SUM(cashflow_amount),0) AS total FROM tasksmis_cashflow WHERE month=? AND year=? AND financial_year=? GROUP BY department');
    $cq->execute([(int)$activeCashflowMonth['month'], (int)$activeCashflowMonth['year'], (string)$activeFY['financial_year']]);
    foreach ($cq->fetchAll() as $r) { $did = (int)$r['department']; if (isset($departments[$did])) $departments[$did]['cashflow'] = (float)$r['total']; }
}
// Cash flow limit for each request = department cash flow minus what the department's OTHER requests already commit
foreach ($requests as $code => $r) {
    $d = $departments[$r['department_id']] ?? ['cashflow'=>0.0,'committed'=>0.0];
    $requests[$code]['cash_limit'] = max(0.0, (float)$d['cashflow'] - ((float)($d['committed'] ?? 0.0) - ($r['reserved_total'] ?? 0.0)));
}
// All departments: fund submitted to AAS PC (Under Analysis onwards) and total OC cashflow for the active months
$stPendingAn = fund_card_state($analysedFundSum, $analysedFundSum + $pendingAnalysisFund, ['none' => 'Nothing to analyse', 'danger' => 'Awaiting analysis', 'warning' => 'Partly analysed', 'success' => 'All analysed']);
$stAnalysed = fund_card_state($analysedFundSum, $analysedFundSum + $pendingAnalysisFund, ['none' => 'Nothing analysed', 'danger' => 'Nothing analysed yet', 'warning' => 'Partly analysed', 'success' => 'All analysed']);
$stFwdRas = fund_card_state($forwardedRasFund, $analysedFundSum, ['none' => 'Nothing to forward', 'danger' => 'Not forwarded to RAS yet', 'warning' => 'Partly forwarded to RAS', 'success' => 'All forwarded to RAS']);
$stFwdCa = fund_card_state($forwardedCaFund, $forwardedRasFund, ['none' => 'Nothing to forward', 'danger' => 'Not forwarded to CA yet', 'warning' => 'Partly forwarded to CA', 'success' => 'All forwarded to CA']);
$totalSubmitted = 0.0; $analysedAll = 0.0; foreach ($requests as $r) { $totalSubmitted += $r['total']; $analysedAll += $r['analysed_total']; }
$monthlyCashflowAll = 0.0; $committedAll = 0.0;
if ($activeFYId > 0 && $activeTaskMonth) {
    $ca = $pdo->prepare('SELECT COALESCE(SUM(CASE WHEN request_status>=4 AND analyzed_fund>0 THEN analyzed_fund ELSE amount_requested END),0) FROM tasksmis_tasks WHERE month=? AND year=? AND financial_year=? AND request_status>=4');
    $ca->execute([(int)$activeTaskMonth['month'], (int)$activeTaskMonth['year'], $activeFYId]);
    $committedAll = (float)$ca->fetchColumn();
}
if ($activeFY && $activeCashflowMonth) {
    $cf = $pdo->prepare('SELECT COALESCE(SUM(cashflow_amount),0) FROM tasksmis_cashflow WHERE month=? AND year=? AND financial_year=?');
    $cf->execute([(int)$activeCashflowMonth['month'], (int)$activeCashflowMonth['year'], (string)$activeFY['financial_year']]);
    $monthlyCashflowAll = (float)$cf->fetchColumn();
}
$availableCashflowAll = $monthlyCashflowAll - $totalSubmitted;   // Monthly OC Cashflow - Total Fund Requested (AAS PC stage or later); can be negative
uasort($departments, static fn($a, $b) => strcasecmp($a['name'], $b['name']));
// requests still needing AAS PC action first
uasort($requests, static fn($a, $b) => ($a['group'] === 'forwarded' ? 1 : 0) <=> ($b['group'] === 'forwarded' ? 1 : 0));

$title = 'Task Requests — Analysis';
require_once __DIR__ . '/../includes/header.php';
$th = '<th>S/No.</th><th>Department</th><th>Task</th><th>Period</th><th>GFS code description</th><th class="text-end">Fund requested</th><th class="text-end">Analysed</th><th class="text-end">Balance</th><th class="text-center">Action</th>';
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame task-requests-frame task-creation-page task-review-page task-analysis-page">
    <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end"><?php if ($canAnalyze || $canForward || $canReturn): ?><div class="page-actions d-flex flex-wrap gap-2"><button type="button" class="btn btn-primary" id="deptForwardOpen" data-bs-toggle="modal" data-bs-target="#deptForwardModal"<?= $awaitingCount ? '' : ' disabled' ?>><i class="fa fa-tasks me-1"></i>Bulk Actions</button></div><?php endif; ?></div>
    <?php foreach (flashes() as $flash): ?><div class="alert alert-<?= e((string)$flash['type']) ?> alert-dismissible fade show" role="alert"><?= e((string)$flash['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endforeach; ?>
    <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endforeach; ?>
    <?php if (!$activeFY): ?><div class="alert alert-warning">No active financial year is configured.</div><?php endif; ?>
    <?php if (!$activeTaskMonth): ?><div class="alert alert-warning">No active Tasks Month is configured. Configure the active month and year under Task Management → Configurations → Tasks Month.</div><?php endif; ?>

    <div class="task-request-summary alert mb-3 text-center" role="status">
        <div class="task-summary-title"><i class="fa fa-line-chart me-2" aria-hidden="true"></i>Analysis Summary · <?= e($taskMonthLabel) ?></div>
        <div class="task-summary-grid">
            <div class="task-summary-item"><span class="task-summary-label">Total Fund Requested · <?= e($taskMonthLabel) ?></span><strong>Tsh <?= task_analysis_money($totalSubmitted) ?>/=</strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Monthly OC Cashflow · <?= e($cashflowMonthLabel) ?></span><strong>Tsh <?= task_analysis_money($monthlyCashflowAll) ?>/=</strong></div>
            <div class="task-summary-item <?= $availableCashflowAll < 0 ? 'fund-danger' : '' ?>"><span class="task-summary-label">Available OC Cashflow Balance</span><strong>Tsh <?= task_analysis_money($availableCashflowAll) ?>/=</strong></div>
            <div class="task-summary-item <?= $stPendingAn['class'] ?>"><span class="task-summary-label">Total fund pending analysis</span><strong>Tsh <?= task_analysis_money($pendingAnalysisFund) ?>/=</strong></div>
            <div class="task-summary-item <?= $stAnalysed['class'] ?>"><span class="task-summary-label">Total analysed fund</span><strong>Tsh <?= task_analysis_money($analysedFundSum) ?>/=</strong></div>
            <div class="task-summary-item <?= $stFwdRas['class'] ?>"><span class="task-summary-label">Total fund forwarded to RAS</span><strong>Tsh <?= task_analysis_money($forwardedRasFund) ?>/=</strong></div>
            <div class="task-summary-item <?= $stFwdCa['class'] ?>"><span class="task-summary-label">Total fund forwarded to CA</span><strong>Tsh <?= task_analysis_money($forwardedCaFund) ?>/=</strong></div>
        </div>
    </div>

    <?php if ($departments): ?>
    <div class="analysis-dept-card mb-3">
        <button class="analysis-dept-toggle" type="button" data-bs-toggle="collapse" data-bs-target="#analysisDeptBody" aria-expanded="true" aria-controls="analysisDeptBody"><span><i class="fa fa-building-o me-2"></i>Department summary <span class="text-muted fw-normal">(<?= count($departments) ?> departments)</span></span><i class="fa fa-chevron-down"></i></button>
        <div class="collapse show" id="analysisDeptBody"><div class="analysis-dept-scroll" tabindex="0" aria-label="Department summary, scrollable"><table class="table table-sm align-middle mb-0 analysis-dept-table"><thead><tr><th style="width:60px">S/NO</th><th>Department</th><th class="text-end">Cashflow</th><th class="text-end">Fund requested</th><th class="text-end">Available Cashflow Balance</th><th class="text-end">Analysed Fund</th><th class="text-center">Show</th></tr></thead><tbody>
        <?php $dn = 0; foreach ($departments as $dp): $dn++; $avail = $dp['cashflow'] - $dp['requested']; ?>
            <tr><td><?= $dn ?></td><td><?= e($dp['name']) ?></td><td class="text-end task-num"><?= task_analysis_money($dp['cashflow']) ?></td><td class="text-end task-num"><?= task_analysis_money($dp['requested']) ?></td><td class="text-end task-num<?= $avail < 0 ? ' num-negative' : '' ?>"><?= task_analysis_money($avail) ?></td><td class="text-end task-num"><?= task_analysis_money($dp['analysed_all'] ?? 0) ?></td><td class="text-center"><button type="button" class="btn btn-sm btn-outline-primary analysis-dept-filter" data-dept="<?= (int)$dp['id'] ?>" title="Show only this department's requests"><i class="fa fa-filter"></i></button></td></tr>
        <?php endforeach; ?>
        </tbody></table></div></div>
    </div>
    <?php endif; ?>

    <div class="dt-toolbar d-flex justify-content-between align-items-center gap-3 flex-wrap mb-2"><div class="dt-buttons"><button type="button" class="dt-btn" onclick="primisTaskExport('copy')">Copy</button><button type="button" class="dt-btn" onclick="primisTaskExport('csv')">CSV</button><button type="button" class="dt-btn" onclick="primisTaskExport('excel')">Excel</button><button type="button" class="dt-btn" onclick="primisTaskExport('pdf')">PDF</button><button type="button" class="dt-btn" onclick="primisTaskExport('print')">Print</button></div></div>
    <div class="row g-2 mb-3"><div class="col-lg-5"><input class="form-control" id="taskSearch" placeholder="Search"></div><div class="col-lg-4"><select class="form-select" id="taskDeptFilter" aria-label="Filter by department"><option value="">All departments</option><?php foreach ($departments as $dp): ?><option value="<?= (int)$dp['id'] ?>"><?= e($dp['name']) ?></option><?php endforeach; ?></select></div><div class="col-lg-3"><select class="form-select" id="taskStatusFilter" aria-label="Filter by status"><option value="open" selected>All awaiting AAS PC</option><option value="pending">Not yet reviewed by AAS PC</option><option value="analysed">Reviewed / analysed by AAS PC</option><option value="adjusted">Analysed fund differs from requested</option><option value="forwarded">Forwarded to RAS</option><option value="all">All requests</option></select></div></div>
    <div class="table-responsive user-table-responsive task-table-scroll">
        <table class="table align-middle table-hover task-grouped-table" id="taskRequestsTable">
            <colgroup><col class="tg-sn"><col class="tg-dept"><col class="tg-task"><col class="tg-period"><col class="tg-desc"><col class="tg-amt"><col class="tg-amt"><col class="tg-amt"><col class="tg-action"></colgroup>
            <thead><tr><?= $th ?></tr></thead>
            <tbody>
            <?php foreach ($requests as $request): $group = $request['group']; $awaiting = in_array($request['sid'], [TASK_ST_UNDER_ANALYSIS, TASK_ST_ANALYSED], true);
                $pillClass = $group === 'forwarded' ? 'is-submitted' : ($group === 'analysed' ? 'is-analysed' : 'is-draft');
                $pillText = $request['status'];
                $adjusted = $request['analysed_total'] > 0 && abs($request['analysed_total'] - $request['total']) > 0.001;   // only once AAS PC has analysed it
                $attrs = 'data-bs-toggle="modal" data-bs-target="#taskReviewModal" data-task="' . e($request['task']) . '" data-code="' . e($request['task_code']) . '" data-department="' . e($request['department']) . '" data-start="' . e($request['weekstart']) . '" data-end="' . e($request['weekend']) . '" data-days="' . (int)$request['days'] . '" data-status="' . e($request['status']) . '" data-resource="' . e($request['resource_type']) . '" data-objective="' . e($request['objective_label']) . '" data-target="' . e($request['target_label']) . '" data-activity="' . e($request['activity_label']) . '" data-total="' . task_analysis_money($request['total']) . '" data-analysed-total="' . task_analysis_money($request['analysed_total']) . '" data-group="' . e($group) . '" data-cash-limit="' . (float)$request['cash_limit'] . '" data-lines="' . e(json_encode($request['lines'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) . '" data-history="' . e(json_encode($request['history'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) . '"'; ?>
                <tr class="task-request-row" data-code="<?= e($request['task_code']) ?>" data-status="<?= e($request['status']) ?>" data-group="<?= e($group) ?>" data-adjusted="<?= $adjusted ? 1 : 0 ?>" data-dept="<?= (int)$request['department_id'] ?>" data-dept-name="<?= e($request['department']) ?>" data-analysed-total="<?= (float)$request['analysed_total'] ?>" data-search="<?= e(strtolower($request['task_code'].' '.$request['task'].' '.$request['department'].' '.$request['status'].' '.$request['resource_type'].' '.$request['objective_label'].' '.$request['target_label'].' '.$request['activity_label'].' '.implode(' ', array_column($request['lines'],'description')))) ?>">
                    <td class="task-serial"></td>
                    <td class="task-dept-cell"><?= e($request['department']) ?></td>
                    <td class="task-info-cell"><div class="fw-semibold task-name"><?= e($request['task']) ?></div><div class="small text-muted task-code-line"><?= e($request['task_code']) ?></div><div class="mt-1"><span class="task-status-pill <?= $pillClass ?>"><?= e($pillText) ?></span></div></td>
                    <td class="task-period"><span class="task-start"><?= e($request['weekstart']) ?></span><br><span class="task-end"><?= e($request['weekend']) ?></span><div class="small text-muted"><span class="task-days"><?= (int)$request['days'] ?></span> day(s)</div></td>
                    <td colspan="4" class="task-stack-cell"><div class="task-stack"><?php foreach ($request['lines'] as $line): ?><div class="task-stack-line" data-desc="<?= e($line['description']) ?>" data-amount="<?= task_analysis_money($line['amount']) ?>" data-analysed="<?= task_analysis_money($line['analyzed']) ?>" data-balance="<?= task_analysis_money($line['balance']) ?>"><div class="task-line-desc"><?= e($line['description']) ?></div><div class="task-line-amt"><?= task_analysis_money($line['amount']) ?></div><div class="task-line-amt<?= abs($line['analyzed'] - $line['amount']) > 0.001 ? ' is-adjusted' : '' ?>"><?= task_analysis_money($line['analyzed']) ?></div><div class="task-line-amt"><?= task_analysis_money($line['balance']) ?></div></div><?php endforeach; ?><div class="task-stack-line task-total-line"><div class="task-line-desc text-end">Total</div><div class="task-line-amt"><?= task_analysis_money($request['total']) ?></div><div class="task-line-amt<?= $adjusted ? ' is-adjusted' : '' ?>"><?= task_analysis_money($request['analysed_total']) ?></div><div class="task-line-amt"><?= task_analysis_money(array_sum(array_column($request['lines'],'balance'))) ?></div></div></div></td>
                    <td class="task-action-cell">
                        <div class="dropdown task-action-dropdown">
                            <button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for <?= e($request['task_code']) ?>"><i class="fa fa-ellipsis-v"></i></button>
                            <ul class="dropdown-menu dropdown-menu-end task-action-menu">
                                <li class="task-menu-head"><?= e($request['task_code']) ?></li>
                                <li><button class="dropdown-item task-act-view" type="button" data-mode="view" <?= $attrs ?>><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</button></li>
                                <?php if ($awaiting && $canAct): ?><li><button class="dropdown-item task-act-review" type="button" data-mode="analyze" <?= $attrs ?>><span class="task-act-icon"><i class="fa fa-calculator"></i></span>Analyze</button></li><?php endif; ?>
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
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><small class="text-muted" id="taskTableInfo"></small><div class="btn-group" id="taskTablePages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="taskTableSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div></div>

<div class="modal fade" id="taskReviewModal" tabindex="-1" aria-labelledby="taskReviewModalLabel" aria-hidden="true"><div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable task-request-modal-dialog"><div class="modal-content task-view-content"><form method="post" id="taskReviewForm"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="task_code" id="reviewTaskCodeField">
<div class="modal-header task-view-header"><div class="task-view-heading"><span class="task-view-icon"><i class="fa fa-calculator"></i></span><div><h2 class="modal-title fs-5 mb-1" id="taskReviewModalLabel">Fund Request Details</h2><div class="task-view-code" id="reviewTaskCode"></div></div></div><div class="d-flex align-items-center gap-2"><span class="task-status-pill" id="reviewStatus"></span><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div></div>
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
<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mt-3 mb-2"><div class="task-view-label mb-0">GFS Code descriptions</div><button type="button" class="btn btn-sm btn-outline-primary d-none" id="reviewCopyRequested"><i class="fa fa-files-o me-1"></i>Use requested amounts</button></div>
<div class="table-responsive task-view-table-wrap"><table class="table align-middle mb-0 task-view-table"><thead><tr><th style="width:44px">#</th><th>GFS Code</th><th>GFS Code description</th><th class="text-end">Fund requested</th><th class="text-end">Balance</th><th class="text-end" style="min-width:150px">Analysed fund</th></tr></thead><tbody id="reviewLines"></tbody><tfoot><tr><th colspan="3" class="text-end">Total</th><th class="text-end" id="reviewTotal"></th><th></th><th class="text-end" id="reviewAnalysedTotal"></th></tr></tfoot></table></div>
<div class="small text-muted mt-2">Balance is the GFS budget balance before this fund was requested. The analysed fund may be lower than, equal to or higher than the requested amount, but cannot exceed the GFS budget balance or the department's available cash flow balance.</div>
<div id="reviewCashInfo" class="review-cash-info d-none"></div>
<div id="reviewHistoryWrap" class="mt-3 d-none"><div class="task-view-label mb-2">Comments &amp; history</div><div class="review-timeline" id="reviewHistory"></div></div>
<?php if ($canAct): ?>
<div id="reviewDecision" class="review-decision d-none"><div class="review-decision-title"><i class="fa fa-calculator me-2"></i>Your analysis decision</div>
<div class="dept-action-switch dept-action-switch-4" id="reviewActionSwitch" role="group" aria-label="Choose the action">
<?php if ($canAnalyze): ?><button type="button" class="dept-switch-btn approve" data-action="analyze_save"><i class="fa fa-check me-1"></i>Save Analysis</button><?php endif; ?>
<?php if ($canAnalyze && $canForward): ?><button type="button" class="dept-switch-btn forward" data-action="analyze_forward"><i class="fa fa-paper-plane me-1"></i>Analyze &amp; forward to RAS</button><?php endif; ?>
<?php if ($canForward): ?><button type="button" class="dept-switch-btn forward" data-action="forward_analyzed"><i class="fa fa-share me-1"></i>Forward analyzed to RAS</button><?php endif; ?>
<?php if ($canReturn): ?><button type="button" class="dept-switch-btn return" data-action="analyze_return"><i class="fa fa-rotate-left me-1"></i>Return to HoS/HoU</button><?php endif; ?>
</div>
<input type="hidden" name="action" id="reviewActionField" value="">
<p class="small text-muted mb-2" id="reviewActionHelp"></p>
<label for="reviewComment" class="form-label fw-semibold">Analysis comment <span class="text-danger">*</span></label><textarea class="form-control" id="reviewComment" name="comment" rows="3" maxlength="1000" placeholder="Write your analysis comment..."></textarea><div class="invalid-feedback">An analysis comment is required.</div></div>
<?php endif; ?>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Close</button>
<?php if ($canAct): ?><button type="submit" class="btn btn-primary px-4 d-none" id="reviewSubmitBtn">Confirm</button><?php endif; ?></div>
</form></div></div></div>

<?php if ($canAnalyze || $canForward || $canReturn): ?>
<div class="modal fade" id="deptForwardModal" tabindex="-1" aria-labelledby="deptForwardTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content task-confirm-content" id="deptModalContent"><form method="post" id="deptForwardForm"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" id="deptActionField" value="">
<div class="modal-header border-0 pb-0"><div><h2 class="h5 mb-1" id="deptForwardTitle"><i class="fa fa-tasks me-2 text-primary"></i>Bulk Actions</h2><div class="small text-muted">Applies to the requests that are Under Analysis for the selected departments in <?= e($taskMonthLabel) ?>.</div></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
<div class="dept-action-switch dept-action-switch-4" role="group" aria-label="Choose the action">
<?php if ($canAnalyze): ?><button type="button" class="dept-switch-btn approve" data-action="dept_analyze"><i class="fa fa-check me-1"></i>Save Analysis</button><?php endif; ?>
<?php if ($canAnalyze && $canForward): ?><button type="button" class="dept-switch-btn forward" data-action="dept_analyze_forward"><i class="fa fa-paper-plane me-1"></i>Analyze &amp; forward to RAS</button><?php endif; ?>
<?php if ($canForward): ?><button type="button" class="dept-switch-btn forward" data-action="dept_forward_ras"><i class="fa fa-share me-1"></i>Forward analyzed to RAS</button><?php endif; ?>
<?php if ($canReturn): ?><button type="button" class="dept-switch-btn return" data-action="dept_return"><i class="fa fa-rotate-left me-1"></i>Return to HoS/HoU</button><?php endif; ?>
</div>
<p class="small text-muted mb-2" id="deptActionHelp"></p>
<div class="dept-forward-all"><label class="d-flex align-items-center gap-2 mb-0"><input type="checkbox" class="form-check-input mt-0" id="deptSelectAll" checked><span class="fw-semibold">All departments</span></label><span class="small text-muted" id="deptForwardTotals"></span></div>
<div class="dept-forward-list">
<?php foreach ($departments as $dp): if ($dp['pend_cnt'] < 1 && $dp['ana_cnt'] < 1) continue; ?>
<label class="dept-forward-item"><input type="checkbox" class="form-check-input dept-forward-check" name="departments[]" value="<?= (int)$dp['id'] ?>" data-pending="<?= (int)$dp['pend_cnt'] ?>" data-analysed="<?= (int)$dp['ana_cnt'] ?>" data-pending-fund="<?= (float)$dp['pend_fund'] ?>" data-analysed-fund="<?= (float)$dp['ana_fund'] ?>" checked><span class="dept-forward-name"><?= e($dp['name']) ?></span><span class="dept-forward-meta"></span></label>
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

.task-analysis-page .task-summary-grid{grid-template-columns:repeat(auto-fit,minmax(200px,1fr))}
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
const num=v=>Number(String(v||'').replace(/,/g,''))||0;
const rowsAll=()=>{const t=document.getElementById('taskRequestsTable');return t?[...t.tBodies[0].querySelectorAll('tr.task-request-row')]:[]};
const filtered=()=>{const q=(document.getElementById('taskSearch')?.value||'').toLowerCase().trim(),g=document.getElementById('taskStatusFilter')?.value||'all',d=document.getElementById('taskDeptFilter')?.value||'';
 return rowsAll().filter(r=>(g==='all'||(g==='open'?r.dataset.group!=='forwarded':(g==='adjusted'?(r.dataset.group!=='forwarded'&&r.dataset.adjusted==='1'):r.dataset.group===g)))&&(!d||r.dataset.dept===d)&&(!q||(r.dataset.search+' '+r.textContent.toLowerCase()).includes(q)))};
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
 const data=[['S/No.','Department','Task code','Task','Status','Start date','End date','No of days','GFS code description','Fund requested','Analysed','Balance (before request)']];
 filtered().forEach((r,i)=>{
  const name=r.querySelector('.task-name').textContent.trim(),s=r.querySelector('.task-start').textContent.trim(),e=r.querySelector('.task-end').textContent.trim(),d=r.querySelector('.task-days').textContent.trim(),st=r.querySelector('.task-status-pill').textContent.trim();
  r.querySelectorAll('.task-stack-line[data-desc]').forEach((l,j)=>data.push([j===0?String(i+1):'',j===0?r.dataset.deptName:'',j===0?r.dataset.code:'',j===0?name:'',j===0?st:'',j===0?s:'',j===0?e:'',j===0?d:'',l.dataset.desc,l.dataset.amount,l.dataset.analysed,l.dataset.balance]));
 });
 if(kind==='copy'){navigator.clipboard?.writeText(data.map(r=>r.join('\t')).join('\n'));return}
 if(kind==='print'||kind==='pdf'){const w=window.open('','_blank');if(!w)return;w.document.write('<!doctype html><html><head><title>Fund Requests Analysis</title><style>body{font:11px Arial;padding:20px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:5px;text-align:left}th{background:#f1f4f8}</style></head><body><h2>Fund Requests Analysis</h2><table>'+data.map((r,i)=>'<tr>'+r.map(c=>i===0?'<th>'+esc(c)+'</th>':'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>');w.document.close();w.focus();setTimeout(()=>w.print(),300);return}
 const csv=data.map(r=>r.map(c=>'"'+c.replaceAll('"','""')+'"').join(',')).join('\n');
 const html='<html><head><meta charset="UTF-8"></head><body><table>'+data.map(r=>'<tr>'+r.map(c=>'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>';
 const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([kind==='excel'?html:'\ufeff'+csv],{type:kind==='excel'?'application/vnd.ms-excel':'text/csv;charset=utf-8'}));a.download=kind==='excel'?'fund-requests-analysis.xls':'fund-requests-analysis.csv';a.click();URL.revokeObjectURL(a.href);
};

/* Four decision buttons on top; buttons that do not fit the request's state are disabled */
let analysisState='pending';
const anCfg={
 analyze_save:{label:'Save Analysis',icon:'fa-check',cls:'btn-primary',help:'Save your analysis. Adjust the analysed fund of any GFS line first (up to its budget balance and the department cash flow limit).',ok:s=>s==='pending',validate:true},
 analyze_forward:{label:'Analyze & forward to RAS',icon:'fa-paper-plane',cls:'btn-success',help:'Save the analysis shown above and forward the request to RAS for approval.',ok:s=>s==='pending',validate:true},
 forward_analyzed:{label:'Forward analyzed to RAS',icon:'fa-share',cls:'btn-success',help:'This request has already been analysed. Forward it to RAS with its saved analysed amounts.',ok:s=>s==='analysed',validate:false},
 analyze_return:{label:'Return to HoS/HoU',icon:'fa-rotate-left',cls:'btn-danger',help:'The request goes back to HoS/HoU for review. Analysed amounts are cleared and reserved budget is restored to the requested amounts.',ok:()=>true,validate:false}};
function setAnalysisAction(a){const cfg=anCfg[a],f=document.getElementById('reviewActionField'),sub=document.getElementById('reviewSubmitBtn');if(!cfg||!f||!sub)return;
 f.value=a;document.getElementById('reviewActionHelp').textContent=cfg.help;document.getElementById('taskReviewForm').noValidate=!cfg.validate;
 document.querySelectorAll('#reviewActionSwitch .dept-switch-btn').forEach(b=>b.classList.toggle('is-active',b.dataset.action===a));
 sub.className='btn px-4 '+cfg.cls;sub.innerHTML='<i class="fa '+cfg.icon+' me-1"></i>'+cfg.label}
function applyAnalysisState(){let first=null;
 document.querySelectorAll('#reviewActionSwitch .dept-switch-btn').forEach(b=>{const ok=anCfg[b.dataset.action].ok(analysisState);b.disabled=!ok;b.title=ok?'':'Not available for this request';if(ok&&!first)first=b});
 if(first)setAnalysisAction(first.dataset.action)}
document.querySelectorAll('#reviewActionSwitch .dept-switch-btn').forEach(b=>b.addEventListener('click',()=>setAnalysisAction(b.dataset.action)));

/* View / Analyze modal */
function sumAnalysed(){let t=0;document.querySelectorAll('#reviewLines .analysis-amount-input').forEach(i=>t+=num(i.value));return t}
function formatInput(i){const raw=i.value.replace(/[^0-9]/g,'');i.value=raw?Number(raw).toLocaleString('en-US'):''}
document.getElementById('taskReviewModal')?.addEventListener('show.bs.modal',ev=>{
 const b=ev.relatedTarget;if(!b)return;const set=(id,v)=>{document.getElementById(id).textContent=v};
 const analyze=b.dataset.mode==='analyze';
 set('taskReviewModalLabel',analyze?'Analyze Fund Request':'Fund Request Details');
 set('reviewTaskCode',b.dataset.code||'');document.getElementById('reviewTaskCodeField').value=b.dataset.code||'';
 set('reviewTaskText',b.dataset.task||'');set('reviewStart',b.dataset.start||'');set('reviewEnd',b.dataset.end||'');set('reviewDays',(b.dataset.days||'')+' day(s)');set('reviewResource',b.dataset.resource||'');set('reviewTotal',b.dataset.total||'0');
 document.getElementById('reviewDepartment').value=b.dataset.department||'';document.getElementById('reviewObjective').value=b.dataset.objective||'';document.getElementById('reviewTarget').value=b.dataset.target||'';document.getElementById('reviewActivity').value=b.dataset.activity||'';
 const st=document.getElementById('reviewStatus');st.textContent=b.dataset.status||'';st.className='task-status-pill '+(b.dataset.group==='pending'?'is-draft':(b.dataset.group==='analysed'?'is-analysed':'is-submitted'));
 const body=document.getElementById('reviewLines');body.replaceChildren();let lines=[];try{lines=JSON.parse(b.dataset.lines||'[]')}catch(_e){}
 const showAnalysed=true;
 const useStored=(b.dataset.group||'pending')!=='pending';
 lines.forEach((line,i)=>{const tr=document.createElement('tr');
  [String(i+1),line.gfs_label||'—',line.description,money(line.amount),money(line.balance)].forEach((v,k)=>{const td=document.createElement('td');td.textContent=v;if(k>2)td.className='text-end task-num';if(k===1)td.className='task-num';tr.appendChild(td)});
  const td=document.createElement('td');td.className='text-end task-num';
  if(analyze&&line.has_budget){const inp=document.createElement('input');inp.type='text';inp.inputMode='numeric';inp.autocomplete='off';inp.required=true;inp.className='form-control form-control-sm analysis-amount-input';inp.name='analyzed['+line.id+']';inp.dataset.max=line.limit;inp.dataset.requested=line.amount;inp.value=money((useStored||Number(line.analyzed)>0)?line.analyzed:line.amount);if(useStored)inp.readOnly=true;td.appendChild(inp);const hint=document.createElement('div');hint.className='analysis-limit-hint';hint.textContent='Max '+money(line.limit)+' (budget balance)';td.appendChild(hint)}
  else td.textContent=showAnalysed?money(line.analyzed):'—';
  tr.appendChild(td);body.appendChild(tr)});
 cashLimit=Number(b.dataset.cashLimit||0);
 const tot=()=>{if(analyze)validateAmounts();else{set('reviewAnalysedTotal',money(lines.reduce((a,l)=>a+Number(l.analyzed),0)));document.getElementById('reviewCashInfo')?.classList.add('d-none')}};tot();
 document.getElementById('reviewCopyRequested')?.classList.toggle('d-none',!analyze||useStored);
 const hist=document.getElementById('reviewHistory');hist.replaceChildren();let h=[];try{h=JSON.parse(b.dataset.history||'[]')}catch(_e){}
 h.forEach(x=>{const d=document.createElement('div');d.className='review-timeline-item is-'+String(x.action).toLowerCase().split(' ')[0];const m=document.createElement('div');m.className='review-timeline-meta';const s=document.createElement('strong');s.textContent=x.action;m.appendChild(s);m.appendChild(document.createTextNode(' · '+x.by+' · '+x.at));const t=document.createElement('div');t.className='review-timeline-text';t.textContent=x.comment;d.appendChild(m);d.appendChild(t);hist.appendChild(d)});
 document.getElementById('reviewHistoryWrap').classList.toggle('d-none',h.length===0);
 document.getElementById('reviewDecision')?.classList.toggle('d-none',!analyze);
 document.getElementById('reviewSubmitBtn')?.classList.toggle('d-none',!analyze);if(analyze){analysisState=b.dataset.group||'pending';applyAnalysisState()}
 const c=document.getElementById('reviewComment');if(c){c.value='';c.classList.remove('is-invalid')}
});
let cashLimit=0;
function validateAmounts(){
 const inputs=[...document.querySelectorAll('#reviewLines .analysis-amount-input')];let total=0,first=null;
 inputs.forEach(i=>{const v=num(i.value);total+=v;first=first||i;const max=Number(i.dataset.max),over=v>max;
  i.setCustomValidity(over?'The analysed amount exceeds the available budget balance of '+money(max)+'.':'');i.classList.toggle('is-invalid',over)});
 const info=document.getElementById('reviewCashInfo'),over=inputs.length>0&&total>cashLimit;
 if(over&&first&&!first.validationMessage)first.setCustomValidity('The total analysed fund exceeds the available cash flow balance of '+money(cashLimit)+'.');
 if(info){info.classList.toggle('d-none',inputs.length===0);info.classList.toggle('is-over',over);info.textContent='Available cash flow balance for this request: Tsh '+money(cashLimit)+'/=  ·  Total analysed: Tsh '+money(total)+'/='+(over?'  — exceeds the cash flow balance':'')}
 document.getElementById('reviewAnalysedTotal').textContent=money(total)}
document.getElementById('reviewLines')?.addEventListener('input',ev=>{const i=ev.target;if(!i.matches('.analysis-amount-input'))return;formatInput(i);validateAmounts()});
document.getElementById('reviewCopyRequested')?.addEventListener('click',()=>{document.querySelectorAll('#reviewLines .analysis-amount-input').forEach(i=>{i.value=money(i.dataset.requested)});validateAmounts()});
document.getElementById('reviewComment')?.addEventListener('input',e=>e.target.classList.remove('is-invalid'));
['reviewSubmitBtn'].forEach(id=>document.getElementById(id)?.addEventListener('click',ev=>{const c=document.getElementById('reviewComment');if(c.value.trim()===''){ev.preventDefault();c.classList.add('is-invalid');c.focus()}}));
document.getElementById('taskReviewForm')?.addEventListener('submit',()=>{document.querySelectorAll('#reviewLines .analysis-amount-input').forEach(i=>i.value=i.value.replace(/,/g,''))});

/* Bulk Actions: analyze / analyze & forward / forward analyzed / return for chosen departments (or all) */
const deptChecks=()=>[...document.querySelectorAll('.dept-forward-check')];
const deptCfg={
 dept_analyze:{label:'Save Analysis',icon:'fa-check',cls:'btn-success',help:'The current analysed fund of every pending request is confirmed as analysed. Use the Analyze action on a single request to adjust individual GFS lines first.',n:c=>+c.dataset.pending,f:c=>+c.dataset.pendingFund},
 dept_analyze_forward:{label:'Analyze & forward to RAS',icon:'fa-paper-plane',cls:'btn-success',help:'Pending requests are analysed and forwarded to RAS for approval. Requests that have already been analysed are not included: use Forward analyzed to RAS for them.',n:c=>+c.dataset.pending,f:c=>+c.dataset.pendingFund},
 dept_forward_ras:{label:'Forward analyzed to RAS',icon:'fa-share',cls:'btn-success',help:'Only requests that have already been analysed are forwarded to RAS.',n:c=>+c.dataset.analysed,f:c=>+c.dataset.analysedFund},
 dept_return:{label:'Return to HoS/HoU',icon:'fa-rotate-left',cls:'btn-danger',help:'The requests go back to HoS/HoU for review. Analysed amounts are cleared and reserved budget is restored to the requested amounts.',n:c=>+c.dataset.pending+ +c.dataset.analysed,f:c=>+c.dataset.pendingFund+ +c.dataset.analysedFund}};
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

/* Bulk forward */

document.addEventListener('DOMContentLoaded',()=>{
 ['taskSearch'].forEach(id=>document.getElementById(id)?.addEventListener('input',()=>{page=1;render()}));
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
