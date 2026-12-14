<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/official_permission.php';
require_once __DIR__ . '/../includes/official_permission_mail.php';
require_login();

/* Staff Permissions > Official Permission > My Official Permissions: request, send, follow and print. The System Administrator uploads the signature (Settings > Employees). */
if (!user_can('request_official_permission')) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }
$userId = (int)(current_user_id() ?? 0);
$me = ss_employee_of_user($pdo, $userId);
$myId = (int)($me['id'] ?? 0);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string)($_POST['action'] ?? '');
    $saved = null;
    try {
        if ($myId < 1) throw new RuntimeException('Your account is not linked to an employee record. Contact the system administrator.');
        if ($action === 'save') {
            $purpose = trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['purpose'] ?? '')));
            $place = trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['place_to_go'] ?? '')));
            $sponsor = trim((string)preg_replace('/\s+/u', ' ', (string)($_POST['sponsor'] ?? '')));
            $days = (int)($_POST['days_requested'] ?? 0); $start = (string)($_POST['start_date'] ?? '');
            $handover = (int)($_POST['handover_employee_id'] ?? 0); $usesCar = ($_POST['uses_car'] ?? '') === '1';
            $car = $usesCar ? mb_strtoupper(trim((string)($_POST['car_number'] ?? ''))) : '';
            if ($purpose === '' || mb_strlen($purpose) > OP_TEXT_MAX) throw new RuntimeException('Write the purpose, up to ' . OP_TEXT_MAX . ' characters.');
            if ($days < 1 || $days > OP_MAX_DAYS) throw new RuntimeException('Enter the number of days (1 to ' . OP_MAX_DAYS . ').');
            $dt = DateTime::createFromFormat('Y-m-d', $start);
            if (!$dt || $dt->format('Y-m-d') !== $start || $start < date('Y-m-d')) throw new RuntimeException('The start date must be today or later.');
            if ($place === '' || mb_strlen($place) > OP_PLACE_MAX) throw new RuntimeException('Write where you are going, up to ' . OP_PLACE_MAX . ' characters.');
            if ($sponsor === '' || mb_strlen($sponsor) > OP_SPONSOR_MAX) throw new RuntimeException('Write who pays for the journey, up to ' . OP_SPONSOR_MAX . ' characters.');
            if ($usesCar && ($car === '' || mb_strlen($car) > OP_CAR_MAX)) throw new RuntimeException('Write the number of the office vehicle, up to ' . OP_CAR_MAX . ' characters.');
            if ($handover === $myId) throw new RuntimeException('Choose another employee to handle your work while you are away.');
            $h = $pdo->prepare('SELECT id, title FROM employees WHERE id=? AND is_active=1'); $h->execute([$handover]); $hand = $h->fetch(PDO::FETCH_ASSOC);
            if (!$hand) throw new RuntimeException('Choose from the list who will handle your work while you are away.');
            $editId = (int)($_POST['permission_id'] ?? 0);
            $file = $_FILES['attachment'] ?? null;
            if ($editId === 0 || ($file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE)) $saved = op_store_attachment($file);   // on edit the attachment stays unless a new one is chosen
            $end = date('Y-m-d', strtotime($start . ' +' . ($days - 1) . ' days'));
            $pdo->beginTransaction();
            if ($editId > 0) {   // only a draft or a returned request can be corrected
                $q = $pdo->prepare('SELECT ref_no, status FROM sp_official_permissions WHERE id=? AND employee_id=? FOR UPDATE'); $q->execute([$editId, $myId]); $old = $q->fetch(PDO::FETCH_ASSOC);
                if (!$old) throw new RuntimeException('Request not found.');
                if (!in_array($old['status'], [OP_ST_DRAFT, OP_ST_RETURNED], true)) throw new RuntimeException('Request ' . $old['ref_no'] . ' was already sent, so it cannot be edited now.');
                $pdo->prepare('UPDATE sp_official_permissions SET purpose=?, days_requested=?, start_date=?, end_date=?, place_to_go=?, sponsor=?, uses_car=?, car_number=?, handover_employee_id=?, handover_title_id=?, title_id=?, department_id=?, direct_to_ras=? WHERE id=?')
                    ->execute([$purpose, $days, $start, $end, $place, $sponsor, $usesCar ? 1 : 0, $car !== '' ? $car : null, $handover, $hand['title'], $me['title_id'], $me['department_id'], op_head_department($pdo, $userId) > 0 ? 1 : 0, $editId]);
                if ($saved) $pdo->prepare('UPDATE sp_official_permissions SET file_name=?, file_stored=?, file_mime=?, file_size=? WHERE id=?')->execute([$saved['file_name'], $saved['file_stored'], $saved['file_mime'], $saved['file_size'], $editId]);
                op_history($pdo, $editId, $userId, 'Corrected by the employee');
                $pdo->commit();
                write_audit_log('official_permission.corrected', 'Corrected official permission request ' . $old['ref_no']);
                flash('success', 'Request ' . $old['ref_no'] . ' saved. Check it, then choose Send.');
                redirect('official-permission-my.php');
            }
            $ref = op_next_no($pdo);
            $pdo->prepare('INSERT INTO sp_official_permissions (ref_no, employee_id, requested_by, department_id, title_id, purpose, days_requested, start_date, end_date, place_to_go, sponsor, uses_car, car_number, handover_employee_id, handover_title_id, file_name, file_stored, file_mime, file_size, direct_to_ras) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$ref, $myId, $userId, $me['department_id'], $me['title_id'], $purpose, $days, $start, $end, $place, $sponsor, $usesCar ? 1 : 0, $car !== '' ? $car : null, $handover, $hand['title'], $saved['file_name'], $saved['file_stored'], $saved['file_mime'], $saved['file_size'], op_head_department($pdo, $userId) > 0 ? 1 : 0]);
            op_history($pdo, (int)$pdo->lastInsertId(), $userId, 'Saved as draft');
            $pdo->commit();
            write_audit_log('official_permission.saved', 'Saved official permission request ' . $ref);
            flash('success', 'Request ' . $ref . ' saved as a draft. Check it, then choose Send.');
            redirect('official-permission-my.php');
        }
        if ($action === 'report') {   // the report of being outside the office, for the approver to check
            $id = (int)($_POST['permission_id'] ?? 0);
            $saved = op_store_attachment($_FILES['report'] ?? null, 'Attach your report of being outside the office.');
            $pdo->beginTransaction();
            $q = $pdo->prepare('SELECT * FROM sp_official_permissions WHERE id=? AND employee_id=? FOR UPDATE'); $q->execute([$id, $myId]); $r = $q->fetch(PDO::FETCH_ASSOC);
            if (!$r) throw new RuntimeException('Request not found.');
            if (!op_can_attach_report($r)) throw new RuntimeException('A report cannot be attached to request ' . $r['ref_no'] . ' now: it is possible from the first approved day, until the report is accepted.');
            $pdo->prepare('UPDATE sp_official_permissions SET report_status=?, report_name=?, report_stored=?, report_mime=?, report_size=?, report_at=NOW(), report_reason=NULL WHERE id=?')->execute([OP_RP_SUBMITTED, $saved['file_name'], $saved['file_stored'], $saved['file_mime'], $saved['file_size'], $id]);
            op_history($pdo, $id, $userId, 'Report attached', $r['ras_decision'] ? 'Sent to the RAS to check.' : 'Sent to the head of section / unit to check.');
            $pdo->commit();
            op_notify($pdo, $id, 'report_attached');   // e-mail + SMS to the approver who decided
            write_audit_log('official_permission.report', 'Attached the report of official permission ' . $r['ref_no']);
            flash('success', 'Your report for ' . $r['ref_no'] . ' was sent. Attendance shows these days as Official permission once it is accepted.');
            redirect('official-permission-my.php');
        }
        if (in_array($action, ['send', 'cancel'], true)) {
            $id = (int)($_POST['permission_id'] ?? 0);
            $pdo->beginTransaction();
            $q = $pdo->prepare('SELECT * FROM sp_official_permissions WHERE id=? AND employee_id=? FOR UPDATE'); $q->execute([$id, $myId]); $r = $q->fetch(PDO::FETCH_ASSOC);
            if (!$r) throw new RuntimeException('Request not found.');
            if ($action === 'cancel') {
                if (!in_array($r['status'], [OP_ST_DRAFT, OP_ST_HOS, OP_ST_RETURNED], true)) throw new RuntimeException('This request can no longer be cancelled.');
                $pdo->prepare('UPDATE sp_official_permissions SET status=? WHERE id=?')->execute([OP_ST_CANCELLED, $id]);
                op_history($pdo, $id, $userId, 'Cancelled by the employee');
                $pdo->commit();
                op_notify($pdo, $id, 'cancelled', ['was' => (string)$r['status']]);   // tells the HoS/HoU it was waiting with
                write_audit_log('official_permission.cancelled', 'Cancelled official permission request ' . $r['ref_no']);
                flash('success', 'Request ' . $r['ref_no'] . ' cancelled.');
                redirect('official-permission-my.php');
            }
            if (!in_array($r['status'], [OP_ST_DRAFT, OP_ST_RETURNED], true)) throw new RuntimeException('This request was already sent.');
            if (($_POST['declare'] ?? '') !== '1') throw new RuntimeException('Tick the declaration to sign and send the request.');
            if (op_is_ras($userId)) throw new RuntimeException('The RAS is the final approver in this channel, so there is nobody to send your own request to.');
            $direct = op_head_department($pdo, $userId) > 0;
            if (!$direct && !ss_section_heads($pdo, (int)$me['department_id'], $myId)) throw new RuntimeException('Your section / unit has no active head of section (role HoS/HoU). Contact the system administrator.');
            $signature = op_sign($userId, 'You');
            $to = $direct ? OP_ST_RAS : OP_ST_HOS;
            $pdo->prepare('UPDATE sp_official_permissions SET status=?, signature_file=?, sent_at=NOW(), direct_to_ras=?, return_stage=NULL, return_reason=NULL WHERE id=?')->execute([$to, $signature, $direct ? 1 : 0, $id]);
            op_history($pdo, $id, $userId, 'Signed and sent', $direct ? 'Sent straight to the RAS.' : 'Sent to the head of section / unit.');
            $pdo->commit();
            op_notify($pdo, $id, 'sent');   // e-mail + SMS to the HoS/HoU (or the RAS for a head's own request)
            write_audit_log('official_permission.sent', 'Sent official permission request ' . $r['ref_no']);
            flash('success', 'Request ' . $r['ref_no'] . ' signed and sent to the ' . ($direct ? 'Regional Administrative Secretary' : 'head of your section / unit') . '.');
            redirect('official-permission-my.php');
        }
        throw new RuntimeException('Unsupported action.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($saved) @unlink(op_storage_dir() . '/' . $saved['file_stored']);
        $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'The request could not be saved. Please try again.';
        if (!($e instanceof RuntimeException)) error_log('PRIMIS official permission: ' . $e->getMessage());
    }
}

