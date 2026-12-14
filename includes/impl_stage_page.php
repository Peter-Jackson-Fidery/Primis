<?php
/**
 * Shared engine for the implementation-report stage pages (HoS/HoU review, AAS PC analysis, RAS approval).
 * The wrapper page defines $cfg and then requires this file. One set of transition rules serves both the
 * single-report modal (three-dot menu) and the Bulk Actions modal.
 *
 * Workflow (tasksmis_imp_statuses):
 *   Draft(1) -> Under Review(2) -> Reviewed . to forward(6) -> Under Analysis(3) -> Analyzed . to forward(7) -> Pending Approval(4) -> Approved(5)
 */
declare(strict_types=1);
require_once __DIR__ . '/tasks_mail.php';

$userId = (int)(current_user_id() ?? 0);
$statusNames = [];
foreach ($pdo->query('SELECT id, status FROM tasksmis_imp_statuses') as $sr) $statusNames[(int)$sr['id']] = (string)$sr['status'];

/* actions this user may perform (every listed permission is required) */
$allowed = [];
foreach ($cfg['actions'] as $key => $a) { $ok = true; foreach ($a['perm'] as $pn) { if (!user_can_any([$pn])) { $ok = false; break; } } if ($ok) $allowed[$key] = $a; }
$canViewList = user_can_any($cfg['view_perms']);
if (!$canViewList && !$allowed) { http_response_code(403); require __DIR__ . '/../public/access-denied.php'; exit; }

$departmentId = 0; $scopeAll = $cfg['scope'] === 'all';
if (!$scopeAll) {
    $d = $pdo->prepare('SELECT e.department FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=? LIMIT 1');
    $d->execute([$userId]); $departmentId = (int)$d->fetchColumn();
}

function impl_stage_money($v): string { return number_format((float)$v, 0, '.', ','); }

/** ONE decision on ONE report (inside a transaction): status moves exactly as configured (the report's status_id is the only implementation status), audit trail written. */
function impl_stage_apply(PDO $pdo, int $reportId, array $act, int $userId, string $comment, int $deptScope, array $statusNames): string {
    $q = $pdo->prepare('SELECT id, task_code, status_id FROM tasksmis_implementation_reports WHERE id=? FOR UPDATE');
    $q->execute([$reportId]); $rep = $q->fetch();
    if (!$rep) throw new RuntimeException('Implementation report not found.');
    $code = (string)$rep['task_code'];
    $t = $pdo->prepare('SELECT DISTINCT department FROM tasksmis_tasks WHERE task_code=?'); $t->execute([$code]); $depts = $t->fetchAll(PDO::FETCH_COLUMN);
    if ($deptScope > 0 && (count($depts) !== 1 || (int)$depts[0] !== $deptScope)) throw new RuntimeException('Report ' . $code . ' does not belong to your department.');
    $from = (int)$rep['status_id'];
    if (!in_array($from, $act['from'], true)) throw new RuntimeException('Report ' . $code . ' is ' . ($statusNames[$from] ?? 'in another stage') . ': "' . $act['label'] . '" cannot be applied to it.');
    $pdo->prepare('UPDATE tasksmis_implementation_reports SET status_id=?, updated_by=? WHERE id=? AND status_id=?')->execute([$act['to'], $userId ?: null, $reportId, $from]);
    $pdo->prepare('INSERT INTO tasksmis_implementation_comments (report_id, commented_by, action, comment) VALUES (?,?,?,?)')->execute([$reportId, $userId ?: null, $act['log'], $comment]);
    return $code;
}

$activeFY = $pdo->query("SELECT fy.id, fy.financial_year FROM financial_years fy JOIN activity_statuses s ON s.id=fy.is_active WHERE s.status='Active' ORDER BY fy.id DESC LIMIT 1")->fetch() ?: null;
$activeFYId = (int)($activeFY['id'] ?? 0);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $post = (string)($_POST['action'] ?? '');
    try {
        $bulk = str_starts_with($post, 'bulk:'); $key = $bulk ? substr($post, 5) : $post;
        if (!isset($cfg['actions'][$key])) throw new RuntimeException('Unsupported action.');
        if (!isset($allowed[$key])) throw new RuntimeException('You do not have permission to perform this action.');
        if (!$scopeAll && $departmentId < 1) throw new RuntimeException('Your account is not linked to a department.');
        $act = $allowed[$key];
        $comment = trim((string)($_POST['comment'] ?? ''));
        if ($comment === '') throw new RuntimeException('A comment is required.');
        if (mb_strlen($comment) > 1000) throw new RuntimeException('The comment cannot exceed 1,000 characters.');
        $ids = $bulk ? array_values(array_unique(array_filter(array_map('intval', (array)($_POST['report_ids'] ?? [])), static fn($v) => $v > 0))) : [(int)($_POST['report_id'] ?? 0)];
        if (!$ids || $ids[0] < 1) throw new RuntimeException('Select at least one implementation report.');
        if (count($ids) > 300) throw new RuntimeException('Select at most 300 reports at a time.');
        sort($ids);
        $pdo->beginTransaction();
        $codes = [];
        foreach ($ids as $rid) $codes[] = impl_stage_apply($pdo, $rid, $act, $userId, $comment, ($scopeAll ? 0 : $departmentId), $statusNames);
        $pdo->commit();
        // e-mail whoever acts next (a "save" step moves to a status nobody else holds, so tm_notify sends nothing)
        tm_notify($pdo, 'report', tm_event('report', (int)$act['to'], array_map('intval', (array)$act['from'])), (int)$act['to'], $codes, $userId, $comment);
        $to = $statusNames[$act['to']] ?? '';
        flash('success', count($codes) === 1 ? 'Implementation report ' . $codes[0] . ': "' . $act['label'] . '" done. Status: ' . $to . '.' : count($codes) . ' implementation reports: "' . $act['label'] . '" done. Status: ' . $to . '.');
        redirect($cfg['file']);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'The action could not be completed. Please try again.';
    }
}

