<?php
declare(strict_types=1);
/* Shared page of the two final decisions. The including page sets $opStage: 'hos' (HoS/HoU Approval: the requests of staff) or 'ras' (RAS Approval: the requests of heads). */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/official_permission.php';
require_once __DIR__ . '/official_permission_mail.php';
require_login();

$isRas = $opStage === 'ras';
if (!user_can($isRas ? 'approve_hos_official_permission_ras' : 'approve_staff_official_permission_hos')) { http_response_code(403); require dirname(__DIR__) . '/public/access-denied.php'; exit; }
$self = $isRas ? 'official-permission-approve.php' : 'official-permission-recommend.php';
$userId = (int)(current_user_id() ?? 0);
$me = ss_employee_of_user($pdo, $userId);
$myId = (int)($me['id'] ?? 0);
$dept = $isRas ? 0 : op_head_department($pdo, $userId);
$yes = $isRas ? 'Nakubali' : 'Aruhusiwe'; $no = $isRas ? 'Sikubali' : 'Asiruhusiwe';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if (($_POST['action'] ?? '') === 'report') {   // check the report: accepting it is what puts the days in Attendance
            $id = (int)($_POST['permission_id'] ?? 0); $check = (string)($_POST['check'] ?? '');
            $reason = trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['reason'] ?? '')));
            if (!in_array($check, ['accept', 'return'], true)) throw new RuntimeException('Choose whether to accept the report or return it.');
            if ($check === 'return' && $reason === '') throw new RuntimeException('Write what the employee must correct in the report.');
            if (mb_strlen($reason) > OP_TEXT_MAX) throw new RuntimeException('Write up to ' . OP_TEXT_MAX . ' characters.');
            if ($myId < 1) throw new RuntimeException('Your account is not linked to an employee record.');
            $pdo->beginTransaction();
            $q = $pdo->prepare('SELECT p.*, e.department AS employee_department FROM sp_official_permissions p JOIN employees e ON e.id=p.employee_id WHERE p.id=? FOR UPDATE'); $q->execute([$id]); $r = $q->fetch(PDO::FETCH_ASSOC);
            if (!$r) throw new RuntimeException('Request not found.');
            if (!ws_same($pdo, $userId, (int)$r['employee_id'])) throw new RuntimeException('Request ' . $r['ref_no'] . ' belongs to an employee of another work station: it is handled there.');
            if ($r['status'] !== OP_ST_APPROVED || $r['report_status'] !== OP_RP_SUBMITTED) throw new RuntimeException('The report of ' . $r['ref_no'] . ' is no longer waiting to be checked.');
            if ((int)$r['employee_id'] === $myId) throw new RuntimeException('You cannot check your own report.');
            if ($isRas !== (bool)$r['ras_decision']) throw new RuntimeException('This report is checked by whoever approved the request.');
            if (!$isRas && ($dept < 1 || (int)$r['employee_department'] !== $dept)) throw new RuntimeException('This employee is not in your section / unit.');
            $who = $isRas ? 'RAS' : 'HoS/HoU'; $leaveId = null; $note = $reason !== '' ? 'Reason: ' . $reason : '';
            if ($check === 'accept') {
                [$from, $to] = op_approved_range($r);
                [$leaveId, $n] = ss_attendance_leave($pdo, ['employee_id' => $r['employee_id'], 'sheet_no' => $r['ref_no'], 'remark' => 'Official permission ' . $r['ref_no'], 'att_leave_id' => null], $from, $to, $userId, 'report accepted by the ' . $who, OP_LEAVE_TYPE);
                $note = trim($note . ' ' . $n);
            }
            $pdo->prepare('UPDATE sp_official_permissions SET report_status=?, report_checked_by=?, report_checked_at=NOW(), report_reason=?, att_leave_id=?, employee_seen=0 WHERE id=?')->execute([$check === 'accept' ? OP_RP_ACCEPTED : OP_RP_RETURNED, $userId, $reason !== '' ? $reason : null, $leaveId, $id]);
            op_history($pdo, $id, $userId, $check === 'accept' ? 'Report accepted by the ' . $who : 'Report returned by the ' . $who . ' for corrections', $note);
            $pdo->commit();
            op_notify($pdo, $id, 'report_checked');   // e-mail + SMS to the employee
            write_audit_log('official_permission.report_checked', $r['ref_no'] . ': report ' . ($check === 'accept' ? 'accepted' : 'returned') . ' by the ' . $who . '. ' . $note);
            if ($check === 'accept') flash('success', 'Report of ' . $r['ref_no'] . ' accepted. ' . $n);
            else flash('success', 'Report of ' . $r['ref_no'] . ' was returned to the employee for corrections.');
            redirect($self);
        }
        if (($_POST['action'] ?? '') !== 'decide') throw new RuntimeException('Unsupported action.');
        $id = (int)($_POST['permission_id'] ?? 0); $decision = (string)($_POST['decision'] ?? '');
        $reason = trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['reason'] ?? '')));
        $isReturn = $decision === 'return';   // corrections needed: back to the employee, no signature
        if (!$isReturn && !in_array($decision, [$yes, $no], true)) throw new RuntimeException('Choose your decision.');
        if ($reason === '' || mb_strlen($reason) > OP_TEXT_MAX) throw new RuntimeException($isReturn ? 'Write what the employee must correct, up to ' . OP_TEXT_MAX . ' characters.' : 'Write the reason, up to ' . OP_TEXT_MAX . ' characters.');
        if (!$isReturn && ($_POST['sign'] ?? '') !== '1') throw new RuntimeException('Tick the box to sign your decision.');
        $days = null; $start = null; $end = null;
        if ($decision === $yes) {
            $days = (int)($_POST['days'] ?? 0); $start = (string)($_POST['start'] ?? '');
            if ($days < 1 || $days > OP_MAX_DAYS) throw new RuntimeException('Enter the number of days (1 to ' . OP_MAX_DAYS . ').');
            $dt = DateTime::createFromFormat('Y-m-d', $start);
            if (!$dt || $dt->format('Y-m-d') !== $start) throw new RuntimeException('Enter a valid start date.');
            $end = date('Y-m-d', strtotime($start . ' +' . ($days - 1) . ' days'));
        }
        if ($myId < 1) throw new RuntimeException('Your account is not linked to an employee record.');
        $pdo->beginTransaction();
        $q = $pdo->prepare('SELECT p.*, e.department AS employee_department FROM sp_official_permissions p JOIN employees e ON e.id=p.employee_id WHERE p.id=? FOR UPDATE'); $q->execute([$id]); $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new RuntimeException('Request not found.');
        if (!ws_same($pdo, $userId, (int)$r['employee_id'])) throw new RuntimeException('Request ' . $r['ref_no'] . ' belongs to an employee of another work station: it is handled there.');
        if ($r['status'] !== ($isRas ? OP_ST_RAS : OP_ST_HOS)) throw new RuntimeException('Request ' . $r['ref_no'] . ' is no longer waiting for this decision.');
        if ((int)$r['employee_id'] === $myId) throw new RuntimeException('You cannot decide your own request.');
        if (!$isRas && ($dept < 1 || (int)$r['employee_department'] !== $dept)) throw new RuntimeException('This employee is not in your section / unit.');
        if ($isReturn) {   // a corrected request goes through the channel again
            $stage = $isRas ? 'RAS' : 'HoS/HoU';
            $pdo->prepare('UPDATE sp_official_permissions SET return_count=return_count+1, last_return_stage=?, last_return_reason=?, last_return_at=NOW() WHERE id=?')->execute([$stage, $reason, $id]);
            $pdo->prepare('UPDATE sp_official_permissions SET status=?, return_stage=?, return_reason=?, signature_file=NULL, hos_user_id=NULL, hos_employee_id=NULL, hos_title_id=NULL, hos_decision=NULL, hos_days=NULL, hos_start=NULL, hos_end=NULL, hos_reason=NULL, hos_signature=NULL, hos_at=NULL WHERE id=?')->execute([OP_ST_RETURNED, $stage, $reason, $id]);
            op_history($pdo, $id, $userId, 'Returned by the ' . $stage . ' for corrections', 'Reason: ' . $reason);
            $pdo->commit();
            op_notify($pdo, $id, 'returned');   // e-mail + SMS to the employee
            write_audit_log('official_permission.returned', 'Returned ' . $r['ref_no'] . ' for corrections: ' . $reason);
            flash('success', 'Request ' . $r['ref_no'] . ' was returned to the employee for corrections.');
            redirect($self);
        }
        $signature = op_sign($userId, 'You');
        $note = ($days ? $days . ' day(s), ' . date('d M Y', strtotime((string)$start)) . ' to ' . date('d M Y', strtotime((string)$end)) . '. ' : '') . 'Reason: ' . $reason;
        if ($isRas) {
            $pdo->prepare('UPDATE sp_official_permissions SET status=?, ras_user_id=?, ras_employee_id=?, ras_title_id=?, ras_decision=?, ras_days=?, ras_start=?, ras_end=?, ras_reason=?, ras_signature=?, ras_at=NOW(), employee_seen=0 WHERE id=?')
                ->execute([$decision === $yes ? OP_ST_APPROVED : OP_ST_REFUSED, $userId, $myId, $me['title_id'], $decision, $days, $start, $end, $reason, $signature, $id]);
            op_history($pdo, $id, $userId, op_decision_label($decision) . ' by the RAS', $note);
        } else {
            $pdo->prepare('UPDATE sp_official_permissions SET status=?, hos_user_id=?, hos_employee_id=?, hos_title_id=?, hos_decision=?, hos_days=?, hos_start=?, hos_end=?, hos_reason=?, hos_signature=?, hos_at=NOW(), employee_seen=0 WHERE id=?')
                ->execute([$decision === $yes ? OP_ST_APPROVED : OP_ST_REFUSED, $userId, $myId, $me['title_id'], $decision, $days, $start, $end, $reason, $signature, $id]);
            op_history($pdo, $id, $userId, op_decision_label($decision) . ' by the HoS/HoU', $note);
        }
        $pdo->commit();
        op_notify($pdo, $id, 'decided');   // e-mail + SMS to the employee
        write_audit_log('official_permission.decided', $r['ref_no'] . ': ' . op_decision_label($decision) . ' by the ' . ($isRas ? 'RAS' : 'HoS/HoU') . '. ' . $note);
        flash('success', 'Request ' . $r['ref_no'] . ': ' . ($decision === $yes ? 'approved. The employee can print the form, then attach the report for you to check.' : 'not approved. The employee can print the form.'));
        redirect($self);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'The decision could not be saved. Please try again.';
        if (!($e instanceof RuntimeException)) error_log('PRIMIS official permission: ' . $e->getMessage());
    }
}