$rows = $myId > 0 ? op_rows($pdo, 'p.employee_id=?', [$myId]) : [];
if ($myId > 0) { $pdo->prepare('UPDATE sp_official_permissions SET employee_seen=1 WHERE employee_id=? AND employee_seen=0')->execute([$myId]); }
$hasSig = op_has_signature($userId);
$isHead = op_head_department($pdo, $userId) > 0;
$title = 'Official Permission';
require_once __DIR__ . '/../includes/header.php';
echo ss_assets();
$th = '<th>S/No.</th><th>Ref. No.</th><th>Applied</th><th>Purpose</th><th>Dates</th><th>Going to</th><th>Status</th><th>Report</th><th class="text-center">Action</th>';
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame">
    <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endforeach; ?>
    <?php if ($myId < 1): ?><div class="alert alert-warning">Your account is not linked to an employee record. Contact the system administrator.</div><?php endif; ?>

    <?php if (!$hasSig): ?><div class="ss-banner ss-banner-warn mb-3"><div class="ss-banner-icon"><i class="fa fa-pencil"></i></div><div class="flex-grow-1"><h3>Your signature</h3>
        <p class="mb-0"><strong>You have no signature yet.</strong> Give your signature to the System Administrator, who uploads it for you. You need it to send a request, and it is printed on the approved form.</p>
    </div></div><?php endif; ?>

    <div class="d-flex flex-wrap justify-content-end align-items-center gap-2 mb-3">
        <?php if ($myId > 0): ?><button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#opNewModal"><i class="fa fa-plus me-1"></i>New request</button><?php endif; ?></div>

    <div class="row g-2 mb-3"><div class="col-md-8"><input class="form-control" id="ssSearch" placeholder="Search"></div><div class="col-md-4"><select class="form-select" id="ssStatus" aria-label="Filter by status"><option value="">All statuses</option><?php foreach ([OP_ST_DRAFT, OP_ST_RETURNED, OP_ST_HOS, OP_ST_RAS, OP_ST_APPROVED, OP_ST_REFUSED, OP_ST_CANCELLED] as $s): ?><option><?= e($s) ?></option><?php endforeach; ?></select></div></div>
    <div class="table-responsive user-table-responsive"><table data-export="My official permissions" class="table align-middle table-hover" id="ssTable"><thead><tr><?= $th ?></tr></thead><tbody>
        <?php foreach ($rows as $r): $st = (string)$r['status']; $done = in_array($st, [OP_ST_APPROVED, OP_ST_REFUSED], true); ?>
        <tr class="ss-row" data-status="<?= e($st) ?>" data-search="<?= e(strtolower($r['ref_no'] . ' ' . $r['purpose'] . ' ' . $r['place_to_go'] . ' ' . $st)) ?>">
            <td class="ss-serial"></td><td class="fw-semibold"><?= e($r['ref_no']) ?></td><td data-sort-value="<?= e((string)$r['created_at']) ?>"><?= e(date('d M Y', strtotime((string)$r['created_at']))) ?></td><td><?= e($r['purpose']) ?></td>
            <td data-sort-value="<?= e((string)$r['start_date']) ?>"><?= e(date('d M', strtotime((string)$r['start_date']))) ?> – <?= e(date('d M Y', strtotime((string)$r['end_date']))) ?><div class="ss-sub"><?= (int)$r['days_requested'] ?> day<?= (int)$r['days_requested'] === 1 ? '' : 's' ?> asked</div></td>
            <td><?= e($r['place_to_go']) ?></td><td><span class="ss-pill <?= e(op_pill($st)) ?>"><?= e($st) ?></span></td>
            <td><?php [$rpText, $rpPill] = op_report_label($r); if ($rpText !== ''): ?><span class="ss-pill <?= e($rpPill) ?>"><?= e($rpText) ?></span><?php endif; ?></td>
            <td class="text-center"><div class="dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" data-bs-boundary="viewport" aria-label="Actions for <?= e($r['ref_no']) ?>"><i class="fa fa-ellipsis-v"></i></button><ul class="dropdown-menu dropdown-menu-end task-action-menu"><li class="task-menu-head"><?= e($r['ref_no']) ?></li>
                <li><button class="dropdown-item task-act-view" type="button" data-bs-toggle="modal" data-bs-target="#opViewModal" data-json='<?= e(op_json($r)) ?>'><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</button></li>
                <?php if (in_array($st, [OP_ST_DRAFT, OP_ST_RETURNED], true)): ?><li><button class="dropdown-item task-act-edit" type="button" data-bs-toggle="modal" data-bs-target="#opNewModal" data-edit-json='<?= e(op_edit_json($r)) ?>'><span class="task-act-icon"><i class="fa fa-pencil"></i></span>Edit</button></li>
                <li><button class="dropdown-item task-act-submit" type="button" data-bs-toggle="modal" data-bs-target="#opSendModal" data-json='<?= e(op_json($r)) ?>'><span class="task-act-icon"><i class="fa fa-paper-plane"></i></span>Send</button></li><?php endif; ?>
                <?php if (op_can_attach_report($r)): ?><li><button class="dropdown-item task-act-submit" type="button" data-bs-toggle="modal" data-bs-target="#opReportModal" data-json='<?= e(op_json($r)) ?>'><span class="task-act-icon"><i class="fa fa-paperclip"></i></span>Attach report</button></li><?php endif; ?>
                <?php if ($done): ?><li><a class="dropdown-item task-act-view" href="official-permission-print.php?id=<?= (int)$r['id'] ?>" target="_blank" rel="noopener"><span class="task-act-icon"><i class="fa fa-print"></i></span>Print form</a></li><?php endif; ?>
                <?php if (in_array($st, [OP_ST_DRAFT, OP_ST_HOS, OP_ST_RETURNED], true)): ?><li><button class="dropdown-item task-act-delete" type="button" data-bs-toggle="modal" data-bs-target="#opCancelModal" data-json='<?= e(op_json($r)) ?>'><span class="task-act-icon"><i class="fa fa-ban"></i></span>Cancel</button></li><?php endif; ?>
            </ul></div></td>
        </tr>
        <?php endforeach; ?>
        <tr class="ss-no-data" <?= $rows ? 'hidden' : '' ?>><td colspan="9" class="primis-empty-state text-center py-5">No official permission requests yet.</td></tr>
    </tbody><tfoot><tr><?= $th ?></tr></tfoot></table></div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><div class="btn-group" id="ssPages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="ssSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div></div>

