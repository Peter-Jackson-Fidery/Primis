<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/sicksheet_mail.php';   // includes sicksheet.php
require_login();

/* Staff Permissions > Sicksheet > Authorization: the HRO authorises (signs) or rejects sick sheet requests. */
$canView = user_can('view_sick_sheet_requests');
$canAuthorize = user_can('authorize_sick_sheet');
$canReject = user_can('reject_sick_sheet');
if (!$canView && !$canAuthorize && !$canReject) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$userId = (int)(current_user_id() ?? 0);
$me = ss_employee_of_user($pdo, $userId);
$myEmployeeId = (int)($me['id'] ?? 0);
require_once __DIR__ . '/../includes/official_permission.php';
$hasSig = op_has_signature($userId);   // printed on the form; uploaded by the System Administrator (Settings > Employees)
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    try {
        $id = (int)($_POST['sicksheet_id'] ?? 0);
        $comment = trim((string)($_POST['comment'] ?? ''));
        if (mb_strlen($comment) > 1000) throw new RuntimeException('The comment can have at most 1,000 characters.');
        $pdo->beginTransaction();
        $q = $pdo->prepare('SELECT * FROM sp_sicksheets WHERE id=? FOR UPDATE'); $q->execute([$id]); $s = $q->fetch(PDO::FETCH_ASSOC);
        if (!$s) throw new RuntimeException('Sick sheet not found.');
        if (!ws_same($pdo, $userId, (int)$s['employee_id'])) throw new RuntimeException('Sick sheet ' . $s['sheet_no'] . ' belongs to an employee of another work station: it is handled there.');
        if ((int)$s['status_id'] !== SS_ST_PENDING) throw new RuntimeException('Sick sheet ' . $s['sheet_no'] . ' is no longer waiting for authorisation.');
        if ($myEmployeeId > 0 && (int)$s['employee_id'] === $myEmployeeId) throw new RuntimeException('You cannot authorise or reject your own sick sheet. Another Human Resource Officer must handle it.');
        if ($act === 'authorize' && ($w = ss_waiting_on($pdo, $s))) throw new RuntimeException('Sick sheet ' . $s['sheet_no'] . ' cannot be authorised yet. ' . $w['reason']);
        if ($act === 'authorize') {
            if (!$canAuthorize) throw new RuntimeException('You do not have permission to authorise sick sheets.');
            if (($_POST['sign'] ?? '') !== '1') throw new RuntimeException('Tick the authorisation box: it binds your signature to the sick sheet.');
            $old = null;
            if ($s['replaces_id']) {   // change of facility: the sheet it replaces must still be authorised and unused
                $o = $pdo->prepare('SELECT * FROM sp_sicksheets WHERE id=? FOR UPDATE'); $o->execute([(int)$s['replaces_id']]); $old = $o->fetch(PDO::FETCH_ASSOC);
                if (!$old || (int)$old['status_id'] !== SS_ST_AUTHORIZED) throw new RuntimeException('Sick sheet ' . ($old['sheet_no'] ?? '') . ' that this change replaces is no longer an unused authorised sheet. Reject this change instead.');
            }
            $signature = ss_sign($userId);   // no uploaded signature: the officer cannot authorise
            $valid = date('Y-m-d H:i:s', strtotime('+' . SS_VALID_MONTHS . ' months'));
            $pdo->prepare('UPDATE sp_sicksheets SET status_id=?, authorized_by=?, authorized_at=NOW(), authorized_signature=?, valid_until=?, station=?, office=?, employee_seen=0 WHERE id=?')
                ->execute([SS_ST_AUTHORIZED, $userId, $signature, $valid, ss_station($pdo, (int)$s['employee_id']), SS_OFFICE, $id]);
            // nothing goes to Attendance yet: the employee is absent until the returned form proves the visit (recorded on Excuse Duty)
            ss_history($pdo, $id, $userId, 'Authorized', 'Signed by the Human Resource Officer. Valid until ' . date('d M Y', strtotime($valid)) . '.' . ($old ? ' Replaces ' . $old['sheet_no'] . '.' : '') . ($comment !== '' ? "\n" . $comment : ''));
            if ($old) {
                $pdo->prepare('UPDATE sp_sicksheets SET status_id=? WHERE id=?')->execute([SS_ST_REPLACED, (int)$old['id']]);
                ss_history($pdo, (int)$old['id'], $userId, 'Replaced', 'Change of facility authorised: replaced by ' . $s['sheet_no'] . ' to ' . $s['facility_name'] . '. This sick sheet is no longer valid.');
            }
            $pdo->commit();
            write_audit_log('sicksheet.authorized', 'Authorized sick sheet ' . $s['sheet_no'] . ' (valid until ' . date('d M Y', strtotime($valid)) . ')' . ($old ? '; it replaces ' . $old['sheet_no'] : ''));
            ss_notify($pdo, $id, 'authorized', ['comment' => $comment]);
            flash('success', 'Sick sheet ' . $s['sheet_no'] . ' was authorised. It is valid until ' . date('d M Y', strtotime($valid)) . ' and was sent back to the employee.' . ($old ? ' Sick sheet ' . $old['sheet_no'] . ' is now Replaced.' : ''));
            redirect('sicksheet-authorization.php');
        }
        if ($act === 'reject') {
            if (!$canReject) throw new RuntimeException('You do not have permission to reject sick sheets.');
            if ($comment === '') throw new RuntimeException('Give the reason the sick sheet is not authorised.');
            $pdo->prepare('UPDATE sp_sicksheets SET status_id=?, employee_seen=0 WHERE id=?')->execute([SS_ST_REJECTED, $id]);
            ss_history($pdo, $id, $userId, 'Rejected', $comment);
            if ($s['replaces_id']) ss_history($pdo, (int)$s['replaces_id'], $userId, 'Change of facility rejected', 'Request ' . $s['sheet_no'] . ' was not authorised: this sick sheet stays valid.' . "\nReason: " . $comment);
            $pdo->commit();
            write_audit_log('sicksheet.rejected', 'Rejected sick sheet ' . $s['sheet_no'] . ': ' . $comment);
            ss_notify($pdo, $id, 'rejected', ['comment' => $comment]);
            flash('success', 'Sick sheet ' . $s['sheet_no'] . ' was rejected and the employee was notified.');
            redirect('sicksheet-authorization.php');
        }
        throw new RuntimeException('Unsupported action.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'The action could not be completed. Please try again.';
        if (!($e instanceof RuntimeException)) error_log('PRIMIS sicksheet-authorization: ' . $e->getMessage());
    }
}

