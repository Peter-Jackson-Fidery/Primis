<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/sicksheet_mail.php';   // includes sicksheet.php
require_once __DIR__ . '/../includes/emergency.php';
require_login();

/* Staff Permissions > Sicksheet > Emergency Treatment: treatment without a sick sheet, reported afterwards with the hospital document. */
$canReport = user_can('report_emergency_treatment');
$canRecord = user_can('record_emergency_treatment');
if (!$canReport && !$canRecord) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$userId = (int)(current_user_id() ?? 0);
$me = ss_employee_of_user($pdo, $userId);
$myEmployeeId = (int)($me['id'] ?? 0);
$errors = [];
$validDate = fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    try {
        if ($act === 'report') {
            $empId = $canRecord ? (int)($_POST['employee_id'] ?? 0) : $myEmployeeId;
            if ($canRecord && $empId <= 0) throw new RuntimeException('Choose the employee from the list.');   // a name typed but not picked must never become the HRO's own report
            if ($empId !== $myEmployeeId && !$canRecord) throw new RuntimeException('You can report only your own emergency treatment.');
            if ($empId === $myEmployeeId && !$canReport) throw new RuntimeException('You do not have permission to report emergency treatment.');
            if ($empId <= 0) throw new RuntimeException('Your account is not linked to an employee record. Contact the system administrator.');
            $e = $pdo->prepare('SELECT id, department FROM employees WHERE id=? AND is_active=1'); $e->execute([$empId]); $emp = $e->fetch(PDO::FETCH_ASSOC);
            if (!$emp) throw new RuntimeException('Choose an active employee.');
            if ($empId !== $myEmployeeId && !ws_same($pdo, $userId, $empId)) throw new RuntimeException('This employee is at another work station: the Human Resource Officer there reports it.');
            $facility = mb_strtoupper(trim((string)($_POST['facility_name'] ?? '')));
            $typeId = (int)($_POST['facility_type_id'] ?? 0);
            $from = (string)($_POST['from_date'] ?? ''); $to = (string)($_POST['to_date'] ?? '');
            $desc = trim((string)($_POST['description'] ?? ''));
            $docType = (string)($_POST['document_type'] ?? '');
            $notice = (string)($_POST['notice_date'] ?? date('Y-m-d'));
            if (!isset(EM_DOC_TYPES[$docType])) throw new RuntimeException('Choose the emergency document from the hospital. An outpatient visit note or a clinic receipt is not an emergency: planned treatment needs a sick sheet.');
            if ($facility === '' || mb_strlen($facility) > 120) throw new RuntimeException('Enter the health facility where the employee was treated (at most 120 characters).');
            if (!isset(ss_facility_types($pdo)[$typeId])) throw new RuntimeException('Choose the type of the health facility.');
            if (!$validDate($from) || !$validDate($to)) throw new RuntimeException('Enter the date of the emergency and the last day of treatment.');
            if ($from > date('Y-m-d')) throw new RuntimeException('The date of the emergency cannot be in the future: report the emergency once it has happened.');
            if ($to < $from) throw new RuntimeException('The last day of treatment cannot be before the date of the emergency.');
            if ((strtotime($to) - strtotime($from)) / 86400 >= EM_MAX_DAYS) throw new RuntimeException('One report covers at most ' . EM_MAX_DAYS . ' days away.');
            if ($desc === '' || mb_strlen($desc) > 1000) throw new RuntimeException('Describe what happened (at most 1,000 characters).');
            if (!$validDate($notice) || $notice < $from || $notice > date('Y-m-d')) throw new RuntimeException('Enter the day the employer was first informed: between the date of the emergency and today.');
            $pdo->beginTransaction();
            $o = $pdo->prepare("SELECT ref_no FROM sp_emergencies WHERE employee_id=? AND status IN ('Waiting for document','Document submitted','Accepted') AND from_date<=? AND to_date>=? LIMIT 1");
            $o->execute([$empId, $to, $from]);
            if ($dup = $o->fetchColumn()) throw new RuntimeException('These days are already in emergency report ' . $dup . '.');
            $no = em_next_no($pdo); $due = date('Y-m-d', strtotime($to . ' +' . EM_DOC_DAYS . ' days'));
            $pdo->prepare('INSERT INTO sp_emergencies (ref_no, employee_id, reported_by, department_id, facility_name, facility_type_id, from_date, to_date, notice_date, document_type, description, document_due) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$no, $empId, $userId, $emp['department'] ?: null, $facility, $typeId, $from, $to, $notice, $docType, $desc, $due]);
            $id = (int)$pdo->lastInsertId();
            $deadline = em_notice_deadline($pdo, $from); $late = $notice > $deadline;
            em_history($pdo, $id, $userId, 'Reported', ($empId === $myEmployeeId ? 'Reported by the employee. ' : 'Reported by the Human Resource Officer for the employee. ') . 'Away ' . em_days($from, $to) . '. Document: ' . EM_DOC_TYPES[$docType] . '. Employer informed on ' . date('d M Y', strtotime($notice))
                . ($late ? ' (LATE NOTICE: due by ' . date('d M Y', strtotime($deadline)) . ')' : '') . '. Hospital document due by ' . date('d M Y', strtotime($due)) . '.');
            $docName = '';
            if (($_FILES['document']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $docName = em_store_document($pdo, $id, $_FILES['document'], $userId);
                $pdo->prepare('UPDATE sp_emergencies SET status=?, submitted_at=NOW() WHERE id=?')->execute([EM_ST_SUBMITTED, $id]);
                em_history($pdo, $id, $userId, 'Document submitted', 'Uploaded ' . $docName . '.');
            }
            $pdo->commit();
            write_audit_log('emergency.reported', "Reported emergency treatment $no for employee #$empId (" . em_days($from, $to) . ')');
            em_notify($pdo, $id, 'reported');
            if ($docName !== '') em_notify($pdo, $id, 'submitted');
            flash($late ? 'warning' : 'success', "Emergency treatment $no was reported." . ($late ? ' The employer was informed after the next working day (' . date('d M Y', strtotime($deadline)) . '): late notice is accepted only with a good reason.' : '') . ($docName !== '' ? ' The hospital document was sent to the Human Resource Officer to check.' : ' Upload the hospital document by ' . date('d M Y', strtotime($due)) . ': until it is accepted the days count as absent.'));
            redirect('sicksheet-emergency.php');
        }

        $id = (int)($_POST['emergency_id'] ?? 0);
        $pdo->beginTransaction();
        $q = $pdo->prepare('SELECT * FROM sp_emergencies WHERE id=? FOR UPDATE'); $q->execute([$id]); $m = $q->fetch(PDO::FETCH_ASSOC);
        if (!$m) throw new RuntimeException('Emergency report not found.');
        $own = $myEmployeeId > 0 && (int)$m['employee_id'] === $myEmployeeId;
        if (!$own && !$canRecord) throw new RuntimeException('You can act only on your own emergency reports.');
        if (!$own && !ws_same($pdo, $userId, (int)$m['employee_id'])) throw new RuntimeException('Emergency report ' . $m['ref_no'] . ' belongs to an employee of another work station: it is handled there.');
        $comment = trim((string)($_POST['comment'] ?? ''));
        if (mb_strlen($comment) > 500) throw new RuntimeException('The comment can have at most 500 characters.');

        if ($act === 'upload') {
            // never swap the document while the HRO is checking it: it can be uploaded again only after "Ask for the correct document" (back to Waiting)
            if ($m['status'] === EM_ST_SUBMITTED) throw new RuntimeException('The hospital document of ' . $m['ref_no'] . ' is with the Human Resource Officer and cannot be changed now. If it is wrong, the HRO asks for the correct document, then it can be uploaded.');
            if ($m['status'] !== EM_ST_WAITING) throw new RuntimeException('Report ' . $m['ref_no'] . ' is closed: no document can be added.');
            $name = em_store_document($pdo, $id, $_FILES['document'] ?? null, $userId);
            $pdo->prepare('UPDATE sp_emergencies SET status=?, submitted_at=NOW() WHERE id=?')->execute([EM_ST_SUBMITTED, $id]);
            em_history($pdo, $id, $userId, 'Document submitted', 'Uploaded ' . $name . '.');
            $pdo->commit();
            write_audit_log('emergency.document', 'Uploaded the hospital document of ' . $m['ref_no']);
            em_notify($pdo, $id, 'submitted');
            flash('success', 'The hospital document of ' . $m['ref_no'] . ' was sent to the Human Resource Officer to check.');
            redirect('sicksheet-emergency.php');
        }
        if ($act === 'cancel') {
            if (!in_array($m['status'], [EM_ST_WAITING, EM_ST_SUBMITTED], true)) throw new RuntimeException('Report ' . $m['ref_no'] . ' can no longer be cancelled.');
            $pdo->prepare('UPDATE sp_emergencies SET status=? WHERE id=?')->execute([EM_ST_CANCELLED, $id]);
            em_history($pdo, $id, $userId, 'Cancelled', $comment);
            $pdo->commit();
            write_audit_log('emergency.cancelled', 'Cancelled emergency report ' . $m['ref_no']);
            flash('success', 'Emergency report ' . $m['ref_no'] . ' was cancelled. Its days count as absent.');
            redirect('sicksheet-emergency.php');
        }
        if ($act === 'accept' || $act === 'not_accept') {
            if (!$canRecord) throw new RuntimeException('You do not have permission to check hospital documents.');
            if ($own) throw new RuntimeException('You cannot check your own emergency report. Another Human Resource Officer must do it.');
            if ($m['status'] !== EM_ST_SUBMITTED) throw new RuntimeException('Report ' . $m['ref_no'] . ' has no hospital document waiting to be checked.');
        }
        if ($act === 'accept') {
            $from = (string)($_POST['accepted_from'] ?? ''); $to = (string)($_POST['accepted_to'] ?? '');
            if (!$validDate($from) || !$validDate($to)) throw new RuntimeException('Enter the first and the last day as shown on the hospital document.');
            if ($to < $from) throw new RuntimeException('The last day cannot be before the first day.');
            if ($to > date('Y-m-d')) throw new RuntimeException('Accept only days that have passed: the document must show them.');
            if ((strtotime($to) - strtotime($from)) / 86400 >= EM_MAX_DAYS) throw new RuntimeException('At most ' . EM_MAX_DAYS . ' days can be accepted on one report.');
            // safeguards: a real emergency, told in time, not planned treatment that should have used a sick sheet
            $checks = array_intersect(['document', 'notice', 'unplanned'], (array)($_POST['checks'] ?? []));
            if (count($checks) < 3) throw new RuntimeException('Tick all three checks before accepting. If it was planned treatment, choose "Not accepted: should have used a sick sheet".');
            $late = em_is_late($pdo, $m); $lateReason = trim((string)($_POST['late_reason'] ?? ''));
            if ($late && $lateReason === '') throw new RuntimeException('The employer was informed late (after ' . date('d M Y', strtotime(em_notice_deadline($pdo, (string)$m['from_date']))) . '). Give the reason the late notice is accepted, or do not accept it.');
            if (mb_strlen($lateReason) > 500) throw new RuntimeException('The reason can have at most 500 characters.');
            $n12 = em_count_12m($pdo, (int)$m['employee_id'], (string)$m['from_date']);
            [$leaveId, $note] = em_attendance_leave($pdo, $m, $from, $to, $userId);
            $pdo->prepare('UPDATE sp_emergencies SET status=?, accepted_from=?, accepted_to=?, late_reason=?, decided_by=?, decided_at=NOW(), att_leave_id=? WHERE id=?')->execute([EM_ST_ACCEPTED, $from, $to, $late ? $lateReason : null, $userId, $leaveId, $id]);
            $diff = $from !== $m['from_date'] || $to !== $m['to_date'] ? ' Reported ' . em_days($m['from_date'], $m['to_date']) . '; the document shows ' . em_days($from, $to) . '.' : '';
            em_history($pdo, $id, $userId, 'Accepted', 'Hospital document accepted: ' . em_days($from, $to) . '.' . $diff . ' ' . $note
                . "\nChecked: emergency document from casualty or admission; employer informed in time" . ($late ? ' (late notice accepted: ' . $lateReason . ')' : '') . '; not planned treatment.'
                . ($n12 >= EM_FREQUENT ? "\nThis is emergency number $n12 of the employee in 12 months." : '') . ($comment !== '' ? "\n" . $comment : ''));
            $pdo->commit();
            write_audit_log('emergency.accepted', 'Accepted the hospital document of ' . $m['ref_no'] . ': ' . em_days($from, $to));
            em_notify($pdo, $id, 'accepted', ['comment' => $comment]);
            flash(str_starts_with($note, 'Not added') || str_contains($note, 'overlaps') ? 'warning' : 'success', 'Emergency treatment ' . $m['ref_no'] . ' accepted. ' . $note);
            redirect('sicksheet-emergency.php');
        }
        if ($act === 'not_accept') {
            $mode = (string)($_POST['mode'] ?? ''); $resend = $mode === 'resend';
            if (!in_array($mode, ['resend', 'sicksheet', 'reject'], true)) throw new RuntimeException('Choose the decision.');
            if ($comment === '') throw new RuntimeException('Give the reason the document is not accepted.');
            if ($mode === 'sicksheet') {   // planned treatment presented as an emergency: closed, the days stay absent
                $pdo->prepare('UPDATE sp_emergencies SET status=?, decided_by=?, decided_at=NOW() WHERE id=?')->execute([EM_ST_SICKSHEET, $userId, $id]);
                em_history($pdo, $id, $userId, 'Sick sheet required', $comment . "\nNot an emergency: planned treatment needs a sick sheet requested and signed before the visit. The days count as absent.");
            } elseif ($resend) {   // wrong or unreadable file: the employee uploads the right document (one more week)
                $due = max((string)$m['document_due'], date('Y-m-d', strtotime('+' . EM_DOC_DAYS . ' days')));
                $pdo->prepare('UPDATE sp_emergencies SET status=?, submitted_at=NULL, document_due=? WHERE id=?')->execute([EM_ST_WAITING, $due, $id]);
                em_history($pdo, $id, $userId, 'Document not accepted', $comment . "\nThe employee must upload the correct hospital document by " . date('d M Y', strtotime($due)) . '.');
            } else {        // no valid proof: closed, the days stay absent
                $pdo->prepare('UPDATE sp_emergencies SET status=?, decided_by=?, decided_at=NOW() WHERE id=?')->execute([EM_ST_NOT_ACCEPTED, $userId, $id]);
                em_history($pdo, $id, $userId, 'Not accepted', $comment . "\nNo valid proof of treatment: the days count as absent.");
            }
            $pdo->commit();
            write_audit_log('emergency.not_accepted', ['resend' => 'Asked for another document for ', 'sicksheet' => 'Sick sheet required (not an emergency) for ', 'reject' => 'Did not accept '][$mode] . $m['ref_no'] . ': ' . $comment);
            em_notify($pdo, $id, ['resend' => 'resend', 'sicksheet' => 'sicksheet_required', 'reject' => 'not_accepted'][$mode], ['comment' => $comment]);
            flash('success', $resend ? 'The employee was asked to upload the correct hospital document for ' . $m['ref_no'] . '.' : 'Emergency report ' . $m['ref_no'] . ' was closed as ' . ($mode === 'sicksheet' ? 'not an emergency (a sick sheet was required)' : 'not accepted') . ': its days count as absent.');
            redirect('sicksheet-emergency.php');
        }
        throw new RuntimeException('Unsupported action.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'The action could not be completed. Please try again.';
        if (!($e instanceof RuntimeException)) error_log('PRIMIS sicksheet-emergency: ' . $e->getMessage());
    }
}

// the HRO: own reports and those of employees at the same work station
$rows = $canRecord ? em_rows($pdo, 'm.employee_id=? OR ' . ws_scope_sql($pdo, $userId), [$myEmployeeId]) : ($myEmployeeId ? em_rows($pdo, 'm.employee_id=?', [$myEmployeeId]) : []);
$cnt = array_count_values(array_column($rows, 'effective_status'));

$title = 'Sicksheet — Emergency Treatment';
require_once __DIR__ . '/../includes/header.php';
echo ss_assets();
$th = '<th>S/No.</th><th>Ref. No.</th>' . ($canRecord ? '<th>Employee</th>' : '') . '<th>Health facility</th><th>Days away</th><th>Document due</th><th>Status</th><th class="text-center">Action</th>';
$cols = $canRecord ? 8 : 7;
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame">
    <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end">
        <?php if (($canReport && $me) || $canRecord): ?><button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#emReportModal"><i class="fa fa-ambulance me-1"></i>Report emergency treatment</button><?php endif; ?>
    </div>
    <?php foreach (flashes() as $flash): ?><div class="alert alert-<?= e((string)$flash['type']) ?> alert-dismissible fade show" role="alert"><?= e((string)$flash['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endforeach; ?>
    <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endforeach; ?>

    <div class="ss-banner ss-banner-info mb-3"><div class="ss-banner-icon"><i class="fa fa-ambulance"></i></div><div><h3>Emergency treatment is not a sick sheet</h3>
        <p>Use this only when there was no time for a sick sheet: an accident, a collapse, a sudden serious illness. Report it when you can (a relative may phone the Human Resource Officer, who reports it for you) and upload the hospital's own document: admission note, discharge summary or medical certificate, within <?= EM_DOC_DAYS ?> days after the last day of treatment. <strong>Until the document is accepted the days count as absent.</strong> For planned treatment, request a sick sheet first.</p></div></div>

    <div class="task-request-summary alert mb-3 text-center" role="status">
        <div class="task-summary-title"><i class="fa fa-ambulance me-2" aria-hidden="true"></i>Emergency Treatment<?= !$canRecord && $me ? ' · ' . e(ss_full_name($me)) : '' ?></div>
        <div class="task-summary-grid ss-cards-row" style="--n:5">
            <div class="task-summary-item"><span class="task-summary-label">Reports</span><strong><?= count($rows) ?></strong></div>
            <div class="task-summary-item <?= ($cnt[EM_ST_WAITING] ?? 0) + ($cnt['Overdue'] ?? 0) ? 'fund-danger' : '' ?>"><span class="task-summary-label">Waiting for document</span><strong><?= ($cnt[EM_ST_WAITING] ?? 0) + ($cnt['Overdue'] ?? 0) ?><?= ($cnt['Overdue'] ?? 0) ? ' <small>(' . $cnt['Overdue'] . ' overdue)</small>' : '' ?></strong></div>
            <div class="task-summary-item <?= $canRecord && ($cnt[EM_ST_SUBMITTED] ?? 0) ? 'fund-danger' : '' ?>"><span class="task-summary-label">Documents to check</span><strong><?= $cnt[EM_ST_SUBMITTED] ?? 0 ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Accepted</span><strong><?= $cnt[EM_ST_ACCEPTED] ?? 0 ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Not accepted</span><strong><?= ($cnt[EM_ST_NOT_ACCEPTED] ?? 0) + ($cnt[EM_ST_SICKSHEET] ?? 0) ?><?= ($cnt[EM_ST_SICKSHEET] ?? 0) ? ' <small>(' . $cnt[EM_ST_SICKSHEET] . ' sick sheet required)</small>' : '' ?></strong></div>
        </div>
    </div>

    <div class="row g-2 mb-3"><div class="col-md-8"><input class="form-control" id="ssSearch" placeholder="Search"></div><div class="col-md-4"><select class="form-select" id="ssStatus" aria-label="Filter by status"><option value="">All statuses</option><?php foreach ([EM_ST_WAITING, 'Overdue', EM_ST_SUBMITTED, EM_ST_ACCEPTED, EM_ST_NOT_ACCEPTED, EM_ST_SICKSHEET, EM_ST_CANCELLED] as $s): ?><option <?= $canRecord && $s === EM_ST_SUBMITTED && ($cnt[EM_ST_SUBMITTED] ?? 0) ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?></select></div></div>
    <div class="table-responsive user-table-responsive">
        <table data-export="Emergency treatment" class="table align-middle table-hover" id="ssTable">
            <thead><tr><?= $th ?></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $st = $r['effective_status']; $own = $myEmployeeId > 0 && (int)$r['employee_id'] === $myEmployeeId; $items = [];
                if ($r['status'] === EM_ST_WAITING && ($own || $canRecord)) $items[] = ['Upload hospital document', 'fa-upload', 'data-bs-toggle="modal" data-bs-target="#emUploadModal"'];
                if ($r['status'] === EM_ST_SUBMITTED && $canRecord) {
                    $items[] = ['Accept as Sick leave', 'fa-check', 'data-bs-toggle="modal" data-bs-target="' . ($own ? '#emOwnModal' : '#emAcceptModal') . '"'];
                    $items[] = ['Not accepted', 'fa-times', 'data-bs-toggle="modal" data-bs-target="' . ($own ? '#emOwnModal' : '#emRejectModal') . '"'];
                }
                if (in_array($r['status'], [EM_ST_WAITING, EM_ST_SUBMITTED], true) && ($own || $canRecord)) $items[] = ['Cancel report', 'fa-ban', 'data-bs-toggle="modal" data-bs-target="#emCancelModal"']; ?>
                <tr class="ss-row" data-status="<?= e($st) ?>" data-search="<?= e(em_search_text($r)) ?>">
                    <td class="ss-serial"></td>
                    <td><span class="ss-no"><?= e($r['ref_no']) ?></span><div class="ss-sub"><?= e(date('d M Y', strtotime((string)$r['created_at']))) ?></div>
                        <?php if ($r['late']): ?><div class="ss-sub text-danger"><i class="fa fa-clock-o"></i> Late notice</div><?php endif; ?>
                        <?php if ($canRecord && (int)$r['count_12m'] >= EM_FREQUENT): ?><div class="ss-sub text-danger"><i class="fa fa-exclamation-triangle"></i> <?= (int)$r['count_12m'] ?> in 12 months</div><?php endif; ?></td>
                    <?php if ($canRecord): ?><td><div class="fw-semibold"><?= e($r['employee_name']) ?></div><div class="ss-sub"><?= e((string)$r['check_no']) ?> · <?= e((string)($r['department_abbr'] ?: $r['department_name'] ?: '-')) ?></div><?php if ($own): ?><div class="ss-sub text-danger">Your own report</div><?php endif; ?></td><?php endif; ?>
                    <td><div class="fw-semibold"><?= e($r['facility_name']) ?></div><div class="ss-sub"><?= e($r['facility_type']) ?></div></td>
                    <td data-sort-value="<?= e((string)$r['from_date']) ?>"><?= e(em_days($r['from_date'], $r['to_date'])) ?><?php if ($r['accepted_from'] && ($r['accepted_from'] !== $r['from_date'] || $r['accepted_to'] !== $r['to_date'])): ?><div class="ss-sub">Accepted: <?= e(em_days($r['accepted_from'], $r['accepted_to'])) ?></div><?php endif; ?></td>
                    <td data-sort-value="<?= e((string)$r['document_due']) ?>"><?= in_array($r['status'], [EM_ST_WAITING, EM_ST_SUBMITTED], true) ? e(date('d M Y', strtotime((string)$r['document_due']))) : '—' ?></td>
                    <td><span class="ss-pill <?= em_pill_class($st) ?>"><?= e($st) ?></span></td>
                    <td class="text-center"><?= em_action_menu($r, $items) ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="ss-no-data" <?= $rows ? 'hidden' : '' ?>><td colspan="<?= $cols ?>" class="primis-empty-state text-center py-5">No emergency treatment has been reported.</td></tr>
            </tbody>
            <tfoot><tr><?= $th ?></tr></tfoot>
        </table>
    </div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><small class="text-muted" id="ssInfo"></small><div class="btn-group" id="ssPages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="ssSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div></div>

<div class="modal fade" id="emViewModal" tabindex="-1" aria-labelledby="emViewTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content">
<div class="modal-header"><div><h2 class="modal-title fs-5 mb-1" id="emViewTitle"><i class="fa fa-ambulance me-2 text-primary"></i>Emergency treatment <span data-ss-field="no"></span></h2><span class="ss-pill" id="emViewPill"></span></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><div class="ss-facts" id="emViewFacts"></div><div class="ss-section-title">What happened</div><div class="small" data-ss-field="description"></div><div id="emViewFile"></div>
<div class="ss-section-title">History</div><div id="emViewHistory"></div></div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button></div>
</div></div></div>

<?php if (($canReport && $me) || $canRecord): ?>
<div class="modal fade" id="emReportModal" tabindex="-1" aria-labelledby="emReportTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post" enctype="multipart/form-data" autocomplete="off">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="report">
<div class="modal-header"><h2 class="modal-title fs-5" id="emReportTitle"><i class="fa fa-ambulance me-2 text-primary"></i>Report emergency treatment</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
    <div class="row g-3">
        <?php if ($canRecord): ?><div class="col-12"><label class="form-label fw-semibold" for="emEmployeeSearch">Employee <span class="text-danger">*</span></label><div class="search-select" data-search-select data-url="api/search.php?type=active_employees&amp;same_station=1"><input class="form-control search-select-input" type="text" id="emEmployeeSearch" placeholder="Type name or check number" value="<?= $me ? e('Myself (' . ss_full_name($me) . ')') : '' ?>" autocomplete="off" required><input type="hidden" id="emEmployee" name="employee_id" value="<?= $me ? $myEmployeeId : '' ?>"><div class="search-results"></div></div><div class="form-text">Report for another employee when a relative or colleague informed you: type their name or check number and pick from the list.</div></div>
        <script>(function(){var s=document.getElementById('emEmployeeSearch'),h=document.getElementById('emEmployee');s.addEventListener('focus',function(){s.select();});
        s.form.addEventListener('submit',function(e){if(!h.value){e.preventDefault();s.setCustomValidity('Choose the employee from the list.');s.reportValidity();}});
        s.addEventListener('input',function(){s.setCustomValidity('');});s.parentNode.addEventListener('click',function(){s.setCustomValidity('');});})();</script><?php endif; ?>
        <div class="col-md-7"><label class="form-label fw-semibold" for="emFacility">Health facility <span class="text-danger">*</span></label><input class="form-control text-uppercase" id="emFacility" name="facility_name" maxlength="120" required></div>
        <div class="col-md-5"><label class="form-label fw-semibold" for="emType">Facility type <span class="text-danger">*</span></label><select class="form-select" id="emType" name="facility_type_id" required><option value="">Choose…</option><?php foreach (ss_facility_types($pdo) as $fid => $fname): ?><option value="<?= (int)$fid ?>"><?= e($fname) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-6"><label class="form-label fw-semibold" for="emFrom">Date of the emergency <span class="text-danger">*</span></label><input class="form-control" type="date" id="emFrom" name="from_date" max="<?= e(date('Y-m-d')) ?>" required></div>
        <div class="col-md-6"><label class="form-label fw-semibold" for="emTo">Last day of treatment <span class="text-danger">*</span></label><input class="form-control" type="date" id="emTo" name="to_date" required><div class="form-text">If still admitted, the expected last day.</div></div>
        <div class="col-12"><label class="form-label fw-semibold" for="emDesc">What happened <span class="text-danger">*</span></label><textarea class="form-control" id="emDesc" name="description" rows="3" maxlength="1000" required placeholder="e.g. road accident on the way to work, admitted at Tumbi"></textarea></div>
        <div class="col-md-6"><label class="form-label fw-semibold" for="emNotice">Employer first informed on <span class="text-danger">*</span></label><input class="form-control" type="date" id="emNotice" name="notice_date" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>" required><div class="form-text">The day the supervisor or HRO was told (a phone call counts). It must be by the next working day after the emergency; later notice needs a good reason.</div></div>
        <div class="col-12"><fieldset><legend class="form-label fw-semibold fs-6 mb-1">Emergency document from the hospital <span class="text-danger">*</span></legend>
            <?php foreach (EM_DOC_TYPES as $k => $label): ?><div class="form-check"><input class="form-check-input" type="radio" name="document_type" id="emDt_<?= e($k) ?>" value="<?= e($k) ?>" required><label class="form-check-label" for="emDt_<?= e($k) ?>"><?= e($label) ?></label></div><?php endforeach; ?>
            <div class="small text-danger mt-1"><i class="fa fa-exclamation-circle"></i> An ordinary outpatient visit note or a clinic receipt is <strong>not</strong> accepted: planned treatment needs a sick sheet requested before the visit.</div></fieldset></div>
        <div class="col-12"><label class="form-label fw-semibold" for="emDoc">Hospital document <span class="text-muted fw-normal">(now, or later within <?= EM_DOC_DAYS ?> days after the last day of treatment)</span></label><input class="form-control" type="file" id="emDoc" name="document" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png"><div class="form-text">Admission note, discharge summary or medical certificate. PDF, JPG or PNG, up to 5 MB.</div></div>
    </div>
    <div class="alert alert-light border small py-2 mt-3 mb-0"><i class="fa fa-calendar-check-o me-1 text-primary"></i><strong>Attendance:</strong> the days count as absent until the Human Resource Officer accepts the hospital document; the days on it then become Sick leave.</div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success"><i class="fa fa-paper-plane me-1"></i>Report</button></div>
</form></div></div></div>
<?php endif; ?>

<div class="modal fade" id="emUploadModal" tabindex="-1" aria-labelledby="emUploadTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered bulk-modal-dialog"><div class="modal-content"><form method="post" enctype="multipart/form-data">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="upload"><input type="hidden" name="emergency_id" value="">
<div class="modal-header"><h2 class="modal-title fs-5" id="emUploadTitle"><i class="fa fa-upload me-2 text-primary"></i>Hospital document · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><div class="ss-facts"><div class="ss-fact"><span>Health facility</span><strong data-ss-field="facility_full"></strong></div><div class="ss-fact"><span>Days away</span><strong data-ss-field="days"></strong></div><div class="ss-fact"><span>Due by</span><strong data-ss-field="due"></strong></div></div>
<label class="form-label fw-semibold" for="emUpDoc">Hospital document <span class="text-danger">*</span></label><input class="form-control" type="file" id="emUpDoc" name="document" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required><div class="form-text">Admission note, discharge summary or medical certificate showing the dates. PDF, JPG or PNG, up to 5 MB.</div></div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success"><i class="fa fa-upload me-1"></i>Upload and send to HRO</button></div>
</form></div></div></div>

<div class="modal fade" id="emCancelModal" tabindex="-1" aria-labelledby="emCancelTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered bulk-modal-dialog"><div class="modal-content"><form method="post">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="emergency_id" value="">
<div class="modal-header"><h2 class="modal-title fs-5" id="emCancelTitle"><i class="fa fa-ban me-2 text-danger"></i>Cancel report · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><p class="small">The report is closed and its days (<strong data-ss-field="days"></strong>) count as absent.</p><label class="form-label fw-semibold" for="emCancelReason">Reason <span class="text-muted fw-normal">(optional)</span></label><textarea class="form-control" id="emCancelReason" name="comment" rows="2" maxlength="500"></textarea></div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Keep it</button><button type="submit" class="btn btn-danger"><i class="fa fa-ban me-1"></i>Cancel report</button></div>
</form></div></div></div>

<?php if ($canRecord): ?>
<div class="modal fade" id="emAcceptModal" tabindex="-1" aria-labelledby="emAcceptTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="accept"><input type="hidden" name="emergency_id" value="">
<div class="modal-header"><h2 class="modal-title fs-5" id="emAcceptTitle"><i class="fa fa-check-circle me-2 text-success"></i>Accept hospital document · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
    <div class="ss-facts"><div class="ss-fact"><span>Employee</span><strong data-ss-field="who"></strong></div><div class="ss-fact"><span>Health facility</span><strong data-ss-field="facility_full"></strong></div><div class="ss-fact"><span>Reported days</span><strong data-ss-field="days"></strong></div></div>
    <div class="ss-banner ss-banner-warn mb-2" data-ss-show="frequent"><div class="ss-banner-icon"><i class="fa fa-exclamation-triangle"></i></div><div><h3>Emergency number <span data-ss-field="count_12m"></span> in 12 months</h3><p>Check carefully: frequent emergencies may be planned treatment avoiding the sick sheet.</p></div></div>
    <div class="ss-banner ss-banner-warn mb-2" data-ss-show="late"><div class="ss-banner-icon"><i class="fa fa-clock-o"></i></div><div><h3>Late notice</h3><p>The employer was informed on <strong data-ss-field="notice"></strong>; it was due by <strong data-ss-field="notice_deadline"></strong>. Accept only with a good reason (e.g. unconscious, admitted with no one to call).</p></div></div>
    <div class="ss-facts"><div class="ss-fact"><span>Document type (stated)</span><strong data-ss-field="doc_type"></strong></div><div class="ss-fact"><span>Employer informed</span><strong data-ss-field="notice"></strong></div></div>
    <div class="ss-section-title mt-0">Hospital document</div><div class="ss-form-file"></div>
    <div class="ss-section-title">Checks <span class="text-danger">*</span></div>
    <label class="ss-sign ss-sign-sm" for="emChk1"><input class="form-check-input" type="checkbox" name="checks[]" value="document" id="emChk1" required><span>The document is from <strong>casualty / emergency department</strong> or shows <strong>admission</strong> (not an outpatient visit note or a clinic receipt).</span></label>
    <label class="ss-sign ss-sign-sm" for="emChk2"><input class="form-check-input" type="checkbox" name="checks[]" value="notice" id="emChk2" required><span>The employer was <strong>informed in time</strong>, or the late notice has a good reason (below).</span></label>
    <label class="ss-sign ss-sign-sm" for="emChk3"><input class="form-check-input" type="checkbox" name="checks[]" value="unplanned" id="emChk3" required><span>It was <strong>not planned treatment</strong>: there was no time to request a sick sheet.</span></label>
    <div class="mt-2" id="emLateWrap" hidden><label class="form-label fw-semibold" for="emLateReason">Reason the late notice is accepted <span class="text-danger">*</span></label><textarea class="form-control" id="emLateReason" name="late_reason" rows="2" maxlength="500"></textarea></div>
    <div class="ss-section-title">Days shown on the document</div>
    <div class="row g-2"><div class="col-sm-6"><label class="form-label small fw-semibold" for="emAccFrom">First day</label><input class="form-control" type="date" id="emAccFrom" name="accepted_from" max="<?= e(date('Y-m-d')) ?>" required></div><div class="col-sm-6"><label class="form-label small fw-semibold" for="emAccTo">Last day</label><input class="form-control" type="date" id="emAccTo" name="accepted_to" max="<?= e(date('Y-m-d')) ?>" required></div></div>
    <p class="small text-muted mt-2 mb-2">Check the dates against the document (admission and discharge, or the days on the certificate) and correct them if they differ. These days become <strong>Sick leave</strong> in Attendance; days already on another leave are not added twice.</p>
    <label class="form-label fw-semibold" for="emAccComment">Comment <span class="text-muted fw-normal">(optional)</span></label><textarea class="form-control" id="emAccComment" name="comment" rows="2" maxlength="500"></textarea>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success"><i class="fa fa-check me-1"></i>Accept as Sick leave</button></div>
</form></div></div></div>

<div class="modal fade" id="emRejectModal" tabindex="-1" aria-labelledby="emRejectTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="not_accept"><input type="hidden" name="emergency_id" value="">
<div class="modal-header"><h2 class="modal-title fs-5" id="emRejectTitle"><i class="fa fa-times-circle me-2 text-danger"></i>Not accepted · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
    <div class="ss-section-title mt-0">Hospital document</div><div class="ss-form-file"></div>
    <div class="mt-3 mb-2"><div class="form-check"><input class="form-check-input" type="radio" name="mode" id="emModeResend" value="resend" checked><label class="form-check-label" for="emModeResend"><strong>Ask for the correct document</strong>: the file is wrong, unreadable or incomplete. The employee gets <?= EM_DOC_DAYS ?> more days to upload it.</label></div>
    <div class="form-check mt-1"><input class="form-check-input" type="radio" name="mode" id="emModeSick" value="sicksheet"><label class="form-check-label" for="emModeSick"><strong>Not an emergency: should have used a sick sheet</strong>: planned treatment (outpatient visit, clinic, review). The days count as absent and it stays on the employee's record.</label></div>
    <div class="form-check mt-1"><input class="form-check-input" type="radio" name="mode" id="emModeReject" value="reject"><label class="form-check-label" for="emModeReject"><strong>Close as not accepted</strong>: there is no valid proof of treatment. The days count as absent.</label></div></div>
    <label class="form-label fw-semibold" for="emRejReason">Reason <span class="text-danger">*</span></label><textarea class="form-control" id="emRejReason" name="comment" rows="2" maxlength="500" required placeholder="e.g. not a hospital document; dates not shown; not stamped"></textarea>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger"><i class="fa fa-times me-1"></i>Send decision</button></div>
</form></div></div></div>

<div class="modal fade" id="emOwnModal" tabindex="-1" aria-labelledby="emOwnTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered bulk-modal-dialog"><div class="modal-content">
<div class="modal-header"><h2 class="modal-title fs-5" id="emOwnTitle"><i class="fa fa-exclamation-triangle me-2 text-warning"></i>This is your own report · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><div class="ss-banner ss-banner-warn mb-0"><div class="ss-banner-icon"><i class="fa fa-user"></i></div><div><h3>You cannot check your own hospital document</h3><p>Another Human Resource Officer must accept it or not. If you are the only HRO, the office appoints an acting officer and gives him/her the HRO role in PRIMIS.</p></div></div></div>
<div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">OK, understood</button></div>
</div></div></div>
<?php endif; ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