<div class="modal fade" id="opNewModal" tabindex="-1" aria-labelledby="opNewTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post" enctype="multipart/form-data" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="save"><input type="hidden" name="permission_id" id="opEditId" value="0">
    <div class="modal-header"><h2 class="modal-title fs-5" id="opNewTitle"><i class="fa fa-car me-2 text-primary"></i><span id="opNewTitleText">New official permission request</span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body"><div class="row g-3">
        <div class="col-12"><label class="form-label fw-semibold" for="opPurpose">Purpose of the journey <span class="text-danger">*</span></label><textarea class="form-control" id="opPurpose" name="purpose" rows="2" maxlength="<?= OP_TEXT_MAX ?>" required></textarea><div class="form-text">Keep it short: up to <?= OP_TEXT_MAX ?> characters, it prints on one line of the form.</div></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label fw-semibold" for="opDays">Number of days <span class="text-danger">*</span></label><input class="form-control" type="number" id="opDays" name="days_requested" min="1" max="<?= OP_MAX_DAYS ?>" required></div>
        <div class="col-sm-6 col-lg-3"><label class="form-label fw-semibold" for="opStart">Start date <span class="text-danger">*</span></label><input class="form-control" type="date" id="opStart" name="start_date" min="<?= e(date('Y-m-d')) ?>" required></div>
        <div class="col-12 col-lg-6"><label class="form-label fw-semibold" for="opPlace">Going to <span class="text-danger">*</span></label><input class="form-control" id="opPlace" name="place_to_go" maxlength="<?= OP_PLACE_MAX ?>" required><div class="form-text">Up to <?= OP_PLACE_MAX ?> characters.</div></div>
        <div class="col-12 col-lg-6"><label class="form-label fw-semibold" for="opSponsor">Journey paid by <span class="text-danger">*</span></label><input class="form-control" id="opSponsor" name="sponsor" maxlength="<?= OP_SPONSOR_MAX ?>" required><div class="form-text">Up to <?= OP_SPONSOR_MAX ?> characters.</div></div>
        <div class="col-12 col-lg-6"><label class="form-label fw-semibold" for="opHandSearch">Who handles your work while away <span class="text-danger">*</span></label><div class="search-select" data-search-select data-url="api/search.php?type=active_employees&amp;exclude_self=1"><input class="form-control search-select-input" type="text" id="opHandSearch" placeholder="Type name or check number" autocomplete="off" required><input type="hidden" id="opHand" name="handover_employee_id"><div class="search-results"></div></div></div>
        <div class="col-sm-6"><label class="form-label fw-semibold" for="opCar">Office vehicle? <span class="text-danger">*</span></label><select class="form-select" id="opCar" name="uses_car" required><option value="">Choose</option><option value="0">No</option><option value="1">Yes</option></select></div>
        <div class="col-sm-6" id="opCarWrap" hidden><label class="form-label fw-semibold" for="opCarNo">Vehicle number <span class="text-danger">*</span></label><input class="form-control" id="opCarNo" name="car_number" maxlength="<?= OP_CAR_MAX ?>"></div>
        <div class="col-12"><label class="form-label fw-semibold" for="opFile">Invitation letter or other document <span class="text-danger" id="opFileStar">*</span></label>
            <div class="ss-file mb-2" id="opFileCurrent" hidden><i class="fa fa-paperclip"></i><div class="flex-grow-1"><div class="fw-semibold" id="opFileName"></div><div class="ss-sub">Current file. Choose a new file below only to replace it.</div></div><a class="btn btn-sm btn-outline-primary" id="opFileView" target="_blank" rel="noopener" href="#"><i class="fa fa-eye me-1"></i>View</a><a class="btn btn-sm btn-outline-secondary" id="opFileDownload" href="#" data-no-loading><i class="fa fa-download me-1"></i>Download</a></div>
            <input class="form-control" type="file" id="opFile" name="attachment" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required><div class="form-text">PDF, JPG or PNG, up to 5 MB.</div></div>
    </div></div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary"><i class="fa fa-save me-1"></i><span id="opSaveText">Save draft</span></button></div>