// pending requests, plus the decisions of the last 90 days for reference
// only the employees of this officer's work station
$rows = ss_rows($pdo, '(s.status_id=? OR (s.authorized_at >= NOW() - INTERVAL 90 DAY) OR (s.status_id=? AND s.updated_at >= NOW() - INTERVAL 90 DAY)) AND ' . ws_scope_sql($pdo, $userId), [SS_ST_PENDING, SS_ST_REJECTED], 's.status_id=1 DESC, s.created_at ASC');
$pending = array_values(array_filter($rows, fn($r) => (int)$r['status_id'] === SS_ST_PENDING));
$oldest = $pending ? max(array_map(fn($p) => ss_working_minutes($pdo, (string)$p['created_at']), $pending)) : 0;   // working time
$remindersSent = [];   // which reminder e-mails were actually recorded, per waiting request
foreach ($pdo->query("SELECT sicksheet_id, recipient_role FROM sp_sicksheet_emails WHERE event_type IN ('reminder','escalated') AND sicksheet_id IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $x) $remindersSent[(int)$x['sicksheet_id']][$x['recipient_role']] = true;$authToday = count(array_filter($rows, fn($r) => $r['authorized_at'] && date('Y-m-d', strtotime((string)$r['authorized_at'])) === date('Y-m-d')));

$title = 'Sicksheet — Authorization';
require_once __DIR__ . '/../includes/header.php';
echo ss_assets();
$th = '<th>S/No.</th><th>Sheet No.</th><th>Employee</th><th>Section/Unit</th><th>Health facility</th><th>Requested</th><th>Status</th><th class="text-center">Action</th>';
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame">
    <?php foreach (flashes() as $flash): ?><div class="alert alert-<?= e((string)$flash['type']) ?> alert-dismissible fade show" role="alert"><?= e((string)$flash['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endforeach; ?>
    <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endforeach; ?>

    <div class="task-request-summary alert mb-3 text-center" role="status">
        <div class="task-summary-title"><i class="fa fa-pencil-square-o me-2" aria-hidden="true"></i>Sick Sheet Authorization</div>
        <div class="task-summary-grid ss-cards-row" style="--n:4">
            <div class="task-summary-item <?= $pending ? 'fund-danger' : 'fund-success' ?>"><span class="task-summary-label">Waiting for authorisation</span><strong><?= count($pending) ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Longest wait (working time)</span><strong><?= $pending ? e(ss_wait_text($oldest, $pdo)) : '—' ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Authorised today</span><strong><?= $authToday ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Validity once authorised</span><strong><?= SS_VALID_MONTHS ?> months</strong></div>
        </div>
    </div>

    <div class="row g-2 mb-3"><div class="col-md-8"><input class="form-control" id="ssSearch" placeholder="Search employee, sheet number, facility…"></div><div class="col-md-4"><select class="form-select" id="ssStatus" aria-label="Filter by status"><option value="Pending Authorization" selected>Waiting for authorisation</option><option value="">All (last 90 days)</option><option value="Authorized">Authorized</option><option value="Form Returned">Form Returned</option><option value="Completed">Completed</option><option value="Rejected">Rejected</option><option value="Replaced">Replaced</option></select></div></div>
    <div class="table-responsive user-table-responsive">
        <table data-export="Sick sheet authorization" class="table align-middle table-hover" id="ssTable">
            <thead><tr><?= $th ?></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $st = $r['effective_status']; $own = $myEmployeeId > 0 && (int)$r['employee_id'] === $myEmployeeId; $items = [];
                $wait = $st === 'Pending Authorization' ? ss_waiting_on($pdo, $r) : null; $r['waiting_reason'] = $wait['reason'] ?? '';
                if ($st === 'Pending Authorization') {   // on your own request both open the alert explaining why it cannot be done; a request waiting for an earlier form opens why it waits
                    if ($canAuthorize) $items[] = ['Authorize', $wait ? 'fa-lock' : 'fa-check', 'data-bs-toggle="modal" data-bs-target="' . ($own ? '#ssOwnModal' : ($wait ? '#ssWaitModal' : '#ssAuthModal')) . '"'];
                    if ($canReject) $items[] = ['Reject', 'fa-times', 'data-bs-toggle="modal" data-bs-target="' . ($own ? '#ssOwnModal' : '#ssRejectModal') . '"'];
                }
                if (in_array((int)$r['status_id'], [SS_ST_AUTHORIZED, SS_ST_RETURNED, SS_ST_COMPLETED], true)) $items[] = ['Print sick sheet form', 'fa-print', 'href="sicksheet-print.php?id=' . (int)$r['id'] . '" target="_blank" rel="noopener" data-no-loading']; ?>
                <tr class="ss-row" data-status="<?= e($st) ?>" data-search="<?= e(ss_search_text($r)) ?>">
                    <td class="ss-serial"></td>
                    <td><span class="ss-no"><?= e($r['sheet_no']) ?></span></td>
                    <td><div class="fw-semibold"><?= e($r['patient_title'] . ' ' . $r['employee_name']) ?></div><div class="ss-sub"><?= e((string)$r['check_no']) ?> · <?= e((string)($r['title_abbr'] ?: $r['title_name'])) ?></div><?php if ($own): ?><div class="ss-sub text-danger">Your own request</div><?php endif; ?><?php if ($wait): ?><div class="ss-sub text-warning"><i class="fa fa-lock"></i> Waits for <?= e($wait['sheet_no']) ?></div><?php endif; ?></td>
                    <td><?= e((string)($r['department_abbr'] ?: $r['department_name'] ?: '-')) ?></td>
                    <td><div class="fw-semibold"><?= e($r['facility_name']) ?></div><div class="ss-sub"><?= e($r['facility_type']) ?></div><?= ss_change_note($r) ?></td>
                    <td data-sort-value="<?= e((string)$r['created_at']) ?>"><?= e(date('d M Y, H:i', strtotime((string)$r['created_at']))) ?><?php if ($st === 'Pending Authorization'): $wm = ss_working_minutes($pdo, (string)$r['created_at']); $sent = $remindersSent[(int)$r['id']] ?? []; ?><div class="ss-sub <?= $wm >= SS_REMIND_MINUTES ? 'text-danger fw-semibold' : '' ?>"><i class="fa fa-hourglass-half"></i> Waiting <?= e(ss_wait_text($wm, $pdo)) ?><?= isset($sent['Human Resource Officer']) ? ' · reminder e-mailed' : '' ?></div><?php endif; ?></td>
                    <td><span class="ss-pill <?= ss_pill_class($st) ?>"><?= e($st) ?></span></td>
                    <td class="text-center"><?= ss_action_menu($r, $items) ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="ss-no-data" <?= $rows ? 'hidden' : '' ?>><td colspan="8" class="primis-empty-state text-center py-5">No sick sheet is waiting for authorisation.</td></tr>
            </tbody>
            <tfoot><tr><?= $th ?></tr></tfoot>
        </table>
    </div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><small class="text-muted" id="ssInfo"></small><div class="btn-group" id="ssPages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="ssSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div></div>

<?= ss_view_modal() ?>

<?php if ($canAuthorize || $canReject): ?>
<div class="modal fade" id="ssOwnModal" tabindex="-1" aria-labelledby="ssOwnTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content">
<div class="modal-header"><h2 class="modal-title fs-5" id="ssOwnTitle"><i class="fa fa-exclamation-triangle me-2 text-warning"></i>This is your own request · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
    <div class="ss-banner ss-banner-warn mb-3"><div class="ss-banner-icon"><i class="fa fa-user"></i></div><div><h3>You cannot authorise or reject your own sick sheet</h3><p>A sick sheet must be signed by someone other than the employee who requested it. Another Human Resource Officer must authorise or reject this request. If you are the only HRO, the office appoints an acting officer and gives him/her the HRO role in PRIMIS.</p></div></div>
    <div class="ss-facts mb-0"><div class="ss-fact"><span>Employee</span><strong data-ss-field="who"></strong></div><div class="ss-fact"><span>Health facility</span><strong data-ss-field="facility_full"></strong></div><div class="ss-fact"><span>Requested</span><strong data-ss-field="requested"></strong></div></div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">OK, understood</button></div>
</div></div></div>
<?php endif; ?>

<div class="modal fade" id="ssWaitModal" tabindex="-1" aria-labelledby="ssWaitTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content">
<div class="modal-header"><h2 class="modal-title fs-5" id="ssWaitTitle"><i class="fa fa-lock me-2 text-warning"></i>Not yet · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
    <div class="ss-banner ss-banner-warn mb-3"><div class="ss-banner-icon"><i class="fa fa-file-text-o"></i></div><div><h3>An earlier form must be checked first</h3><p data-ss-field="waiting"></p><p class="mb-0">This stops a new sick sheet being issued on an irrelevant or missing form. The employee's request is kept: its request day still becomes Sick leave once you authorise it.</p></div></div>
    <div class="ss-facts mb-0"><div class="ss-fact"><span>Employee</span><strong data-ss-field="who"></strong></div><div class="ss-fact"><span>Health facility</span><strong data-ss-field="facility_full"></strong></div><div class="ss-fact"><span>Requested</span><strong data-ss-field="requested"></strong></div></div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button><a class="btn btn-primary" href="sicksheet-excuse-duty.php"><i class="fa fa-bed me-1"></i>Open Excuse Duty</a></div>
</div></div></div>

<?php if ($canAuthorize): ?>
<div class="modal fade" id="ssAuthModal" tabindex="-1" aria-labelledby="ssAuthTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="authorize"><input type="hidden" name="sicksheet_id" value="">
<div class="modal-header"><h2 class="modal-title fs-5" id="ssAuthTitle"><i class="fa fa-check-circle me-2 text-success"></i>Authorize sick sheet · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
    <div class="ss-facts"><div class="ss-fact"><span>Employee</span><strong data-ss-field="who"></strong></div><div class="ss-fact"><span>Designation</span><strong data-ss-field="designation"></strong></div><div class="ss-fact"><span>Health facility</span><strong data-ss-field="facility_full"></strong></div><div class="ss-fact"><span>Requested</span><strong data-ss-field="requested"></strong></div></div>
    <div class="ss-banner ss-banner-info" data-ss-show="replaces_no"><div class="ss-banner-icon"><i class="fa fa-exchange"></i></div><div><h3>Change of facility</h3><p>This request replaces <strong data-ss-field="replaces_no"></strong> (<span data-ss-field="replaces_facility"></span>). Authorising it marks that sheet <em>Replaced</em>: it can no longer be used. Reason: <span data-ss-field="note"></span></p><p class="mb-0"><i class="fa fa-pencil-square-o me-1"></i>The employee <strong>declared they have not been treated</strong> at <span data-ss-field="replaces_facility"></span> with <span data-ss-field="replaces_no"></span>. If you know they were, reject the change: the form of that visit must be returned first.</p></div></div>
    <p class="small mb-2">1. To: The Medical Officer in Charge of <strong data-ss-field="facility"></strong> — the employee requires treatment and is entitled to Grade treatment in terms of Standing Order K.2.</p>
    <div class="alert alert-light border small py-2 mb-3"><i class="fa fa-calendar-check-o me-1 text-primary"></i><strong>Attendance:</strong> nothing is recorded now. The employee counts as absent until the completed form is returned and accepted; the date seen at the health facility then becomes Sick leave.</div>
    <label class="form-label fw-semibold" for="ssAuthComment">Comment <span class="text-muted fw-normal">(optional)</span></label><textarea class="form-control mb-3" id="ssAuthComment" name="comment" rows="2" maxlength="1000"></textarea>
    <?php if (!$hasSig): ?><div class="alert alert-warning small"><i class="fa fa-exclamation-triangle me-1"></i>You have no signature yet. Ask the System Administrator to upload it (Settings, Employees) before you authorise: it is printed on the sick sheet form.</div><?php endif; ?>
    <label class="ss-sign" for="ssAuthTick"><input class="form-check-input" type="checkbox" value="1" id="ssAuthTick" name="sign" required><span><strong>Authorization:</strong> ticking this box binds my signature to this sick sheet. It becomes valid for <?= SS_VALID_MONTHS ?> months and is sent back to the employee to print and attend treatment.</span></label>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success" <?= $hasSig ? '' : 'disabled' ?>><i class="fa fa-check me-1"></i>Authorize and send back</button></div>
</form></div></div></div>
<?php endif; ?>

<?php if ($canReject): ?>
<div class="modal fade" id="ssRejectModal" tabindex="-1" aria-labelledby="ssRejectTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="reject"><input type="hidden" name="sicksheet_id" value="">
<div class="modal-header"><h2 class="modal-title fs-5" id="ssRejectTitle"><i class="fa fa-times-circle me-2 text-danger"></i>Reject sick sheet · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><p class="mb-2">The request of <strong data-ss-field="who"></strong> to attend <strong data-ss-field="facility_full"></strong> will not be authorised. The employee sees the reason.</p>
<p class="small text-muted mb-2" data-ss-show="replaces_no">This is a change of facility: sick sheet <strong data-ss-field="replaces_no"></strong> stays valid.</p>
<label class="form-label fw-semibold" for="ssRejectReason">Reason <span class="text-danger">*</span></label><textarea class="form-control" id="ssRejectReason" name="comment" rows="3" maxlength="1000" required></textarea></div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger"><i class="fa fa-times me-1"></i>Reject</button></div>
</form></div></div></div>
<?php endif; ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
