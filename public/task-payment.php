<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/tasks_mail.php';
require_login();

$canView     = user_can_any(['view_approved_fund_requests_for_payment']);
$canPay      = user_can_any(['update_payment_details']);
$canComplete = user_can_any(['complete_fund_request_process']);
if (!$canView && !$canPay && !$canComplete) {
    http_response_code(403); require __DIR__ . '/access-denied.php'; exit;
}
$userId = (int)(current_user_id() ?? 0);
$payMethods = ['Bank transfer (EFT)', 'Cheque', 'Cash', 'Mobile money', 'Other'];

function pay_money($value): string { return number_format((float)$value, 0, '.', ','); }
/** Lock every line of a request; the request must be Under Payment (status 8). */
function pay_lock(PDO $pdo, string $code): array {
    $q = $pdo->prepare('SELECT t.* FROM tasksmis_tasks t WHERE t.task_code=? ORDER BY t.id FOR UPDATE');
    $q->execute([$code]); $rows = $q->fetchAll();
    if (!$rows) throw new RuntimeException('Invalid fund request: ' . $code . '.');
    foreach ($rows as $r) { if ((int)$r['request_status'] !== TASK_ST_UNDER_PAYMENT) throw new RuntimeException('Fund request ' . $code . ' is not awaiting payment (it must be Under Payment).'); }
    return $rows;
}
function pay_fully_paid(array $rows): bool {
    foreach ($rows as $r) { if ((float)$r['approved_fund'] > 0 && (float)$r['disbursed_fund'] + 0.5 < (float)$r['approved_fund']) return false; }
    return true;
}
function pay_comment(PDO $pdo, string $code, int $userId, string $action, string $text): void {
    $pdo->prepare('INSERT INTO tasksmis_task_comments (task_code, commented_by, action, comment) VALUES (?,?,?,?)')->execute([$code, $userId > 0 ? $userId : null, $action, $text]);
}
/**
 * Record a payment on one request (inside a transaction).
 * $amounts = [task row id => amount]; null = pay the whole outstanding balance of every GFS line.
 * When the full approved amount is paid and the user may complete the process, the request becomes Paid (9).
 */
function pay_apply(PDO $pdo, string $code, ?array $amounts, string $date, string $ref, string $method, string $remarks, int $userId, bool $canComplete): array {
    $rows = pay_lock($pdo, $code); $total = 0.0;
    $ins = $pdo->prepare('INSERT INTO tasksmis_payments (task_code, task_id, amount, payment_date, reference, method, remarks, paid_by) VALUES (?,?,?,?,?,?,?,?)');
    $upd = $pdo->prepare('UPDATE tasksmis_tasks SET disbursed_fund=disbursed_fund+? WHERE id=?');
    foreach ($rows as $k => $r) {
        $approved = (float)$r['approved_fund']; if ($approved <= 0) continue;
        $outstanding = $approved - (float)$r['disbursed_fund'];
        if ($amounts === null) { $amt = max(0.0, $outstanding); }
        else {
            $raw = str_replace([',', ' '], '', (string)($amounts[(int)$r['id']] ?? ''));
            if ($raw !== '' && !preg_match('/^\d+$/', $raw)) throw new RuntimeException('Enter valid payment amounts (whole numbers).');
            $amt = $raw === '' ? 0.0 : (float)$raw;
        }
        if ($amt <= 0) continue;
        if ($amt > $outstanding + 0.0001) throw new RuntimeException('A payment cannot exceed the outstanding balance of its GFS line (Tsh ' . pay_money($outstanding) . '/=).');
        $ins->execute([$code, (int)$r['id'], $amt, $date, $ref, $method, $remarks !== '' ? $remarks : null, $userId > 0 ? $userId : null]);
        $upd->execute([$amt, (int)$r['id']]);
        $rows[$k]['disbursed_fund'] = (float)$r['disbursed_fund'] + $amt; $total += $amt;
    }
    if ($total <= 0) throw new RuntimeException($amounts === null ? 'Fund request ' . $code . ' has no outstanding balance to pay.' : 'Enter a payment amount for at least one GFS line.');
    pay_comment($pdo, $code, $userId, 'Payment recorded', 'Tsh ' . pay_money($total) . '/= paid on ' . $date . ' (Ref: ' . $ref . ', ' . $method . ').' . ($remarks !== '' ? ' ' . $remarks : ''));
    $completed = false;
    if ($canComplete && pay_fully_paid($rows)) {
        $pdo->prepare('UPDATE tasksmis_tasks SET request_status=? WHERE task_code=?')->execute([TASK_ST_PAID, $code]);
        pay_comment($pdo, $code, $userId, 'Paid', 'The full approved amount has been paid.');
        $completed = true;
    }
    return ['paid' => $total, 'completed' => $completed];
}
/** Mark a fully paid request as Paid (9). */
function pay_complete(PDO $pdo, string $code, int $userId): void {
    $rows = pay_lock($pdo, $code);
    if (!pay_fully_paid($rows)) throw new RuntimeException('Fund request ' . $code . ' has not been paid in full yet.');
    $pdo->prepare('UPDATE tasksmis_tasks SET request_status=? WHERE task_code=?')->execute([TASK_ST_PAID, $code]);
    pay_comment($pdo, $code, $userId, 'Paid', 'The full approved amount has been paid.');
}

$activeFY = $pdo->query("SELECT fy.id, fy.financial_year FROM financial_years fy JOIN activity_statuses s ON s.id=fy.is_active WHERE s.status='Active' ORDER BY fy.id DESC LIMIT 1")->fetch() ?: null;
$activeFYId = (int)($activeFY['id'] ?? 0);
$errors = []; $migrated = true;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    try {
        if (!in_array($action, ['record_payment', 'complete_payment', 'bulk_pay_full', 'bulk_complete'], true)) throw new RuntimeException('Unsupported action.');
        $isBulk = str_starts_with($action, 'bulk_');
        $codes = $isBulk ? array_values(array_unique(array_filter(array_map('trim', (array)($_POST['task_codes'] ?? [])), 'strlen'))) : [trim((string)($_POST['task_code'] ?? ''))];
        if (!$codes || $codes[0] === '') throw new RuntimeException('Select at least one fund request.');
        if (count($codes) > 300) throw new RuntimeException('Select at most 300 fund requests at a time.');
        sort($codes);
        if (in_array($action, ['complete_payment', 'bulk_complete'], true)) {
            if (!$canComplete) throw new RuntimeException('You do not have permission to complete fund request payments.');
            $pdo->beginTransaction();
            foreach ($codes as $code) pay_complete($pdo, $code, $userId);
            $pdo->commit();
            tm_notify($pdo, 'request', 'paid', TASK_ST_PAID, $codes, $userId);   // e-mail the Budget Officer
            flash('success', count($codes) === 1 ? 'Fund request ' . $codes[0] . ' was marked as Paid.' : count($codes) . ' fund requests were marked as Paid.');
            redirect('task-payment.php');
        }
        if (!$canPay) throw new RuntimeException('You do not have permission to record payments.');
        $date = trim((string)($_POST['payment_date'] ?? '')); $ref = trim((string)($_POST['reference'] ?? '')); $method = trim((string)($_POST['method'] ?? '')); $remarks = trim((string)($_POST['remarks'] ?? ''));
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) throw new RuntimeException('Enter a valid payment date.');
        if ($d > new DateTimeImmutable('today')) throw new RuntimeException('The payment date cannot be in the future.');
        if ($ref === '' || mb_strlen($ref) > 100) throw new RuntimeException('Enter the payment reference (voucher, cheque or transaction number).');
        if (!in_array($method, $payMethods, true)) throw new RuntimeException('Select a payment method.');
        if (mb_strlen($remarks) > 500) throw new RuntimeException('Remarks cannot exceed 500 characters.');
        $pdo->beginTransaction(); $sum = 0.0; $done = 0; $paidCodes = [];
        foreach ($codes as $code) {
            $res = pay_apply($pdo, $code, $action === 'bulk_pay_full' ? null : (is_array($_POST['pay'] ?? null) ? $_POST['pay'] : []), $date, $ref, $method, $remarks, $userId, $canComplete);
            $sum += $res['paid']; if ($res['completed']) { $done++; $paidCodes[] = $code; }
        }
        $pdo->commit();
        if ($paidCodes) tm_notify($pdo, 'request', 'paid', TASK_ST_PAID, $paidCodes, $userId, $remarks);   // fully paid: e-mail the Budget Officer
        flash('success', 'Payment of Tsh ' . pay_money($sum) . '/= recorded for ' . count($codes) . ' fund request(s).' . ($done ? ' ' . $done . ' request(s) are now fully paid.' : ''));
        redirect('task-payment.php');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'The payment could not be saved. Make sure the latest database migration (migration_payments.sql) was run.';
    }
}