</form></div></div></div>

<div class="modal fade" id="opViewModal" tabindex="-1" aria-labelledby="opViewTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content">
    <div class="modal-header"><h2 class="modal-title fs-5" id="opViewTitle"><i class="fa fa-eye me-2 text-primary"></i>Official permission request</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body"><div class="ss-steps op-steps"></div><?= op_details_html() ?></div><div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Close</button></div>
</div></div></div>

<div class="modal fade" id="opCancelModal" tabindex="-1" aria-labelledby="opCancelTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="permission_id" value="">
    <div class="modal-header"><h2 class="modal-title fs-5" id="opCancelTitle"><i class="fa fa-ban me-2 text-danger"></i>Cancel this request?</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
        <div class="ss-facts"><div class="ss-fact"><span>Reference</span><strong data-ss-field="ref"></strong></div><div class="ss-fact"><span>Going to</span><strong data-ss-field="place"></strong></div><div class="ss-fact"><span>Dates asked</span><strong data-ss-field="asked"></strong></div></div>
        <div class="alert alert-warning small mt-3 mb-0"><i class="fa fa-exclamation-triangle me-1"></i>A cancelled request cannot be opened again. If you still need to travel, you will have to make a new request.</div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Keep the request</button><button type="submit" class="btn btn-danger"><i class="fa fa-ban me-1"></i>Yes, cancel it</button></div>