// a head sees his/her section; the RAS the requests of heads, and any older one that reached the RAS; both only at their own work station
$ws = ws_scope_sql($pdo, $userId);
$rows = $isRas ? op_rows($pdo, "p.status<>'" . OP_ST_DRAFT . "' AND p.status<>'" . OP_ST_CANCELLED . "' AND (p.direct_to_ras=1 OR p.ras_decision IS NOT NULL OR p.status='" . OP_ST_RAS . "') AND $ws", [], "(p.status='" . OP_ST_RAS . "' OR p.report_status='" . OP_RP_SUBMITTED . "') DESC, p.id DESC")
    : ($dept > 0 ? op_rows($pdo, "e.department=? AND p.employee_id<>? AND p.status<>'" . OP_ST_DRAFT . "' AND p.status<>'" . OP_ST_CANCELLED . "' AND $ws", [$dept, $myId], "(p.status='" . OP_ST_HOS . "' OR p.report_status='" . OP_RP_SUBMITTED . "') DESC, p.id DESC") : []);
$waitStatus = $isRas ? OP_ST_RAS : OP_ST_HOS;
$hasSig = op_has_signature($userId);
$title = $isRas ? 'Official Permission — RAS Approval' : 'Official Permission — HoS/HoU Approval';
require_once __DIR__ . '/header.php';
echo ss_assets();
$th = '<th>S/No.</th><th>Ref. No.</th><th>Employee</th><th>Purpose</th><th>Dates asked</th><th>Going to</th><th>Status</th><th>Report</th><th class="text-center">Action</th>';
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame">
    <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endforeach; ?>
    <?php if (!$isRas && $dept < 1): ?><div class="alert alert-warning">Your account is not linked to a section / unit.</div><?php endif; ?>
    <?php if (!$hasSig): ?><div class="alert alert-warning"><i class="fa fa-exclamation-triangle me-1"></i>You have no signature yet. Ask the System Administrator to upload it before you sign a decision.</div><?php endif; ?>
    <div class="row g-2 mb-3"><div class="col-md-8"><input class="form-control" id="ssSearch" placeholder="Search"></div><div class="col-md-4"><select class="form-select" id="ssStatus" aria-label="Filter by status"><option value="<?= e($waitStatus) ?>" selected>Waiting for me</option><option value="">All</option><?php foreach ([OP_ST_RETURNED, OP_ST_APPROVED, OP_ST_REFUSED] as $s): ?><option><?= e($s) ?></option><?php endforeach; ?></select></div></div>
    <div class="table-responsive user-table-responsive"><table data-export="Official permission approval" class="table align-middle table-hover" id="ssTable"><thead><tr><?= $th ?></tr></thead><tbody>
        <?php foreach ($rows as $r): $st = (string)$r['status']; $done = in_array($st, [OP_ST_APPROVED, OP_ST_REFUSED], true); $checkReport = $st === OP_ST_APPROVED && $r['report_status'] === OP_RP_SUBMITTED && $isRas === (bool)$r['ras_decision']; ?>
        <tr class="ss-row" data-status="<?= e($st) ?>"<?= $checkReport ? ' data-also="' . e($waitStatus) . '"' : '' ?> data-search="<?= e(strtolower($r['ref_no'] . ' ' . $r['employee_name'] . ' ' . $r['check_no'] . ' ' . $r['purpose'] . ' ' . $r['place_to_go'] . ' ' . $st)) ?>">
            <td class="ss-serial"></td><td class="fw-semibold"><?= e($r['ref_no']) ?><?php if ((int)$r['return_count'] > 0 && $st === $waitStatus): ?><div class="ss-sub mt-1 text-primary"><i class="fa fa-repeat me-1"></i>Corrected, sent again</div><?php endif; ?></td><td><div class="fw-semibold"><?= e($r['employee_name']) ?></div><div class="ss-sub"><?= e((string)$r['check_no']) ?> · <?= e((string)($r['title_abbr'] ?: $r['title_name'])) ?><?= $isRas ? ' · ' . e((string)($r['department_abbr'] ?: $r['department_name'])) : '' ?></div></td><td><?= e($r['purpose']) ?></td>
            <td data-sort-value="<?= e((string)$r['start_date']) ?>"><?= e(date('d M', strtotime((string)$r['start_date']))) ?> – <?= e(date('d M Y', strtotime((string)$r['end_date']))) ?><div class="ss-sub"><?= (int)$r['days_requested'] ?> day<?= (int)$r['days_requested'] === 1 ? '' : 's' ?></div></td>
            <td><?= e($r['place_to_go']) ?></td><td><span class="ss-pill <?= e(op_pill($st)) ?>"><?= e($st) ?></span></td>
            <td><?php [$rpText, $rpPill] = op_report_label($r); if ($rpText !== ''): ?><span class="ss-pill <?= e($rpPill) ?>"><?= e($rpText) ?></span><?php endif; ?></td>
            <td class="text-center"><div class="dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-label="Actions for <?= e($r['ref_no']) ?>"><i class="fa fa-ellipsis-v"></i></button><ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?= e($r['ref_no']) ?></li>
                <li><button class="dropdown-item task-act-view" type="button" data-bs-toggle="modal" data-bs-target="#opViewModal" data-json='<?= e(op_json($r)) ?>'><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</button></li>
                <?php if ($st === $waitStatus): ?><li><button class="dropdown-item task-act-submit" type="button" data-bs-toggle="modal" data-bs-target="#opDecideModal" data-json='<?= e(op_json($r)) ?>'><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Decide</button></li><?php endif; ?>
                <?php if ($checkReport): ?><li><button class="dropdown-item task-act-submit" type="button" data-bs-toggle="modal" data-bs-target="#opCheckModal" data-json='<?= e(op_json($r)) ?>'><span class="task-act-icon"><i class="fa fa-check"></i></span>Check report</button></li><?php endif; ?>
                <?php if ($done): ?><li><a class="dropdown-item task-act-view" href="official-permission-print.php?id=<?= (int)$r['id'] ?>" target="_blank" rel="noopener"><span class="task-act-icon"><i class="fa fa-print"></i></span>Print form</a></li><?php endif; ?>
            </ul></div></td>
        </tr>
        <?php endforeach; ?>
        <tr class="ss-no-data" <?= $rows ? 'hidden' : '' ?>><td colspan="9" class="primis-empty-state text-center py-5">No requests to show.</td></tr>
    </tbody><tfoot><tr><?= $th ?></tr></tfoot></table></div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><div class="btn-group" id="ssPages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="ssSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div></div>

