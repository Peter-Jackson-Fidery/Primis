<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/sicksheet_mail.php';   // includes sicksheet.php
require_login();

/* Staff Permissions > Sicksheet > My Sick Sheets: request, track, print, upload the completed form, cancel. */
$canRequest = user_can('request_sick_sheet');
$canView = user_can('view_own_sick_sheets');
$canUpload = user_can('upload_sick_sheet_form');
$canCancel = user_can('cancel_sick_sheet_request');
if (!$canRequest && !$canView && !$canUpload && !$canCancel) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$userId = (int)(current_user_id() ?? 0);
$me = ss_employee_of_user($pdo, $userId);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $act = (string)($_POST['action'] ?? '');
    $stored = null;
    try {
        if (!$me) throw new RuntimeException('Your account is not linked to an employee record. Contact the system administrator.');
        if ($act === 'request') {
            if (!$canRequest) throw new RuntimeException('You do not have permission to request a sick sheet.');
            $title = (string)($_POST['patient_title'] ?? ''); $facility = mb_strtoupper(trim((string)($_POST['facility_name'] ?? '')));
            $typeId = (int)($_POST['facility_type_id'] ?? 0); $type = (string)(ss_facility_types($pdo)[$typeId] ?? '');
            $note = trim((string)($_POST['request_note'] ?? ''));
            if (!in_array($title, SS_TITLES, true)) throw new RuntimeException('Choose your title (Mr., Mrs. or Miss.).');
            if ($facility === '' || mb_strlen($facility) > 120) throw new RuntimeException('Enter the name of the health facility you will attend (at most 120 characters).');
            if ($type === '') throw new RuntimeException('Choose the type of the health facility.');
            if (mb_strlen($note) > 500) throw new RuntimeException('The note can have at most 500 characters.');
            $pdo->beginTransaction();
            $pdo->prepare('SELECT id FROM employees WHERE id=? FOR UPDATE')->execute([(int)$me['id']]);   // one request at a time per employee
            if ($b = ss_blocking_sheet($pdo, (int)$me['id'])) throw new RuntimeException('You cannot request another sick sheet yet. ' . $b['reason']);
            $no = ss_next_no($pdo);
            $pdo->prepare('INSERT INTO sp_sicksheets (sheet_no, employee_id, requested_by, department_id, title_id, patient_title, facility_name, facility_type_id, request_note, status_id) VALUES (?,?,?,?,?,?,?,?,?,?)')
                ->execute([$no, (int)$me['id'], $userId, $me['department_id'] ?: null, $me['title_id'] ?: null, $title, $facility, $typeId, $note !== '' ? $note : null, SS_ST_PENDING]);
            $id = (int)$pdo->lastInsertId();
            ss_history($pdo, $id, $userId, 'Requested', 'To attend treatment at ' . $facility . ' ' . $type . '.' . ($note !== '' ? "\n" . $note : ''));
            $pdo->commit();
            write_audit_log('sicksheet.requested', "Requested sick sheet $no to attend treatment at $facility $type");
            ss_notify($pdo, $id, 'requested');
            flash('success', "Sick sheet $no was sent to the Human Resource Officer for authorisation.");
            redirect('sicksheet-my.php');
        }
        $id = (int)($_POST['sicksheet_id'] ?? 0);
        $pdo->beginTransaction();
        $q = $pdo->prepare('SELECT * FROM sp_sicksheets WHERE id=? AND employee_id=? FOR UPDATE'); $q->execute([$id, (int)$me['id']]); $s = $q->fetch(PDO::FETCH_ASSOC);
        if (!$s) throw new RuntimeException('Sick sheet not found.');
        if ($act === 'cancel') {
            if (!$canCancel) throw new RuntimeException('You do not have permission to cancel a sick sheet request.');
            if ((int)$s['status_id'] !== SS_ST_PENDING) throw new RuntimeException('Only a request that is still waiting for authorisation can be cancelled.');
            $reason = trim((string)($_POST['comment'] ?? ''));
            $pdo->prepare('UPDATE sp_sicksheets SET status_id=? WHERE id=?')->execute([SS_ST_CANCELLED, $id]);
            ss_history($pdo, $id, $userId, 'Cancelled', $reason);
            if ($s['replaces_id']) ss_history($pdo, (int)$s['replaces_id'], $userId, 'Change of facility cancelled', 'Request ' . $s['sheet_no'] . ' was cancelled: this sick sheet stays valid.');
            $pdo->commit();
            write_audit_log('sicksheet.cancelled', 'Cancelled sick sheet request ' . $s['sheet_no']);
            ss_notify($pdo, $id, 'cancelled', ['comment' => $reason]);
            flash('success', 'Sick sheet request ' . $s['sheet_no'] . ' was cancelled.');
            redirect('sicksheet-my.php');
        }
        if ($act === 'change_facility') {
            // change of facility: an authorised, still valid sheet without a returned form gets a new request to another facility
            if (!$canRequest) throw new RuntimeException('You do not have permission to request a sick sheet.');
            if ((int)$s['status_id'] !== SS_ST_AUTHORIZED) throw new RuntimeException('The health facility can be changed only on an authorised sick sheet whose completed form has not been uploaded.');
            if (strtotime((string)$s['valid_until']) < time()) throw new RuntimeException('Sick sheet ' . $s['sheet_no'] . ' has expired. Request a new sick sheet instead.');
            $p = $pdo->prepare('SELECT sheet_no FROM sp_sicksheets WHERE replaces_id=? AND status_id=? LIMIT 1'); $p->execute([$id, SS_ST_PENDING]);
            if ($pending = $p->fetchColumn()) throw new RuntimeException('A change of facility (' . $pending . ') is already waiting for the Human Resource Officer.');
            $facility = mb_strtoupper(trim((string)($_POST['facility_name'] ?? '')));
            $typeId = (int)($_POST['facility_type_id'] ?? 0); $types = ss_facility_types($pdo); $type = (string)($types[$typeId] ?? '');
            $reason = trim((string)($_POST['comment'] ?? ''));
            if ($facility === '' || mb_strlen($facility) > 120) throw new RuntimeException('Enter the name of the new health facility (at most 120 characters).');
            if ($type === '') throw new RuntimeException('Choose the type of the new health facility.');
            if ($facility === mb_strtoupper((string)$s['facility_name']) && $typeId === (int)$s['facility_type_id']) throw new RuntimeException('The new health facility is the same as the current one.');
            // a visit already made is an official record: its form is returned, then a new sick sheet is requested (second opinion, referral)
            $seenThere = (string)($_POST['already_seen'] ?? '');
            if ($seenThere === 'yes') throw new RuntimeException('You were already seen at ' . $s['facility_name'] . ', so its form must be returned first. Upload the completed form of ' . $s['sheet_no'] . '; once the Human Resource Officer records it, request a new sick sheet for the other facility.');
            if ($seenThere !== 'no') throw new RuntimeException('Say whether you have already been seen at ' . $s['facility_name'] . ' with this sick sheet.');
            if (($_POST['declare'] ?? '') !== '1') throw new RuntimeException('Tick the declaration that you have not been treated at ' . $s['facility_name'] . ' with this sick sheet.');
            if ($reason === '') throw new RuntimeException('Give the reason for changing the health facility.');
            if (mb_strlen($reason) > 500) throw new RuntimeException('The reason can have at most 500 characters.');
            $no = ss_next_no($pdo);
            $oldPlace = $s['facility_name'] . ' ' . ($types[(int)$s['facility_type_id']] ?? '');
            $pdo->prepare('INSERT INTO sp_sicksheets (sheet_no, employee_id, requested_by, department_id, title_id, patient_title, facility_name, facility_type_id, request_note, replaces_id, status_id) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$no, (int)$me['id'], $userId, $me['department_id'] ?: null, $me['title_id'] ?: null, $s['patient_title'], $facility, $typeId, $reason, $id, SS_ST_PENDING]);
            $newId = (int)$pdo->lastInsertId();
            ss_history($pdo, $newId, $userId, 'Requested (change of facility)', 'Replaces ' . $s['sheet_no'] . ': ' . $oldPlace . ' -> ' . $facility . ' ' . $type . '. The employee declared they have not been treated at ' . $oldPlace . ' with ' . $s['sheet_no'] . ".\nReason: " . $reason);
            ss_history($pdo, $id, $userId, 'Change of facility requested', 'New request ' . $no . ' to ' . $facility . ' ' . $type . '. This sick sheet stays valid until the HRO authorises the new one.' . "\nReason: " . $reason);
            $pdo->commit();
            write_audit_log('sicksheet.change_requested', "Requested change of facility for sick sheet {$s['sheet_no']}: $oldPlace -> $facility $type (new request $no)");
            ss_notify($pdo, $newId, 'change_requested');
            flash('success', "Change of facility $no was sent to the Human Resource Officer. Sick sheet {$s['sheet_no']} stays valid until the new one is authorised.");
            redirect('sicksheet-my.php');
        }
        if ($act === 'upload') {
            if (!$canUpload) throw new RuntimeException('You do not have permission to upload the sick sheet form.');
            $sid = (int)$s['status_id'];
            $p = $pdo->prepare('SELECT sheet_no FROM sp_sicksheets WHERE replaces_id=? AND status_id=? LIMIT 1'); $p->execute([$id, SS_ST_PENDING]);
            if ($pending = $p->fetchColumn()) throw new RuntimeException('A change of facility (' . $pending . ') is waiting for the Human Resource Officer. Cancel it first if you attended ' . $s['facility_name'] . '.');
            // never swap the form while the HRO is checking it: it can be uploaded again only after "Form not accepted" (back to Authorized)
            if ($sid === SS_ST_RETURNED) throw new RuntimeException('Your form is with the Human Resource Officer and cannot be changed now. If it is wrong, ask the HRO to mark it Form not accepted, then upload the correct one.');
            if ($sid !== SS_ST_AUTHORIZED) throw new RuntimeException('The completed form can be uploaded only for an authorised sick sheet.');
            if (strtotime((string)$s['valid_until']) < time()) throw new RuntimeException('This sick sheet expired on ' . date('d M Y', strtotime((string)$s['valid_until'])) . '. Request a new one.');
            // the date the employee was seen at the facility, as on the form; the HRO checks it against the form when recording the medical outcome
            // never before the day of the request; not bound to the signing day, because the HRO may sign late
            $seen = (string)($_POST['seen_date'] ?? ''); $reqDay = date('Y-m-d', strtotime((string)$s['created_at']));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $seen) || !checkdate((int)substr($seen, 5, 2), (int)substr($seen, 8, 2), (int)substr($seen, 0, 4))) throw new RuntimeException('Enter the date you were seen at the health facility, as written on the form.');
            if ($seen < $reqDay || $seen > date('Y-m-d')) throw new RuntimeException('The date you were seen at the health facility must be between the day you requested the sick sheet (' . date('d M Y', strtotime($reqDay)) . ') and today.');
            // the days the employee says he/she was away: only days the HRO could excuse; the HRO still decides each one
            $claimed = array_values(array_unique(array_filter(array_map('strval', (array)($_POST['claim_days'] ?? [])), fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d))));
            sort($claimed);
            if (array_diff($claimed, ss_excusable_days($pdo, $s, $seen))) throw new RuntimeException('You can tick only the ' . SS_WAIT_MAX_DAYS . ' working days just before the visit, and not a day you punched in.');
            $explain = trim((string)($_POST['wait_explanation'] ?? ''));
            if ($claimed && $explain === '') throw new RuntimeException('Give the reason you were away on the days you ticked.');
            if (mb_strlen($explain) > 500) throw new RuntimeException('The reason can have at most 500 characters.');
            [$stored, $mime, $size, $orig] = ss_store_upload($_FILES['form_file'] ?? null);
            $pdo->prepare('INSERT INTO sp_sicksheet_attachments (sicksheet_id, original_name, stored_name, mime_type, file_size, uploaded_by) VALUES (?,?,?,?,?,?)')->execute([$id, $orig, $stored, $mime, $size, $userId]);
            $pdo->prepare('UPDATE sp_sicksheets SET status_id=?, form_returned_at=NOW(), seen_date=?, wait_explanation=?, wait_claimed=? WHERE id=?')->execute([SS_ST_RETURNED, $seen, $claimed ? $explain : null, $claimed ? implode(',', $claimed) : null, $id]);
            ss_history($pdo, $id, $userId, 'Form returned', 'Uploaded ' . $orig . '. Seen at the health facility on ' . date('d M Y', strtotime($seen)) . ' (stated by the employee).' . ($claimed ? "\nSays did not come to work on: " . implode(', ', array_map(fn($d) => date('d M Y', strtotime($d)), $claimed)) . '. Reason: ' . $explain : ''));
            $pdo->commit(); $stored = null;
            write_audit_log('sicksheet.form_uploaded', 'Uploaded the completed form of sick sheet ' . $s['sheet_no']);
            ss_notify($pdo, $id, 'form_returned');
            flash('success', 'The completed form of sick sheet ' . $s['sheet_no'] . ' was sent to the Human Resource Officer to record the medical outcome.');
            redirect('sicksheet-my.php');
        }
        if ($act === 'followup_proof') {   // after a follow-up visit: its own proof, one per visit
            if (!$canUpload) throw new RuntimeException('You do not have permission to upload.');
            $q = $pdo->prepare('SELECT * FROM sp_sicksheet_followups WHERE id=? AND sicksheet_id=? FOR UPDATE'); $q->execute([(int)($_POST['followup_id'] ?? 0), $id]); $f = $q->fetch(PDO::FETCH_ASSOC);
            if (!$f) throw new RuntimeException('Follow-up visit not found.');
            if ($f['status'] === 'Accepted') throw new RuntimeException('The proof of this visit was already accepted.');
            // never swap the file while the HRO is checking it: he/she could accept a document never seen. It can be uploaded again only after "Not accepted"
            if ($f['status'] === 'Proof submitted') throw new RuntimeException('Your proof is with the Human Resource Officer and cannot be changed now. If it is wrong, ask the HRO to mark it Not accepted, then upload the correct one.');
            // the day actually attended can differ from the planned day; only that day can become Sick leave
            $attended = (string)($_POST['attended_date'] ?? '');
            if (($err = ss_followup_date_error($pdo, $s, (int)$f['id'], $attended)) !== '') throw new RuntimeException($err);
            try { [$stored, $mime, $size, $orig] = ss_store_upload($_FILES['proof_file'] ?? null); }
            catch (RuntimeException $e) { throw new RuntimeException(str_replace(['completed sick sheet form', 'the completed form'], ['proof of the visit', 'the proof'], $e->getMessage())); }
            $pdo->prepare("UPDATE sp_sicksheet_followups SET status='Proof submitted', attended_date=?, attempts=attempts+1, original_name=?, stored_name=?, mime_type=?, file_size=?, uploaded_by=?, uploaded_at=NOW(), decided_by=NULL, decided_at=NULL, decision_note=NULL WHERE id=?")->execute([$attended, $orig, $stored, $mime, $size, $userId, (int)$f['id']]);
            $dayTxt = date('d M Y', strtotime($attended));
            ss_history($pdo, $id, $userId, 'Follow-up proof submitted', 'Planned ' . date('d M Y', strtotime((string)$f['visit_date'])) . ', attended ' . $dayTxt . ' (stated by the employee): uploaded ' . $orig . '.');
            $pdo->commit(); $stored = null;
            write_audit_log('sicksheet.followup_proof', 'Uploaded the proof of the follow-up visit of ' . $dayTxt . ' on sick sheet ' . $s['sheet_no']);
            $f['attempts'] = (int)$f['attempts'] + 1; $f['attended_date'] = $attended;
            ss_notify($pdo, $id, 'followup_submitted', ['followup' => $f]);
            flash('success', 'The proof of your follow-up visit of ' . $dayTxt . ' was sent to the Human Resource Officer.');
            redirect('sicksheet-my.php');
        }
        throw new RuntimeException('Unsupported action.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($stored && is_file(ss_storage_dir() . '/' . $stored)) @unlink(ss_storage_dir() . '/' . $stored);
        $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'The action could not be completed. Please try again.';
        if (!($e instanceof RuntimeException)) error_log('PRIMIS sicksheet-my: ' . $e->getMessage());
    }
}