</form></div></div></div>

<div class="modal fade" id="opSendModal" tabindex="-1" aria-labelledby="opSendTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="send"><input type="hidden" name="permission_id" value="">
    <div class="modal-header"><h2 class="modal-title fs-5" id="opSendTitle"><i class="fa fa-paper-plane me-2 text-primary"></i>Sign and send</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body"><?= op_details_html() ?>
        <?php if (!$hasSig): ?><div class="alert alert-warning small mt-3 mb-0"><i class="fa fa-exclamation-triangle me-1"></i>You have no signature yet. Ask the System Administrator to upload it, then send this request.</div><?php endif; ?>
        <label class="ss-sign mt-3" for="opDeclare"><input class="form-check-input" type="checkbox" value="1" id="opDeclare" name="declare" required><span><strong>Declaration:</strong> the information is complete and correct. False information can lead to refusal and disciplinary measures. Ticking binds my signature, and the request goes to the <?= $isHead ? 'Regional Administrative Secretary' : 'head of my section / unit' ?>.</span></label>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-success" <?= $hasSig ? '' : 'disabled' ?>><i class="fa fa-paper-plane me-1"></i>Sign and send</button></div>
</form></div></div></div>
<div class="modal fade" id="opReportModal" tabindex="-1" aria-labelledby="opReportTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" enctype="multipart/form-data">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="report"><input type="hidden" name="permission_id" value="">
    <div class="modal-header"><h2 class="modal-title fs-5" id="opReportTitle"><i class="fa fa-paperclip me-2 text-primary"></i>Attach report</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body">
        <div class="ss-facts"><div class="ss-fact"><span>Reference</span><strong data-ss-field="ref"></strong></div><div class="ss-fact"><span>Going to</span><strong data-ss-field="place"></strong></div></div>
        <div class="small mt-2 mb-3"><strong>Report:</strong> <span data-ss-field="report_line"></span></div>
        <label class="form-label fw-semibold" for="opReportFile">Report of being outside the office <span class="text-danger">*</span></label>
        <input class="form-control" type="file" id="opReportFile" name="report" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required><div class="form-text">PDF, JPG or PNG, up to 5 MB.</div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-primary"><i class="fa fa-paper-plane me-1"></i>Send report</button></div>