<div class="modal fade" id="opViewModal" tabindex="-1" aria-labelledby="opViewTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content">
    <div class="modal-header"><h2 class="modal-title fs-5" id="opViewTitle"><i class="fa fa-eye me-2 text-primary"></i>Official permission request</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body"><div class="ss-steps op-steps"></div><?= op_details_html() ?></div><div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Close</button></div>
</div></div></div>

<div class="modal fade" id="opDecideModal" tabindex="-1" aria-labelledby="opDecideTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="decide"><input type="hidden" name="permission_id" value="">
    <div class="modal-header"><h2 class="modal-title fs-5" id="opDecideTitle"><i class="fa fa-pencil me-2 text-primary"></i><?= $isRas ? 'RAS decision' : 'HoS/HoU decision' ?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body"><?= op_details_html() ?>
        <div class="ss-section-title">Your decision</div>
        <div class="d-flex flex-wrap gap-3 mb-3"><div class="form-check"><input class="form-check-input op-decision" type="radio" name="decision" id="opYes" value="<?= e($yes) ?>" checked><label class="form-check-label" for="opYes">Approve</label></div><div class="form-check"><input class="form-check-input op-decision" type="radio" name="decision" id="opNo" value="<?= e($no) ?>"><label class="form-check-label" for="opNo">Do not approve</label></div><div class="form-check"><input class="form-check-input op-decision" type="radio" name="decision" id="opReturn" value="return"><label class="form-check-label" for="opReturn">Return for corrections</label></div></div>
        <div class="row g-3 mb-3" id="opDaysRow"><div class="col-sm-6"><label class="form-label fw-semibold" for="opDDays">Number of days <span class="text-danger">*</span></label><input class="form-control" type="number" id="opDDays" name="days" min="1" max="<?= OP_MAX_DAYS ?>" required></div><div class="col-sm-6"><label class="form-label fw-semibold" for="opDStart">Start date <span class="text-danger">*</span></label><input class="form-control" type="date" id="opDStart" name="start" required></div></div>
        <div class="mb-3"><label class="form-label fw-semibold" for="opReason"><span id="opReasonLabel">Reason</span> <span class="text-danger">*</span></label><textarea class="form-control" id="opReason" name="reason" rows="2" maxlength="<?= OP_TEXT_MAX ?>" required></textarea><div class="form-text">Up to <?= OP_TEXT_MAX ?> characters: it prints on one line of the form.</div></div>
        <label class="ss-sign" for="opSign" id="opSignWrap"><input class="form-check-input" type="checkbox" value="1" id="opSign" name="sign" required><span><strong>Signature:</strong> ticking this box attaches my signature to this decision on the form.</span></label>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-success" id="opDecideSave" <?= $hasSig ? '' : 'disabled' ?>><i class="fa fa-check me-1"></i><span id="opDecideSaveText">Sign and save</span></button></div>
