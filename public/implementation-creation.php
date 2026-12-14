<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/tasks_mail.php';
require_login();

$canView   = user_can_any(['view_implementation_report']);
$canCreate = user_can_any(['create_implementation_report']);
$canEdit   = user_can_any(['edit_implementation_report']);
$canSubmit = user_can_any(['submit_implementation_report_to_hos']);
if (!$canView && !$canCreate && !$canEdit && !$canSubmit) {
    http_response_code(403); require __DIR__ . '/access-denied.php'; exit;
}
$userId = (int)(current_user_id() ?? 0);
$deptStmt = $pdo->prepare('SELECT e.department, d.name AS department_name FROM users u JOIN employees e ON e.id=u.employee_id LEFT JOIN departments d ON d.id=e.department WHERE u.id=? LIMIT 1');
$deptStmt->execute([$userId]);
$userDepartment = $deptStmt->fetch() ?: ['department'=>null,'department_name'=>''];
$departmentId = (int)($userDepartment['department'] ?? 0);

function impl_money($value): string { return number_format((float)$value, 0, '.', ','); }
$activeFY = $pdo->query("SELECT fy.id, fy.financial_year FROM financial_years fy JOIN activity_statuses s ON s.id=fy.is_active WHERE s.status='Active' ORDER BY fy.id DESC LIMIT 1")->fetch() ?: null;
$activeFYId = (int)($activeFY['id'] ?? 0);
$errors = [];
$migrated = true;

