<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/sicksheet_mail.php';   // includes sicksheet.php
require_login();

/* Staff Permissions > Sicksheet > Excuse Duty: the HRO reads the returned form and records the medical outcome / light duty granted. */
$canView = user_can('view_returned_sick_sheet_forms');
$canRecord = user_can('record_excuse_duty');
if (!$canView && !$canRecord) { http_response_code(403); require __DIR__ . '/access-denied.php'; exit; }

$userId = (int)(current_user_id() ?? 0);
$me = ss_employee_of_user($pdo, $userId);
$myEmployeeId = (int)($me['id'] ?? 0);
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    try {
        if (($_POST['action'] ?? '') === 'reject_form') {   // irrelevant, unreadable or unsigned upload: back to the employee to upload the right form
            if (!$canRecord) throw new RuntimeException('You do not have permission to check returned forms.');
            $id = (int)($_POST['sicksheet_id'] ?? 0);
            $reason = trim((string)($_POST['comment'] ?? ''));
            if ($reason === '') throw new RuntimeException('Give the reason the form is not accepted, so the employee knows what to upload.');
            if (mb_strlen($reason) > 500) throw new RuntimeException('The reason can have at most 500 characters.');
            $pdo->beginTransaction();
            $q = $pdo->prepare('SELECT * FROM sp_sicksheets WHERE id=? FOR UPDATE'); $q->execute([$id]); $s = $q->fetch(PDO::FETCH_ASSOC);
            if (!$s) throw new RuntimeException('Sick sheet not found.');
            if (!ws_same($pdo, $userId, (int)$s['employee_id'])) throw new RuntimeException('Sick sheet ' . $s['sheet_no'] . ' belongs to an employee of another work station: it is handled there.');
            if ((int)$s['status_id'] !== SS_ST_RETURNED) throw new RuntimeException('Sick sheet ' . $s['sheet_no'] . ' has no returned form waiting to be checked.');
            if ($myEmployeeId > 0 && (int)$s['employee_id'] === $myEmployeeId) throw new RuntimeException('You cannot check the form of your own sick sheet. Another Human Resource Officer must do it.');
            $pdo->prepare('UPDATE sp_sicksheets SET status_id=?, form_returned_at=NULL, seen_date=NULL, wait_claimed=NULL, wait_explanation=NULL, employee_seen=0 WHERE id=?')->execute([SS_ST_AUTHORIZED, $id]);
            $expired = strtotime((string)$s['valid_until']) < time();
            ss_history($pdo, $id, $userId, 'Form not accepted', $reason . "\nThe employee must upload the correct form." . ($expired ? ' The sick sheet has expired, so the employee must request a new one.' : ''));
            $pdo->commit();
            write_audit_log('sicksheet.form_rejected', 'Did not accept the returned form of sick sheet ' . $s['sheet_no'] . ': ' . $reason);
            ss_notify($pdo, $id, 'form_rejected', ['comment' => $reason]);
            flash('success', 'The form of sick sheet ' . $s['sheet_no'] . ' was sent back to the employee to upload the correct one. Any new sick sheet request of this employee stays locked until it is accepted.');
            redirect('sicksheet-excuse-duty.php');
        }
        if (($_POST['action'] ?? '') === 'followup_decide') {   // proof of a follow-up visit: accepted = Sick leave on that day, otherwise it stays absent
            if (!$canRecord) throw new RuntimeException('You do not have permission to check follow-up proofs.');
            $fid = (int)($_POST['followup_id'] ?? 0); $accept = ($_POST['decision'] ?? '') === 'accept';
            $reason = trim((string)($_POST['comment'] ?? ''));
            if (!$accept && $reason === '') throw new RuntimeException('Give the reason the proof is not accepted, so the employee knows what to bring.');
            if (mb_strlen($reason) > 500) throw new RuntimeException('The comment can have at most 500 characters.');
            // what the Medical Officer granted at this visit, as at the first visit
            $fuType = (string)($_POST['fu_type'] ?? ''); $fuDays = (int)($_POST['fu_days'] ?? 0); $fuStart = (string)($_POST['fu_start'] ?? '');
            $fuRestriction = $fuType === 'light' ? trim((string)($_POST['fu_restriction'] ?? '')) : '';
            $fuNext = trim((string)($_POST['fu_next'] ?? ''));
            if ($accept) {
                if (!in_array($fuType, ['excuse', 'light', 'none'], true)) throw new RuntimeException('Choose what the Medical Officer granted at this visit.');
                if ($fuType !== 'none' && ($fuDays < 1 || $fuDays > 365)) throw new RuntimeException('Enter the number of days granted (1 to 365).');
                if ($fuType !== 'none' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fuStart) || !checkdate((int)substr($fuStart, 5, 2), (int)substr($fuStart, 8, 2), (int)substr($fuStart, 0, 4)))) throw new RuntimeException('Enter a valid start date.');
                if ($fuType === 'light' && $fuRestriction === '') throw new RuntimeException('Write the light duty restriction from the proof, so the head of section can give suitable work.');
                if (mb_strlen($fuRestriction) > 500) throw new RuntimeException('The restriction can have at most 500 characters.');
                if ($fuNext !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fuNext) || !checkdate((int)substr($fuNext, 5, 2), (int)substr($fuNext, 8, 2), (int)substr($fuNext, 0, 4)))) throw new RuntimeException('Enter a valid next follow-up date.');
            }
            $pdo->beginTransaction();
            $q = $pdo->prepare('SELECT * FROM sp_sicksheet_followups WHERE id=? FOR UPDATE'); $q->execute([$fid]); $f = $q->fetch(PDO::FETCH_ASSOC);
            if (!$f || $f['status'] !== 'Proof submitted') throw new RuntimeException('This follow-up proof is no longer waiting to be checked.');
            $q = $pdo->prepare('SELECT * FROM sp_sicksheets WHERE id=? FOR UPDATE'); $q->execute([(int)$f['sicksheet_id']]); $s = $q->fetch(PDO::FETCH_ASSOC);
            if (!ws_same($pdo, $userId, (int)$s['employee_id'])) throw new RuntimeException('Sick sheet ' . $s['sheet_no'] . ' belongs to an employee of another work station: it is handled there.');
            if ($myEmployeeId > 0 && (int)$s['employee_id'] === $myEmployeeId) throw new RuntimeException('You cannot check the proof of your own follow-up visit. Another Human Resource Officer must do it.');
            $planned = date('d M Y', strtotime((string)$f['visit_date'])); $stated = (string)($f['attended_date'] ?: $f['visit_date']);
            $dayTxt = date('d M Y', strtotime($stated));
            if ($accept) {   // the HRO checks the day against the proof: only that day becomes Sick leave, whatever was planned
                $attended = (string)($_POST['attended_date'] ?? '');
                if (($err = ss_followup_date_error($pdo, $s, $fid, $attended)) !== '') throw new RuntimeException($err);
                if ($fuType !== 'none' && $fuStart < $attended) throw new RuntimeException('The ' . ($fuType === 'light' ? 'light duty' : 'excuse duty') . ' cannot start before the day attended (' . date('d M Y', strtotime($attended)) . '): the doctor grants it at the visit.');
                $corrected = $attended !== $stated ? ' (corrected from the proof; the employee stated ' . $dayTxt . ')' : '';
                $dayTxt = date('d M Y', strtotime($attended));
                [$lid, $n] = ss_followup_leave($pdo, $s, $attended, $userId);
                $fuEnd = $fuType === 'none' ? null : ss_ed_end($fuStart, $fuDays);
                if ($fuType === 'excuse' && ($_POST['fu_attendance'] ?? '') === '1') {   // starting then or the next day it extends the same leave, otherwise a new one
                    $s['att_leave_id'] = $lid;
                    [$edLeave, $n2] = ss_attendance_leave($pdo, $s, $fuStart, $fuEnd, $userId);
                    if ($edLeave) $lid = $edLeave;
                    $n = trim($n . ' ' . $n2);
                }
                $nextNote = '';
                if ($fuNext !== '') {   // the doctor asked the employee to come back again: planned only, it needs its own proof
                    $validDay = date('Y-m-d', strtotime((string)$s['valid_until']));
                    if ($fuNext <= $attended || $fuNext > $validDay) throw new RuntimeException('The next follow-up must be after the day attended (' . $dayTxt . ') and no later than ' . date('d M Y', strtotime($validDay)) . ', while this sick sheet is valid.');
                    $dup = $pdo->prepare('SELECT COUNT(*) FROM sp_sicksheet_followups WHERE sicksheet_id=? AND visit_date=?'); $dup->execute([(int)$s['id'], $fuNext]);
                    if ($dup->fetchColumn()) throw new RuntimeException('A follow-up visit is already planned for ' . date('d M Y', strtotime($fuNext)) . '.');
                    $pdo->prepare('INSERT INTO sp_sicksheet_followups (sicksheet_id, visit_date, created_by) VALUES (?,?,?)')->execute([(int)$s['id'], $fuNext, $userId]);
                    $nextNote = ' Next follow-up planned: ' . date('d M Y', strtotime($fuNext)) . '.';
                }
                $pdo->prepare("UPDATE sp_sicksheet_followups SET status='Accepted', attended_date=?, ed_type=?, ed_days=?, ed_start=?, ed_end=?, ed_restriction=?, decided_by=?, decided_at=NOW(), decision_note=?, att_leave_id=? WHERE id=?")
                    ->execute([$attended, $fuType, $fuType === 'none' ? 0 : $fuDays, $fuType === 'none' ? ss_next_working_day($pdo, $attended) : $fuStart, $fuEnd, $fuRestriction !== '' ? $fuRestriction : null, $userId, $reason !== '' ? $reason : null, $lid, $fid]);
                $f = array_merge($f, ['attended_date' => $attended, 'ed_type' => $fuType, 'ed_days' => $fuType === 'none' ? 0 : $fuDays, 'ed_start' => $fuType === 'none' ? ss_next_working_day($pdo, $attended) : $fuStart, 'ed_end' => $fuEnd, 'ed_restriction' => $fuRestriction]);
                ss_history($pdo, (int)$s['id'], $userId, 'Follow-up outcome recorded', 'Planned ' . $planned . ', attended ' . $dayTxt . $corrected . '. Granted: ' . ss_followup_outcome($f) . ($fuRestriction !== '' ? '. Restriction: ' . $fuRestriction : '') . '. ' . $n . $nextNote . ($reason !== '' ? "\n" . $reason : ''));
            } else {
                $n = '';
                $pdo->prepare("UPDATE sp_sicksheet_followups SET status='Not accepted', decided_by=?, decided_at=NOW(), decision_note=? WHERE id=?")->execute([$userId, $reason, $fid]);
                ss_history($pdo, (int)$s['id'], $userId, 'Follow-up proof not accepted', 'Planned ' . $planned . ', stated attended ' . $dayTxt . ': the day stays absent unless a correct proof is accepted.' . "\n" . $reason);
            }
            $pdo->commit();
            write_audit_log('sicksheet.followup_decided', ($accept ? 'Accepted' : 'Did not accept') . ' the proof of the follow-up visit of ' . $dayTxt . ' on sick sheet ' . $s['sheet_no']);
            ss_notify($pdo, (int)$s['id'], $accept ? 'followup_accepted' : 'followup_rejected', ['comment' => $reason, 'followup' => $f]);
            $lines = ['Follow-up visit of ' . $dayTxt . ' on sick sheet ' . $s['sheet_no'] . ($accept ? ' accepted' : ' not accepted: the day stays absent. The employee was told why.')];
            if ($accept) {
                $lines[] = 'Granted: ' . ss_followup_outcome($f);
                if ($fuRestriction !== '') $lines[] = 'Restriction: ' . $fuRestriction;
                if ($lid) { $l = $pdo->prepare('SELECT leave_type, from_date, to_date FROM att_leaves WHERE id=?'); $l->execute([$lid]); if ($l = $l->fetch(PDO::FETCH_ASSOC)) $lines[] = 'In Attendance as ' . $l['leave_type'] . ': ' . ss_range_text((string)$l['from_date'], (string)$l['to_date']); }
                array_push($lines, ...ss_note_problems($n));
                if ($fuNext !== '') $lines[] = 'Next follow-up planned: ' . date('d M Y', strtotime($fuNext));
            }
            flash(str_contains($n, 'Not added') || str_contains($n, 'overlaps') ? 'warning' : 'success', implode("\n", $lines));
            redirect('sicksheet-excuse-duty.php');
        }
        if (($_POST['action'] ?? '') !== 'record_ed') throw new RuntimeException('Unsupported action.');
        if (!$canRecord) throw new RuntimeException('You do not have permission to record the medical outcome.');
        $id = (int)($_POST['sicksheet_id'] ?? 0);
        $type = (string)($_POST['ed_type'] ?? '');
        $days = $type === 'none' ? 0 : (int)($_POST['ed_days'] ?? 0);
        $start = (string)($_POST['ed_start'] ?? '');
        $comment = trim((string)($_POST['comment'] ?? ''));
        $toAttendance = ($_POST['to_attendance'] ?? '') === '1';
        $restriction = $type === 'light' ? trim((string)($_POST['ed_restriction'] ?? '')) : '';   // light duty: what the head of section must not ask of the employee
        if ($type === 'light' && $restriction === '') throw new RuntimeException('Write the light duty restriction from the form (what the employee must not do), so the head of section can give suitable work.');
        if (mb_strlen($restriction) > 500) throw new RuntimeException('The restriction can have at most 500 characters.');
        $seen = (string)($_POST['seen_date'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $seen) || !checkdate((int)substr($seen, 5, 2), (int)substr($seen, 8, 2), (int)substr($seen, 0, 4))) throw new RuntimeException('Enter the date the employee was seen at the health facility, as written on the form.');
        if (!in_array($type, ['excuse', 'light', 'none'], true)) throw new RuntimeException('Choose what the Medical Officer granted: excuse duty, light duty, or fit to resume.');
        if ($type !== 'none' && ($days < 1 || $days > 365)) throw new RuntimeException('Enter the number of days granted (1 to 365).');
        // fit to resume: no dates to enter, the employee is back on the next working day after the visit
        if ($type === 'none') $start = ss_next_working_day($pdo, $seen);
        elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !checkdate((int)substr($start, 5, 2), (int)substr($start, 8, 2), (int)substr($start, 0, 4))) throw new RuntimeException('Enter a valid start date.');
        if (mb_strlen($comment) > 1000) throw new RuntimeException('The comment can have at most 1,000 characters.');
        $followups = [];   // days the Medical Officer asked the employee to come back (tests, review), whatever the outcome: planned only
        foreach (array_slice((array)($_POST['followup'] ?? []), 0, 3) as $f) {
            $f = trim((string)$f); if ($f === '') continue;
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) || !checkdate((int)substr($f, 5, 2), (int)substr($f, 8, 2), (int)substr($f, 0, 4))) throw new RuntimeException('Enter valid follow-up visit dates.');
            $followups[$f] = $f;
        }
        ksort($followups);
        $end = $type === 'none' ? null : ss_ed_end($start, $days);
        $pdo->beginTransaction();
        $q = $pdo->prepare('SELECT * FROM sp_sicksheets WHERE id=? FOR UPDATE'); $q->execute([$id]); $s = $q->fetch(PDO::FETCH_ASSOC);
        if (!$s) throw new RuntimeException('Sick sheet not found.');
        if (!ws_same($pdo, $userId, (int)$s['employee_id'])) throw new RuntimeException('Sick sheet ' . $s['sheet_no'] . ' belongs to an employee of another work station: it is handled there.');
        if ((int)$s['status_id'] !== SS_ST_RETURNED) throw new RuntimeException('Sick sheet ' . $s['sheet_no'] . ' is not waiting for the excuse duty to be recorded.');
        if ($myEmployeeId > 0 && (int)$s['employee_id'] === $myEmployeeId) throw new RuntimeException('You cannot record the medical outcome of your own sick sheet. Another Human Resource Officer must do it.');
        // nothing before the day of the request (no backdating); the signing day is no limit, because the HRO may sign late
        $reqDay = date('Y-m-d', strtotime((string)$s['created_at'])); $retDay = date('Y-m-d', strtotime((string)($s['form_returned_at'] ?: 'now')));
        if ($seen < $reqDay || $seen > $retDay) throw new RuntimeException('The date seen at the health facility must be between the day the sick sheet was requested (' . date('d M Y', strtotime($reqDay)) . ') and the day the form was returned (' . date('d M Y', strtotime($retDay)) . '). A visit before the request is not covered by this sick sheet.');
        if ($type !== 'none' && $start < $seen) throw new RuntimeException('The ' . ($type === 'light' ? 'light duty' : 'excuse duty') . ' cannot start before the day the employee was seen at the health facility (' . date('d M Y', strtotime($seen)) . '): the doctor grants it at the visit.');
        // excused sick days: not on the form, so absent unless the HRO listens to the employee, ticks the day and gives a reason (never when fit to resume)
        $accepted = $type === 'none' ? [] : array_values(array_filter(array_map('strval', (array)($_POST['accept_days'] ?? [])), fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)));
        $acceptReason = trim((string)($_POST['accept_reason'] ?? ''));
        if ($accepted && $acceptReason === '') throw new RuntimeException('Give the reason you excuse the days before the visit.');
        if (mb_strlen($acceptReason) > 500) throw new RuntimeException('The reason can have at most 500 characters.');
        if (array_diff($accepted, ss_excusable_days($pdo, $s, $seen))) throw new RuntimeException('Only the ' . SS_WAIT_MAX_DAYS . ' working days just before the visit, with no punch-in, can be excused.');
        // the accepted form is the proof: the date seen becomes Sick leave (absent until now), unless the employee worked that whole day
        [$leaveId, $leaveNote] = ss_treatment_day_leave($pdo, $s, $seen, $userId, $accepted, $type === 'none');
        if ($accepted) $leaveNote .= ' Excused by the HRO. Reason: ' . $acceptReason . '.';
        $notExcused = array_diff(array_filter(explode(',', (string)($s['wait_claimed'] ?? ''))), $accepted);   // said on the upload but not ticked: shown to the HRO straight away
        $notExcusedNote = $notExcused ? 'Not excused, stays Absent: ' . implode(', ', array_map(fn($d) => date('d M Y', strtotime($d)), $notExcused)) . ' (the employee said they did not come to work).' : '';
        $overlap = str_contains($leaveNote, 'Not added') || str_contains($leaveNote, 'overlaps') ? ' ' . $leaveNote : '';
        $s['att_leave_id'] = $leaveId;
        // excuse duty in Attendance: extends the Sick leave of the day of treatment when it follows on, otherwise a new Sick leave
        if ($type === 'excuse' && $toAttendance) {
            [$edLeave, $n] = ss_attendance_leave($pdo, $s, $start, $end, $userId);
            if ($edLeave) $leaveId = $edLeave;
            $leaveNote = trim($leaveNote . ' ' . $n);
            if (str_contains($n, 'overlaps') || str_starts_with($n, 'Not added')) $overlap .= ' ' . $n;
        }
        $validDay = date('Y-m-d', strtotime((string)$s['valid_until']));
        foreach ($followups as $f) {   // planned only: nothing goes to Attendance until the employee brings proof of the visit and the HRO accepts it
            if ($f <= $seen || $f > $validDay) throw new RuntimeException('A follow-up visit must be after the day seen (' . date('d M Y', strtotime($seen)) . ') and no later than ' . date('d M Y', strtotime($validDay)) . ', while this sick sheet is valid. For a later visit the employee requests a new sick sheet.');
            $pdo->prepare('INSERT INTO sp_sicksheet_followups (sicksheet_id, visit_date, created_by) VALUES (?,?,?)')->execute([$id, $f, $userId]);
        }
        // a visit inside the excuse duty days is Sick leave already; any other visit needs its proof first
        $plannedText = implode('; ', array_map(fn($f) => date('d M Y', strtotime($f)) . ($type === 'excuse' && $toAttendance && $f >= $start && $f <= $end ? ' (already Sick leave as excuse duty)' : ' (Sick leave only after proof is accepted)'), $followups));
        if ($followups) $leaveNote = trim($leaveNote . ' Follow-up visits planned: ' . $plannedText . '.');
        $pdo->prepare('UPDATE sp_sicksheets SET status_id=?, ed_type=?, ed_days=?, ed_start=?, ed_end=?, ed_recorded_by=?, ed_recorded_at=NOW(), att_leave_id=?, seen_date=?, ed_restriction=?, head_ack_by=NULL, head_ack_at=NULL, employee_seen=0 WHERE id=?')
            ->execute([SS_ST_COMPLETED, $type, $type === 'none' ? 0 : $days, $start, $end, $userId, $leaveId, $seen, $restriction !== '' ? $restriction : null, $id]);
        $stated = (string)($s['seen_date'] ?? '');   // the employee's date from the upload; the HRO's checked date is final
        $check = $stated === '' ? '' : ($stated === $seen ? ' (checked against the form)' : ' (corrected from the form; the employee stated ' . date('d M Y', strtotime($stated)) . ')');
        $what = 'Seen at the health facility on ' . date('d M Y', strtotime($seen)) . $check . '. ' . ($type === 'none' ? 'Fit to resume duty on ' . date('d M Y', strtotime($start)) . ' (no excuse duty).' : $days . ' day(s) ' . ($type === 'light' ? 'light duty' : 'excuse duty') . ', ' . date('d M Y', strtotime($start)) . ' to ' . date('d M Y', strtotime($end)) . '; resumes ' . date('d M Y', strtotime($end . ' +1 day')) . '.') . ($restriction !== '' ? ' Restriction: ' . $restriction . '.' : '');
        ss_history($pdo, $id, $userId, 'Medical outcome recorded', $what . ($leaveNote !== '' ? ' ' . $leaveNote : '') . ($notExcusedNote !== '' ? ' ' . $notExcusedNote : '') . ($comment !== '' ? "\n" . $comment : ''));
        $pdo->commit();
        write_audit_log('sicksheet.excuse_duty', 'Recorded the medical outcome of sick sheet ' . $s['sheet_no'] . ': ' . $what);
        ss_notify($pdo, $id, 'ed_recorded', ['comment' => $comment]);
        // short list for the HRO (the history keeps the full wording): heading first, then one line per fact
        $edName = $type === 'light' ? 'Light duty' : 'Excuse duty';
        $lines = ['Sick sheet ' . $s['sheet_no'] . ' completed', 'Seen at the health facility: ' . date('d M Y', strtotime($seen)) . ($stated !== '' && $stated !== $seen ? ' (corrected; the employee stated ' . date('d M Y', strtotime($stated)) . ')' : ''),
            $type === 'none' ? 'Fit to resume: back on ' . date('d M Y', strtotime($start)) : $edName . ': ' . $days . ' day' . ($days === 1 ? '' : 's') . ', ' . ss_range_text($start, $end) . '. Resumes ' . date('d M Y', strtotime($end . ' +1 day'))];
        if ($restriction !== '') $lines[] = 'Restriction: ' . $restriction;
        $sheetLeaves = $pdo->prepare('SELECT leave_type, from_date, to_date FROM att_leaves WHERE employee_id=? AND is_active=1 AND remarks LIKE ? ORDER BY from_date'); $sheetLeaves->execute([(int)$s['employee_id'], 'Sick sheet ' . $s['sheet_no'] . ' -%']);
        foreach ($sheetLeaves->fetchAll(PDO::FETCH_ASSOC) as $l) $lines[] = 'In Attendance as ' . $l['leave_type'] . ': ' . ss_range_text((string)$l['from_date'], (string)$l['to_date']) . ($l['leave_type'] === ATT_LEAVE_EXCUSED ? ' (reason: ' . $acceptReason . ')' : '');
        array_push($lines, ...ss_note_problems($leaveNote));
        if ($followups) $lines[] = 'Follow-up visits planned: ' . $plannedText;
        flash($overlap !== '' ? 'warning' : 'success', implode("\n", $lines));   // warning when a day was already on leave or overlaps one
        if ($notExcusedNote !== '') flash('warning', $notExcusedNote);
        redirect('sicksheet-excuse-duty.php');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'The excuse duty could not be recorded. Please try again.';
        if (!($e instanceof RuntimeException)) error_log('PRIMIS sicksheet-excuse-duty: ' . $e->getMessage());
    }
}