/* ---- reports that have reached this stage ---- */
$reports = []; $departments = [];
if ($activeFYId > 0 && ($scopeAll || $departmentId > 0)) {
    $marks = implode(',', array_fill(0, count($cfg['reached']), '?'));
    $sql = "SELECT r.id AS report_id, r.task_code, r.implementation_report, r.challenges, r.measures, r.percentage, r.status_id, t.task, t.weekstart, t.weekend, t.department, t.approved_fund, t.received_fund, d.name AS department_name, b.gfs_code, b.description AS gfs_description, a.activity_code, att.id AS att_id, att.original_name AS att_name, att.file_size AS att_size FROM tasksmis_implementation_reports r JOIN tasksmis_tasks t ON t.task_code=r.task_code LEFT JOIN departments d ON d.id=t.department LEFT JOIN tasksmis_budgets b ON b.id=t.budget_id LEFT JOIN tasksmis_activities a ON a.id=COALESCE(t.activity_id,b.activity_id) LEFT JOIN tasksmis_implementation_attachments att ON att.report_id=r.id WHERE t.financial_year=? AND r.status_id IN ($marks)" . ($scopeAll ? '' : ' AND t.department=?') . ' ORDER BY d.name, t.weekstart DESC, r.task_code, t.id';
    $params = array_merge([$activeFYId], $cfg['reached'], $scopeAll ? [] : [$departmentId]);
    $q = $pdo->prepare($sql); $q->execute($params);
    foreach ($q->fetchAll() as $r) {
        $id = (int)$r['report_id'];
        if (!isset($reports[$id])) $reports[$id] = ['id'=>$id,'code'=>(string)$r['task_code'],'task'=>(string)$r['task'],'start'=>(string)$r['weekstart'],'end'=>(string)$r['weekend'],'dept_id'=>(int)$r['department'],'department'=>(string)($r['department_name'] ?: '—'),'sid'=>(int)$r['status_id'],'status'=>$statusNames[(int)$r['status_id']] ?? '—','pct'=>(float)$r['percentage'],'report'=>(string)$r['implementation_report'],'challenges'=>(string)$r['challenges'],'measures'=>(string)$r['measures'],'attachment'=>!empty($r['att_id']) ? ['id'=>(int)$r['att_id'],'name'=>(string)$r['att_name'],'size'=>(int)$r['att_size']] : null,'lines'=>[],'approved'=>0.0,'received'=>0.0,'history'=>[]];
        $reports[$id]['lines'][] = ['label'=>($r['gfs_code'] ?? '') === '' ? '—' : trim((string)($r['activity_code'] ?? '') . ' - ' . $r['gfs_code'], ' -'),'description'=>$r['gfs_description'] ?: 'No financial GFS line','approved'=>(float)$r['approved_fund'],'received'=>(float)$r['received_fund']];
        $reports[$id]['approved'] += (float)$r['approved_fund']; $reports[$id]['received'] += (float)$r['received_fund'];
        $departments[(int)$r['department']] = (string)($r['department_name'] ?: '—');
    }
    if ($reports) {
        foreach (array_chunk(array_keys($reports), 500) as $chunk) {
            try {
                $cq = $pdo->prepare('SELECT c.report_id, c.action, c.comment, c.created_at, TRIM(CONCAT(COALESCE(e.firstname,\'\'),\' \',COALESCE(e.surname,\'\'))) AS by_name FROM tasksmis_implementation_comments c LEFT JOIN users u ON u.id=c.commented_by LEFT JOIN employees e ON e.id=u.employee_id WHERE c.report_id IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') ORDER BY c.id ASC');
                $cq->execute($chunk);
                foreach ($cq->fetchAll() as $c) $reports[(int)$c['report_id']]['history'][] = ['action'=>$c['action'],'comment'=>$c['comment'],'by'=>$c['by_name'] ?: '—','at'=>substr((string)$c['created_at'], 0, 16)];
            } catch (Throwable $e) { /* comments table not installed yet */ }
        }
    }
}
asort($departments);
/* summary: every report is counted once, by its status */
$total = count($reports); $open = 0;
foreach ($reports as $r) if (in_array($r['sid'], $cfg['open'], true)) $open++;
$stProgress = fund_card_state((float)($total - $open), (float)$total, ['none' => '', 'danger' => '', 'warning' => '', 'success' => '']);
$cards = [];
foreach ($cfg['cards'] as $c) {
    $n = $c['statuses'] === null ? $total : count(array_filter($reports, static fn($r) => in_array($r['sid'], $c['statuses'], true)));
    $cards[] = ['label' => $c['label'], 'n' => $n, 'class' => $c['statuses'] === null ? '' : $stProgress['class']];
}
$title = $cfg['title'];
require_once __DIR__ . '/header.php';
$th = '<th>S/No.</th><th>Department</th><th>Task</th><th>Period</th><th class="text-end">Completion</th><th class="text-end">Fund approved</th><th class="text-end">Fund received</th><th class="text-center">Action</th>';
$jsActions = [];
foreach ($allowed as $k => $a) $jsActions[] = ['key'=>$k,'label'=>$a['label'],'cls'=>$a['cls'],'icon'=>$a['icon'],'help'=>$a['help'],'from'=>$a['from']];
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame task-requests-frame task-creation-page task-review-page task-analysis-page task-approval-page impl-stage-page">
    <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end">
    <?php if ($allowed): ?><div class="page-actions d-flex flex-wrap gap-2"><button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#bulkImplModal"<?= $open ? '' : ' disabled' ?>><i class="fa fa-tasks me-1"></i>Bulk Actions</button></div><?php endif; ?></div>
    <?php foreach (flashes() as $flash): ?><div class="alert alert-<?= e((string)$flash['type']) ?> alert-dismissible fade show" role="alert"><?= e((string)$flash['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endforeach; ?>
    <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endforeach; ?>
    <?php if (!$activeFY): ?><div class="alert alert-warning">No active financial year is configured.</div><?php endif; ?>
    <?php if (!$scopeAll && $departmentId < 1): ?><div class="alert alert-warning">Your account is not linked to a department.</div><?php endif; ?>

    <div class="task-request-summary alert mb-3 text-center" role="status">
        <div class="task-summary-title"><i class="fa <?= e($cfg['icon']) ?> me-2" aria-hidden="true"></i><?= e($cfg['summary_title']) ?><?= $activeFY ? ' · ' . e((string)$activeFY['financial_year']) : '' ?></div>
        <div class="task-summary-grid">
            <?php foreach ($cards as $c): ?><div class="task-summary-item <?= e($c['class']) ?>"><span class="task-summary-label"><?= e($c['label']) ?></span><strong><?= (int)$c['n'] ?></strong></div><?php endforeach; ?>
        </div>
    </div>

    <div class="dt-toolbar d-flex justify-content-between align-items-center gap-3 flex-wrap mb-2"><div class="dt-buttons"><button type="button" class="dt-btn" onclick="primisImplExport('copy')">Copy</button><button type="button" class="dt-btn" onclick="primisImplExport('csv')">CSV</button><button type="button" class="dt-btn" onclick="primisImplExport('excel')">Excel</button><button type="button" class="dt-btn" onclick="primisImplExport('pdf')">PDF</button><button type="button" class="dt-btn" onclick="primisImplExport('print')">Print</button></div></div>
    <div class="row g-2 mb-3"><div class="col-lg-5"><input class="form-control" id="implSearch" placeholder="Search"></div><div class="col-lg-4"><select class="form-select" id="implDeptFilter" aria-label="Filter by department"><option value="">All departments</option><?php foreach ($departments as $did => $dname): ?><option value="<?= (int)$did ?>"><?= e($dname) ?></option><?php endforeach; ?></select></div><div class="col-lg-3"><select class="form-select" id="implStatusFilter" aria-label="Filter by status"><option value="open" selected>Awaiting <?= e($cfg['role_label']) ?> action</option><?php foreach ($cfg['reached'] as $sid): ?><option value="s<?= (int)$sid ?>"><?= e($statusNames[$sid] ?? '') ?></option><?php endforeach; ?><option value="all">All reports</option></select></div></div>
    <div class="table-responsive user-table-responsive task-table-scroll">
        <table class="table align-middle table-hover task-grouped-table" id="implTable">
            <colgroup><col class="ig-sn"><col class="ig-dept"><col class="ig-task"><col class="ig-period"><col class="ig-pct"><col class="ig-amt"><col class="ig-amt"><col class="ig-action"></colgroup>
            <thead><tr><?= $th ?></tr></thead>
            <tbody>
            <?php foreach ($reports as $r): $isOpen = in_array($r['sid'], $cfg['open'], true);
                $pill = $r['sid'] === IMP_ST_APPROVED ? 'is-submitted' : ($isOpen ? 'is-draft' : 'is-analysed');
                $json = ['id'=>$r['id'],'code'=>$r['code'],'task'=>$r['task'],'department'=>$r['department'],'start'=>$r['start'],'end'=>$r['end'],'status'=>$r['status'],'sid'=>$r['sid'],'pct'=>$r['pct'],'report'=>$r['report'],'challenges'=>$r['challenges'],'measures'=>$r['measures'],'attachment'=>$r['attachment'],'lines'=>$r['lines'],'history'=>$r['history']]; ?>
                <tr class="impl-row" data-id="<?= (int)$r['id'] ?>" data-sid="<?= (int)$r['sid'] ?>" data-open="<?= $isOpen ? '1' : '0' ?>" data-dept="<?= (int)$r['dept_id'] ?>" data-dept-name="<?= e($r['department']) ?>" data-code="<?= e($r['code']) ?>" data-json="<?= e(json_encode($json, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) ?>" data-search="<?= e(strtolower($r['code'].' '.$r['task'].' '.$r['department'].' '.$r['status'].' '.$r['report'].' '.implode(' ', array_column($r['lines'],'description')))) ?>">
                    <td class="task-serial"></td>
                    <td class="task-dept-cell"><?= e($r['department']) ?></td>
                    <td class="task-info-cell"><div class="fw-semibold task-name"><?= e($r['task']) ?></div><div class="small text-muted task-code-line"><?= e($r['code']) ?></div><div class="mt-1"><span class="task-status-pill <?= $pill ?>"><?= e($r['status']) ?></span></div></td>
                    <td class="task-period"><span class="task-start"><?= e($r['start']) ?></span><br><span class="task-end"><?= e($r['end']) ?></span></td>
                    <td class="text-end task-num"><?= rtrim(rtrim(number_format($r['pct'], 2), '0'), '.') ?>%</td>
                    <td class="text-end task-num"><?= impl_stage_money($r['approved']) ?></td>
                    <td class="text-end task-num"><?= impl_stage_money($r['received']) ?></td>
                    <td class="task-action-cell">
                        <div class="dropdown task-action-dropdown">
                            <button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for <?= e($r['code']) ?>"><i class="fa fa-ellipsis-v"></i></button>
                            <ul class="dropdown-menu dropdown-menu-end task-action-menu">
                                <li class="task-menu-head"><?= e($r['code']) ?></li>
                                <li><button class="dropdown-item" type="button" data-impl-open="view"><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</button></li>
                                <?php if ($allowed && $isOpen): ?><li><button class="dropdown-item" type="button" data-impl-open="decide"><span class="task-act-icon"><i class="fa fa-gavel"></i></span>Decide</button></li><?php endif; ?>
                            </ul>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            <tr class="task-no-data" <?= $reports ? 'hidden' : '' ?>><td colspan="8" class="primis-empty-state text-center py-5">No data available in table</td></tr>
            </tbody>
            <tfoot><tr><?= $th ?></tr></tfoot>
        </table>
    </div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><small class="text-muted" id="implInfo"></small><div class="btn-group" id="implPages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="implSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div></div>

<div class="modal fade" id="implStageModal" tabindex="-1" aria-labelledby="implStageLabel" aria-hidden="true"><div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable task-request-modal-dialog"><div class="modal-content task-view-content"><form method="post" id="implStageForm"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="report_id" id="isReportId"><input type="hidden" name="action" id="isActionField" value="">
<div class="modal-header task-view-header"><div class="task-view-heading"><span class="task-view-icon"><i class="fa fa-tasks"></i></span><div><h2 class="modal-title fs-5 mb-1" id="implStageLabel">Implementation Report</h2><div class="task-view-code" id="isCode"></div></div></div><div class="d-flex align-items-center gap-2"><span class="task-status-pill" id="isStatus"></span><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div></div>
<div class="modal-body">
<div class="task-view-task"><div class="task-view-label">Task</div><div id="isTask"></div><div class="small text-muted mt-1" id="isPeriod"></div></div>
<div class="task-view-label mt-3 mb-2">Fund received per GFS code</div>
<div class="table-responsive task-view-table-wrap"><table class="table align-middle mb-0 task-view-table"><thead><tr><th style="width:44px">#</th><th>GFS code</th><th>Description</th><th class="text-end">Fund approved</th><th class="text-end" style="min-width:170px">Fund received</th></tr></thead><tbody id="isLines"></tbody><tfoot><tr><th colspan="3" class="text-end">Total</th><th class="text-end" id="isApprovedTotal"></th><th class="text-end" id="isReceivedTotal"></th></tr></tfoot></table></div>
<div class="row g-3 mt-1">
<div class="col-12"><label for="isReport" class="form-label fw-semibold">Implementation report</label><textarea class="form-control" id="isReport" rows="4" disabled readonly></textarea></div>
<div class="col-md-6"><label for="isChallenges" class="form-label fw-semibold">Challenges encountered</label><textarea class="form-control" id="isChallenges" rows="3" disabled readonly></textarea></div>
<div class="col-md-6"><label for="isMeasures" class="form-label fw-semibold">Measures used to overcome the challenges</label><textarea class="form-control" id="isMeasures" rows="3" disabled readonly></textarea></div>
<div class="col-md-6"><label for="isPct" class="form-label fw-semibold">Percentage of completion</label><div class="impl-pct-box"><input type="range" class="form-range" id="isPctRange" min="0" max="100" step="1" value="0" disabled aria-label="Percentage of completion"><div class="input-group impl-pct-input"><input type="number" class="form-control" id="isPct" min="0" max="100" step="0.01" value="0" disabled readonly><span class="input-group-text">%</span></div></div></div>
<div class="col-md-6"><label class="form-label fw-semibold">Attached file</label><div class="impl-current-file" id="isCurrentFile"></div></div>
</div>
<div id="isHistoryWrap" class="mt-3 d-none"><div class="task-view-label mb-2">Comments &amp; history</div><div class="review-timeline" id="isHistory"></div></div>
<?php if ($allowed): ?>
<div id="isDecision" class="review-decision d-none"><div class="review-decision-title"><i class="fa fa-gavel me-2"></i>Your decision</div>
<div class="dept-action-switch impl-switch" id="isSwitch" role="group" aria-label="Choose the action" style="--n:<?= count($allowed) ?>"><?php foreach ($allowed as $k => $a): ?><button type="button" class="dept-switch-btn <?= $a['cls'] === 'btn-danger' ? 'sw-return' : ($a['cls'] === 'btn-success' ? 'sw-forward' : '') ?>" data-action="<?= e($k) ?>"><i class="fa <?= e($a['icon']) ?> me-1"></i><?= e($a['label']) ?></button><?php endforeach; ?></div>
<p class="small text-muted mb-2 mt-2" id="isHelp"></p>
<label for="isComment" class="form-label fw-semibold">Decision comment <span class="text-danger">*</span></label><textarea class="form-control" id="isComment" name="comment" rows="3" maxlength="1000" placeholder="Add a comment"></textarea><div class="invalid-feedback">A comment is required.</div></div>
<?php endif; ?>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Close</button><?php if ($allowed): ?><button type="submit" class="btn btn-primary px-4 d-none" id="isSubmit">Confirm</button><?php endif; ?></div>
</form></div></div></div>

<?php if ($allowed): ?>
<div class="modal fade" id="bulkImplModal" tabindex="-1" aria-labelledby="bulkImplTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content task-confirm-content"><form method="post" id="bulkImplForm"><input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" id="biActionField" value="">
<div class="modal-header border-0 pb-0"><div><h2 class="h5 mb-1" id="bulkImplTitle"><i class="fa fa-tasks me-2 text-primary"></i>Bulk Actions</h2><div class="small text-muted">Choose an action, then select all or some of the reports it can be applied to.</div></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
<div class="dept-action-switch impl-switch" id="biSwitch" role="group" aria-label="Choose the action" style="--n:<?= count($allowed) ?>"><?php foreach ($allowed as $k => $a): ?><button type="button" class="dept-switch-btn <?= $a['cls'] === 'btn-danger' ? 'sw-return' : ($a['cls'] === 'btn-success' ? 'sw-forward' : '') ?>" data-action="<?= e($k) ?>"><i class="fa <?= e($a['icon']) ?> me-1"></i><?= e($a['label']) ?></button><?php endforeach; ?></div>
<p class="small text-muted mb-2 mt-2" id="biHelp"></p>
<div class="row g-2 mb-2"><div class="col-md-7"><input class="form-control form-control-sm" id="biSearch" placeholder="Search reports"></div></div>
<div class="dept-forward-all"><label class="d-flex align-items-center gap-2 mb-0"><input type="checkbox" class="form-check-input mt-0" id="biAll"><span class="fw-semibold">Select all</span></label><span class="small text-muted" id="biTotals"></span></div>
<div class="table-responsive mt-2" style="max-height:300px"><table class="table table-sm align-middle mb-0"><thead><tr><th style="width:36px"></th><th>Task</th><th>Department</th><th>Status</th><th class="text-end">Completion</th></tr></thead><tbody id="biRows">
<?php foreach ($reports as $r): if (!in_array($r['sid'], $cfg['open'], true)) continue; ?>
<tr class="bi-row" data-sid="<?= (int)$r['sid'] ?>" data-search="<?= e(strtolower($r['code'].' '.$r['task'].' '.$r['department'])) ?>"><td><input type="checkbox" class="form-check-input bi-check" name="report_ids[]" value="<?= (int)$r['id'] ?>" aria-label="Select <?= e($r['code']) ?>"></td><td><div class="fw-semibold"><?= e($r['task']) ?></div><div class="small text-muted"><?= e($r['code']) ?></div></td><td><?= e($r['department']) ?></td><td><span class="task-status-pill <?= $r['sid'] === IMP_ST_APPROVED ? 'is-submitted' : 'is-draft' ?>"><?= e($r['status']) ?></span></td><td class="text-end task-num"><?= rtrim(rtrim(number_format($r['pct'], 2), '0'), '.') ?>%</td></tr>
<?php endforeach; ?>
</tbody></table></div>
<label for="biComment" class="form-label fw-semibold mt-3">Comment <span class="text-danger">*</span></label><textarea class="form-control" id="biComment" name="comment" rows="3" maxlength="1000" placeholder="Add a comment" required></textarea><div class="invalid-feedback">A comment is required.</div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light px-4" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary px-4" id="biSubmit" disabled>Confirm</button></div>
</form></div></div></div>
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
.dept-switch-btn:disabled{opacity:.4;cursor:not-allowed;background:transparent!important;color:#8a97ab!important}

.impl-stage-page .task-summary-grid{grid-template-columns:repeat(auto-fit,minmax(200px,1fr))}
.impl-stage-page .impl-readonly{min-height:2.4rem;white-space:pre-wrap;background:#f8fafd;height:auto}
.impl-stage-page .bi-row.is-empty{opacity:.45}
.impl-stage-page .dept-switch-btn:disabled{opacity:.4;cursor:not-allowed}
.impl-stage-page .dept-switch-btn.is-active{background:#1d63c4;color:#fff}
.impl-stage-page .dept-switch-btn.is-active.sw-forward{background:#17803f}
.impl-stage-page .dept-switch-btn.is-active.sw-return{background:#c23030}
.impl-stage-page .impl-pct-box,.impl-pct-box{display:flex;align-items:center;gap:1rem}.impl-pct-box .form-range{flex:1 1 auto}.impl-pct-input{width:130px;flex:0 0 130px}
.impl-current-file{padding:.45rem .65rem;border:1px solid #dbe7f5;border-radius:10px;background:#f4f8fd;font-size:.85rem;overflow-wrap:anywhere;min-height:2.4rem}
/* Report table sized like #taskRequestsTable on task-review.php: fills the frame, fixed column widths, scrolls below 980px */
#implTable{table-layout:fixed;width:100%;min-width:980px;margin-bottom:0}
#implTable .ig-sn{width:5%}#implTable .ig-dept{width:14%}#implTable .ig-task{width:28%}#implTable .ig-period{width:11%}
#implTable .ig-pct{width:9%}#implTable .ig-amt{width:12%}#implTable .ig-action{width:9%}
#implTable thead th,#implTable tfoot th{white-space:normal}
#implTable .task-name,#implTable .task-code-line,#implTable .task-dept-cell{overflow-wrap:anywhere}
#implTable .task-action-cell{text-align:center;white-space:nowrap}
#implStageModal .modal-dialog{max-width:min(1040px,calc(100vw - 1rem));max-height:calc(100vh - 1rem)}
#implStageModal .modal-content{max-height:100%;overflow:hidden}
#implStageForm{display:flex;flex-direction:column;flex:1 1 auto;min-height:0;max-height:100%;overflow:hidden}
#implStageForm .modal-header,#implStageForm .modal-footer{flex:0 0 auto}
#implStageForm .modal-body{flex:1 1 auto;min-height:0;overflow-y:auto;overscroll-behavior:contain}
#bulkImplModal .modal-dialog{max-width:min(660px,calc(100vw - 1rem));max-height:calc(100vh - 1rem)}
#bulkImplModal .modal-content{max-height:100%;overflow:hidden}
#bulkImplForm{display:flex;flex-direction:column;flex:1 1 auto;min-height:0;max-height:100%;overflow:hidden}
#bulkImplForm .modal-header,#bulkImplForm .modal-footer{flex:0 0 auto}
#bulkImplForm .modal-body{flex:1 1 auto;min-height:0;overflow-y:auto;overscroll-behavior:contain}
.impl-switch{display:grid;grid-template-columns:repeat(var(--n,2),minmax(0,1fr))}.impl-switch .dept-switch-btn{white-space:normal;line-height:1.25}
.impl-stage-page .task-table-scroll{overflow-x:auto!important}
.task-action-menu.task-floating{position:fixed}
@media(max-width:767.98px){.impl-switch{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:575.98px){#implStageModal .modal-dialog,#bulkImplModal .modal-dialog{margin:.5rem auto}#implStageForm .modal-footer,#bulkImplForm .modal-footer{flex-wrap:wrap}#implStageForm .modal-footer .btn,#bulkImplForm .modal-footer .btn{flex:1 1 100%}.impl-pct-box{flex-wrap:wrap}.impl-switch{grid-template-columns:1fr}}
</style>
<script>
(function(){
const ACTIONS=<?= json_encode($jsActions, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) ?>;
const TITLE=<?= json_encode((string)$cfg['title'], JSON_UNESCAPED_UNICODE) ?>;
let page=1;
const esc=t=>String(t).replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#39;');
const money=n=>Number(n).toLocaleString('en-US',{maximumFractionDigits:0});
const rowsAll=()=>[...document.querySelectorAll('#implTable tbody tr.impl-row')];
const filtered=()=>{const q=(document.getElementById('implSearch')?.value||'').toLowerCase().trim(),g=document.getElementById('implStatusFilter')?.value||'all',d=document.getElementById('implDeptFilter')?.value||'';
 return rowsAll().filter(r=>(g==='all'||(g==='open'?r.dataset.open==='1':('s'+r.dataset.sid)===g))&&(!d||r.dataset.dept===d)&&(!q||(r.dataset.search+' '+r.textContent.toLowerCase()).includes(q)))};
// header/footer click-to-sort (app.js) reorders the rows: show the first page in the new order
document.getElementById('implTable')?.addEventListener('primis:table-sorted',()=>{page=1;render()});
function render(){
 const t=document.getElementById('implTable');if(!t)return;
 const size=Number(document.getElementById('implSize')?.value)||25,all=rowsAll(),f=filtered(),pages=Math.max(1,Math.ceil(f.length/size));
 page=Math.min(page,pages);all.forEach(r=>r.hidden=true);
 f.slice((page-1)*size,page*size).forEach((r,i)=>{r.hidden=false;r.querySelector('.task-serial').textContent=String((page-1)*size+i+1)});
 const e=t.tBodies[0].querySelector('.task-no-data');if(e)e.hidden=f.length>0;
 document.getElementById('implInfo').textContent=f.length?`Showing ${(page-1)*size+1}–${Math.min(page*size,f.length)} of ${f.length} reports`:'No matching reports';
 const nav=document.getElementById('implPages');nav.replaceChildren();
 const btn=(l,d,a,fn)=>{const b=document.createElement('button');b.type='button';b.className='btn btn-sm '+(a?'btn-primary':'btn-outline-secondary');b.textContent=l;b.disabled=d;b.onclick=fn;nav.appendChild(b)};
 btn('Previous',page===1,false,()=>{page--;render()});
 const max=7,st=Math.max(1,Math.min(page-Math.floor(max/2),pages-max+1));
 for(let n=st;n<st+Math.min(max,pages);n++)btn(String(n),false,n===page,()=>{page=n;render()});
 btn('Next',page===pages,false,()=>{page++;render()});
}
window.primisImplExport=function(kind){
 const data=[['S/No.','Department','Task code','Task','Status','Start date','End date','Completion %','Fund approved','Fund received']];
 filtered().forEach((r,i)=>{const j=JSON.parse(r.dataset.json);data.push([String(i+1),j.department,j.code,j.task,j.status,j.start,j.end,String(j.pct),money(j.lines.reduce((a,l)=>a+l.approved,0)),money(j.lines.reduce((a,l)=>a+l.received,0))])});
 if(kind==='copy'){navigator.clipboard?.writeText(data.map(r=>r.join('\t')).join('\n'));return}
 if(kind==='print'||kind==='pdf'){const w=window.open('','_blank');if(!w)return;w.document.write('<!doctype html><html><head><title>'+esc(TITLE)+'</title><style>body{font:11px Arial;padding:20px}table{width:100%;border-collapse:collapse}th,td{border:1px solid #ccc;padding:5px;text-align:left}th{background:#f1f4f8}</style></head><body><h2>'+esc(TITLE)+'</h2><table>'+data.map((r,i)=>'<tr>'+r.map(c=>i===0?'<th>'+esc(c)+'</th>':'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>');w.document.close();w.focus();setTimeout(()=>w.print(),300);return}
 const csv=data.map(r=>r.map(c=>'"'+c.replaceAll('"','""')+'"').join(',')).join('\n');
 const html='<html><head><meta charset="UTF-8"></head><body><table>'+data.map(r=>'<tr>'+r.map(c=>'<td>'+esc(c)+'</td>').join('')+'</tr>').join('')+'</table></body></html>';
 const a=document.createElement('a');a.href=URL.createObjectURL(new Blob([kind==='excel'?html:'\ufeff'+csv],{type:kind==='excel'?'application/vnd.ms-excel':'text/csv;charset=utf-8'}));a.download='implementation-reports'+(kind==='excel'?'.xls':'.csv');a.click();URL.revokeObjectURL(a.href);
};
['implSearch','implStatusFilter','implDeptFilter','implSize'].forEach(id=>document.getElementById(id)?.addEventListener(id==='implSearch'?'input':'change',()=>{page=1;render()}));

/* ---- single report modal: buttons that do not fit the report's status are disabled ---- */
const cfgOf=k=>ACTIONS.find(a=>a.key===k);
let curSid=0;
function setAction(k){const c=cfgOf(k),f=document.getElementById('isActionField'),sub=document.getElementById('isSubmit');if(!c||!f||!sub)return;
 f.value=k;document.getElementById('isHelp').textContent=c.help;
 document.querySelectorAll('#isSwitch .dept-switch-btn').forEach(b=>b.classList.toggle('is-active',b.dataset.action===k));
 sub.className='btn px-4 '+c.cls;sub.innerHTML='<i class="fa '+c.icon+' me-1"></i>'+esc(c.label)}
function applyState(){let first=null;
 document.querySelectorAll('#isSwitch .dept-switch-btn').forEach(b=>{const ok=cfgOf(b.dataset.action).from.includes(curSid);b.disabled=!ok;b.title=ok?'':'Not available for this report';if(ok&&!first)first=b});
 if(first)setAction(first.dataset.action)}
document.querySelectorAll('#isSwitch .dept-switch-btn').forEach(b=>b.addEventListener('click',()=>setAction(b.dataset.action)));
const modal=document.getElementById('implStageModal');
document.addEventListener('click',ev=>{const b=ev.target.closest('[data-impl-open]');if(!b||!modal)return;
 const tr=b.closest('tr.impl-row')||b.closest('.dropdown-menu')?._row;if(!tr)return;const j=JSON.parse(tr.dataset.json),decide=b.dataset.implOpen==='decide';
 const set=(id,v)=>{document.getElementById(id).textContent=v};
 set('implStageLabel',decide?'Implementation Report Decision':'Implementation Report');set('isCode',j.code);document.getElementById('isReportId').value=j.id;
 set('isTask',j.task);set('isPeriod',j.department+' · '+j.start+' → '+j.end);
 document.getElementById('isReport').value=j.report||'';document.getElementById('isChallenges').value=j.challenges||'';document.getElementById('isMeasures').value=j.measures||'';
 document.getElementById('isPct').value=j.pct;document.getElementById('isPctRange').value=j.pct;
 const st=document.getElementById('isStatus');st.textContent=j.status;st.className='task-status-pill '+(tr.dataset.open==='1'?'is-draft':'is-submitted');
 const at=document.getElementById('isCurrentFile');at.replaceChildren();
 if(j.attachment){const ic=document.createElement('i');ic.className='fa fa-paperclip me-1';const a=document.createElement('a');a.href='download-implementation-attachment.php?id='+j.attachment.id;a.textContent=j.attachment.name;const sz=document.createElement('span');sz.className='text-muted';sz.textContent=' ('+Math.max(1,Math.round(j.attachment.size/1024))+' KB)';at.append(ic,a,sz)}else{at.classList.add('text-muted');at.textContent='No file attached.'}
 if(j.attachment)at.classList.remove('text-muted');
 const body=document.getElementById('isLines');body.replaceChildren();
 j.lines.forEach((l,i)=>{const r=document.createElement('tr');[String(i+1),l.label,l.description,money(l.approved),money(l.received)].forEach((v,k)=>{const td=document.createElement('td');td.textContent=v;if(k>2)td.className='text-end task-num';if(k===1)td.className='task-num';r.appendChild(td)});body.appendChild(r)});
 set('isApprovedTotal',money(j.lines.reduce((a,l)=>a+l.approved,0)));set('isReceivedTotal',money(j.lines.reduce((a,l)=>a+l.received,0)));
 const hist=document.getElementById('isHistory');hist.replaceChildren();
 j.history.forEach(x=>{const d=document.createElement('div');d.className='review-timeline-item is-'+String(x.action).toLowerCase().split(' ')[0];const m=document.createElement('div');m.className='review-timeline-meta';const s=document.createElement('strong');s.textContent=x.action;m.appendChild(s);m.appendChild(document.createTextNode(' · '+x.by+' · '+x.at));const t=document.createElement('div');t.className='review-timeline-text';t.textContent=x.comment;d.appendChild(m);d.appendChild(t);hist.appendChild(d)});
 document.getElementById('isHistoryWrap').classList.toggle('d-none',j.history.length===0);
 curSid=j.sid;const dec=document.getElementById('isDecision'),sub=document.getElementById('isSubmit');
 dec?.classList.toggle('d-none',!decide);sub?.classList.toggle('d-none',!decide);
 const c=document.getElementById('isComment');if(c){c.value='';c.classList.remove('is-invalid')}
 if(decide)applyState();
 bootstrap.Modal.getOrCreateInstance(modal).show();
});
document.getElementById('isComment')?.addEventListener('input',e=>e.target.classList.remove('is-invalid'));
document.getElementById('isSubmit')?.addEventListener('click',ev=>{const c=document.getElementById('isComment');if(c.value.trim()===''){ev.preventDefault();c.classList.add('is-invalid');c.focus()}});

/* ---- Bulk Actions: choose the action, then tick all or some of the reports it can be applied to ---- */
const biChecks=()=>[...document.querySelectorAll('.bi-check')];
let biKey='';
function biRefresh(){
 const c=cfgOf(biKey);
 document.querySelectorAll('.bi-row').forEach(r=>{const ok=!!c&&c.from.includes(Number(r.dataset.sid)),chk=r.querySelector('.bi-check');chk.disabled=!ok;if(!ok)chk.checked=false;r.classList.toggle('is-empty',!ok)});
 const vis=biChecks().filter(x=>!x.disabled&&!x.closest('tr').hidden),sel=biChecks().filter(x=>x.checked),all=document.getElementById('biAll');
 document.getElementById('biTotals').textContent=sel.length+' report(s) selected';
 all.checked=vis.length>0&&vis.every(x=>x.checked);all.indeterminate=!all.checked&&vis.some(x=>x.checked);all.disabled=vis.length===0;
 document.getElementById('biSubmit').disabled=sel.length===0;
}
function biSet(k){const c=cfgOf(k);if(!c)return;biKey=k;document.getElementById('biActionField').value='bulk:'+k;document.getElementById('biHelp').textContent=c.help;
 document.querySelectorAll('#biSwitch .dept-switch-btn').forEach(b=>b.classList.toggle('is-active',b.dataset.action===k));
 const s=document.getElementById('biSubmit');s.className='btn px-4 '+(c.cls==='btn-danger'?'btn-danger':'btn-success');s.innerHTML='<i class="fa '+c.icon+' me-1"></i>'+esc(c.label);
 biChecks().forEach(x=>{x.checked=!x.disabled&&cfgOf(k).from.includes(Number(x.closest('tr').dataset.sid))});biRefresh()}
document.querySelectorAll('#biSwitch .dept-switch-btn').forEach(b=>b.addEventListener('click',()=>biSet(b.dataset.action)));
document.getElementById('bulkImplModal')?.addEventListener('show.bs.modal',()=>{const cm=document.getElementById('biComment');cm.value='';cm.classList.remove('is-invalid');document.getElementById('biSearch').value='';document.querySelectorAll('.bi-row').forEach(r=>r.hidden=false);
 const open=new Set([...document.querySelectorAll('.bi-row')].map(r=>Number(r.dataset.sid)));const first=ACTIONS.find(a=>a.from.some(s=>open.has(s)));
 // an action with no report it can apply to is disabled (and never coloured)
 document.querySelectorAll('#biSwitch .dept-switch-btn').forEach(b=>{const c=cfgOf(b.dataset.action),ok=c.from.some(s=>open.has(s));b.disabled=!ok;b.title=ok?'':'No report this action can be applied to';if(!ok)b.classList.remove('is-active')});
 if(first)biSet(first.key)});
document.getElementById('biAll')?.addEventListener('change',ev=>{biChecks().forEach(x=>{if(!x.disabled&&!x.closest('tr').hidden)x.checked=ev.target.checked});biRefresh()});
document.getElementById('bulkImplModal')?.addEventListener('change',ev=>{if(ev.target.matches('.bi-check'))biRefresh()});
document.getElementById('biSearch')?.addEventListener('input',ev=>{const q=ev.target.value.toLowerCase().trim();document.querySelectorAll('.bi-row').forEach(r=>r.hidden=!!q&&!r.dataset.search.includes(q));biRefresh()});
document.getElementById('biComment')?.addEventListener('input',e=>e.target.classList.remove('is-invalid'));
document.getElementById('bulkImplForm')?.addEventListener('submit',ev=>{const c=document.getElementById('biComment');if(c.value.trim()===''){ev.preventDefault();c.classList.add('is-invalid');c.focus()}});

/* action menus float above the table (never clipped by the scroll area, also on the last rows) */
document.querySelectorAll('.task-action-dropdown').forEach(dd=>{const btn=dd.querySelector('[data-bs-toggle="dropdown"]'),menu=dd.querySelector('.dropdown-menu');if(!btn||!menu)return;
 const place=()=>{if(!menu.classList.contains('task-floating'))return;const r=btn.getBoundingClientRect();menu.style.position='fixed';menu.style.zIndex='1090';menu.style.display='block';menu.style.margin='0';menu.style.transform='none';menu.style.inset='auto';const w=Math.max(200,menu.offsetWidth),h=menu.offsetHeight||120,left=Math.max(8,Math.min(innerWidth-w-8,r.right-w)),top=(innerHeight-r.bottom>=h+8)?r.bottom+4:Math.max(8,r.top-h-4);menu.style.left=Math.round(left)+'px';menu.style.top=Math.round(top)+'px'};
 dd.addEventListener('show.bs.dropdown',()=>{menu._row=dd.closest('tr.impl-row');document.body.appendChild(menu);menu.classList.add('task-floating');place()});
 dd.addEventListener('shown.bs.dropdown',place);
 dd.addEventListener('hidden.bs.dropdown',()=>{menu.classList.remove('task-floating');menu.style.cssText='';dd.appendChild(menu)});
 window.addEventListener('scroll',place,true);window.addEventListener('resize',place)});
render();
})();
</script>
<?php require_once __DIR__ . '/footer.php'; ?>