/* ---------- Save the implementation report as DRAFT ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $storedPath = null; $oldFileToDelete = null;
    try {
        $act = (string)($_POST['action'] ?? '');
        if ($departmentId < 1) throw new RuntimeException('Your account is not linked to a department.');
        if ($act === 'submit_report') {
            if (!$canSubmit) throw new RuntimeException('You do not have permission to submit implementation reports.');
            $taskCode = trim((string)($_POST['task_code'] ?? ''));
            $draftId = IMP_ST_DRAFT; $reviewId = IMP_ST_UNDER_REVIEW;
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT t.id, t.department, rs.id AS rs_id FROM tasksmis_tasks t JOIN tasksmis_request_statuses rs ON rs.id=t.request_status WHERE t.task_code=? FOR UPDATE');
            $lock->execute([$taskCode]); $rows = $lock->fetchAll();
            if (!$rows) throw new RuntimeException('Invalid task.');
            foreach ($rows as $r) {
                if ((int)$r['department'] !== $departmentId) throw new RuntimeException('You can only submit your own department\'s reports.');
                if ((int)$r['rs_id'] < TASK_ST_UNDER_PAYMENT) throw new RuntimeException('The task has not been approved and forwarded to the Chief Accountant (Under Payment) yet.');
            }
            $rp = $pdo->prepare('SELECT id, implementation_report, status_id FROM tasksmis_implementation_reports WHERE task_code=? FOR UPDATE'); $rp->execute([$taskCode]); $report = $rp->fetch();
            if (!$report) throw new RuntimeException('Save the implementation report as Draft before submitting it.');
            if ((int)$report['status_id'] !== $draftId) throw new RuntimeException('This implementation report has already been submitted.');
            if (trim((string)$report['implementation_report']) === '') throw new RuntimeException('Fill in the implementation report text before submitting it.');
            $pdo->prepare('UPDATE tasksmis_implementation_reports SET status_id=?, updated_by=? WHERE id=?')->execute([$reviewId, $userId ?: null, (int)$report['id']]);
            $pdo->prepare('INSERT INTO tasksmis_implementation_comments (report_id, commented_by, action, comment) VALUES (?,?,?,?)')->execute([(int)$report['id'], $userId ?: null, 'Submitted', 'Submitted to HoS/HoU for review.']);
            $pdo->commit();
            tm_notify($pdo, 'report', 'submitted', IMP_ST_UNDER_REVIEW, [$taskCode], $userId);   // e-mail the HoS/HoU
            flash('success', 'The implementation report for task ' . $taskCode . ' was submitted to HoS/HoU.');
            redirect('implementation-creation.php');
        }
        if ($act !== 'save_draft') throw new RuntimeException('Unsupported action.');
        $taskCode = trim((string)($_POST['task_code'] ?? ''));
        $text = trim((string)($_POST['implementation'] ?? ''));
        $challenges = trim((string)($_POST['challenges'] ?? ''));
        $measures = trim((string)($_POST['measures'] ?? ''));
        $pctRaw = str_replace(',', '.', trim((string)($_POST['percentage'] ?? '0')));
        if ($pctRaw === '' || !is_numeric($pctRaw) || (float)$pctRaw < 0 || (float)$pctRaw > 100) throw new RuntimeException('Percentage of completion must be a number between 0 and 100.');
        $pct = round((float)$pctRaw, 2);
        if (mb_strlen($text) > 5000 || mb_strlen($challenges) > 3000 || mb_strlen($measures) > 3000) throw new RuntimeException('One of the text fields is too long.');

        // optional attachment
        $file = $_FILES['attachment'] ?? null; $hasFile = $file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if ($hasFile) {
            if (($file['error'] ?? 0) !== UPLOAD_ERR_OK) throw new RuntimeException(in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'The attachment exceeds the maximum allowed size of 5 MB.' : 'The attachment could not be uploaded.');
            if ((int)$file['size'] > 5 * 1024 * 1024) throw new RuntimeException('The attachment exceeds the maximum allowed size of 5 MB.');
            if (!is_uploaded_file($file['tmp_name'])) throw new RuntimeException('Invalid attachment upload.');
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
            $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
            $allowed = ['application/pdf','image/jpeg','image/png','image/gif','text/plain','text/csv','application/msword','application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/vnd.ms-excel','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'];
            if (!in_array($mime, $allowed, true) && !($mime === 'application/zip' && in_array($ext, ['docx','xlsx'], true))) throw new RuntimeException('Unsupported attachment type. Upload a PDF, image, Word, Excel, CSV or text file.');
        }

        $pdo->beginTransaction();
        $lock = $pdo->prepare('SELECT t.*, rs.id AS rs_id FROM tasksmis_tasks t JOIN tasksmis_request_statuses rs ON rs.id=t.request_status WHERE t.task_code=? ORDER BY t.id FOR UPDATE');
        $lock->execute([$taskCode]); $rows = $lock->fetchAll();
        if (!$rows) throw new RuntimeException('Invalid task.');
        $draftId = IMP_ST_DRAFT;
        foreach ($rows as $r) {
            if ((int)$r['department'] !== $departmentId) throw new RuntimeException('You can only report on your own department\'s tasks.');
            if ((int)$r['rs_id'] < TASK_ST_UNDER_PAYMENT) throw new RuntimeException('The implementation report can be filled only after the request is approved and forwarded to the Chief Accountant.');
        }
        // The report's status_id is the only implementation status: once it has left Draft the report is locked
        $existing = $pdo->prepare('SELECT id, status_id FROM tasksmis_implementation_reports WHERE task_code=? FOR UPDATE'); $existing->execute([$taskCode]); $existingReport = $existing->fetch();
        $reportId = (int)($existingReport['id'] ?? 0);
        if ($existingReport && (int)$existingReport['status_id'] !== $draftId) throw new RuntimeException('This implementation report has already been submitted and can no longer be edited.');
        if ($reportId > 0 ? !$canEdit : !$canCreate) throw new RuntimeException('You do not have permission to ' . ($reportId > 0 ? 'edit' : 'create') . ' implementation reports.');

        $received = is_array($_POST['received'] ?? null) ? $_POST['received'] : [];
        // the report text and % live only in tasksmis_implementation_reports; the task lines keep the fund received
        $upd = $pdo->prepare('UPDATE tasksmis_tasks SET received_fund=? WHERE id=?');
        foreach ($rows as $r) {
            if (empty($r['budget_id'])) { $amount = 0.0; }
            else {
                $raw = str_replace([',', ' '], '', (string)($received[(int)$r['id']] ?? ''));
                if ($raw === '' || !preg_match('/^\d+$/', $raw)) throw new RuntimeException('Enter the fund received for every GFS line (use 0 if nothing was received).');
                $amount = (float)$raw;
                if ($amount > (float)$r['approved_fund']) throw new RuntimeException('Fund received cannot exceed the approved fund of the GFS line.');
            }
            $upd->execute([$amount, (int)$r['id']]);
        }
        if ($reportId > 0) {
            $pdo->prepare('UPDATE tasksmis_implementation_reports SET implementation_report=?, challenges=?, measures=?, percentage=?, status_id=?, updated_by=? WHERE id=?')->execute([$text, $challenges, $measures, $pct, $draftId, $userId ?: null, $reportId]);
        } else {
            $pdo->prepare('INSERT INTO tasksmis_implementation_reports (task_code, implementation_report, challenges, measures, percentage, status_id, created_by, updated_by) VALUES (?,?,?,?,?,?,?,?)')->execute([$taskCode, $text, $challenges, $measures, $pct, $draftId, $userId ?: null, $userId ?: null]);
            $reportId = (int)$pdo->lastInsertId();
        }
        if ($hasFile) {
            $dir = dirname(__DIR__) . '/storage/implementation-attachments';
            if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Attachment storage could not be initialised.');
            $stored = bin2hex(random_bytes(24)); $storedPath = $dir . '/' . $stored;
            if (!move_uploaded_file($file['tmp_name'], $storedPath)) throw new RuntimeException('The attachment could not be stored.');
            $old = $pdo->prepare('SELECT stored_name FROM tasksmis_implementation_attachments WHERE report_id=?'); $old->execute([$reportId]); $oldName = $old->fetchColumn();
            if ($oldName) $oldFileToDelete = $dir . '/' . basename((string)$oldName);
            $pdo->prepare('DELETE FROM tasksmis_implementation_attachments WHERE report_id=?')->execute([$reportId]);
            $pdo->prepare('INSERT INTO tasksmis_implementation_attachments (report_id, original_name, stored_name, mime_type, file_size, uploaded_by) VALUES (?,?,?,?,?,?)')->execute([$reportId, mb_substr(basename((string)$file['name']), 0, 250), $stored, $mime, (int)$file['size'], $userId ?: null]);
        }
        $pdo->commit();
        if ($oldFileToDelete && is_file($oldFileToDelete)) @unlink($oldFileToDelete);
        flash('success', 'The implementation report for task ' . $taskCode . ' was saved as Draft.');
        redirect('implementation-creation.php');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($storedPath && is_file($storedPath)) @unlink($storedPath);
        $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'The implementation report could not be saved. Make sure the latest database migration was run.';
    }
}

/* ---------- Approved tasks of the user's department (Approved / forwarded to CA onwards) ---------- */
$tasks = [];
if ($departmentId > 0 && $activeFYId > 0) {
    try {
        $q = $pdo->prepare("SELECT t.*, rs.status AS request_status_label, imp.status AS imp_status_label, b.gfs_code, b.description AS gfs_description, a.activity_code, rep.id AS report_id, rep.implementation_report, rep.challenges, rep.measures, rep.percentage AS rep_percentage, att.id AS att_id, att.original_name AS att_name, att.file_size AS att_size FROM tasksmis_tasks t JOIN tasksmis_request_statuses rs ON rs.id=t.request_status LEFT JOIN tasksmis_budgets b ON b.id=t.budget_id LEFT JOIN tasksmis_activities a ON a.id=COALESCE(t.activity_id,b.activity_id) LEFT JOIN tasksmis_implementation_reports rep ON rep.task_code=t.task_code LEFT JOIN tasksmis_imp_statuses imp ON imp.id=rep.status_id LEFT JOIN tasksmis_implementation_attachments att ON att.report_id=rep.id WHERE t.department=? AND t.financial_year=? AND t.request_status>=8 ORDER BY t.weekstart DESC, t.task_code, t.id");
        $q->execute([$departmentId, $activeFYId]);
        foreach ($q->fetchAll() as $r) {
            $code = (string)$r['task_code'];
            if (!isset($tasks[$code])) {
                $hasReport = !empty($r['report_id']);
                $st = $hasReport ? (string)($r['imp_status_label'] ?: 'Draft') : 'Not started';
                $tasks[$code] = ['task_code'=>$code,'task'=>$r['task'],'weekstart'=>$r['weekstart'],'weekend'=>$r['weekend'],'month'=>(int)$r['month'],'year'=>(int)$r['year'],'ym'=>sprintf('%04d-%02d', (int)$r['year'], (int)$r['month']),'status'=>$st,'group'=>!$hasReport ? 'notstarted' : ($st === 'Draft' ? 'draft' : 'submitted'),
                    'editable'=>(!$hasReport || $st === 'Draft'),'has_report'=>$hasReport,'percentage'=>$hasReport ? (float)$r['rep_percentage'] : 0.0,
                    'report'=>(string)($r['implementation_report'] ?? ''),'challenges'=>(string)($r['challenges'] ?? ''),'measures'=>(string)($r['measures'] ?? ''),
                    'report_id'=>(int)($r['report_id'] ?? 0),'returned'=>'','attachment'=>!empty($r['att_id']) ? ['id'=>(int)$r['att_id'],'name'=>$r['att_name'],'size'=>(int)$r['att_size']] : null,
                    'lines'=>[],'requested'=>0.0,'approved'=>0.0,'received'=>0.0];
            }
            $tasks[$code]['lines'][] = ['id'=>(int)$r['id'],'has_budget'=>!empty($r['budget_id']),'label'=>($r['gfs_code'] ?? '') === '' ? '—' : trim((string)($r['activity_code'] ?? '') . ' - ' . $r['gfs_code'], ' -'),'description'=>$r['gfs_description'] ?: 'No financial GFS line','requested'=>(float)$r['amount_requested'],'approved'=>(float)$r['approved_fund'],'received'=>(float)$r['received_fund']];
            $tasks[$code]['requested'] += (float)$r['amount_requested']; $tasks[$code]['approved'] += (float)$r['approved_fund']; $tasks[$code]['received'] += (float)$r['received_fund'];
        }
    } catch (Throwable $e) { $migrated = false; }
}
// a report sent back by HoS/HoU (Draft again): show the reason to the Budget Officer
$byReport = [];
foreach ($tasks as $code => $t) { if ($t['report_id'] > 0 && $t['status'] === 'Draft') $byReport[$t['report_id']] = $code; }
if ($byReport) {
    try {
        $rq = $pdo->prepare('SELECT c.report_id, c.action, c.comment FROM tasksmis_implementation_comments c WHERE c.report_id IN (' . implode(',', array_fill(0, count($byReport), '?')) . ') ORDER BY c.id ASC');
        $rq->execute(array_keys($byReport));
        $lastC = [];
        foreach ($rq->fetchAll() as $c) $lastC[(int)$c['report_id']] = $c;
        foreach ($lastC as $rid => $c) { if (str_starts_with((string)$c['action'], 'Returned')) $tasks[$byReport[$rid]]['returned'] = 'Returned for correction: ' . $c['comment']; }
    } catch (Throwable $e) { /* comments table not installed yet */ }
}
// months present in the data (month + year come from tasksmis_tasks); default = active Tasks Month, otherwise the latest one
$monthOptions = [];
foreach ($tasks as $t) $monthOptions[$t['ym']] = date('F', mktime(0, 0, 0, $t['month'], 1)) . ', ' . $t['year'];
krsort($monthOptions);
$activeMonthRow = $pdo->query("SELECT tm.month, tm.year FROM tasksmis_month tm JOIN activity_statuses s ON s.id=tm.is_active AND s.status='Active' ORDER BY tm.year DESC, tm.month DESC, tm.id DESC LIMIT 1")->fetch() ?: null;
$activeYm = $activeMonthRow ? sprintf('%04d-%02d', (int)$activeMonthRow['year'], (int)$activeMonthRow['month']) : '';
$defaultYm = isset($monthOptions[$activeYm]) ? $activeYm : (string)(array_key_first($monthOptions) ?? '');
$cApproved = $cNot = $cDraft = $cSubmitted = 0; $fApproved = $fReceived = 0.0; $pendingOtherMonths = 0;
foreach ($tasks as $t) {
    if ($t['ym'] !== $defaultYm) { if ($t['group'] !== 'submitted') $pendingOtherMonths++; continue; }
    $cApproved++; if ($t['group'] === 'notstarted') $cNot++; elseif ($t['group'] === 'draft') $cDraft++; else $cSubmitted++;
    $fApproved += $t['approved']; $fReceived += $t['received'];
}
$summaryLabel = $defaultYm !== '' ? $monthOptions[$defaultYm] : 'All months';