// only the employees of this officer's work station
$wsScope = ws_scope_sql($pdo, $userId);
$rows = ss_rows($pdo, '(s.status_id=? OR (s.status_id=? AND s.ed_recorded_at >= NOW() - INTERVAL 90 DAY)) AND ' . $wsScope, [SS_ST_RETURNED, SS_ST_COMPLETED], 's.status_id=3 DESC, s.form_returned_at ASC');
$waiting = array_values(array_filter($rows, fn($r) => (int)$r['status_id'] === SS_ST_RETURNED));
$c = ss_counts($rows);
$fuToCheck = ss_followups_to_check($pdo, $userId);
$onEdToday = (int)$pdo->query("SELECT COUNT(DISTINCT x.employee_id) FROM (SELECT s.employee_id FROM sp_sicksheets s JOIN employees e ON e.id=s.employee_id WHERE s.ed_type='excuse' AND CURDATE() BETWEEN s.ed_start AND s.ed_end AND $wsScope
    UNION ALL SELECT s.employee_id FROM sp_sicksheet_followups f JOIN sp_sicksheets s ON s.id=f.sicksheet_id JOIN employees e ON e.id=s.employee_id WHERE f.ed_type='excuse' AND CURDATE() BETWEEN f.ed_start AND f.ed_end AND $wsScope) x")->fetchColumn();