/* ---------- Requests that reached the Chief Accountant (Under Payment / Paid), all departments ---------- */
$tasks = [];
if ($activeFYId > 0) {
    try {
        $q = $pdo->prepare("SELECT t.*, rs.status AS status_label, d.name AS department_name, b.gfs_code, b.description AS gfs_description, o.objective_code, o.objective_name, tg.target_code, tg.target_name, a.activity_code, a.activity_name FROM tasksmis_tasks t JOIN tasksmis_request_statuses rs ON rs.id=t.request_status LEFT JOIN departments d ON d.id=t.department LEFT JOIN tasksmis_budgets b ON b.id=t.budget_id LEFT JOIN tasksmis_objectives o ON o.id=COALESCE(t.objective_id,b.objective_id) LEFT JOIN tasksmis_targets tg ON tg.id=COALESCE(t.target_id,b.target_id) LEFT JOIN tasksmis_activities a ON a.id=COALESCE(t.activity_id,b.activity_id) WHERE t.financial_year=? AND t.request_status>=" . TASK_ST_UNDER_PAYMENT . " ORDER BY d.name, t.weekstart DESC, t.task_code, t.id");
        $q->execute([$activeFYId]);
        foreach ($q->fetchAll() as $r) {
            $code = (string)$r['task_code'];
            if (!isset($tasks[$code])) {
                $tasks[$code] = ['task_code'=>$code,'task'=>$r['task'],'weekstart'=>$r['weekstart'],'weekend'=>$r['weekend'],'month'=>(int)$r['month'],'year'=>(int)$r['year'],'ym'=>sprintf('%04d-%02d', (int)$r['year'], (int)$r['month']),
                    'department_id'=>(int)$r['department'],'department'=>$r['department_name'] ?: '—','status_id'=>(int)$r['request_status'],'status'=>$r['status_label'],
                    'objective_label'=>trim((string)($r['objective_code'] ?? '') . ' - ' . (string)($r['objective_name'] ?? '—'), ' -'),'target_label'=>trim((string)($r['target_code'] ?? '') . ' - ' . (string)($r['target_name'] ?? '—'), ' -'),'activity_label'=>trim((string)($r['activity_code'] ?? '') . ' - ' . (string)($r['activity_name'] ?? '—'), ' -'),
                    'lines'=>[],'payments'=>[],'history'=>[],'approved'=>0.0,'paid'=>0.0];
            }
            $ap = (float)$r['approved_fund']; $pd = (float)$r['disbursed_fund'];
            $tasks[$code]['lines'][] = ['id'=>(int)$r['id'],'payable'=>$ap > 0,'label'=>($r['gfs_code'] ?? '') === '' ? '—' : trim((string)($r['activity_code'] ?? '') . ' - ' . $r['gfs_code'], ' -'),'description'=>$r['gfs_description'] ?: 'No financial GFS line','approved'=>$ap,'paid'=>$pd,'outstanding'=>max(0.0, $ap - $pd)];
            $tasks[$code]['approved'] += $ap; $tasks[$code]['paid'] += $pd;
        }
        foreach ($tasks as $code => $t) {
            $out = max(0.0, $t['approved'] - $t['paid']);
            $tasks[$code]['outstanding'] = $out;
            $tasks[$code]['group'] = $t['status_id'] === TASK_ST_PAID ? 'paid' : ($t['paid'] <= 0 ? 'unpaid' : ($out > 0.5 ? 'partial' : 'ready'));
        }
        foreach (array_chunk(array_keys($tasks), 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $pq = $pdo->prepare("SELECT p.task_code, p.task_id, p.amount, p.payment_date, p.reference, p.method, p.remarks, p.created_at, TRIM(CONCAT(COALESCE(e.firstname,''),' ',COALESCE(e.surname,''))) AS by_name FROM tasksmis_payments p LEFT JOIN users u ON u.id=p.paid_by LEFT JOIN employees e ON e.id=u.employee_id WHERE p.task_code IN ($marks) ORDER BY p.id ASC");
            $pq->execute($chunk);
            foreach ($pq->fetchAll() as $p) { if (isset($tasks[$p['task_code']])) $tasks[$p['task_code']]['payments'][] = ['task_id'=>(int)$p['task_id'],'amount'=>(float)$p['amount'],'date'=>$p['payment_date'],'reference'=>$p['reference'],'method'=>$p['method'],'by'=>$p['by_name'] ?: '—']; }
            $cq = $pdo->prepare("SELECT c.task_code, c.action, c.comment, c.created_at, TRIM(CONCAT(COALESCE(e.firstname,''),' ',COALESCE(e.surname,''))) AS by_name FROM tasksmis_task_comments c LEFT JOIN users u ON u.id=c.commented_by LEFT JOIN employees e ON e.id=u.employee_id WHERE c.task_code IN ($marks) ORDER BY c.id ASC");
            $cq->execute($chunk);
            foreach ($cq->fetchAll() as $c) { if (isset($tasks[$c['task_code']])) $tasks[$c['task_code']]['history'][] = ['action'=>$c['action'],'comment'=>$c['comment'],'by'=>$c['by_name'] ?: '—','at'=>substr((string)$c['created_at'], 0, 16)]; }
        }
        // map each payment to its GFS label
        foreach ($tasks as $code => $t) { $lab = []; foreach ($t['lines'] as $l) $lab[$l['id']] = $l['label']; foreach ($t['payments'] as $k => $p) $tasks[$code]['payments'][$k]['gfs'] = $lab[$p['task_id']] ?? '—'; }
    } catch (Throwable $e) { $migrated = false; }
}

// months present in the data; default = active Tasks Month, otherwise the latest one
$monthOptions = [];
foreach ($tasks as $t) $monthOptions[$t['ym']] = date('F', mktime(0, 0, 0, $t['month'], 1)) . ', ' . $t['year'];
krsort($monthOptions);
$activeMonthRow = $pdo->query("SELECT tm.month, tm.year FROM tasksmis_month tm JOIN activity_statuses s ON s.id=tm.is_active AND s.status='Active' ORDER BY tm.year DESC, tm.month DESC, tm.id DESC LIMIT 1")->fetch() ?: null;
$activeYm = $activeMonthRow ? sprintf('%04d-%02d', (int)$activeMonthRow['year'], (int)$activeMonthRow['month']) : '';
$defaultYm = isset($monthOptions[$activeYm]) ? $activeYm : (string)(array_key_first($monthOptions) ?? '');
$deptOptions = []; foreach ($tasks as $t) $deptOptions[$t['department_id']] = $t['department']; asort($deptOptions);
$cUnpaid = $cPartial = $cPaid = $cTotal = 0; $fApproved = $fPaid = 0.0; $pendingOtherMonths = 0;
foreach ($tasks as $t) {
    if ($t['ym'] !== $defaultYm) { if ($t['group'] !== 'paid') $pendingOtherMonths++; continue; }
    $cTotal++; if ($t['group'] === 'unpaid') $cUnpaid++; elseif ($t['group'] === 'paid') $cPaid++; else $cPartial++;
    $fApproved += $t['approved']; $fPaid += $t['paid'];
}
$fOutstanding = max(0.0, $fApproved - $fPaid);
$stPaid = fund_card_state($fPaid, $fApproved, ['none' => '', 'danger' => '', 'warning' => '', 'success' => '']);
$summaryLabel = $defaultYm !== '' ? $monthOptions[$defaultYm] : 'All months';

$title = 'Task Requests — Payment';
require_once __DIR__ . '/../includes/header.php';
$th = '<th class="text-center"><input type="checkbox" class="form-check-input" id="taskSelectAll" aria-label="Select all"></th><th>S/No.</th><th>Department</th><th>Task</th><th>GFS code description</th><th class="text-end">Fund approved</th><th class="text-end">Fund paid</th><th class="text-end">Outstanding</th><th class="text-center">Action</th>';
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame task-requests-frame task-creation-page task-review-page task-approval-page task-pay-page">
    <?php if ($canPay || $canComplete): ?><div class="d-flex justify-content-end mb-3"><button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#payBulkModal"<?= $tasks ? '' : ' disabled' ?>><i class="fa fa-tasks me-1"></i>Bulk Action</button></div><?php endif; ?>
    <?php foreach (flashes() as $flash): ?><div class="alert alert-<?= e((string)$flash['type']) ?> alert-dismissible fade show" role="alert"><?= e((string)$flash['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endforeach; ?>
    <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endforeach; ?>
    <?php if (!$activeFY): ?><div class="alert alert-warning">No active financial year is configured.</div><?php endif; ?>
    <?php if (!$migrated): ?><div class="alert alert-warning">The payment table is not installed yet. Run <code>database/migration_payments.sql</code> once.</div><?php endif; ?>
    <?php if ($pendingOtherMonths > 0): ?><div class="alert alert-info"><i class="fa fa-info-circle me-1"></i><strong><?= (int)$pendingOtherMonths ?></strong> request(s) in other months are still waiting for payment. Use the <strong>Month</strong> filter to see them.</div><?php endif; ?>

    <div class="task-request-summary alert mb-3 text-center" role="status">
        <div class="task-summary-title"><i class="fa fa-money me-2" aria-hidden="true"></i>Payment Summary · <span id="paySummaryLabel"><?= e($summaryLabel) ?></span></div>
        <div class="task-summary-grid">
            <div class="task-summary-item"><span class="task-summary-label">Total fund approved for payment</span><strong id="sumApproved">Tsh <?= pay_money($fApproved) ?>/=</strong></div>
            <div class="task-summary-item <?= $stPaid['class'] ?>" id="cardPaid"><span class="task-summary-label">Total fund paid</span><strong id="sumPaid">Tsh <?= pay_money($fPaid) ?>/=</strong></div>
            <div class="task-summary-item <?= $stPaid['class'] ?>" id="cardOut"><span class="task-summary-label">Outstanding balance</span><strong id="sumOut">Tsh <?= pay_money($fOutstanding) ?>/=</strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Tasks awaiting payment</span><strong id="sumUnpaid"><?= (int)$cUnpaid ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Tasks partly paid</span><strong id="sumPartial"><?= (int)$cPartial ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Tasks paid</span><strong id="sumPaidCnt"><?= (int)$cPaid ?></strong></div>
        </div>
    </div>

    <div class="dt-toolbar d-flex justify-content-between align-items-center gap-3 flex-wrap mb-2"><div class="dt-buttons"><button type="button" class="dt-btn" onclick="primisTaskExport('copy')">Copy</button><button type="button" class="dt-btn" onclick="primisTaskExport('csv')">CSV</button><button type="button" class="dt-btn" onclick="primisTaskExport('excel')">Excel</button><button type="button" class="dt-btn" onclick="primisTaskExport('pdf')">PDF</button><button type="button" class="dt-btn" onclick="primisTaskExport('print')">Print</button></div></div>
    <div class="row g-2 mb-3"><div class="col-lg-4"><input class="form-control" id="taskSearch" placeholder="Search"></div>
        <div class="col-lg-3"><select class="form-select" id="payMonthFilter" aria-label="Filter by month"><option value="">All months</option><?php foreach ($monthOptions as $ym => $lbl): ?><option value="<?= e($ym) ?>"<?= $ym === $defaultYm ? ' selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?></select></div>
        <div class="col-lg-3"><select class="form-select" id="payDeptFilter" aria-label="Filter by department"><option value="">All departments</option><?php foreach ($deptOptions as $id => $nm): ?><option value="<?= (int)$id ?>"><?= e($nm) ?></option><?php endforeach; ?></select></div>
        <div class="col-lg-2"><select class="form-select" id="taskStatusFilter" aria-label="Filter by payment status"><option value="open" selected>To pay</option><option value="unpaid">Not paid yet</option><option value="partial">Partly paid</option><option value="ready">Fully paid · to complete</option><option value="paid">Paid</option><option value="all">All</option></select></div></div>
    <div class="table-responsive user-table-responsive task-table-scroll">
        <table class="table align-middle table-hover task-grouped-table" id="taskRequestsTable">
            <colgroup><col class="tg-chk"><col class="tg-sn"><col class="tg-dept"><col class="tg-task"><col class="tg-desc"><col class="tg-amt"><col class="tg-amt"><col class="tg-amt"><col class="tg-action"></colgroup>
            <thead><tr><?= $th ?></tr></thead>
            <tbody>
            <?php foreach ($tasks as $t): $g = $t['group'];
                $pill = $g === 'paid' ? 'is-submitted' : ($g === 'unpaid' ? 'is-draft' : 'is-analysed');
                $pillText = ['unpaid' => 'Awaiting payment', 'partial' => 'Partly paid', 'ready' => 'Fully paid · to complete', 'paid' => 'Paid'][$g];
                $pct = $t['approved'] > 0 ? min(100, round($t['paid'] / $t['approved'] * 100)) : 0;
                $attrs = 'data-bs-toggle="modal" data-bs-target="#payModal" data-code="' . e($t['task_code']) . '" data-task="' . e($t['task']) . '" data-department="' . e($t['department']) . '" data-start="' . e($t['weekstart']) . '" data-end="' . e($t['weekend']) . '" data-status="' . e($t['status']) . '" data-group="' . e($g) . '" data-objective="' . e($t['objective_label']) . '" data-target="' . e($t['target_label']) . '" data-activity="' . e($t['activity_label']) . '" data-lines="' . e(json_encode($t['lines'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) . '" data-payments="' . e(json_encode($t['payments'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) . '" data-history="' . e(json_encode($t['history'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) . '"'; ?>
                <tr class="task-request-row" data-code="<?= e($t['task_code']) ?>" data-status="<?= e($t['status']) ?>" data-group="<?= e($g) ?>" data-dept="<?= (int)$t['department_id'] ?>" data-dept-name="<?= e($t['department']) ?>" data-ym="<?= e($t['ym']) ?>" data-approved="<?= (float)$t['approved'] ?>" data-paid="<?= (float)$t['paid'] ?>" data-outstanding="<?= (float)$t['outstanding'] ?>" data-search="<?= e(strtolower($t['task_code'].' '.$t['task'].' '.$t['department'].' '.$t['status'].' '.$pillText.' '.implode(' ', array_column($t['lines'],'description')).' '.implode(' ', array_column($t['payments'],'reference')))) ?>">
                    <td class="text-center task-check-cell"><?php if ($g !== 'paid' && ($canPay || $canComplete)): ?><input type="checkbox" class="form-check-input task-select" value="<?= e($t['task_code']) ?>" aria-label="Select <?= e($t['task_code']) ?>"><?php endif; ?></td>
                    <td class="task-serial"></td>
                    <td class="task-dept-cell"><?= e($t['department']) ?></td>
                    <td class="task-info-cell"><div class="fw-semibold task-name"><?= e($t['task']) ?></div><div class="small text-muted task-code-line"><?= e($t['task_code']) ?></div><div class="small text-muted"><span class="task-start"><?= e($t['weekstart']) ?></span> → <span class="task-end"><?= e($t['weekend']) ?></span></div><div class="mt-1"><span class="task-status-pill <?= $pill ?>"><?= e($pillText) ?></span></div><div class="impl-progress" title="<?= (int)$pct ?>% paid"><span style="width:<?= (int)$pct ?>%"></span></div><div class="small text-muted pay-pct"><?= (int)$pct ?>% paid</div></td>
                    <td colspan="4" class="task-stack-cell"><div class="task-stack"><?php foreach ($t['lines'] as $l): ?><div class="task-stack-line" data-desc="<?= e($l['label'] . ' ' . $l['description']) ?>" data-approved="<?= pay_money($l['approved']) ?>" data-paid="<?= pay_money($l['paid']) ?>" data-outstanding="<?= pay_money($l['outstanding']) ?>"><div class="task-line-desc"><strong class="impl-gfs-code"><?= e($l['label']) ?></strong> <?= e($l['description']) ?></div><div class="task-line-amt"><?= pay_money($l['approved']) ?></div><div class="task-line-amt"><?= pay_money($l['paid']) ?></div><div class="task-line-amt<?= $l['outstanding'] > 0.5 ? ' is-adjusted' : '' ?>"><?= pay_money($l['outstanding']) ?></div></div><?php endforeach; ?><div class="task-stack-line task-total-line"><div class="task-line-desc text-end">Total</div><div class="task-line-amt"><?= pay_money($t['approved']) ?></div><div class="task-line-amt"><?= pay_money($t['paid']) ?></div><div class="task-line-amt"><?= pay_money($t['outstanding']) ?></div></div></div></td>
                    <td class="task-action-cell">
                        <div class="dropdown task-action-dropdown">
                            <button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for <?= e($t['task_code']) ?>"><i class="fa fa-ellipsis-v"></i></button>
                            <ul class="dropdown-menu dropdown-menu-end task-action-menu">
                                <li class="task-menu-head"><?= e($t['task_code']) ?></li>
                                <li><button class="dropdown-item task-act-view" type="button" data-mode="view" <?= $attrs ?>><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</button></li>
                                <?php if ($canPay && in_array($g, ['unpaid', 'partial'], true)): ?><li><button class="dropdown-item task-act-edit" type="button" data-mode="pay" <?= $attrs ?>><span class="task-act-icon"><i class="fa fa-money"></i></span>Record payment</button></li><?php endif; ?>
                                <?php if ($canComplete && $g === 'ready'): ?><li><button class="dropdown-item task-act-submit" type="button" data-bs-toggle="modal" data-bs-target="#payCompleteModal" data-code="<?= e($t['task_code']) ?>" data-task="<?= e($t['task']) ?>" data-paid="<?= pay_money($t['paid']) ?>"><span class="task-act-icon"><i class="fa fa-check-circle"></i></span>Mark as Paid</button></li><?php endif; ?>
                            </ul>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <tr class="task-no-data" <?= $tasks ? 'hidden' : '' ?>><td colspan="9" class="primis-empty-state text-center py-5">No data available in table</td></tr>
            </tbody>
            <tfoot><tr><?= $th ?></tr></tfoot>
        </table>
    </div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><small class="text-muted" id="taskTableInfo"></small><div class="btn-group" id="taskTablePages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="taskTableSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div></div>

<div class="modal fade" id="payModal" tabindex="-1" aria-labelledby="payModalLabel" aria-hidden="true"><div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable task-request-modal-dialog"><div class="modal-content task-view-content"><form method="post" id="payForm"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="record_payment"><input type="hidden" name="task_code" id="payTaskCode">
<div class="modal-header task-view-header"><div class="task-view-heading"><span class="task-view-icon"><i class="fa fa-money"></i></span><div><h2 class="modal-title fs-5 mb-1" id="payModalLabel">Payment Details</h2><div class="task-view-code" id="payCode"></div></div></div><div class="d-flex align-items-center gap-2"><span class="task-status-pill" id="payStatus"></span><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div></div>
<div class="modal-body">
<div class="task-view-task"><div class="task-view-label">Task</div><div id="payTaskText"></div><div class="small text-muted mt-1" id="payPeriod"></div></div>
<div class="task-view-label mt-3 mb-2">Planning reference</div>
<div class="task-view-ref"><label class="task-view-ref-label" for="payDepartment">Department</label><input type="text" class="form-control" id="payDepartment" readonly></div>
<div class="task-view-ref"><label class="task-view-ref-label" for="payObjective">Objective</label><input type="text" class="form-control" id="payObjective" readonly></div>
<div class="task-view-ref"><label class="task-view-ref-label" for="payTarget">Target</label><input type="text" class="form-control" id="payTarget" readonly></div>
<div class="task-view-ref"><label class="task-view-ref-label" for="payActivity">Activity</label><input type="text" class="form-control" id="payActivity" readonly></div>
<div id="payFields" class="pay-fields d-none"><div class="task-view-label mt-3 mb-2">Payment details</div>
<div class="row g-3"><div class="col-md-3"><label for="payDate" class="form-label fw-semibold">Payment date <span class="text-danger">*</span></label><input type="date" class="form-control" id="payDate" name="payment_date" max="<?= e(date('Y-m-d')) ?>" value="<?= e(date('Y-m-d')) ?>" required></div>
<div class="col-md-4"><label for="payRef" class="form-label fw-semibold">Payment reference <span class="text-danger">*</span></label><input type="text" class="form-control" id="payRef" name="reference" maxlength="100" placeholder="Voucher / cheque / transaction no." required></div>
<div class="col-md-3"><label for="payMethod" class="form-label fw-semibold">Payment method <span class="text-danger">*</span></label><select class="form-select" id="payMethod" name="method" required><?php foreach ($payMethods as $m): ?><option><?= e($m) ?></option><?php endforeach; ?></select></div>
<div class="col-md-2 d-flex align-items-end"><button type="button" class="btn btn-outline-primary w-100" id="payFillAll"><i class="fa fa-files-o me-1"></i>Pay in full</button></div>
<div class="col-12"><label for="payRemarks" class="form-label fw-semibold">Remarks</label><input type="text" class="form-control" id="payRemarks" name="remarks" maxlength="500" placeholder="Optional"></div></div></div>
<div class="task-view-label mt-3 mb-2">Fund per GFS code</div>
<div class="table-responsive task-view-table-wrap"><table class="table align-middle mb-0 task-view-table"><thead><tr><th style="width:44px">#</th><th>GFS code</th><th>Description</th><th class="text-end">Fund approved</th><th class="text-end">Paid so far</th><th class="text-end">Outstanding</th><th class="text-end pay-now-col" style="min-width:150px">Pay now</th></tr></thead><tbody id="payLines"></tbody><tfoot><tr><th colspan="3" class="text-end">Total</th><th class="text-end" id="payTotApproved"></th><th class="text-end" id="payTotPaid"></th><th class="text-end" id="payTotOut"></th><th class="text-end pay-now-col" id="payTotNow"></th></tr></tfoot></table></div>
<div class="small text-muted mt-2" id="payNote"></div>
<div id="payHistWrap" class="mt-3 d-none"><div class="task-view-label mb-2">Payments recorded</div><div class="table-responsive task-view-table-wrap"><table class="table table-sm align-middle mb-0 task-view-table"><thead><tr><th>Date</th><th>Reference</th><th>GFS code</th><th>Method</th><th class="text-end">Amount</th><th>Recorded by</th></tr></thead><tbody id="payHist"></tbody></table></div></div>
<div id="payTimelineWrap" class="mt-3 d-none"><div class="task-view-label mb-2">Comments &amp; history</div><div class="review-timeline" id="payTimeline"></div></div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Close</button><?php if ($canPay): ?><button type="submit" class="btn btn-success px-4 d-none" id="paySaveBtn"><i class="fa fa-money me-1"></i>Record payment</button><?php endif; ?></div>
</form></div></div></div>

<?php if ($canComplete): ?>
<div class="modal fade" id="payCompleteModal" tabindex="-1" aria-labelledby="payCompleteTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content task-confirm-content"><form method="post"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="complete_payment"><input type="hidden" name="task_code" id="payCompleteCode">
<div class="modal-body p-4"><div class="task-confirm-icon is-success"><i class="fa fa-check-circle"></i></div><h2 class="h5 text-center mb-1" id="payCompleteTitle">Mark this request as Paid?</h2><p class="text-muted text-center small mb-2" id="payCompleteTask"></p><p class="text-center mb-0">Full approved amount paid: <strong id="payCompleteAmt"></strong></p></div>
<div class="modal-footer justify-content-center border-0 pt-0 pb-4"><button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success px-4"><i class="fa fa-check me-1"></i>Yes, mark as Paid</button></div></form></div></div></div>
<?php endif; ?>

<?php if ($canPay || $canComplete): ?>
<div class="modal fade" id="payBulkModal" tabindex="-1" aria-labelledby="payBulkTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content task-confirm-content"><form method="post" id="payBulkForm"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" id="payBulkAction" value=""><div id="payBulkCodes"></div>
<div class="modal-header border-0 pb-0"><div><h2 class="h5 mb-1" id="payBulkTitle"><i class="fa fa-tasks me-2 text-primary"></i>Bulk Actions</h2><div class="small text-muted">Choose the action, tick the tasks it applies to, then confirm.</div></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
<div class="dept-action-switch dept-action-switch-2" role="group" aria-label="Choose the action">
<?php if ($canPay): ?><button type="button" class="dept-switch-btn forward" data-action="bulk_pay_full"><i class="fa fa-money me-1"></i>Pay outstanding balance</button><?php endif; ?>
<?php if ($canComplete): ?><button type="button" class="dept-switch-btn approve" data-action="bulk_complete"><i class="fa fa-check-circle me-1"></i>Mark fully paid as Paid</button><?php endif; ?>
</div>
<p class="small text-muted mb-2" id="payBulkHelp"></p>
<div id="payBulkFields" class="row g-2 mb-3 d-none"><div class="col-sm-3"><label class="form-label small fw-semibold mb-1" for="bulkPayDate">Payment date *</label><input type="date" class="form-control form-control-sm" id="bulkPayDate" name="payment_date" max="<?= e(date('Y-m-d')) ?>" value="<?= e(date('Y-m-d')) ?>"></div><div class="col-sm-4"><label class="form-label small fw-semibold mb-1" for="bulkPayRef">Payment reference *</label><input type="text" class="form-control form-control-sm" id="bulkPayRef" name="reference" maxlength="100" placeholder="Voucher / transaction no."></div><div class="col-sm-3"><label class="form-label small fw-semibold mb-1" for="bulkPayMethod">Method *</label><select class="form-select form-select-sm" id="bulkPayMethod" name="method"><?php foreach ($payMethods as $m): ?><option><?= e($m) ?></option><?php endforeach; ?></select></div><div class="col-sm-2"><label class="form-label small fw-semibold mb-1" for="bulkPayRemarks">Remarks</label><input type="text" class="form-control form-control-sm" id="bulkPayRemarks" name="remarks" maxlength="500"></div></div>
<div class="row g-2 align-items-center mb-2"><div class="col-sm-7"><input type="text" class="form-control form-control-sm" id="bulkSearch" placeholder="Search"></div><div class="col-sm-5 text-sm-end small text-muted" id="payBulkTotals"></div></div>
<div class="bulk-task-scroll"><table class="table table-sm align-middle mb-0 bulk-task-table"><thead><tr><th style="width:44px" class="text-center"><input type="checkbox" class="form-check-input" id="payBulkAll" aria-label="Select all tasks"></th><th>Task</th><th class="text-end">Fund approved</th><th class="text-end">Fund paid</th><th class="text-end">Outstanding</th></tr></thead><tbody>
<?php foreach ($tasks as $t): if ($t['group'] === 'paid') continue; ?>
<tr class="bulk-task-row" data-group="<?= e($t['group']) ?>" data-approved="<?= (float)$t['approved'] ?>" data-paid="<?= (float)$t['paid'] ?>" data-outstanding="<?= (float)$t['outstanding'] ?>" data-search="<?= e(strtolower($t['task_code'].' '.$t['task'].' '.$t['department'])) ?>"><td class="text-center"><input type="checkbox" class="form-check-input bulk-check" value="<?= e($t['task_code']) ?>"></td><td><div class="fw-semibold bulk-task-name"><?= e($t['task']) ?></div><div class="small text-muted"><?= e($t['task_code']) ?> · <?= e($t['department']) ?></div></td><td class="text-end task-num"><?= pay_money($t['approved']) ?></td><td class="text-end task-num"><?= pay_money($t['paid']) ?></td><td class="text-end task-num"><?= pay_money($t['outstanding']) ?></td></tr>
<?php endforeach; ?>
</tbody></table></div></div>
<div class="modal-footer"><button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success px-4" id="payBulkSubmit">Confirm</button></div></form></div></div></div>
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
#taskRequestsTable .tg-chk{width:3%}#taskRequestsTable .tg-sn{width:4%}#taskRequestsTable .tg-dept{width:11%}#taskRequestsTable .tg-task{width:18%}#taskRequestsTable .tg-period{width:9%}#taskRequestsTable .tg-desc{width:18%}#taskRequestsTable .tg-amt{width:9%}#taskRequestsTable .tg-action{width:7%}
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

.task-impl-page .task-summary-grid{grid-template-columns:repeat(auto-fit,minmax(170px,1fr))}
#taskRequestsTable .tg-sn{width:5%}#taskRequestsTable .tg-task{width:22%}#taskRequestsTable .tg-impl{width:16%}#taskRequestsTable .tg-desc{width:21%}#taskRequestsTable .tg-amt{width:10%}#taskRequestsTable .tg-action{width:6%}
#taskRequestsTable .task-stack-line{grid-template-columns:21fr 10fr 10fr 10fr}
.task-status-pill.is-notstarted{background:#e9edf3;color:#4a5b73}
.impl-progress{height:7px;border-radius:99px;background:#e3eaf3;overflow:hidden;margin:.45rem 0 .15rem}
.impl-progress span{display:block;height:100%;border-radius:99px;background:linear-gradient(90deg,#1fb5a8,#168b91)}
.impl-snippet{margin-top:.3rem;color:#41546f;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;overflow-wrap:anywhere}
.impl-gfs-code{color:#1d4f9c;font-weight:700}
.impl-pct-box{display:flex;align-items:center;gap:1rem}.impl-pct-box .form-range{flex:1 1 auto}.impl-pct-input{width:130px;flex:0 0 130px}
.impl-current-file{margin-top:.4rem;padding:.45rem .65rem;border:1px solid #dbe7f5;border-radius:10px;background:#f4f8fd;font-size:.85rem;overflow-wrap:anywhere}
.amount-input-sm{text-align:right;font-variant-numeric:tabular-nums;min-width:130px}
.impl-readonly .edit-only{display:none}
#implModal .modal-dialog{max-width:min(1040px,calc(100vw - 1rem));max-height:calc(100vh - 1rem)}
#implModal .modal-content{max-height:100%;overflow:hidden}
#implForm{display:flex;flex-direction:column;flex:1 1 auto;min-height:0;max-height:100%;overflow:hidden}
#implForm .modal-header,#implForm .modal-footer{flex:0 0 auto}
#implForm .modal-body{flex:1 1 auto;min-height:0;overflow-y:auto;overscroll-behavior:contain}
@media(max-width:575.98px){#implModal .modal-dialog{margin:.5rem auto}#implForm .modal-footer{flex-wrap:wrap}#implForm .modal-footer .btn{flex:1 1 100%}.impl-pct-box{flex-wrap:wrap}}
@media(max-width:991.98px){#taskRequestsTable{min-width:1050px}}
.impl-submit-facts{list-style:none;margin:0;padding:0;border:1px solid #e0e8f2;border-radius:12px;overflow:hidden}.impl-submit-facts li{display:flex;justify-content:space-between;gap:1rem;padding:.55rem .85rem;border-bottom:1px solid #edf1f6}.impl-submit-facts li:last-child{border-bottom:0}.impl-submit-facts span{color:#6b7c93}.impl-submit-facts strong{text-align:right;overflow-wrap:anywhere}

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

.task-pay-page .task-summary-grid{grid-template-columns:repeat(auto-fit,minmax(170px,1fr))}
#taskRequestsTable .tg-chk{width:3%}#taskRequestsTable .tg-sn{width:4%}#taskRequestsTable .tg-dept{width:12%}#taskRequestsTable .tg-task{width:24%}#taskRequestsTable .tg-desc{width:24%}#taskRequestsTable .tg-amt{width:9%}#taskRequestsTable .tg-action{width:6%}
#taskRequestsTable .task-stack-line{grid-template-columns:24fr 9fr 9fr 9fr}
#taskRequestsTable .task-dept-cell{overflow-wrap:anywhere;font-size:.88rem}
.dept-action-switch-2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr))}
@media(max-width:480px){.dept-action-switch-2{grid-template-columns:1fr}}
.dept-switch-btn:disabled{opacity:.42;cursor:not-allowed}
.task-status-pill.is-analysed{background:#dde9fb;color:#1d4f9c}
.bulk-task-row.is-empty{opacity:.5}
.bulk-task-scroll{max-height:min(38vh,320px);overflow:auto!important;border:1px solid #e0e8f2;border-radius:12px;scrollbar-width:thin}
.bulk-task-table thead th{position:sticky;top:0;background:#eef3fa;z-index:1;font-size:.72rem;letter-spacing:.04em;text-transform:uppercase;color:#41546f}
.bulk-task-table .task-num{font-variant-numeric:tabular-nums;white-space:nowrap}
.pay-fields{border:1px solid #dbe7f5;background:#f6faff;border-radius:12px;padding:.2rem 1rem 1rem}
.pay-amount-input{text-align:right;font-variant-numeric:tabular-nums;min-width:130px}
.pay-readonly .pay-now-col,.pay-readonly #payFields{display:none!important}
#payModal .modal-dialog{max-width:min(1040px,calc(100vw - 1rem));max-height:calc(100vh - 1rem)}
#payModal .modal-content{max-height:100%;overflow:hidden}
#payForm{display:flex;flex-direction:column;flex:1 1 auto;min-height:0;max-height:100%;overflow:hidden}
#payForm .modal-header,#payForm .modal-footer{flex:0 0 auto}
#payForm .modal-body{flex:1 1 auto;min-height:0;overflow-y:auto;overscroll-behavior:contain}
#payBulkModal .modal-content{max-height:100%;overflow:hidden}
#payBulkForm{display:flex;flex-direction:column;flex:1 1 auto;min-height:0;max-height:100%;overflow:hidden}
#payBulkForm .modal-header,#payBulkForm .modal-footer{flex:0 0 auto}
#payBulkForm .modal-body{flex:1 1 auto;min-height:0;overflow-y:auto}
@media(max-width:575.98px){#payModal .modal-dialog{margin:.5rem auto}#payForm .modal-footer{flex-wrap:wrap}#payForm .modal-footer .btn{flex:1 1 100%}}
@media(max-width:991.98px){#taskRequestsTable{min-width:1100px}}
</style>
<script>
(function(){
let page=1;
const esc=t=>String(t).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#39;');
const money=n=>Number(n).toLocaleString('en-US',{maximumFractionDigits:0});
const num=v=>Number(String(v||'').replace(/,/g,''))||0;
const rowsAll=()=>{const t=document.getElementById('taskRequestsTable');return t?[...t.tBodies[0].querySelectorAll('tr.task-request-row')]:[]};
const filtered=()=>{const q=(document.getElementById('taskSearch')?.value||'').toLowerCase().trim(),g=document.getElementById('taskStatusFilter')?.value||'all',ym=document.getElementById('payMonthFilter')?.value||'',d=document.getElementById('payDeptFilter')?.value||'';
 return rowsAll().filter(r=>(g==='all'||(g==='open'?r.dataset.group!=='paid':r.dataset.group===g))&&(!ym||r.dataset.ym===ym)&&(!d||r.dataset.dept===d)&&(!q||(r.dataset.search+' '+r.textContent.toLowerCase()).includes(q)))};
const selectedRows=()=>[...document.querySelectorAll('.task-select:checked')].map(c=>c.closest('tr'));
function updateSummary(){
 const ym=document.getElementById('payMonthFilter')?.value||'',d=document.getElementById('payDeptFilter')?.value||'',rows=rowsAll().filter(r=>(!ym||r.dataset.ym===ym)&&(!d||r.dataset.dept===d));
 let ap=0,pd=0,un=0,pa=0,pc=0;rows.forEach(r=>{ap+=Number(r.dataset.approved);pd+=Number(r.dataset.paid);const g=r.dataset.group;if(g==='unpaid')un++;else if(g==='paid')pc++;else pa++});
 const set=(id,v)=>{const e=document.getElementById(id);if(e)e.textContent=v};
 const sel=document.getElementById('payMonthFilter');set('paySummaryLabel',ym?sel.selectedOptions[0].textContent:'All months');
 set('sumApproved','Tsh '+money(ap)+'/=');set('sumPaid','Tsh '+money(pd)+'/=');set('sumOut','Tsh '+money(Math.max(0,ap-pd))+'/=');set('sumUnpaid',un);set('sumPartial',pa);set('sumPaidCnt',pc);
 const cls=ap<=0.0001?'fund-muted':(pd<=0.0001?'fund-danger':(pd+0.0001<ap?'fund-warning':'fund-success'));
 ['cardPaid','cardOut'].forEach(id=>{const e=document.getElementById(id);if(e){e.classList.remove('fund-muted','fund-danger','fund-warning','fund-success');e.classList.add(cls)}})}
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
 updateSummary();
 const all2=document.getElementById('taskSelectAll');if(all2){const el=f.map(r=>r.querySelector('.task-select')).filter(Boolean);all2.checked=el.length>0&&el.every(c=>c.checked)}
}
window.primisTaskExport=function(kind){
 const data=[['S/No.','Department','Task code','Task','Status','GFS code description','Fund approved','Fund paid','Outstanding']];
 filtered().forEach((r,i)=>{const name=r.querySelector('.task-name').textContent.trim(),st=r.querySelector('.task-status-pill').textContent.trim();
  r.querySelectorAll('.task-stack-line[data-desc]').forEach((l,j)=>data.push([j===0?String(i+1):'',j===0?r.dataset.deptName:'',j===0?r.dataset.code:'',j===0?name:'',j===0?st:'',l.dataset.desc,l.dataset.approved,l.dataset.paid,l.dataset.outstanding]))});
 if(kind==='copy'){navigator.clipboard?.writeText(data.map(r=>r.join('\t')).join('\n'));return}
 if(kind==='print'||kind==='pdf'){const w=window.open('','_blank');if(!w)return;w.document.write('<!doctype html><html><head><title>Payments</title><style>body{font:11px Arial;padding:20px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:5px;text-align:left}th{background:#f1f4f8}</style></head><body><h2>Payments</h2><table>'+data.map((r,i)=>'<tr>'+r.map(c=>i===0?'<th>'+esc(c)+'</th>':'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>');w.document.close();w.focus();setTimeout(()=>w.print(),300);return}
 const csv=data.map(r=>r.map(c=>'"'+c.replaceAll('"','""')+'"').join(',')).join('\n');
 const html='<html><head><meta charset="UTF-8"></head><body><table>'+data.map(r=>'<tr>'+r.map(c=>'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>';
 const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([kind==='excel'?html:'\ufeff'+csv],{type:kind==='excel'?'application/vnd.ms-excel':'text/csv;charset=utf-8'}));a.download=kind==='excel'?'payments.xls':'payments.csv';a.click();URL.revokeObjectURL(a.href);
};

/* View / Record payment modal */
const payForm=document.getElementById('payForm');
function sumNow(){let t=0;document.querySelectorAll('#payLines .pay-amount-input').forEach(i=>t+=num(i.value));return t}
function validateNow(){document.querySelectorAll('#payLines .pay-amount-input').forEach(i=>{const over=num(i.value)>Number(i.dataset.max)+0.0001;i.setCustomValidity(over?'The payment cannot exceed the outstanding balance ('+money(i.dataset.max)+').':'');i.classList.toggle('is-invalid',over)});document.getElementById('payTotNow').textContent=money(sumNow())}
document.getElementById('payModal')?.addEventListener('show.bs.modal',ev=>{
 const b=ev.relatedTarget;if(!b)return;const pay=b.dataset.mode==='pay',set=(id,v)=>{document.getElementById(id).textContent=v};
 payForm.classList.toggle('pay-readonly',!pay);document.getElementById('payFields')?.classList.toggle('d-none',!pay);
 set('payModalLabel',pay?'Record Payment':'Payment Details');set('payCode',b.dataset.code||'');document.getElementById('payTaskCode').value=b.dataset.code||'';
 set('payTaskText',b.dataset.task||'');set('payPeriod',(b.dataset.start||'')+' → '+(b.dataset.end||''));
 document.getElementById('payDepartment').value=b.dataset.department||'';document.getElementById('payObjective').value=b.dataset.objective||'';document.getElementById('payTarget').value=b.dataset.target||'';document.getElementById('payActivity').value=b.dataset.activity||'';
 const g=b.dataset.group,st=document.getElementById('payStatus');st.textContent=b.dataset.status||'';st.className='task-status-pill '+(g==='paid'?'is-submitted':(g==='unpaid'?'is-draft':'is-analysed'));
 let lines=[];try{lines=JSON.parse(b.dataset.lines||'[]')}catch(_e){}
 const body=document.getElementById('payLines');body.replaceChildren();let ta=0,tp=0,to=0;
 lines.forEach((l,i)=>{const tr=document.createElement('tr');
  [String(i+1),l.label||'—',l.description,money(l.approved),money(l.paid),money(l.outstanding)].forEach((v,k)=>{const td=document.createElement('td');td.textContent=v;if(k>2)td.className='text-end task-num';if(k===1)td.className='task-num';tr.appendChild(td)});
  const td=document.createElement('td');td.className='text-end task-num pay-now-col';
  if(l.payable&&Number(l.outstanding)>0.5){const inp=document.createElement('input');inp.type='text';inp.inputMode='numeric';inp.autocomplete='off';inp.className='form-control form-control-sm pay-amount-input';inp.name='pay['+l.id+']';inp.dataset.max=l.outstanding;inp.placeholder='0';td.appendChild(inp)}else td.textContent='—';
  tr.appendChild(td);body.appendChild(tr);ta+=Number(l.approved);tp+=Number(l.paid);to+=Number(l.outstanding)});
 set('payTotApproved',money(ta));set('payTotPaid',money(tp));set('payTotOut',money(to));set('payTotNow',money(0));
 document.getElementById('payNote').textContent=pay?'Enter the amount paid for each GFS code (up to its outstanding balance). When the full approved amount is paid, the request becomes Paid if you have the Complete permission; otherwise it stays Under Payment until it is completed.':'';
 let pays=[];try{pays=JSON.parse(b.dataset.payments||'[]')}catch(_e){}
 const hb=document.getElementById('payHist');hb.replaceChildren();
 pays.forEach(p=>{const tr=document.createElement('tr');[p.date,p.reference,p.gfs,p.method,money(p.amount),p.by].forEach((v,k)=>{const td=document.createElement('td');td.textContent=v;if(k===4)td.className='text-end task-num';tr.appendChild(td)});hb.appendChild(tr)});
 document.getElementById('payHistWrap').classList.toggle('d-none',pays.length===0);
 let h=[];try{h=JSON.parse(b.dataset.history||'[]')}catch(_e){}
 const tl=document.getElementById('payTimeline');tl.replaceChildren();
 h.forEach(x=>{const d=document.createElement('div');d.className='review-timeline-item is-'+String(x.action).toLowerCase().split(' ')[0];const m=document.createElement('div');m.className='review-timeline-meta';const s=document.createElement('strong');s.textContent=x.action;m.appendChild(s);m.appendChild(document.createTextNode(' · '+x.by+' · '+x.at));const t=document.createElement('div');t.className='review-timeline-text';t.textContent=x.comment;d.appendChild(m);d.appendChild(t);tl.appendChild(d)});
 document.getElementById('payTimelineWrap').classList.toggle('d-none',h.length===0);
 document.getElementById('paySaveBtn')?.classList.toggle('d-none',!pay);
 if(pay){document.getElementById('payRef').value='';document.getElementById('payRemarks').value=''}
});
document.getElementById('payLines')?.addEventListener('input',ev=>{const i=ev.target;if(!i.matches('.pay-amount-input'))return;const raw=i.value.replace(/[^0-9]/g,'');i.value=raw?Number(raw).toLocaleString('en-US'):'';validateNow()});
document.getElementById('payFillAll')?.addEventListener('click',()=>{document.querySelectorAll('#payLines .pay-amount-input').forEach(i=>{i.value=money(i.dataset.max)});validateNow()});
payForm?.addEventListener('submit',ev=>{if(sumNow()<=0){ev.preventDefault();primisAlert('Enter a payment amount for at least one GFS code.');return}document.querySelectorAll('#payLines .pay-amount-input').forEach(i=>i.value=i.value.replace(/,/g,''))});
document.getElementById('payCompleteModal')?.addEventListener('show.bs.modal',ev=>{const b=ev.relatedTarget;if(!b)return;document.getElementById('payCompleteCode').value=b.dataset.code||'';document.getElementById('payCompleteTask').textContent=(b.dataset.code||'')+' — '+(b.dataset.task||'');document.getElementById('payCompleteAmt').textContent='Tsh '+(b.dataset.paid||'0')+'/='});

/* Bulk Action modal */
const bulkCfg={bulk_pay_full:{label:'Pay outstanding balance',icon:'fa-money',cls:'btn-success',help:'The whole outstanding balance of every ticked task is paid with the payment details entered below. Tasks that become fully paid are marked Paid when you have the Complete permission.',ok:['unpaid','partial'],fields:true},
 bulk_complete:{label:'Mark fully paid as Paid',icon:'fa-check-circle',cls:'btn-success',help:'Only tasks whose full approved amount has already been paid can be ticked. They are marked Paid.',ok:['ready'],fields:false}};
const bulkRows=()=>[...document.querySelectorAll('.bulk-task-row')];
function bulkRefresh(){const rows=bulkRows(),sel=rows.filter(r=>{const c=r.querySelector('.bulk-check');return c.checked&&!c.disabled});let o=0;sel.forEach(r=>o+=Number(r.dataset.outstanding));
 const t=document.getElementById('payBulkTotals');if(t)t.textContent=sel.length+' task(s) · outstanding Tsh '+money(o)+'/=';
 const vis=rows.filter(r=>!r.hidden&&!r.querySelector('.bulk-check').disabled),all=document.getElementById('payBulkAll');
 if(all){all.checked=vis.length>0&&vis.every(r=>r.querySelector('.bulk-check').checked);all.indeterminate=!all.checked&&vis.some(r=>r.querySelector('.bulk-check').checked);all.disabled=vis.length===0}
 const b=document.getElementById('payBulkSubmit');if(b)b.disabled=sel.length===0}
function setBulk(a){const cfg=bulkCfg[a];if(!cfg)return;
 document.getElementById('payBulkAction').value=a;document.getElementById('payBulkHelp').textContent=cfg.help;
 document.querySelectorAll('#payBulkModal .dept-switch-btn').forEach(b=>b.classList.toggle('is-active',b.dataset.action===a));
 const f=document.getElementById('payBulkFields');f.classList.toggle('d-none',!cfg.fields);['bulkPayDate','bulkPayRef','bulkPayMethod'].forEach(id=>{const e=document.getElementById(id);if(e)e.required=cfg.fields});
 bulkRows().forEach(r=>{const ok=cfg.ok.includes(r.dataset.group),c=r.querySelector('.bulk-check');c.disabled=!ok;c.checked=ok&&c.dataset.keep==='1';r.classList.toggle('is-empty',!ok)});
 const sub=document.getElementById('payBulkSubmit');sub.className='btn px-4 '+cfg.cls;sub.innerHTML='<i class="fa '+cfg.icon+' me-1"></i>'+cfg.label;bulkRefresh()}
document.querySelectorAll('#payBulkModal .dept-switch-btn').forEach(b=>b.addEventListener('click',()=>{bulkRows().forEach(r=>{const c=r.querySelector('.bulk-check');c.dataset.keep=c.checked&&!c.disabled?'1':'0'});setBulk(b.dataset.action)}));
document.getElementById('payBulkAll')?.addEventListener('change',ev=>{bulkRows().filter(r=>!r.hidden).forEach(r=>{const c=r.querySelector('.bulk-check');if(!c.disabled)c.checked=ev.target.checked});bulkRefresh()});
document.querySelector('.bulk-task-table')?.addEventListener('change',ev=>{if(ev.target.matches('.bulk-check'))bulkRefresh()});
document.getElementById('bulkSearch')?.addEventListener('input',ev=>{const q=ev.target.value.toLowerCase().trim();bulkRows().forEach(r=>r.hidden=!!q&&!(r.dataset.search+' '+r.textContent.toLowerCase()).includes(q));bulkRefresh()});
document.getElementById('payBulkModal')?.addEventListener('show.bs.modal',()=>{const preset=new Set(selectedRows().map(r=>r.dataset.code));bulkRows().forEach(r=>{r.hidden=false;const c=r.querySelector('.bulk-check');c.dataset.keep=preset.has(c.value)?'1':'0'});const s=document.getElementById('bulkSearch');if(s)s.value='';document.getElementById('bulkPayRef').value='';document.getElementById('bulkPayRemarks').value='';// an action with no task it can apply to is disabled (and never coloured); the first available one is selected
 const btns=[...document.querySelectorAll('#payBulkModal .dept-switch-btn')];btns.forEach(b=>{const ok=bulkRows().some(r=>(bulkCfg[b.dataset.action]?.ok||[]).includes(r.dataset.group));b.disabled=!ok;b.title=ok?'':'No task this action can be applied to';if(!ok)b.classList.remove('is-active')});
 const first=btns.find(b=>!b.disabled);if(first)setBulk(first.dataset.action);
 // when nothing was ticked in the table, tick every eligible task
 if(!preset.size)bulkRows().forEach(r=>{const c=r.querySelector('.bulk-check');if(!c.disabled)c.checked=true});bulkRefresh()});
document.getElementById('payBulkForm')?.addEventListener('submit',()=>{const box=document.getElementById('payBulkCodes');box.replaceChildren();bulkRows().forEach(r=>{const c=r.querySelector('.bulk-check');if(c.checked&&!c.disabled){const i=document.createElement('input');i.type='hidden';i.name='task_codes[]';i.value=c.value;box.appendChild(i)}})});
document.getElementById('taskRequestsTable')?.addEventListener('change',ev=>{if(ev.target.matches('.task-select'))render()});
document.getElementById('taskSelectAll')?.addEventListener('change',ev=>{filtered().map(r=>r.querySelector('.task-select')).filter(Boolean).forEach(c=>c.checked=ev.target.checked)});

document.addEventListener('DOMContentLoaded',()=>{
 document.getElementById('taskSearch')?.addEventListener('input',()=>{page=1;render()});
 ['taskStatusFilter','payMonthFilter','payDeptFilter','taskTableSize'].forEach(id=>document.getElementById(id)?.addEventListener('change',()=>{page=1;render()}));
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