$title = 'Task Implementation';
require_once __DIR__ . '/../includes/header.php';
$th = '<th>S/No.</th><th>Task</th><th>Implementation</th><th>GFS code description</th><th class="text-end">Fund requested</th><th class="text-end">Fund approved</th><th class="text-end">Fund received</th><th class="text-center">Action</th>';
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame task-requests-frame task-creation-page task-review-page task-approval-page task-impl-page">
    <?php foreach (flashes() as $flash): ?><div class="alert alert-<?= e((string)$flash['type']) ?> alert-dismissible fade show" role="alert"><?= e((string)$flash['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endforeach; ?>
    <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endforeach; ?>
    <?php if (!$activeFY): ?><div class="alert alert-warning">No active financial year is configured.</div><?php endif; ?>
    <?php if ($departmentId < 1): ?><div class="alert alert-warning">Your account is not linked to a department. Contact the system administrator.</div><?php endif; ?>
    <?php if (!$migrated): ?><div class="alert alert-warning">The implementation report tables are not installed yet. Run <code>database/migration_implementation.sql</code> once.</div><?php endif; ?>

    <?php if ($pendingOtherMonths > 0): ?><div class="alert alert-info"><i class="fa fa-info-circle me-1"></i>You also have <strong><?= (int)$pendingOtherMonths ?></strong> implementation report(s) waiting for action in other months. Use the <strong>Month</strong> filter to see them.</div><?php endif; ?>
    <div class="task-request-summary alert mb-3 text-center" role="status">
        <div class="task-summary-title"><i class="fa fa-tasks me-2" aria-hidden="true"></i>Implementation Summary · <span id="implSummaryLabel"><?= e($summaryLabel) ?></span></div>
        <div class="task-summary-grid">
            <div class="task-summary-item"><span class="task-summary-label">Approved tasks</span><strong id="sumTasks"><?= (int)$cApproved ?> task(s)</strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Reports not started</span><strong id="sumNot"><?= (int)$cNot ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Reports saved as Draft</span><strong id="sumDraft"><?= (int)$cDraft ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Reports submitted to HoS/HoU</span><strong id="sumSubmitted"><?= (int)$cSubmitted ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Total fund approved</span><strong id="sumApproved">Tsh <?= impl_money($fApproved) ?>/=</strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Total fund received</span><strong id="sumReceived">Tsh <?= impl_money($fReceived) ?>/=</strong></div>
        </div>
    </div>

    <div class="dt-toolbar d-flex justify-content-between align-items-center gap-3 flex-wrap mb-2"><div class="dt-buttons"><button type="button" class="dt-btn" onclick="primisTaskExport('copy')">Copy</button><button type="button" class="dt-btn" onclick="primisTaskExport('csv')">CSV</button><button type="button" class="dt-btn" onclick="primisTaskExport('excel')">Excel</button><button type="button" class="dt-btn" onclick="primisTaskExport('pdf')">PDF</button><button type="button" class="dt-btn" onclick="primisTaskExport('print')">Print</button></div></div>
    <div class="row g-2 mb-3"><div class="col-md-6"><input class="form-control" id="taskSearch" placeholder="Search"></div><div class="col-md-3"><select class="form-select" id="implMonthFilter" aria-label="Filter by month"><option value="">All months</option><?php foreach ($monthOptions as $ym => $lbl): ?><option value="<?= e($ym) ?>"<?= $ym === $defaultYm ? ' selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?></select></div><div class="col-md-3"><select class="form-select" id="taskStatusFilter" aria-label="Filter by implementation status"><option value="all" selected>All tasks</option><option value="notstarted">Not started</option><option value="draft">Draft</option><option value="submitted">Submitted</option></select></div></div>
    <div class="table-responsive user-table-responsive task-table-scroll">
        <table class="table align-middle table-hover task-grouped-table" id="taskRequestsTable">
            <colgroup><col class="tg-sn"><col class="tg-task"><col class="tg-impl"><col class="tg-desc"><col class="tg-amt"><col class="tg-amt"><col class="tg-amt"><col class="tg-action"></colgroup>
            <thead><tr><?= $th ?></tr></thead>
            <tbody>
            <?php foreach ($tasks as $t): $pill = $t['group'] === 'notstarted' ? 'is-notstarted' : ($t['group'] === 'draft' ? 'is-draft' : 'is-submitted'); $pct = (float)$t['percentage'];
                $attrs = 'data-bs-toggle="modal" data-bs-target="#implModal" data-returned="' . e($t['returned']) . '" data-code="' . e($t['task_code']) . '" data-task="' . e($t['task']) . '" data-start="' . e($t['weekstart']) . '" data-end="' . e($t['weekend']) . '" data-status="' . e($t['status']) . '" data-report="' . e($t['report']) . '" data-challenges="' . e($t['challenges']) . '" data-measures="' . e($t['measures']) . '" data-percentage="' . $pct . '" data-attachment="' . e(json_encode($t['attachment'], JSON_UNESCAPED_UNICODE)) . '" data-lines="' . e(json_encode($t['lines'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) . '"'; ?>
                <tr class="task-request-row" data-code="<?= e($t['task_code']) ?>" data-status="<?= e($t['status']) ?>" data-group="<?= e($t['group']) ?>" data-ym="<?= e($t['ym']) ?>" data-approved="<?= (float)$t['approved'] ?>" data-received="<?= (float)$t['received'] ?>" data-search="<?= e(strtolower($t['task_code'].' '.$t['task'].' '.$t['status'].' '.$t['report'].' '.implode(' ', array_column($t['lines'],'description')))) ?>">
                    <td class="task-serial"></td>
                    <td class="task-info-cell"><div class="fw-semibold task-name"><?= e($t['task']) ?></div><div class="small text-muted task-code-line"><?= e($t['task_code']) ?></div><div class="small text-muted"><span class="task-start"><?= e($t['weekstart']) ?></span> → <span class="task-end"><?= e($t['weekend']) ?></span></div></td>
                    <td class="impl-cell"><span class="task-status-pill <?= $pill ?>"><?= e($t['status']) ?></span><div class="impl-progress" title="<?= e(number_format($pct, 0)) ?>% complete"><span style="width:<?= max(0, min(100, $pct)) ?>%"></span></div><div class="small text-muted impl-pct"><?= e(number_format($pct, 0)) ?>% complete</div><?php if ($t['report'] !== ''): ?><div class="small impl-snippet"><?= e($t['report']) ?></div><?php endif; ?></td>
                    <td colspan="4" class="task-stack-cell"><div class="task-stack"><?php foreach ($t['lines'] as $l): ?><div class="task-stack-line" data-desc="<?= e($l['label'] . ' ' . $l['description']) ?>" data-requested="<?= impl_money($l['requested']) ?>" data-approved="<?= impl_money($l['approved']) ?>" data-received="<?= impl_money($l['received']) ?>"><div class="task-line-desc"><strong class="impl-gfs-code"><?= e($l['label']) ?></strong> <?= e($l['description']) ?></div><div class="task-line-amt"><?= impl_money($l['requested']) ?></div><div class="task-line-amt"><?= impl_money($l['approved']) ?></div><div class="task-line-amt"><?= $t['has_report'] ? impl_money($l['received']) : '—' ?></div></div><?php endforeach; ?><div class="task-stack-line task-total-line"><div class="task-line-desc text-end">Total</div><div class="task-line-amt"><?= impl_money($t['requested']) ?></div><div class="task-line-amt"><?= impl_money($t['approved']) ?></div><div class="task-line-amt"><?= $t['has_report'] ? impl_money($t['received']) : '—' ?></div></div></div></td>
                    <td class="task-action-cell">
                        <div class="dropdown task-action-dropdown">
                            <button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for <?= e($t['task_code']) ?>"><i class="fa fa-ellipsis-v"></i></button>
                            <ul class="dropdown-menu dropdown-menu-end task-action-menu">
                                <li class="task-menu-head"><?= e($t['task_code']) ?></li>
                                <li><button class="dropdown-item task-act-view" type="button" data-mode="view" <?= $attrs ?>><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</button></li>
                                <?php if ($t['editable'] && ($t['has_report'] ? $canEdit : $canCreate)): ?><li><button class="dropdown-item task-act-edit" type="button" data-mode="edit" <?= $attrs ?>><span class="task-act-icon"><i class="fa fa-pencil"></i></span><?= $t['has_report'] ? 'Edit report' : 'Fill report' ?></button></li><?php endif; ?>
                                <?php if ($t['group'] === 'draft' && $canSubmit): ?><li><button class="dropdown-item task-act-submit" type="button" <?= str_replace('#implModal', '#implSubmitModal', $attrs) ?>><span class="task-act-icon"><i class="fa fa-paper-plane"></i></span>Submit</button></li><?php endif; ?>
                            </ul>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <tr class="task-no-data" <?= $tasks ? 'hidden' : '' ?>><td colspan="8" class="primis-empty-state text-center py-5">No data available in table</td></tr>
            </tbody>
            <tfoot><tr><?= $th ?></tr></tfoot>
        </table>
    </div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><small class="text-muted" id="taskTableInfo"></small><div class="btn-group" id="taskTablePages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="taskTableSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div></div>

<?php if ($canSubmit): ?>
<div class="modal fade" id="implSubmitModal" tabindex="-1" aria-labelledby="implSubmitTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content task-confirm-content"><form method="post" id="implSubmitForm"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="submit_report"><input type="hidden" name="task_code" id="implSubmitCode">
<div class="modal-body p-4"><div class="task-confirm-icon is-success"><i class="fa fa-paper-plane"></i></div><h2 class="h5 text-center mb-1" id="implSubmitTitle">Submit implementation report?</h2><p class="text-muted text-center small mb-3" id="implSubmitTask"></p>
<ul class="impl-submit-facts"><li><span>Task code</span><strong id="implSubmitCodeText"></strong></li><li><span>Completion</span><strong id="implSubmitPct"></strong></li><li><span>Fund received</span><strong id="implSubmitReceived"></strong></li><li><span>Attachment</span><strong id="implSubmitFile"></strong></li></ul>
<div class="alert alert-warning small mb-0 mt-3"><i class="fa fa-exclamation-triangle me-1"></i>Once submitted to HoS/HoU the report can no longer be edited.</div></div>
<div class="modal-footer justify-content-center border-0 pt-0 pb-4"><button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success px-4"><i class="fa fa-paper-plane me-1"></i>Yes, submit</button></div></form></div></div></div>
<?php endif; ?>

<div class="modal fade" id="implModal" tabindex="-1" aria-labelledby="implModalLabel" aria-hidden="true"><div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable task-request-modal-dialog"><div class="modal-content task-view-content"><form method="post" enctype="multipart/form-data" id="implForm"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save_draft"><input type="hidden" name="task_code" id="implTaskCode">
<div class="modal-header task-view-header"><div class="task-view-heading"><span class="task-view-icon"><i class="fa fa-tasks"></i></span><div><h2 class="modal-title fs-5 mb-1" id="implModalLabel">Implementation Report</h2><div class="task-view-code" id="implCode"></div></div></div><div class="d-flex align-items-center gap-2"><span class="task-status-pill" id="implStatus"></span><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div></div>
<div class="modal-body"><div class="alert alert-warning d-none" id="implReturned" role="alert"></div>
<div class="task-view-task"><div class="task-view-label">Task</div><div id="implTaskText"></div><div class="small text-muted mt-1" id="implPeriod"></div></div>
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3 mb-2"><div class="task-view-label mb-0">Fund received per GFS code</div><button type="button" class="btn btn-outline-primary btn-sm edit-only" id="implFillAll"><i class="fa fa-files-o me-1"></i>Received in full</button></div>
<div class="table-responsive task-view-table-wrap"><table class="table align-middle mb-0 task-view-table"><thead><tr><th style="width:44px">#</th><th>GFS code</th><th>Description</th><th class="text-end">Fund approved</th><th class="text-end" style="min-width:170px">Fund received <span class="text-danger edit-only">*</span></th></tr></thead><tbody id="implLines"></tbody><tfoot><tr><th colspan="3" class="text-end">Total</th><th class="text-end" id="implApprovedTotal"></th><th class="text-end" id="implReceivedTotal"></th></tr></tfoot></table></div>
<div class="row g-3 mt-1">
<div class="col-12"><label for="implText" class="form-label fw-semibold">Implementation report</label><textarea class="form-control" id="implText" name="implementation" rows="4" maxlength="5000" placeholder="Describe how the task was implemented..."></textarea></div>
<div class="col-md-6"><label for="implChallenges" class="form-label fw-semibold">Challenges encountered</label><textarea class="form-control" id="implChallenges" name="challenges" rows="3" maxlength="3000" placeholder="Challenges met during implementation..."></textarea></div>
<div class="col-md-6"><label for="implMeasures" class="form-label fw-semibold">Measures used to overcome the challenges</label><textarea class="form-control" id="implMeasures" name="measures" rows="3" maxlength="3000" placeholder="What was done to overcome them..."></textarea></div>
<div class="col-md-6"><label for="implPct" class="form-label fw-semibold">Percentage of completion <span class="text-danger edit-only">*</span></label><div class="impl-pct-box"><input type="range" class="form-range" id="implPctRange" min="0" max="100" step="1" value="0" aria-label="Percentage of completion"><div class="input-group impl-pct-input"><input type="number" class="form-control" id="implPct" name="percentage" min="0" max="100" step="0.01" value="0" required><span class="input-group-text">%</span></div></div></div>
<div class="col-md-6"><label for="implFile" class="form-label fw-semibold">Attach file</label><input type="file" class="form-control" id="implFile" name="attachment" accept=".pdf,.jpg,.jpeg,.png,.gif,.txt,.csv,.doc,.docx,.xls,.xlsx"><div class="form-text" id="implFileHelp">PDF, image, Word, Excel, CSV or text file — up to 5 MB.</div><div class="impl-current-file d-none" id="implCurrentFile"></div></div>
</div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-primary px-4 d-none" id="implSaveBtn"><i class="fa fa-save me-1"></i>Save as Draft</button></div>
</form></div></div></div>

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
</style>
<script>
(function(){
let page=1;
const esc=t=>String(t).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#39;');
const money=n=>Number(n).toLocaleString('en-US',{maximumFractionDigits:0});
const num=v=>Number(String(v||'').replace(/,/g,''))||0;
const rowsAll=()=>{const t=document.getElementById('taskRequestsTable');return t?[...t.tBodies[0].querySelectorAll('tr.task-request-row')]:[]};
const filtered=()=>{const q=(document.getElementById('taskSearch')?.value||'').toLowerCase().trim(),g=document.getElementById('taskStatusFilter')?.value||'all',ym=document.getElementById('implMonthFilter')?.value||'';
 return rowsAll().filter(r=>(g==='all'||r.dataset.group===g)&&(!ym||r.dataset.ym===ym)&&(!q||(r.dataset.search+' '+r.textContent.toLowerCase()).includes(q)))};
function updateSummary(){
 const sel=document.getElementById('implMonthFilter');if(!sel)return;const ym=sel.value,rows=rowsAll().filter(r=>!ym||r.dataset.ym===ym);
 let ns=0,dr=0,su=0,fa=0,fr=0;rows.forEach(r=>{const g=r.dataset.group;if(g==='notstarted')ns++;else if(g==='draft')dr++;else su++;fa+=Number(r.dataset.approved);fr+=Number(r.dataset.received)});
 const set=(id,v)=>{const e=document.getElementById(id);if(e)e.textContent=v};
 set('implSummaryLabel',ym?sel.selectedOptions[0].textContent:'All months');set('sumTasks',rows.length+' task(s)');set('sumNot',ns);set('sumDraft',dr);set('sumSubmitted',su);
 set('sumApproved','Tsh '+money(fa)+'/=');set('sumReceived','Tsh '+money(fr)+'/=')}
// header/footer click-to-sort (app.js) reorders the rows: show the first page in the new order
document.getElementById('taskRequestsTable')?.addEventListener('primis:table-sorted',()=>{page=1;render()});
function render(){
 const t=document.getElementById('taskRequestsTable');if(!t)return;
 const size=Number(document.getElementById('taskTableSize')?.value)||25,all=rowsAll(),f=filtered(),pages=Math.max(1,Math.ceil(f.length/size));
 page=Math.min(page,pages);all.forEach(r=>r.hidden=true);
 f.slice((page-1)*size,page*size).forEach((r,i)=>{r.hidden=false;r.querySelector('.task-serial').textContent=String((page-1)*size+i+1)});
 const e=t.tBodies[0].querySelector('.task-no-data');if(e)e.hidden=f.length>0;
 document.getElementById('taskTableInfo').textContent=f.length?`Showing ${(page-1)*size+1}–${Math.min(page*size,f.length)} of ${f.length} tasks`:'No matching tasks';
 const nav=document.getElementById('taskTablePages');nav.replaceChildren();
 const btn=(l,d,a,fn)=>{const b=document.createElement('button');b.type='button';b.className='btn btn-sm '+(a?'btn-primary':'btn-outline-secondary');b.textContent=l;b.disabled=d;b.onclick=fn;nav.appendChild(b)};
 btn('Previous',page===1,false,()=>{page--;render()});
 const max=7,st=Math.max(1,Math.min(page-Math.floor(max/2),pages-max+1));
 for(let n=st;n<st+Math.min(max,pages);n++)btn(String(n),false,n===page,()=>{page=n;render()});
 btn('Next',page===pages,false,()=>{page++;render()});
 updateSummary();
}
window.primisTaskExport=function(kind){
 const data=[['S/No.','Task code','Task','Implementation status','% complete','GFS code description','Fund requested','Fund approved','Fund received']];
 filtered().forEach((r,i)=>{
  const name=r.querySelector('.task-name').textContent.trim(),pct=r.querySelector('.impl-pct').textContent.trim();
  r.querySelectorAll('.task-stack-line[data-desc]').forEach((l,j)=>data.push([j===0?String(i+1):'',j===0?r.dataset.code:'',j===0?name:'',j===0?r.dataset.status:'',j===0?pct:'',l.dataset.desc,l.dataset.requested,l.dataset.approved,l.dataset.received]));
 });
 if(kind==='copy'){navigator.clipboard?.writeText(data.map(r=>r.join('\t')).join('\n'));return}
 if(kind==='print'||kind==='pdf'){const w=window.open('','_blank');if(!w)return;w.document.write('<!doctype html><html><head><title>Task Implementation</title><style>body{font:11px Arial;padding:20px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:5px;text-align:left}th{background:#f1f4f8}</style></head><body><h2>Task Implementation</h2><table>'+data.map((r,i)=>'<tr>'+r.map(c=>i===0?'<th>'+esc(c)+'</th>':'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>');w.document.close();w.focus();setTimeout(()=>w.print(),300);return}
 const csv=data.map(r=>r.map(c=>'"'+c.replaceAll('"','""')+'"').join(',')).join('\n');
 const html='<html><head><meta charset="UTF-8"></head><body><table>'+data.map(r=>'<tr>'+r.map(c=>'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>';
 const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([kind==='excel'?html:'\ufeff'+csv],{type:kind==='excel'?'application/vnd.ms-excel':'text/csv;charset=utf-8'}));a.download=kind==='excel'?'task-implementation.xls':'task-implementation.csv';a.click();URL.revokeObjectURL(a.href);
};

/* Implementation report modal (view / fill / edit) */
const form=document.getElementById('implForm');
function sumReceived(){let t=0;document.querySelectorAll('#implLines .impl-received').forEach(i=>t+=num(i.value));return t}
function validateReceived(){document.querySelectorAll('#implLines .impl-received').forEach(i=>{const over=num(i.value)>Number(i.dataset.max);i.setCustomValidity(over?'Fund received cannot exceed the approved fund ('+money(i.dataset.max)+').':'');i.classList.toggle('is-invalid',over)});document.getElementById('implReceivedTotal').textContent=money(sumReceived())}
document.getElementById('implModal')?.addEventListener('show.bs.modal',ev=>{
 const b=ev.relatedTarget;if(!b)return;const edit=b.dataset.mode==='edit',set=(id,v)=>{document.getElementById(id).textContent=v};
 form.classList.toggle('impl-readonly',!edit);
 set('implModalLabel',edit?(b.dataset.report||b.dataset.status!=='Not started'?'Edit Implementation Report':'Fill Implementation Report'):'Implementation Report');
 set('implCode',b.dataset.code||'');document.getElementById('implTaskCode').value=b.dataset.code||'';
 set('implTaskText',b.dataset.task||'');set('implPeriod',(b.dataset.start||'')+' → '+(b.dataset.end||''));
 const st=document.getElementById('implStatus'),s=b.dataset.status||'';st.textContent=s;st.className='task-status-pill '+(s==='Not started'?'is-notstarted':(s==='Draft'?'is-draft':'is-submitted'));const rt=document.getElementById('implReturned');if(rt){rt.textContent=b.dataset.returned||'';rt.classList.toggle('d-none',!b.dataset.returned)}
 let lines=[];try{lines=JSON.parse(b.dataset.lines||'[]')}catch(_e){}
 const body=document.getElementById('implLines');body.replaceChildren();
 lines.forEach((l,i)=>{const tr=document.createElement('tr');
  [String(i+1),l.label||'—',l.description,money(l.approved)].forEach((v,k)=>{const td=document.createElement('td');td.textContent=v;if(k===3)td.className='text-end task-num';if(k===1)td.className='task-num';tr.appendChild(td)});
  const td=document.createElement('td');td.className='text-end task-num';
  if(l.has_budget){if(edit){const inp=document.createElement('input');inp.type='text';inp.inputMode='numeric';inp.autocomplete='off';inp.required=true;inp.className='form-control form-control-sm amount-input-sm impl-received';inp.name='received['+l.id+']';inp.dataset.max=l.approved;inp.value=money(l.received);td.appendChild(inp)}else td.textContent=money(l.received)}else td.textContent='—';
  tr.appendChild(td);body.appendChild(tr)});
 set('implApprovedTotal',money(lines.reduce((a,l)=>a+Number(l.approved),0)));
 const text=document.getElementById('implText'),ch=document.getElementById('implChallenges'),me=document.getElementById('implMeasures'),pct=document.getElementById('implPct'),rng=document.getElementById('implPctRange'),file=document.getElementById('implFile');
 text.value=b.dataset.report||'';ch.value=b.dataset.challenges||'';me.value=b.dataset.measures||'';pct.value=b.dataset.percentage||'0';rng.value=b.dataset.percentage||'0';file.value='';
 [text,ch,me,pct,rng,file].forEach(x=>{x.disabled=!edit;});
 text.readOnly=ch.readOnly=me.readOnly=!edit;
 document.getElementById('implFile').closest('.col-md-6').classList.toggle('d-none',!edit&&!b.dataset.attachment||false);
 let att=null;try{att=JSON.parse(b.dataset.attachment||'null')}catch(_e){}
 const cur=document.getElementById('implCurrentFile');cur.classList.toggle('d-none',!att);
 if(att){cur.innerHTML='<i class="fa fa-paperclip me-1"></i><a href="download-implementation-attachment.php?id='+att.id+'">'+esc(att.name)+'</a> <span class="text-muted">('+Math.max(1,Math.round(att.size/1024))+' KB)</span>'+(edit?' — choosing a new file replaces it.':'')}
 document.getElementById('implFile').classList.toggle('d-none',!edit);document.getElementById('implFileHelp').classList.toggle('d-none',!edit);
 document.getElementById('implSaveBtn')?.classList.toggle('d-none',!edit);
 if(edit)validateReceived();else document.getElementById('implReceivedTotal').textContent=money(lines.reduce((a,l)=>a+Number(l.received),0));
});
document.getElementById('implFillAll')?.addEventListener('click',()=>{document.querySelectorAll('#implLines .impl-received').forEach(i=>{i.value=money(i.dataset.max)});validateReceived()});
document.getElementById('implLines')?.addEventListener('input',ev=>{const i=ev.target;if(!i.matches('.impl-received'))return;const raw=i.value.replace(/[^0-9]/g,'');i.value=raw?Number(raw).toLocaleString('en-US'):'';validateReceived()});
const pctIn=document.getElementById('implPct'),pctRg=document.getElementById('implPctRange');
pctRg?.addEventListener('input',()=>{pctIn.value=pctRg.value});pctIn?.addEventListener('input',()=>{const v=Math.max(0,Math.min(100,Number(pctIn.value)||0));pctRg.value=v});
form?.addEventListener('submit',()=>{document.querySelectorAll('#implLines .impl-received').forEach(i=>i.value=i.value.replace(/,/g,''))});

document.getElementById('implSubmitModal')?.addEventListener('show.bs.modal',ev=>{
 const b=ev.relatedTarget;if(!b)return;const set=(id,v)=>{document.getElementById(id).textContent=v};
 let lines=[];try{lines=JSON.parse(b.dataset.lines||'[]')}catch(_e){}let att=null;try{att=JSON.parse(b.dataset.attachment||'null')}catch(_e){}
 document.getElementById('implSubmitCode').value=b.dataset.code||'';set('implSubmitCodeText',b.dataset.code||'');set('implSubmitTask',b.dataset.task||'');
 set('implSubmitPct',Number(b.dataset.percentage||0)+'%');set('implSubmitReceived','Tsh '+money(lines.reduce((a,l)=>a+Number(l.received),0))+'/=');set('implSubmitFile',att?att.name:'None');
});

document.addEventListener('DOMContentLoaded',()=>{
 document.getElementById('taskSearch')?.addEventListener('input',()=>{page=1;render()});
 ['taskStatusFilter','implMonthFilter','taskTableSize'].forEach(id=>document.getElementById(id)?.addEventListener('change',()=>{page=1;render()}));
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