$title = 'Sicksheet — Excuse Duty';
require_once __DIR__ . '/../includes/header.php';
echo ss_assets();
$th = '<th>S/No.</th><th>Sheet No.</th><th>Employee</th><th>Section/Unit</th><th>Health facility</th><th>Form returned</th><th>Status</th><th>Excuse duty</th><th class="text-center">Action</th>';
?>
<div class="page-content"><div class="settings-table-frame targets-table-frame">
    <?php foreach (flashes() as $flash): ?><div class="alert alert-<?= e((string)$flash['type']) ?> alert-dismissible fade show" role="alert"><?= e((string)$flash['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div><?php endforeach; ?>
    <?php foreach ($errors as $error): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endforeach; ?>

    <div class="task-request-summary alert mb-3 text-center" role="status">
        <div class="task-summary-title"><i class="fa fa-bed me-2" aria-hidden="true"></i>Excuse Duty</div>
        <div class="task-summary-grid ss-cards-row" style="--n:4">
            <div class="task-summary-item <?= $waiting ? 'fund-danger' : 'fund-success' ?>"><span class="task-summary-label">Returned forms to record</span><strong><?= count($waiting) ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Completed (last 90 days)</span><strong><?= $c['Completed'] ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Excuse duty days granted (last 90 days)</span><strong><?= $c['ed_days'] ?></strong></div>
            <div class="task-summary-item"><span class="task-summary-label">Staff on excuse duty today</span><strong><?= $onEdToday ?></strong></div>
        </div>
    </div>

    <?php if ($fuToCheck): ?>
    <section class="ss-panel" aria-labelledby="ssFuHeading">
    <div class="ss-panel-head"><h2 id="ssFuHeading"><i class="fa fa-repeat" aria-hidden="true"></i>Follow-up visit proofs to check (<?= count($fuToCheck) ?>)</h2>
    <p>Open the three-dot menu: <strong>Record follow-up outcome</strong> if the proof is good (the day attended becomes Sick leave, not the planned day), or <strong>Not accepted</strong> (the day stays absent).</p></div>
    <div class="table-responsive"><table class="table align-middle table-sm mb-0">
        <thead><tr><th>Sheet No.</th><th>Employee</th><th>Planned day</th><th>Day attended</th><th>Proof</th><th class="text-center">Action</th></tr></thead>
        <tbody><?php foreach ($fuToCheck as $f): $own = $myEmployeeId > 0 && (int)$f['employee_id'] === $myEmployeeId; ?>
        <tr><td><span class="ss-no"><?= e($f['sheet_no']) ?></span></td>
            <td><div class="fw-semibold"><?= e($f['employee_name']) ?></div><div class="ss-sub"><?= e((string)$f['check_no']) ?> · <?= e($f['facility_name']) ?></div><?php if ($own): ?><div class="ss-sub text-danger">Your own sick sheet</div><?php endif; ?></td>
            <td><?= e(date('d M Y', strtotime((string)$f['visit_date']))) ?></td>
            <td><?php $att = (string)($f['attended_date'] ?: $f['visit_date']); ?><?= e(date('d M Y', strtotime($att))) ?>
                <?php if ($att !== (string)$f['visit_date']): ?><div class="ss-sub text-danger fw-semibold"><i class="fa fa-exclamation-circle"></i> Differs from the planned day</div><?php endif; ?></td>
            <td class="small"><a href="sicksheet-attachment.php?fu=<?= (int)$f['id'] ?>&amp;inline=1" target="_blank" rel="noopener"><i class="fa fa-eye me-1"></i><?= e((string)$f['original_name']) ?></a><div class="ss-sub">uploaded <?= e(date('d M Y, H:i', strtotime((string)$f['uploaded_at']))) ?></div></td>
            <td class="text-center"><?php
                $sheet = ss_rows($pdo, 's.id=?', [(int)$f['sicksheet_id']])[0];
                $fj = e(json_encode(['id' => (int)$f['sicksheet_id'], 'fid' => (int)$f['id'], 'no' => $f['sheet_no'], 'name' => $f['employee_name'], 'day' => date('d M Y', strtotime((string)$f['visit_date'])), 'facility' => $sheet['facility_name'], 'facility_type' => $sheet['facility_type'], 'valid_until' => date('d M Y', strtotime((string)$f['valid_until'])), 'attended_iso' => $att, 'attended_min' => date('Y-m-d', strtotime($f['seen_date'] . ' +1 day')), 'stated' => date('d M Y', strtotime($att)),
                    'attachment' => ['id' => (int)$f['id'], 'name' => $f['original_name'], 'size' => (int)$f['file_size'], 'mime' => $f['mime_type'], 'at' => date('d M Y, H:i', strtotime((string)$f['uploaded_at'])), 'url' => 'sicksheet-attachment.php?fu=' . (int)$f['id']]]));
                $li = '<li class="task-menu-head">' . e($f['sheet_no']) . '</li><li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="#ssViewModal" data-json="' . e(ss_json($sheet)) . '"><span class="task-act-icon"><i class="fa fa-eye"></i></span>View</button></li>';
                if ($canRecord) {   // your own: the alert explains why not
                    $li .= '<li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="' . ($own ? '#ssOwnModal' : '#ssFuModal') . '" data-json="' . $fj . '"><span class="task-act-icon"><i class="fa fa-check"></i></span>Record follow-up outcome</button></li>';
                    $li .= '<li><button class="dropdown-item" type="button" data-bs-toggle="modal" data-bs-target="' . ($own ? '#ssOwnModal' : '#ssFuRejectModal') . '" data-json="' . $fj . '"><span class="task-act-icon"><i class="fa fa-times"></i></span>Not accepted</button></li>';
                }
                echo '<div class="dropdown task-action-dropdown"><button class="btn btn-sm task-action-trigger" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Actions for ' . e($f['sheet_no']) . '"><i class="fa fa-ellipsis-v"></i></button><ul class="dropdown-menu dropdown-menu-end task-action-menu">' . $li . '</ul></div>'; ?></td></tr>
        <?php endforeach; ?></tbody>
        <tfoot><tr><th>Sheet No.</th><th>Employee</th><th>Planned day</th><th>Day attended</th><th>Proof</th><th class="text-center">Action</th></tr></tfoot>
    </table></div>
    </section>
    <h2 class="ss-table-title"><i class="fa fa-file-text-o" aria-hidden="true"></i>Returned forms</h2>
    <?php endif; ?>

    <div class="row g-2 mb-3"><div class="col-md-8"><input class="form-control" id="ssSearch" placeholder="Search employee, sheet number, facility…"></div><div class="col-md-4"><select class="form-select" id="ssStatus" aria-label="Filter by status"><option value="Form Returned" selected>Returned forms to record</option><option value="Completed">Completed (last 90 days)</option><option value="">All</option></select></div></div>
    <div class="table-responsive user-table-responsive">
        <table data-export="Excuse duty" class="table align-middle table-hover" id="ssTable">
            <thead><tr><?= $th ?></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): $st = $r['effective_status']; $own = $myEmployeeId > 0 && (int)$r['employee_id'] === $myEmployeeId; $items = [];
                if ($st === 'Form Returned' && $canRecord) $r['wait_days'] = ss_wait_candidates($pdo, $r);   // the days before the visit, for the HRO to see in the window
                if ($st === 'Form Returned' && $canRecord) $items[] = ['Record medical outcome', 'fa-bed', 'data-bs-toggle="modal" data-bs-target="' . ($own ? '#ssOwnModal' : '#ssEdModal') . '"'];   // your own: the alert explains why not
                if ($st === 'Form Returned' && $canRecord) $items[] = ['Form not accepted', 'fa-undo', 'data-bs-toggle="modal" data-bs-target="' . ($own ? '#ssOwnModal' : '#ssFormRejectModal') . '"'];
                if ($r['att_id']) $items[] = ['Download completed form', 'fa-download', 'href="sicksheet-attachment.php?id=' . (int)$r['att_id'] . '" data-no-loading'];
                $items[] = ['Print sick sheet form', 'fa-print', 'href="sicksheet-print.php?id=' . (int)$r['id'] . '" target="_blank" rel="noopener" data-no-loading']; ?>
                <tr class="ss-row" data-status="<?= e($st) ?>" data-search="<?= e(ss_search_text($r)) ?>">
                    <td class="ss-serial"></td>
                    <td><span class="ss-no"><?= e($r['sheet_no']) ?></span></td>
                    <td><div class="fw-semibold"><?= e($r['patient_title'] . ' ' . $r['employee_name']) ?></div><div class="ss-sub"><?= e((string)$r['check_no']) ?> · <?= e((string)($r['title_abbr'] ?: $r['title_name'])) ?></div><?php if ($own): ?><div class="ss-sub text-danger">Your own sick sheet</div><?php endif; ?></td>
                    <td><?= e((string)($r['department_abbr'] ?: $r['department_name'] ?: '-')) ?></td>
                    <td><div class="fw-semibold"><?= e($r['facility_name']) ?></div><div class="ss-sub"><?= e($r['facility_type']) ?></div></td>
                    <td data-sort-value="<?= e((string)$r['form_returned_at']) ?>"><?= $r['form_returned_at'] ? e(date('d M Y, H:i', strtotime((string)$r['form_returned_at']))) : '—' ?></td>
                    <td><span class="ss-pill <?= ss_pill_class($st) ?>"><?= e($st) ?></span></td>
                    <td class="small"><?= e(ss_ed_text_all($r)) ?></td>
                    <td class="text-center"><?= ss_action_menu($r, $items) ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="ss-no-data" <?= $rows ? 'hidden' : '' ?>><td colspan="9" class="primis-empty-state text-center py-5">No returned sick sheet form is waiting.</td></tr>
            </tbody>
            <tfoot><tr><?= $th ?></tr></tfoot>
        </table>
    </div>
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-2 px-3 pb-3"><small class="text-muted" id="ssInfo"></small><div class="btn-group" id="ssPages"></div><label class="small text-muted">Show <select class="form-select form-select-sm d-inline-block w-auto" id="ssSize"><option>10</option><option selected>25</option><option>50</option><option>100</option></select> entries</label></div>
</div></div>

<?= ss_view_modal() ?>

<?php if ($canRecord): ?>
<div class="modal fade" id="ssOwnModal" tabindex="-1" aria-labelledby="ssOwnTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content">
<div class="modal-header"><h2 class="modal-title fs-5" id="ssOwnTitle"><i class="fa fa-exclamation-triangle me-2 text-warning"></i>This is your own sick sheet · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
    <div class="ss-banner ss-banner-warn mb-3"><div class="ss-banner-icon"><i class="fa fa-user"></i></div><div><h3>You cannot record the medical outcome of your own sick sheet</h3><p>The medical outcome must be recorded by someone other than the employee who attended treatment. Another Human Resource Officer must record it. If you are the only HRO, the office appoints an acting officer and gives him/her the HRO role in PRIMIS.</p></div></div>
    <div class="ss-facts mb-0"><div class="ss-fact"><span>Employee</span><strong data-ss-field="who"></strong></div><div class="ss-fact"><span>Health facility</span><strong data-ss-field="facility_full"></strong></div><div class="ss-fact"><span>Form returned</span><strong data-ss-field="returned"></strong></div></div>
</div>
<div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">OK, understood</button></div>
</div></div></div>
<?php endif; ?>

<?php if ($canRecord): ?>
<div class="modal fade" id="ssEdModal" tabindex="-1" aria-labelledby="ssEdTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="record_ed"><input type="hidden" name="sicksheet_id" value="">
<div class="modal-header"><h2 class="modal-title fs-5" id="ssEdTitle"><i class="fa fa-bed me-2 text-primary"></i>Record medical outcome · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
    <div class="ss-facts"><div class="ss-fact"><span>Employee</span><strong data-ss-field="who"></strong></div><div class="ss-fact"><span>Health facility</span><strong data-ss-field="facility_full"></strong></div><div class="ss-fact"><span>Form returned</span><strong data-ss-field="returned"></strong></div></div>
    <div class="ss-section-title mt-0">Completed form</div><div id="ssEdFile"></div>
    <div class="ss-section-title">Date seen at the health facility</div>
    <div class="row g-2 align-items-end mb-1"><div class="col-sm-4"><label class="visually-hidden" for="ssEdSeen">Date seen at the health facility</label><input class="form-control" type="date" id="ssEdSeen" name="seen_date" required></div>
    <div class="col-sm-8 small"><div>Stated by the employee: <strong data-ss-field="seen_stated"></strong></div>
    <div class="text-muted">Check it against the date the Medical Officer wrote on the form and correct it if it differs. Until now the employee counts as absent; recording this form makes this date <strong>Sick leave</strong>, unless the employee worked that whole day (punched in and out).</div></div></div>
    <div id="ssEdWaitBox" hidden>
        <div class="ss-section-title">Excused sick days <span class="text-muted fw-normal small">(optional)</span></div>
        <p class="small text-muted mb-2" id="ssEdWaitHelp">These days are not on the doctor's form, so they stay <strong>Absent</strong>. Tick a day only if the employee has talked to you and you accept the explanation. It is recorded as an <strong>Excused sick day</strong>, not Sick leave.</p>
        <div class="alert alert-light border small py-2 mb-2" id="ssEdWaitWhy" hidden><div id="ssEdClaimed" hidden><strong>Employee says did not come to work on:</strong> <span></span></div><strong id="ssEdWhyLabel">Employee's explanation:</strong> <span data-ss-field="wait_explanation"></span></div>
        <div id="ssEdWaitList"></div>
        <div class="mt-2" id="ssEdAcceptWrap" hidden><label class="form-label fw-semibold small" for="ssEdAcceptReason">Why you excuse these days <span class="text-danger">*</span></label><textarea class="form-control" id="ssEdAcceptReason" name="accept_reason" rows="2" maxlength="500"></textarea></div>
    </div>
    <div class="ss-section-title">4. The Medical Officer in Charge granted</div>
    <div class="d-flex flex-wrap gap-3 mb-3">
        <div class="form-check"><input class="form-check-input" type="radio" name="ed_type" id="ssEdExcuse" value="excuse" checked><label class="form-check-label" for="ssEdExcuse">Excuse duty</label></div>
        <div class="form-check"><input class="form-check-input" type="radio" name="ed_type" id="ssEdLight" value="light"><label class="form-check-label" for="ssEdLight">Light duty</label></div>
        <div class="form-check"><input class="form-check-input" type="radio" name="ed_type" id="ssEdNone" value="none"><label class="form-check-label" for="ssEdNone">Fit to resume (no excuse duty days)</label></div>
    </div>
    <div class="row g-3">
        <div class="col-md-4" id="ssEdDaysWrap"><label class="form-label fw-semibold" for="ssEdDays">Number of days <span class="text-danger">*</span></label><input class="form-control" type="number" id="ssEdDays" name="ed_days" min="1" max="365" step="1" required></div>
        <div class="col-md-4" id="ssEdStartWrap"><label class="form-label fw-semibold" for="ssEdStart">Start date <span class="text-danger">*</span></label><input class="form-control" type="date" id="ssEdStart" name="ed_start" required></div>
        <div class="col-md-4" id="ssEdLeaveWrap"><div class="d-flex align-items-end h-100"><label class="ss-sign ss-sign-sm w-100" for="ssEdLeave"><input class="form-check-input" type="checkbox" value="1" id="ssEdLeave" name="to_attendance" checked><span>Add to Attendance as <strong>Sick leave</strong> (not counted absent)</span></label></div></div>
    </div>
    <div class="alert alert-light border small py-2 mb-0" id="ssEdFitLine" hidden></div>
    <div class="ss-ed-calc" id="ssEdCalc"><div><span>Last day</span><strong id="ssEdEnd">—</strong></div><div><span>Resumes duty on</span><strong id="ssEdResume">—</strong></div></div>
    <div class="mt-3" id="ssEdRestrictWrap" hidden><label class="form-label fw-semibold" for="ssEdRestrict">Light duty restriction <span class="text-danger">*</span></label><textarea class="form-control" id="ssEdRestrict" name="ed_restriction" rows="2" maxlength="500" placeholder="e.g. no lifting, no field trips or long travel, desk work only"></textarea><div class="form-text">As written by the Medical Officer. The employee comes to work; the head of section sees this restriction on Section Duty and by e-mail, and must confirm it before giving out work.</div></div>
    <div id="ssEdFuWrap">
    <div class="ss-section-title">Follow-up visits <span class="text-muted fw-normal small">(optional)</span></div>
    <p class="small text-muted mb-2">Days the Medical Officer asked the employee to come back for tests or review. They are only <strong>planned</strong>: nothing goes to Attendance now. After each visit the employee uploads proof; once you accept it, that day becomes <strong>Sick leave</strong>. No proof, no Sick leave. Only days while this sick sheet is valid (until <strong data-ss-field="valid_until"></strong>); for a later visit the employee requests a new sick sheet.</p>
    <div class="row g-2"><?php for ($i = 1; $i <= 3; $i++): ?><div class="col-sm-4"><label class="visually-hidden" for="ssEdFu<?= $i ?>">Follow-up visit <?= $i ?></label><input class="form-control form-control-sm ss-followup" type="date" id="ssEdFu<?= $i ?>" name="followup[]"></div><?php endfor; ?></div>
    </div>
    <label class="form-label fw-semibold mt-3" for="ssEdComment">Comment <span class="text-muted fw-normal">(optional)</span></label><textarea class="form-control" id="ssEdComment" name="comment" rows="2" maxlength="1000"></textarea>
</div>
<div class="alert alert-warning small rounded-0 border-0 mb-0 py-2 flex-shrink-0" id="ssEdNotTicked" role="status" hidden><i class="fa fa-exclamation-triangle me-1"></i><strong>Not ticked: <span></span>.</strong> The employee said they did not come to work on these days. If you save now, they stay Absent.</div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success"><i class="fa fa-check me-1"></i>Record and close the sick sheet</button></div>
</form></div></div></div>

<div class="modal fade" id="ssFuModal" tabindex="-1" aria-labelledby="ssFuTitle" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="followup_decide"><input type="hidden" name="followup_id" value=""><input type="hidden" name="decision" value="accept">
<div class="modal-header"><h2 class="modal-title fs-5" id="ssFuTitle"><i class="fa fa-repeat me-2 text-primary"></i>Record follow-up outcome · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
    <div class="ss-facts"><div class="ss-fact"><span>Employee</span><strong data-ss-field="who"></strong></div><div class="ss-fact"><span>Health facility</span><strong data-ss-field="facility_full"></strong></div><div class="ss-fact"><span>Planned day</span><strong data-ss-field="day"></strong></div></div>
    <div class="ss-section-title mt-0">Proof of the visit</div><div class="ss-form-file"></div>
    <div class="ss-section-title">Date attended</div>
    <div class="row g-2 align-items-end mb-1"><div class="col-sm-4"><label class="visually-hidden" for="ssFuDate">Date attended</label><input class="form-control" type="date" id="ssFuDate" name="attended_date" max="<?= e(date('Y-m-d')) ?>" required></div>
    <div class="col-sm-8 small"><div>Stated by the employee: <strong data-ss-field="stated"></strong></div><div class="text-muted">Check it against the proof and correct it if it differs. This day becomes <strong>Sick leave</strong>, not the planned day, unless the employee worked that whole day.</div></div></div>
    <div class="ss-section-title">The Medical Officer granted at this visit</div>
    <div class="d-flex flex-wrap gap-3 mb-3">
        <div class="form-check"><input class="form-check-input" type="radio" name="fu_type" id="ssFuExcuse" value="excuse" checked><label class="form-check-label" for="ssFuExcuse">Excuse duty</label></div>
        <div class="form-check"><input class="form-check-input" type="radio" name="fu_type" id="ssFuLight" value="light"><label class="form-check-label" for="ssFuLight">Light duty</label></div>
        <div class="form-check"><input class="form-check-input" type="radio" name="fu_type" id="ssFuNone" value="none"><label class="form-check-label" for="ssFuNone">Fit to resume (no excuse duty days)</label></div>
    </div>
    <div class="row g-3" id="ssFuDaysRow">
        <div class="col-md-4"><label class="form-label fw-semibold" for="ssFuDays">Number of days <span class="text-danger">*</span></label><input class="form-control" type="number" id="ssFuDays" name="fu_days" min="1" max="365" step="1"></div>
        <div class="col-md-4"><label class="form-label fw-semibold" for="ssFuStart">Start date <span class="text-danger">*</span></label><input class="form-control" type="date" id="ssFuStart" name="fu_start"></div>
        <div class="col-md-4" id="ssFuLeaveWrap"><div class="d-flex align-items-end h-100"><label class="ss-sign ss-sign-sm w-100" for="ssFuLeave"><input class="form-check-input" type="checkbox" value="1" id="ssFuLeave" name="fu_attendance" checked><span>Add to Attendance as <strong>Sick leave</strong> (not counted absent)</span></label></div></div>
    </div>
    <div class="alert alert-light border small py-2 mb-0" id="ssFuFitLine" hidden></div>
    <div class="ss-ed-calc" id="ssFuCalc"><div><span>Last day</span><strong id="ssFuEnd">—</strong></div><div><span>Resumes duty on</span><strong id="ssFuResume">—</strong></div></div>
    <div class="mt-3" id="ssFuRestrictWrap" hidden><label class="form-label fw-semibold" for="ssFuRestrict">Light duty restriction <span class="text-danger">*</span></label><textarea class="form-control" id="ssFuRestrict" name="fu_restriction" rows="2" maxlength="500" placeholder="e.g. no lifting, no field trips or long travel, desk work only"></textarea><div class="form-text">As written by the Medical Officer. The head of section sees it on Section Duty and by e-mail, and must confirm it.</div></div>
    <div class="ss-section-title">Next follow-up visit <span class="text-muted fw-normal small">(optional)</span></div>
    <div class="row g-2 align-items-center"><div class="col-sm-4"><label class="visually-hidden" for="ssFuNext">Next follow-up visit</label><input class="form-control form-control-sm" type="date" id="ssFuNext" name="fu_next"></div><div class="col-sm-8 small text-muted">If the doctor asked the employee to come back again. Planned only: it needs its own proof. Only while this sick sheet is valid (until <strong data-ss-field="valid_until"></strong>).</div></div>
    <label class="form-label fw-semibold mt-3" for="ssFuComment">Comment <span class="text-muted fw-normal">(optional)</span></label><textarea class="form-control" id="ssFuComment" name="comment" rows="2" maxlength="500"></textarea>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-success"><i class="fa fa-check me-1"></i>Record follow-up outcome</button></div>
</form></div></div></div>

<div class="modal fade" id="ssFuRejectModal" tabindex="-1" aria-labelledby="ssFuRejectTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered bulk-modal-dialog"><div class="modal-content"><form method="post">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="followup_decide"><input type="hidden" name="followup_id" value=""><input type="hidden" name="decision" value="reject">
<div class="modal-header"><h2 class="modal-title fs-5" id="ssFuRejectTitle"><i class="fa fa-times-circle me-2 text-danger"></i>Follow-up proof not accepted · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body"><p class="small mb-2"><strong data-ss-field="who"></strong>, visit of <strong data-ss-field="day"></strong>: the day stays absent. The employee is told why and can upload a correct proof.</p>
<label class="form-label fw-semibold" for="ssFuRejectReason">Reason <span class="text-danger">*</span></label><textarea class="form-control" id="ssFuRejectReason" name="comment" rows="2" maxlength="500" required placeholder="e.g. not from the health facility; date not shown; unreadable"></textarea></div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger"><i class="fa fa-times me-1"></i>Not accepted</button></div>
</form></div></div></div>

<div class="modal fade" id="ssFormRejectModal" tabindex="-1" aria-labelledby="ssFormRejectTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered modal-dialog-scrollable bulk-modal-dialog"><div class="modal-content"><form method="post">
<input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="reject_form"><input type="hidden" name="sicksheet_id" value="">
<div class="modal-header"><h2 class="modal-title fs-5" id="ssFormRejectTitle"><i class="fa fa-undo me-2 text-danger"></i>Form not accepted · <span data-ss-field="no"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
<div class="modal-body">
    <div class="ss-facts"><div class="ss-fact"><span>Employee</span><strong data-ss-field="who"></strong></div><div class="ss-fact"><span>Health facility</span><strong data-ss-field="facility_full"></strong></div><div class="ss-fact"><span>Valid until</span><strong data-ss-field="valid_until"></strong></div></div>
    <div class="ss-section-title mt-0">Uploaded form</div><div class="ss-form-file"></div>
    <p class="small mt-3 mb-2">Use this when the upload is not the sick sheet form of this visit: another document, unreadable, or not filled and signed by the Medical Officer. The sheet goes back to <em>Authorized</em> and the employee is emailed to upload the correct form. A new sick sheet for this employee cannot be authorised until it is accepted.</p>
    <label class="form-label fw-semibold" for="ssFormRejectReason">Reason <span class="text-danger">*</span></label><textarea class="form-control" id="ssFormRejectReason" name="comment" rows="2" maxlength="500" required placeholder="e.g. not the sick sheet form; not signed or stamped by the Medical Officer; unreadable"></textarea>
</div>
<div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-danger"><i class="fa fa-undo me-1"></i>Send back to the employee</button></div>
</form></div></div></div>
<?php endif; ?>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