</form></div></div></div>
<div class="modal fade" id="opCheckModal" tabindex="-1" aria-labelledby="opCheckTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="report"><input type="hidden" name="permission_id" value="">
    <div class="modal-header"><h2 class="modal-title fs-5" id="opCheckTitle"><i class="fa fa-check me-2 text-primary"></i>Check the report</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body"><?= op_details_html() ?>
        <div class="ss-section-title">Your check</div>
        <div class="d-flex flex-wrap gap-3 mb-3"><div class="form-check"><input class="form-check-input op-check" type="radio" name="check" id="opCheckYes" value="accept" checked><label class="form-check-label" for="opCheckYes">Accept: Attendance shows the approved days as Official permission</label></div><div class="form-check"><input class="form-check-input op-check" type="radio" name="check" id="opCheckBack" value="return"><label class="form-check-label" for="opCheckBack">Return for corrections</label></div></div>
        <label class="form-label fw-semibold" for="opCheckReason"><span id="opCheckLabel">Comment (optional)</span></label><textarea class="form-control" id="opCheckReason" name="reason" rows="2" maxlength="<?= OP_TEXT_MAX ?>"></textarea>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-success" id="opCheckSave"><i class="fa fa-check me-1"></i><span id="opCheckSaveText">Accept the report</span></button></div>