$rows = $me ? ss_rows($pdo, 's.employee_id=?', [(int)$me['id']]) : [];
foreach ($rows as &$fr) if ((int)$fr['status_id'] === SS_ST_AUTHORIZED) $fr['wait_days'] = ss_wait_candidates($pdo, $fr);   // the days the employee can say he/she was away
unset($fr);
$blocking = $me ? ss_blocking_sheet($pdo, (int)$me['id']) : null;
if ($me) $pdo->prepare('UPDATE sp_sicksheets SET employee_seen=1 WHERE employee_id=? AND employee_seen=0')->execute([(int)$me['id']]);   // the bell is cleared once seen
$c = ss_counts($rows);
$latest = $rows[0] ?? null;
$today = date('Y-m-d');

$title = 'Sicksheet — My Sick Sheets';
require_once __DIR__ . '/../includes/header.php';
echo ss_assets();
$th = '<th>S/No.</th><th>Sheet No.</th><th>Health facility</th><th>Requested</th><th>Authorized</th><th>Status</th><th>Valid until</th><th>Excuse duty</th><th class="text-center">Action</th>';
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame">
    <div class="section-heading settings-section-heading settings-frame-heading" style="justify-content:flex-end">
        <?php if ($canRequest && $me): ?>
            <?php if ($blocking): ?><button type="button" class="btn btn-primary ss-btn-blocked" data-bs-toggle="modal" data-bs-target="#ssBlockedModal" title="A new sick sheet cannot be requested yet: click to see why"><i class="fa fa-lock me-1"></i>Request Sick Sheet</button>
            <?php else: ?><button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#ssRequestModal"><i class="fa fa-user-md me-1"></i>Request Sick Sheet</button><?php endif; ?>
        <?php endif; ?>
    </div>
    <?php foreach (flashes() as $flash): ?><div class="alert alert-<?= e((string)$flash['type']) ?> alert-dismissible fade show" role="alert"><?= e((string)$flash['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endforeach; ?>
    <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endforeach; ?>
    <?php if (!$me): ?><div class="alert alert-warning">Your account is not linked to an employee record, so you cannot request a sick sheet. Contact the system administrator.</div><?php endif; ?>

    <?php foreach ($rows as $fr) foreach ($fr['followups'] as $v) if (in_array($v['ed_type'], ['excuse', 'light'], true) && (string)$v['ed_end'] >= $today): $vl = $v['ed_type'] === 'light'; ?>
        <div class="ss-banner ss-banner-ed"><div class="ss-banner-icon"><i class="fa <?= $vl ? 'fa-briefcase' : 'fa-bed' ?>"></i></div><div><h3>You are on <?= $vl ? 'light duty' : 'excuse duty' ?><?= (string)$v['ed_start'] > $today ? ' from ' . e(date('d M Y', strtotime((string)$v['ed_start']))) : '' ?> <small class="fw-normal">(follow-up visit)</small></h3>
            <p><?= e(ss_followup_outcome($v)) ?>. <?= $vl ? "Come to work and punch in and out as usual, but only do work that respects the Medical Officer's restriction: <strong>" . e((string)$v['ed_restriction']) . '</strong>. Full duty from' : 'You resume duty on' ?> <strong><?= e(date('d M Y', strtotime($v['ed_end'] . ' +1 day'))) ?></strong>.</p></div></div>
    <?php endif; ?>
    <?php if ($latest):
        $st = $latest['effective_status'];
        if ($latest['ed_type'] === 'excuse' && $latest['ed_start'] <= $today && $latest['ed_end'] >= $today): ?>
        <div class="ss-banner ss-banner-ed"><div class="ss-banner-icon"><i class="fa fa-bed"></i></div><div><h3>You are on excuse duty</h3><p><?= e(ss_ed_text($latest)) ?>. You resume duty on <strong><?= e(date('d M Y', strtotime($latest['ed_end'] . ' +1 day'))) ?></strong>.</p></div></div>
    <?php elseif ($latest['ed_type'] === 'light' && $latest['ed_end'] >= $today): ?>
        <div class="ss-banner ss-banner-ed"><div class="ss-banner-icon"><i class="fa fa-briefcase"></i></div><div><h3>You are on light duty<?= $latest['ed_start'] > $today ? ' from ' . e(date('d M Y', strtotime((string)$latest['ed_start']))) : '' ?></h3>
            <p>Come to work and punch in and out as usual, but only do work that respects the Medical Officer's restriction: <strong><?= e((string)$latest['ed_restriction'] ?: 'see your form') ?></strong>. <?= e(ss_ed_text($latest)) ?>; full duty from <strong><?= e(date('d M Y', strtotime($latest['ed_end'] . ' +1 day'))) ?></strong>.
            <?= $latest['head_ack_at'] ? 'Your head of section has confirmed it.' : 'Your head of section has been informed.' ?></p></div></div>
    <?php elseif ($st === 'Pending Authorization'): ?>
        <?php if ($latest['replaces_no']): ?>
        <div class="ss-banner ss-banner-info"><div class="ss-banner-icon"><i class="fa fa-exchange"></i></div><div><h3>Change of facility <?= e($latest['sheet_no']) ?> is waiting for authorisation</h3><p>From <?= e((string)$latest['replaces_facility']) ?> to <strong><?= e($latest['facility_name'] . ' ' . $latest['facility_type']) ?></strong>. Your sick sheet <?= e($latest['replaces_no']) ?> stays valid until the Human Resource Officer authorises the change; it is then replaced. You will be notified on the bell.</p></div></div>
        <?php else: ?>
        <div class="ss-banner ss-banner-info"><div class="ss-banner-icon"><i class="fa fa-hourglass-half"></i></div><div><h3>Sick sheet <?= e($latest['sheet_no']) ?> is waiting for authorisation</h3><p>The Human Resource Officer will authorise it. You will be notified on the bell. Only the day you are seen at the health facility becomes Sick leave. Any day you were away before that counts as absent: talk to the Human Resource Officer, who may record up to <?= SS_WAIT_MAX_DAYS ?> working days as Excused sick days if your explanation is accepted. If you cannot wait, go to casualty and report it as Emergency Treatment.</p></div></div>
        <?php endif; ?>
    <?php elseif ($st === 'Authorized'): $left = max(0, (int)$latest['days_left']); $pct = min(100, max(0, $left / (SS_VALID_MONTHS * 30.4) * 100)); ?>
        <div class="ss-banner ss-banner-ok"><div class="ss-banner-icon"><i class="fa fa-check"></i></div><div class="flex-grow-1"><h3>Sick sheet <?= e($latest['sheet_no']) ?> is authorised</h3>
            <p>Print it, take it to <?= e($latest['facility_name'] . ' ' . $latest['facility_type']) ?>, and upload the form completed by the Medical Officer in Charge. Valid until <strong><?= e(date('d M Y', strtotime((string)$latest['valid_until']))) ?></strong> (<?= $left ?> day<?= $left === 1 ? '' : 's' ?> left).</p>
            <div class="ss-validity"><span style="width:<?= round($pct) ?>%"></span></div>
            <div class="d-flex flex-wrap gap-2 mt-2"><a class="btn btn-sm btn-success" href="sicksheet-print.php?id=<?= (int)$latest['id'] ?>" target="_blank" rel="noopener" data-no-loading><i class="fa fa-print me-1"></i>Print sick sheet form</a><?php if ($canUpload): ?><button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#ssUploadModal" data-json="<?= e(ss_json($latest)) ?>"><i class="fa fa-upload me-1"></i>Upload completed form</button><?php endif; ?><?php if ($canRequest && ss_can_change($latest)): ?><button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#ssChangeModal" data-json="<?= e(ss_json($latest)) ?>"><i class="fa fa-exchange me-1"></i>Change health facility</button><?php endif; ?></div></div></div>
    <?php elseif ($st === 'Form Returned'): ?>
        <div class="ss-banner ss-banner-info"><div class="ss-banner-icon"><i class="fa fa-inbox"></i></div><div><h3>Completed form of <?= e($latest['sheet_no']) ?> received</h3><p>The Human Resource Officer is recording the medical outcome granted. You will be notified on the bell.</p></div></div>
    <?php elseif ($st === 'Expired'): ?>
        <div class="ss-banner ss-banner-warn"><div class="ss-banner-icon"><i class="fa fa-clock-o"></i></div><div><h3>Sick sheet <?= e($latest['sheet_no']) ?> expired</h3><p>It was valid until <?= e(date('d M Y', strtotime((string)$latest['valid_until']))) ?> and no completed form was uploaded. Request a new sick sheet if you still need treatment.</p></div></div>
    <?php elseif ($st === 'Rejected'): $last = end($latest['history']); ?>
        <div class="ss-banner ss-banner-warn"><div class="ss-banner-icon"><i class="fa fa-times"></i></div><div><h3>Sick sheet <?= e($latest['sheet_no']) ?> was not authorised</h3><p><?= e($last && $last['comment'] !== '' ? 'Reason: ' . $last['comment'] : 'Contact the Human Resource Officer for details.') ?></p></div></div>
    <?php endif; endif; ?>

    <div class="task-request-summary alert mb-3 text-center" role="status">
        <div class="task-summary-title"><i class="fa fa-medkit me-2" aria-hidden="true"></i>My Sick Sheets<?= $me ? ' · ' . e(ss_full_name($me)) : '' ?></div>
        <div class="task-summary-grid ss-cards-row" style="--n:5">
            <div class="task-summary-item"><span class="task-summary-label">Sick sheets</span><strong><?= $c['total'] ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Waiting for authorisation</span><strong><?= $c['Pending Authorization'] ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Authorised (valid)</span><strong><?= $c['Authorized'] ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Completed</span><strong><?= $c['Completed'] ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Excuse duty days</span><strong><?= $c['ed_days'] ?></strong></div>
        </div>
    </div>

    <?php $visits = []; foreach ($rows as $r) foreach ($r['followups'] as $v) if ((string)$v['visit_date'] >= date('Y-m-d', strtotime('-90 days'))) $visits[] = $v + ['sheet_no' => $r['sheet_no'], 'seen_date' => $r['seen_date']];
    usort($visits, fn($a, $b) => strcmp((string)$a['visit_date'], (string)$b['visit_date']));
    if ($visits): ?>
    <section class="ss-panel" aria-labelledby="ssFuHeading">
    <div class="ss-panel-head"><h2 id="ssFuHeading"><i class="fa fa-repeat" aria-hidden="true"></i>My follow-up visits</h2>
    <p>After each visit, upload proof from the health facility. That day becomes Sick leave only when the Human Resource Officer accepts it; if you did not go, it counts as absent, or as a normal day if you came to work.</p></div>
    <div class="table-responsive"><table class="table align-middle table-sm mb-0">
        <thead><tr><th>Sheet No.</th><th>Planned day</th><th>Day attended</th><th>Status</th><th class="text-center">Action</th></tr></thead>
        <tbody><?php foreach ($visits as $v): $vs = ss_followup_status($v); ?>
        <tr><td><span class="ss-no"><?= e($v['sheet_no']) ?></span></td><td><?= e(date('d M Y', strtotime((string)$v['visit_date']))) ?></td><td><?= $v['attended_date'] ? e(date('d M Y', strtotime((string)$v['attended_date']))) : '—' ?></td>
            <td><?= e($vs) ?><?php if ($vs === 'Not accepted' && $v['decision_note']): ?><div class="ss-sub text-danger"><?= e((string)$v['decision_note']) ?></div><?php endif; ?></td>
            <td class="text-center"><?php if ($vs === 'Proof submitted'): ?><span class="ss-sub">With the HRO</span><?php elseif ($canUpload && $vs !== 'Accepted'): ?><button type="button" class="btn btn-sm btn-outline-success" data-bs-toggle="modal" data-bs-target="#ssFuProofModal" data-json="<?= e(json_encode(['id' => (int)$v['sicksheet_id'], 'fid' => (int)$v['id'], 'no' => $v['sheet_no'], 'name' => '', 'day' => date('d M Y', strtotime((string)$v['visit_date'])), 'attended_default' => (string)($v['attended_date'] ?: ((string)$v['visit_date'] <= date('Y-m-d') ? $v['visit_date'] : '')), 'attended_min' => date('Y-m-d', strtotime($v['seen_date'] . ' +1 day'))])) ?>"><i class="fa fa-upload me-1"></i><?= $v['stored_name'] ? 'Upload again' : 'Upload proof' ?></button><?php else: ?>—<?php endif; ?></td></tr>
        <?php endforeach; ?></tbody>
        <tfoot><tr><th>Sheet No.</th><th>Planned day</th><th>Day attended</th><th>Status</th><th class="text-center">Action</th></tr></tfoot>
    </table></div>
    </section>
    <?php endif; ?>

    <h2 class="ss-table-title"><i class="fa fa-medkit" aria-hidden="true"></i>My sick sheets</h2>
    <div class="row g-2 mb-3"><div class="col-md-8"><input class="form-control" id="ssSearch" placeholder="Search"></div><div class="col-md-4"><select class="form-select" id="ssStatus" aria-label="Filter by status"><option value="">All statuses</option><?php foreach (['Pending Authorization', 'Authorized', 'Expired', 'Form Returned', 'Completed', 'Rejected', 'Cancelled', 'Replaced'] as $s): ?><option><?= e($s) ?></option><?php endforeach; ?></select></div></div>
    <div class="table-responsive user-table-responsive">
        <table data-export="My sick sheets" class="table align-middle table-hover" id="ssTable">
            <thead><tr><?= $th ?></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $st = $r['effective_status']; $items = [];
                if (in_array((int)$r['status_id'], [SS_ST_AUTHORIZED, SS_ST_RETURNED, SS_ST_COMPLETED], true)) $items[] = ['Print sick sheet form', 'fa-print', 'href="sicksheet-print.php?id=' . (int)$r['id'] . '" target="_blank" rel="noopener" data-no-loading'];
                if ($canUpload && $st === 'Authorized' && !$r['change_pending_no']) $items[] = ['Upload completed form', 'fa-upload', 'data-bs-toggle="modal" data-bs-target="#ssUploadModal"'];
                if ($canRequest && ss_can_change($r)) $items[] = ['Change health facility', 'fa-exchange', 'data-bs-toggle="modal" data-bs-target="#ssChangeModal"'];
                if ($canCancel && $st === 'Pending Authorization') $items[] = [$r['replaces_no'] ? 'Cancel change of facility' : 'Cancel request', 'fa-ban', 'data-bs-toggle="modal" data-bs-target="#ssCancelModal"']; ?>
                <tr class="ss-row" data-status="<?= e($st) ?>" data-search="<?= e(ss_search_text($r)) ?>">
                    <td class="ss-serial"></td>
                    <td><span class="ss-no"><?= e($r['sheet_no']) ?></span></td>
                    <td><div class="fw-semibold"><?= e($r['facility_name']) ?></div><div class="ss-sub"><?= e($r['facility_type']) ?></div><?= ss_change_note($r) ?></td>
                    <td data-sort-value="<?= e((string)$r['created_at']) ?>"><?= e(date('d M Y', strtotime((string)$r['created_at']))) ?></td>
                    <td data-sort-value="<?= e((string)$r['authorized_at']) ?>"><?= $r['authorized_at'] ? e(date('d M Y', strtotime((string)$r['authorized_at']))) : '—' ?></td>
                    <td><span class="ss-pill <?= ss_pill_class($st) ?>"><?= e($st) ?></span></td>
                    <td data-sort-value="<?= e((string)$r['valid_until']) ?>"><?= $r['valid_until'] ? e(date('d M Y', strtotime((string)$r['valid_until']))) : '—' ?><?php if ($st === 'Authorized'): ?><div class="ss-days-left<?= (int)$r['days_left'] <= 14 ? ' is-low' : '' ?>"><?= (int)$r['days_left'] ?> day(s) left</div><?php endif; ?></td>
                    <td class="small"><?= e(ss_ed_text_all($r)) ?></td>
                    <td class="text-center"><?= ss_action_menu($r, $items) ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="ss-no-data" <?= $rows ? 'hidden' : '' ?>><td colspan="9" class="primis-empty-state text-center py-5">You have not requested a sick sheet yet.</td></tr>
            </tbody>
            <tfoot><tr><?= $th ?></tr></tfoot>
        </table>
    </div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><small class="text-muted" id="ssInfo"></small><div class="btn-group" id="ssPages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="ssSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div></div>

<?= ss_view_modal() ?>

<?php if ($canRequest && $me && !$blocking): ?>
<div class="modal fade" id="ssRequestModal" tabindex="-1" aria-labelledby="ssRequestTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post" autocomplete="off">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="request">
<div class="modal-header"><h2 class="modal-title fs-5" id="ssRequestTitle"><i class="fa fa-user-md me-2 text-primary"></i>Request Sick Sheet</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><div class="ss-official">
    <div class="ss-official-head"><div class="ss-appendix">APPENDIX K/III</div><div class="ss-small">(Made under Standing Order K.11)</div><div class="mt-2 fw-bold">THE UNITED REPUBLIC OF TANZANIA</div><div class="fw-bold">STANDING ORDERS OF THE PUBLIC SERVICE</div><div class="ss-form-name">SICK SHEET FORM</div><div class="ss-small">(To be filled in by patient’s Office/Division and filed when completed)</div></div>
    <div class="row g-3">
        <div class="col-md-3"><label class="form-label fw-semibold" for="ssTitle">Title <span class="text-danger">*</span></label><select class="form-select" id="ssTitle" name="patient_title" required><option value="">Choose…</option><?php foreach (SS_TITLES as $t): ?><option><?= e($t) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-5"><label class="form-label fw-semibold">Name</label><input class="form-control" value="<?= e(ss_full_name($me)) ?>" readonly></div>
        <div class="col-md-4"><label class="form-label fw-semibold">Designation</label><input class="form-control" value="<?= e((string)($me['title_abbr'] ?: $me['title_name'] ?: '-')) ?>" readonly title="<?= e((string)$me['title_name']) ?>"></div>
        <div class="col-md-7"><label class="form-label fw-semibold" for="ssFacility">Health facility you will attend <span class="text-danger">*</span></label><input class="form-control text-uppercase" id="ssFacility" name="facility_name" maxlength="120" placeholder="e.g. TUMBI" required></div>
        <div class="col-md-5"><label class="form-label fw-semibold" for="ssType">Facility type <span class="text-danger">*</span></label><select class="form-select" id="ssType" name="facility_type_id" required><option value="">Choose…</option><?php foreach (ss_facility_types($pdo) as $fid => $fname): ?><option value="<?= (int)$fid ?>"><?= e($fname) ?></option><?php endforeach; ?></select></div>
        <div class="col-12"><label class="form-label fw-semibold" for="ssNote">Note to the Human Resource Officer <span class="text-muted fw-normal">(optional)</span></label><textarea class="form-control" id="ssNote" name="request_note" rows="2" maxlength="500" placeholder="Anything the HRO should know"></textarea></div>
    </div>
    <div class="ss-section-title">Instructions</div>
    <ol class="ss-instructions" type="a"><li>The sick sheet is used in all departments by all Government employees.</li><li>Once authorised by the Human Resource Officer it is valid for <strong>three months</strong>.</li><li>Print it, take it to the health facility, and upload the form completed by the Medical Officer in Charge.</li><li>The outcome given by the Medical Officer is then recorded by the Human Resource Officer.</li></ol>
</div></div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success"><i class="fa fa-paper-plane me-1"></i>Send to Human Resource Officer</button></div>
</form></div></div></div>
<?php endif; ?>

<?php if ($canRequest && $me && $blocking):
    $bRow = null; foreach ($rows as $x) if ((int)$x['id'] === (int)$blocking['id']) { $bRow = $x; break; }
    $bSid = (int)$blocking['status_id'];
    $when = match ($bSid) {
        SS_ST_PENDING => 'once the Human Resource Officer has authorised or rejected it, or after you cancel it.',
        SS_ST_RETURNED => 'once the Human Resource Officer has recorded the medical outcome.',
        default => 'after ' . date('d M Y', strtotime((string)$blocking['valid_until'])) . ', when it stops being valid, or as soon as you upload its completed form and the medical outcome is recorded.',
    }; ?>
<div class="modal fade" id="ssBlockedModal" tabindex="-1" aria-labelledby="ssBlockedTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content">
<div class="modal-header"><h2 class="modal-title fs-5" id="ssBlockedTitle"><i class="fa fa-lock me-2 text-warning"></i>You cannot request a new sick sheet yet</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
    <div class="ss-banner ss-banner-warn mb-3"><div class="ss-banner-icon"><i class="fa fa-info"></i></div><div><h3>One sick sheet at a time</h3><p><?= e($blocking['reason']) ?></p></div></div>
    <?php if ($bRow): ?><div class="ss-facts"><div class="ss-fact"><span>Sick sheet</span><strong><?= e($bRow['sheet_no']) ?></strong></div><div class="ss-fact"><span>Status</span><strong><span class="ss-pill <?= ss_pill_class($bRow['effective_status']) ?>"><?= e($bRow['effective_status']) ?></span></strong></div><div class="ss-fact"><span>Health facility</span><strong><?= e($bRow['facility_name'] . ' ' . $bRow['facility_type']) ?></strong></div><div class="ss-fact"><span>Requested</span><strong><?= e(date('d M Y, H:i', strtotime((string)$bRow['created_at']))) ?></strong></div><?php if ($bRow['valid_until']): ?><div class="ss-fact"><span>Valid until</span><strong><?= e(date('d M Y', strtotime((string)$bRow['valid_until']))) ?></strong></div><?php endif; ?></div><?php endif; ?>
    <p class="mb-0"><strong>You can request a new sick sheet</strong> <?= e($when) ?></p>
</div>
<div class="modal-footer">
    <?php if ($bRow && $bSid === SS_ST_PENDING && $canCancel): ?><button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#ssCancelModal" data-json="<?= e(ss_json($bRow)) ?>"><i class="fa fa-ban me-1"></i>Cancel that request</button><?php endif; ?>
    <?php if ($bRow && $bSid === SS_ST_AUTHORIZED && $canRequest && ss_can_change($bRow)): ?><button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#ssChangeModal" data-json="<?= e(ss_json($bRow)) ?>"><i class="fa fa-exchange me-1"></i>Change health facility</button><?php endif; ?>
    <?php if ($bRow && $bSid === SS_ST_AUTHORIZED && $canUpload && !$bRow['change_pending_no']): ?><button type="button" class="btn btn-outline-success" data-bs-toggle="modal" data-bs-target="#ssUploadModal" data-json="<?= e(ss_json($bRow)) ?>"><i class="fa fa-upload me-1"></i>Upload its completed form</button><?php endif; ?>
    <?php if ($bRow): ?><button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#ssViewModal" data-json="<?= e(ss_json($bRow)) ?>"><i class="fa fa-eye me-1"></i>View <?= e($bRow['sheet_no']) ?></button><?php endif; ?>
    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Close</button>
</div>
</div></div></div>
<?php endif; ?>

<?php if ($canRequest && $me): ?>
<div class="modal fade" id="ssChangeModal" tabindex="-1" aria-labelledby="ssChangeTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post" autocomplete="off">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="change_facility"><input type="hidden" name="sicksheet_id" value="">
<div class="modal-header"><h2 class="modal-title fs-5" id="ssChangeTitle"><i class="fa fa-exchange me-2 text-primary"></i>Change health facility · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
    <div class="ss-facts"><div class="ss-fact"><span>Current health facility</span><strong data-ss-field="facility_full"></strong></div><div class="ss-fact"><span>Valid until</span><strong data-ss-field="valid_until"></strong></div></div>
    <div class="ss-banner ss-banner-info"><div class="ss-banner-icon"><i class="fa fa-info"></i></div><div><p>A new sick sheet to the facility below is sent to the Human Resource Officer. <strong>Your current sheet stays valid until the HRO authorises the new one</strong>; it is then marked <em>Replaced</em> and can no longer be used. If the HRO rejects the change, the current sheet stays valid.</p></div></div>
    <fieldset class="mb-3"><legend class="form-label fw-semibold fs-6 mb-1">Have you already been seen at <span data-ss-field="facility_full"></span> with this sick sheet? <span class="text-danger">*</span></legend>
        <div class="d-flex flex-wrap gap-3"><div class="form-check"><input class="form-check-input" type="radio" name="already_seen" id="ssSeenNo" value="no" required><label class="form-check-label" for="ssSeenNo">No, I have not been treated there</label></div>
        <div class="form-check"><input class="form-check-input" type="radio" name="already_seen" id="ssSeenYes" value="yes"><label class="form-check-label" for="ssSeenYes">Yes, I was seen there</label></div></div>
    </fieldset>
    <div class="ss-banner ss-banner-warn" id="ssSeenStop" hidden><div class="ss-banner-icon"><i class="fa fa-exclamation-triangle"></i></div><div><h3>Return this form first</h3><p>The form filled by the Medical Officer is an official record and must be returned, even if you do not agree with the treatment or you were referred. <strong>Upload the completed form of <span data-ss-field="no"></span></strong>; once the Human Resource Officer records it, request a new sick sheet for the other facility.</p></div></div>
    <div class="row g-3" id="ssChangeFields">
        <div class="col-md-7"><label class="form-label fw-semibold" for="ssChangeFacility">New health facility <span class="text-danger">*</span></label><input class="form-control text-uppercase" id="ssChangeFacility" name="facility_name" maxlength="120" required></div>
        <div class="col-md-5"><label class="form-label fw-semibold" for="ssChangeType">Facility type <span class="text-danger">*</span></label><select class="form-select" id="ssChangeType" name="facility_type_id" required><option value="">Choose…</option><?php foreach (ss_facility_types($pdo) as $fid => $fname): ?><option value="<?= (int)$fid ?>"><?= e($fname) ?></option><?php endforeach; ?></select></div>
        <div class="col-12"><label class="form-label fw-semibold" for="ssChangeReason">Reason for the change <span class="text-danger">*</span></label><textarea class="form-control" id="ssChangeReason" name="comment" rows="2" maxlength="500" required placeholder="e.g. the facility is closed, too far, or the doctor is not available"></textarea></div>
        <div class="col-12"><label class="ss-sign" for="ssChangeDeclare"><input class="form-check-input" type="checkbox" value="1" id="ssChangeDeclare" name="declare" required><span><strong>Declaration:</strong> I confirm that I have not been treated at <span data-ss-field="facility_full"></span> with sick sheet <span data-ss-field="no"></span>. A false declaration is a disciplinary matter.</span></label></div>
    </div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success" id="ssChangeSend"><i class="fa fa-paper-plane me-1"></i>Send change to Human Resource Officer</button></div>
</form></div></div></div>
<?php endif; ?>

<?php if ($canUpload): ?>
<div class="modal fade" id="ssFuProofModal" tabindex="-1" aria-labelledby="ssFuProofTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered bulk-modal-dialog"><div class="modal-content"><form method="post" enctype="multipart/form-data">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="followup_proof"><input type="hidden" name="sicksheet_id" value=""><input type="hidden" name="followup_id" value="">
<div class="modal-header"><h2 class="modal-title fs-5" id="ssFuProofTitle"><i class="fa fa-upload me-2 text-primary"></i>Follow-up proof · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><p class="small mb-2">Planned for <strong data-ss-field="day"></strong>. Upload proof from the health facility, for example the form stamped again or a hospital note.</p>
<label class="form-label fw-semibold" for="ssFuAttended">Date you actually went <span class="text-danger">*</span></label><input class="form-control mb-1" type="date" id="ssFuAttended" name="attended_date" max="<?= e(date('Y-m-d')) ?>" required><div class="form-text mb-3">Change it if you went on another day. It must match the proof: only this day can become Sick leave.</div>
<label class="form-label fw-semibold" for="ssFuProofFile">Proof of the visit <span class="text-danger">*</span></label><input class="form-control" type="file" id="ssFuProofFile" name="proof_file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required><div class="form-text">PDF, JPG or PNG, up to 5 MB.</div></div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success"><i class="fa fa-upload me-1"></i>Upload and send to HRO</button></div>
</form></div></div></div>

<div class="modal fade" id="ssUploadModal" tabindex="-1" aria-labelledby="ssUploadTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post" enctype="multipart/form-data">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="upload"><input type="hidden" name="sicksheet_id" value="">
<div class="modal-header"><h2 class="modal-title fs-5" id="ssUploadTitle"><i class="fa fa-upload me-2 text-primary"></i>Upload completed form · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><p class="small text-muted mb-2">Upload the sick sheet form completed and signed by the Medical Officer in Charge of <strong data-ss-field="facility_full"></strong>. It goes to the Human Resource Officer, who records the medical outcome granted.</p>
<label class="form-label fw-semibold" for="ssFormFile">Completed form <span class="text-danger">*</span></label><input class="form-control" type="file" id="ssFormFile" name="form_file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required><div class="form-text">PDF, JPG or PNG, up to 5 MB. A clear scan or photo of every page.</div>
<label class="form-label fw-semibold mt-3" for="ssSeenDate">Date you were seen at the health facility <span class="text-danger">*</span></label><input class="form-control" type="date" id="ssSeenDate" name="seen_date" max="<?= e(date('Y-m-d')) ?>" required><div class="form-text">As written on the form by the Medical Officer. The Human Resource Officer checks it against the form; it is the day recorded as Sick leave in Attendance.</div>
<div id="ssClaimWrap" class="mt-3" hidden>
    <div class="form-label fw-semibold">Were you away from work before you were seen at the health facility, including before you requested this sick sheet? <span class="text-muted fw-normal">(optional)</span></div>
    <div class="form-text mt-0 mb-2">Tick the days you were away. The form proves only the day you were seen, so these days count as absent unless the Human Resource Officer accepts your reason and records them as Excused sick days.</div>
    <div id="ssClaimList"></div>
    <div id="ssClaimReason" class="mt-2" hidden><label class="form-label fw-semibold" for="ssWaitExplain">Why were you away? <span class="text-danger">*</span></label><textarea class="form-control" id="ssWaitExplain" name="wait_explanation" rows="2" maxlength="500" placeholder="e.g. sick at home, no transport, the facility was closed"></textarea></div>
</div></div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success"><i class="fa fa-upload me-1"></i>Upload and send to HRO</button></div>
</form></div></div></div>
<?php endif; ?>

<?php if ($canCancel): ?>
<div class="modal fade" id="ssCancelModal" tabindex="-1" aria-labelledby="ssCancelTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="cancel"><input type="hidden" name="sicksheet_id" value="">
<div class="modal-header"><h2 class="modal-title fs-5" id="ssCancelTitle"><i class="fa fa-ban me-2 text-danger"></i>Cancel request · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><p class="mb-2">Withdraw your request to attend treatment at <strong data-ss-field="facility_full"></strong>? The Human Resource Officer will no longer see it.</p>
<label class="form-label fw-semibold" for="ssCancelReason">Reason <span class="text-muted fw-normal">(optional)</span></label><textarea class="form-control" id="ssCancelReason" name="comment" rows="2" maxlength="500"></textarea></div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Keep the request</button><button type="submit" class="btn btn-danger"><i class="fa fa-ban me-1"></i>Cancel request</button></div>
</form></div></div></div>
<?php endif; ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