</form></div></div></div>
<?= op_modal_script() ?>
<script>(function(){var c=document.getElementById('opCar'),w=document.getElementById('opCarWrap'),n=document.getElementById('opCarNo'),s=document.getElementById('opHandSearch'),h=document.getElementById('opHand');
function carSync(){var y=c.value==='1';w.hidden=!y;n.required=y;if(!y)n.value='';}
c.addEventListener('change',carSync);
document.getElementById('opNewModal').addEventListener('show.bs.modal',function(ev){   // New: empty; Edit: the saved values
    var g=function(i){return document.getElementById(i)},d={};try{d=JSON.parse((ev.relatedTarget&&ev.relatedTarget.dataset.editJson)||'{}')}catch(_){}
    var edit=!!d.id;g('opEditId').value=d.id||0;g('opNewTitleText').textContent=edit?'Correct request '+d.ref:'New official permission request';g('opSaveText').textContent=edit?'Save changes':'Save draft';
    g('opPurpose').value=d.purpose||'';g('opDays').value=d.days||'';g('opStart').value=d.start||'';g('opPlace').value=d.place||'';g('opSponsor').value=d.sponsor||'';
    h.value=d.handover_id||'';s.value=d.handover_label||'';s.setCustomValidity('');c.value=edit?String(d.uses_car):'';n.value=d.car_number||'';carSync();
    g('opFile').value='';g('opFile').required=!edit;g('opFileStar').hidden=edit;g('opFileCurrent').hidden=!edit;g('opFileName').textContent=d.file_name||'';
    if(edit){var file='official-permission-file.php?id='+encodeURIComponent(d.id);g('opFileView').href=file+'&inline=1';g('opFileDownload').href=file;}
});
s.form.addEventListener('submit',function(e){if(!h.value){e.preventDefault();s.setCustomValidity('Choose the employee from the list.');s.reportValidity();}});
s.addEventListener('input',function(){s.setCustomValidity('');});s.parentNode.addEventListener('click',function(){s.setCustomValidity('');});})();</script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