</form></div></div></div>
<?= op_modal_script() ?>
<script>(function(){var m=document.getElementById('opCheckModal'),g=function(i){return document.getElementById(i)};
function sync(){var back=g('opCheckBack').checked;g('opCheckReason').required=back;g('opCheckLabel').textContent=back?'What must be corrected':'Comment (optional)';g('opCheckSaveText').textContent=back?'Return to the employee':'Accept the report';g('opCheckSave').className='btn '+(back?'btn-warning':'btn-success');}
m.addEventListener('change',function(e){if(e.target.classList.contains('op-check'))sync();});
m.addEventListener('show.bs.modal',function(){g('opCheckYes').checked=true;g('opCheckReason').value='';sync();});})();</script>
<script>(function(){var m=document.getElementById('opDecideModal'),row=document.getElementById('opDaysRow'),dd=document.getElementById('opDDays'),ds=document.getElementById('opDStart');
var hasSig=<?= $hasSig ? 'true' : 'false' ?>;
function sync(){var g=function(i){return document.getElementById(i)},y=g('opYes').checked,back=g('opReturn').checked;row.hidden=!y;dd.required=y;ds.required=y;dd.disabled=!y;ds.disabled=!y;
g('opSignWrap').hidden=back;g('opSign').required=!back;g('opReasonLabel').textContent=back?'What must be corrected':'Reason';g('opDecideSaveText').textContent=back?'Return to the employee':'Sign and save';g('opDecideSave').disabled=!back&&!hasSig;g('opDecideSave').className='btn '+(back?'btn-warning':'btn-success');}
m.addEventListener('change',function(e){if(e.target.classList.contains('op-decision'))sync();});
m.addEventListener('show.bs.modal',function(ev){var b=ev.relatedTarget,d={};try{d=JSON.parse(b.dataset.json)}catch(_){}document.getElementById('opYes').checked=true;document.getElementById('opSign').checked=false;dd.value=d.days||'';ds.value=d.start||'';sync();});})();</script>
<?php require_once __DIR__ . '/footer.php'; ?>
