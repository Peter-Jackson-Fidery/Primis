<?php
declare(strict_types=1);
/**
 * Staff Permissions > Sicksheet: e-mail notifications.
 *   ss_notify($pdo, $sheetId, 'requested'|'change_requested'|'cancelled'|'authorized'|'rejected'|'form_returned'|'ed_recorded', [...])
 * Uses the Help Desk mail transport and template (includes/helpdesk_mail.php, settings in config/mail.php). Every e-mail is
 * recorded in sp_sicksheet_emails and sent after the page has been delivered; a unique dedupe_key per (sheet, event, recipient)
 * means the same notification is never sent twice. Sending never throws: a mail problem must not break the sick sheet flow.
 * The SMS follows the e-mail (sp_sicksheet_sms, gateway in config/sms.php): every e-mail recorded here also sends a short SMS
 * to the same person, at the same moment.
 */
require_once __DIR__ . '/helpdesk_mail.php';
require_once __DIR__ . '/sicksheet.php';
require_once __DIR__ . '/emergency.php';

/** Link to a sicksheet page inside PRIMIS ('' when the public address is unknown). */
function ss_mail_url(string $page): string
{
    $t = hd_ticket_url(1);   // same base address as the Help Desk links
    return $t === '' ? '' : substr($t, 0, (int)strrpos($t, '/') + 1) . $page;
}

/** Record one e-mail and queue it. $sheetId is an emergency report id when $emergency is true. */
function ss_mail_dispatch(PDO $pdo, int $sheetId, string $event, string $role, string $toEmail, string $toName, string $subject, array $mail, bool $emergency = false): void
{
    $toEmail = trim($toEmail);
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) return;
    $key = sha1(($emergency ? 'em' : '') . $sheetId . '|' . $event . '|' . strtolower($toEmail));
    try {
        $ins = $pdo->prepare("INSERT IGNORE INTO sp_sicksheet_emails (sicksheet_id,emergency_id,event_type,recipient_role,recipient_name,recipient_email,subject,body_html,body_text,dedupe_key,status,attempts) VALUES (?,?,?,?,?,?,?,?,?,?,'Pending',0)");
        $ins->execute([$emergency ? null : $sheetId, $emergency ? $sheetId : null, $event, $role, $toName, $toEmail, $subject, $mail[0], $mail[1], $key]);
        if ($ins->rowCount() === 0) return;   // already recorded: never sent twice
        $GLOBALS['__ss_mail_queue'][] = (int)$pdo->lastInsertId();
        ss_queue_register();
        // the SMS follows the e-mail: every e-mail also sends a short SMS to the same person, at the same moment
        $ph = $pdo->prepare('SELECT phone_number FROM employees WHERE email_address=? LIMIT 1'); $ph->execute([$toEmail]);
        ss_sms_dispatch($pdo, $sheetId, $event, $role, (string)$ph->fetchColumn(), $toName, 'PRIMIS: ' . trim(preg_replace('/^\[[^\]]*\]\s*/', '', $subject)) . ($subject !== '' && preg_match('/^\[([^\]]+)\]/', $subject, $no) ? ' (' . $no[1] . ')' : '') . '. Open PRIMIS > Staff Permissions.', $key, $emergency);
    } catch (Throwable $e) { error_log('PRIMIS sicksheet mail record failed: ' . $e->getMessage()); }
}

/** Send this request's queued e-mails and SMS once the page has been delivered to the browser. */
function ss_queue_register(): void
{
    static $registered = false;
    if ($registered) return;
    $registered = true;
    if (PHP_SAPI !== 'cli' && !headers_sent() && ob_get_level() === 0) ob_start();   // hold the output so it can be released before sending
    register_shutdown_function('ss_mail_run_queue');
}

/** Record one SMS (to the same person as an e-mail) and queue it. Uses the shared SMS gateway (config/sms.php, e.g. mGov). */
function ss_sms_dispatch(PDO $pdo, int $sheetId, string $event, string $role, string $phone, string $name, string $message, string $mailKey, bool $emergency): void
{
    $phone = hd_sms_normalize($phone); $message = hd_sms_clean($message);
    if ($phone === '' || $message === '') return;
    try {
        $ins = $pdo->prepare("INSERT IGNORE INTO sp_sicksheet_sms (sicksheet_id,emergency_id,event_type,recipient_role,recipient_name,recipient_phone,message,dedupe_key,status,attempts) VALUES (?,?,?,?,?,?,?,?,'Pending',0)");
        $ins->execute([$emergency ? null : $sheetId, $emergency ? $sheetId : null, $event, $role, $name, $phone, $message, sha1('sms|' . $mailKey)]);
        if ($ins->rowCount() === 0) return;   // already recorded: never sent twice
        $GLOBALS['__ss_sms_queue'][] = (int)$pdo->lastInsertId();
        ss_queue_register();
    } catch (Throwable $e) { error_log('PRIMIS sicksheet sms record failed: ' . $e->getMessage()); }
}

/** Send the stored SMS with this id (already claimed) and store the outcome. */
function ss_sms_attempt(PDO $pdo, int $id): string
{
    $st = $pdo->prepare('SELECT * FROM sp_sicksheet_sms WHERE id=?'); $st->execute([$id]); $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) return 'Failed';
    if (!hd_sms_configured()) {
        $pdo->prepare("UPDATE sp_sicksheet_sms SET status='Skipped', last_error='SMS is not configured (see config/sms.php)' WHERE id=?")->execute([$id]);
        return 'Skipped';
    }
    try {
        hd_sms_deliver((string)$m['recipient_phone'], (string)$m['message']);
        $pdo->prepare("UPDATE sp_sicksheet_sms SET status='Sent', attempts=attempts+1, last_error=NULL, sent_at=NOW() WHERE id=?")->execute([$id]);
        return 'Sent';
    } catch (Throwable $e) {
        $pdo->prepare("UPDATE sp_sicksheet_sms SET status='Failed', attempts=attempts+1, last_error=? WHERE id=?")->execute([mb_substr($e->getMessage(), 0, 240), $id]);
        error_log('PRIMIS sicksheet sms send failed (#' . $id . '): ' . $e->getMessage());
        return 'Failed';
    }
}

/** Retry SMS that failed (or were skipped while SMS was off); used by the scheduled task. Returns how many were sent. */
function ss_sms_retry_failed(PDO $pdo, int $limit = 50): int
{
    if (!hd_sms_configured()) return 0;
    $n = 0;
    try {
        $ids = $pdo->query("SELECT id FROM sp_sicksheet_sms WHERE (status IN ('Failed','Skipped') OR (status IN ('Pending','Sending') AND created_at < (NOW() - INTERVAL 5 MINUTE))) AND attempts<3 AND created_at > (NOW() - INTERVAL 1 DAY) ORDER BY id LIMIT " . (int)$limit)->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $c = $pdo->prepare("UPDATE sp_sicksheet_sms SET status='Sending' WHERE id=? AND status IN ('Failed','Skipped','Pending','Sending')"); $c->execute([(int)$id]);
            if ($c->rowCount() && ss_sms_attempt($pdo, (int)$id) === 'Sent') $n++;
        }
    } catch (Throwable $e) { error_log('PRIMIS sicksheet sms retry failed: ' . $e->getMessage()); }
    return $n;
}

function ss_mail_run_queue(): void
{
    global $pdo;
    $ids = $GLOBALS['__ss_mail_queue'] ?? []; $GLOBALS['__ss_mail_queue'] = [];
    $sms = $GLOBALS['__ss_sms_queue'] ?? []; $GLOBALS['__ss_sms_queue'] = [];
    if ((!$ids && !$sms) || !($pdo instanceof PDO)) return;
    hd_mail_release_browser();
    foreach ($sms as $id) {   // SMS first: the employee is sick and waiting, the SMS reaches people sooner
        try {
            $c = $pdo->prepare("UPDATE sp_sicksheet_sms SET status='Sending' WHERE id=? AND status='Pending'"); $c->execute([$id]);
            if ($c->rowCount() === 1) ss_sms_attempt($pdo, (int)$id);
        } catch (Throwable $e) { error_log('PRIMIS sicksheet sms queue failed: ' . $e->getMessage()); }
    }
    foreach ($ids as $id) {
        try {
            $c = $pdo->prepare("UPDATE sp_sicksheet_emails SET status='Sending' WHERE id=? AND status='Pending'"); $c->execute([$id]);
            if ($c->rowCount() === 1) ss_mail_attempt($pdo, $id);
        } catch (Throwable $e) { error_log('PRIMIS sicksheet mail queue failed: ' . $e->getMessage()); }
    }
}

/** Send the stored e-mail with this id (already claimed) and store the outcome. */
function ss_mail_attempt(PDO $pdo, int $id): string
{
    $st = $pdo->prepare('SELECT * FROM sp_sicksheet_emails WHERE id=?'); $st->execute([$id]); $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) return 'Failed';
    if (!hd_mail_configured()) {
        $pdo->prepare("UPDATE sp_sicksheet_emails SET status='Skipped', last_error='Mail is not configured (see config/mail.php)' WHERE id=?")->execute([$id]);
        return 'Skipped';
    }
    try {
        hd_mail_deliver((string)$m['recipient_email'], (string)$m['recipient_name'], (string)$m['subject'], (string)$m['body_html'], (string)$m['body_text']);
        $pdo->prepare("UPDATE sp_sicksheet_emails SET status='Sent', attempts=attempts+1, last_error=NULL, sent_at=NOW() WHERE id=?")->execute([$id]);
        return 'Sent';
    } catch (Throwable $e) {
        $pdo->prepare("UPDATE sp_sicksheet_emails SET status='Failed', attempts=attempts+1, last_error=? WHERE id=?")->execute([mb_substr($e->getMessage(), 0, 240), $id]);
        error_log('PRIMIS sicksheet mail send failed (#' . $id . '): ' . $e->getMessage());
        return 'Failed';
    }
}

/** Retry e-mails that failed (or were skipped while mail was off); used by the scheduled task. Returns how many were sent. */
function ss_mail_retry_failed(PDO $pdo, int $limit = 50): int
{
    if (!hd_mail_configured()) return 0;
    $n = 0;
    try {
        $ids = $pdo->query("SELECT id FROM sp_sicksheet_emails WHERE (status IN ('Failed','Skipped') OR (status IN ('Pending','Sending') AND created_at < (NOW() - INTERVAL 5 MINUTE))) AND attempts<3 AND created_at > (NOW() - INTERVAL 3 DAY) ORDER BY id LIMIT " . (int)$limit)->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $c = $pdo->prepare("UPDATE sp_sicksheet_emails SET status='Sending' WHERE id=? AND status IN ('Failed','Skipped','Pending','Sending')"); $c->execute([(int)$id]);
            if ($c->rowCount() && ss_mail_attempt($pdo, (int)$id) === 'Sent') $n++;
        }
    } catch (Throwable $e) { error_log('PRIMIS sicksheet mail retry failed: ' . $e->getMessage()); }
    return $n;
}

/** Active users holding this permission who have an e-mail address, at the same work station as the employee the sheet belongs to (never that employee). */
function ss_mail_staff_with(PDO $pdo, string $permission, int $exceptEmployeeId, ?bool $hro = null): array
{
    // $hro: true = only users with the HRO role, false = only users without it (deputy authorisers), null = everyone with the permission
    $isHro = "EXISTS (SELECT 1 FROM user_roles hr JOIN roles hrr ON hrr.id=hr.role_id AND hrr.role='HRO' AND hrr.is_active=1 WHERE hr.user_id=u.id AND hr.is_active=1)";
    $q = $pdo->prepare("SELECT DISTINCT e.id, TRIM(CONCAT_WS(' ',e.firstname,NULLIF(e.middlename,''),e.surname)) AS name, e.email_address AS email
        FROM users u JOIN employees e ON e.id=u.employee_id JOIN user_roles ur ON ur.user_id=u.id AND ur.is_active=1 JOIN roles r ON r.id=ur.role_id AND r.is_active=1
        JOIN role_permissions rp ON rp.role_id=r.id JOIN permissions p ON p.id=rp.permission_id
        WHERE u.is_active=1 AND p.permission_name=? AND e.id<>? AND e.email_address IS NOT NULL AND e.email_address<>''
          AND e.work_station <=> (SELECT x.work_station FROM employees x WHERE x.id=?)" . ($hro === null ? '' : ' AND ' . ($hro ? '' : 'NOT ') . $isHro));
    $q->execute([$permission, $exceptEmployeeId, $exceptEmployeeId]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** Send the e-mails for a sick sheet event. $ctx: 'comment' (reason / HRO comment). Never throws. */
function ss_notify(PDO $pdo, int $sheetId, string $event, array $ctx = []): void
{
    try {
        $r = ss_rows($pdo, 's.id=?', [$sheetId])[0] ?? null;
        if (!$r) return;
        $e = $pdo->prepare('SELECT email_address FROM employees WHERE id=?'); $e->execute([(int)$r['employee_id']]); $empEmail = (string)$e->fetchColumn();
        $no = (string)$r['sheet_no']; $who = trim($r['patient_title'] . ' ' . $r['employee_name']); $empName = (string)$r['employee_name'];
        $fac = $r['facility_name'] . ' (' . $r['facility_type'] . ')';
        $d = fn($v, string $f = 'd M Y, H:i'): string => $v ? date($f, strtotime((string)$v)) : '';
        $comment = trim((string)($ctx['comment'] ?? ''));
        $base = ['Sick sheet number' => $no, 'Employee' => $who, 'Check number' => (string)$r['check_no'], 'Section/Unit' => (string)$r['department_name'], 'Health facility' => $fac, 'Requested' => $d($r['created_at'])];
        if ($r['replaces_no']) $base['Change of facility'] = 'Replaces ' . $r['replaces_no'] . ' (' . $r['replaces_facility'] . ')';
        $render = fn(string $heading, string $intro, array $det, string $page, string $btn, array $extra = []) =>
            hd_mail_render($heading, $intro, $det, ss_mail_url($page), $btn, $extra, 'STAFF PERMISSIONS', 'Staff Permissions > Sicksheet');
        // a form can be returned and not accepted more than once: each round is its own email (the dedupe key includes the round)
        $mailEvent = $event;
        if (in_array($event, ['form_returned', 'form_rejected'], true)) {
            $c = $pdo->prepare("SELECT COUNT(*) FROM sp_sicksheet_history WHERE sicksheet_id=? AND action='Form not accepted'"); $c->execute([$sheetId]);
            if ($n = (int)$c->fetchColumn()) $mailEvent .= '#' . $n;
        }
        if (!empty($ctx['followup'])) $mailEvent = str_replace('followup_', 'fu_', $event) . '#' . (int)$ctx['followup']['id'] . '.' . (int)$ctx['followup']['attempts'];   // one e-mail per visit and per proof
        $toEmployee = fn(string $subject, array $mail) => ss_mail_dispatch($pdo, $sheetId, $mailEvent, 'Employee', $empEmail, $empName, "[$no] " . $subject, $mail);
        $toStaff = function (string $permission, string $role, string $subject, array $mail, ?bool $hro = null) use ($pdo, $sheetId, $mailEvent, $r, $no): void {
            foreach (ss_mail_staff_with($pdo, $permission, (int)$r['employee_id'], $hro) as $p) ss_mail_dispatch($pdo, $sheetId, $mailEvent, $role, (string)$p['email'], (string)$p['name'], "[$no] " . $subject, $mail);
        };

        switch ($event) {
            case 'requested':
            case 'change_requested':
                $chg = $event === 'change_requested';
                $det = $base + [($chg ? 'Reason for the change' : 'Note') => (string)$r['request_note']];
                $toEmployee($chg ? 'Change of facility sent for authorisation' : 'Sick sheet request sent for authorisation',
                    $render($chg ? 'Your change of facility was sent' : 'Your sick sheet request was sent',
                        $chg ? "Your request $no to attend $fac instead was sent to the Human Resource Officer. Sick sheet {$r['replaces_no']} stays valid until the new one is authorised."
                             : "Your sick sheet request $no was sent to the Human Resource Officer for authorisation. You will receive an e-mail when it is authorised.",
                        $det, 'sicksheet-my.php', 'View my sick sheets'));
                $toStaff('authorize_sick_sheet', 'Human Resource Officer', ($chg ? 'Change of facility to authorise: ' : 'Sick sheet to authorise: ') . $who,
                    $render($chg ? 'Change of facility waiting for authorisation' : 'Sick sheet waiting for authorisation',
                        $chg ? "$who asked to attend $fac instead of {$r['replaces_facility']}. Please authorise or reject request $no."
                             : "$who requested a sick sheet to attend $fac. Please authorise or reject request $no.",
                        $det, 'sicksheet-authorization.php', 'Open Authorization'));
                break;

            case 'cancelled':
                $toStaff('authorize_sick_sheet', 'Human Resource Officer', 'Request cancelled by the employee: ' . $who,
                    $render('Sick sheet request cancelled', "$who cancelled request $no before it was authorised. No action is needed.", $base + ['Reason' => $comment], 'sicksheet-authorization.php', 'Open Authorization'));
                break;

            case 'authorized':
                $det = $base + ['Authorised by' => (string)$r['authorized_by_name'], 'Authorised on' => $d($r['authorized_at']), 'Valid until' => $d($r['valid_until'], 'd M Y'), 'Comment' => $comment];
                $toEmployee('Sick sheet authorised',
                    $render('Your sick sheet has been authorised', "Sick sheet $no has been authorised. Print the form, take it to $fac, and upload the completed form in PRIMIS after treatment.", $det, 'sicksheet-my.php', 'Print my sick sheet',
                        array_merge(['The sick sheet is valid until ' . $d($r['valid_until'], 'd M Y') . '.'], $r['replaces_no'] ? ['Sick sheet ' . $r['replaces_no'] . ' has been replaced by this one and can no longer be used.'] : [])));
                break;

            case 'rejected':
                $toEmployee('Sick sheet not authorised',
                    $render('Your sick sheet was not authorised', "Sick sheet request $no was not authorised by the Human Resource Officer.", $base + ['Reason' => $comment], 'sicksheet-my.php', 'View my sick sheets',
                        $r['replaces_no'] ? ['Your sick sheet ' . $r['replaces_no'] . ' (' . $r['replaces_facility'] . ') stays valid.'] : []));
                break;

            case 'form_returned':
                $toStaff('record_excuse_duty', 'Human Resource Officer', 'Completed form returned: ' . $who,
                    $render('Completed sick sheet form returned', "$who uploaded the completed form of sick sheet $no. Please record the medical outcome granted by the Medical Officer.", $base + ['Form returned' => $d($r['form_returned_at'])], 'sicksheet-excuse-duty.php', 'Open Excuse Duty'));
                break;

            case 'reminder':    // unsigned for 2 working hours: the employee is sick and waiting
            case 'escalated':   // 4 working hours: urgent second reminder (only the HRO signs)
                $wait = ss_wait_text((int)($ctx['wait'] ?? 0), $pdo);
                $mail = $render(($event === 'escalated' ? 'URGENT: ' : '') . 'Sick sheet still waiting for authorisation', "$who requested sick sheet $no and has been waiting $wait (working time). The employee cannot go for treatment until it is signed, so please authorise or reject it now.", $base + ['Waiting' => $wait], 'sicksheet-authorization.php', 'Open Authorization');
                $toStaff('authorize_sick_sheet', 'Human Resource Officer', ($event === 'escalated' ? 'URGENT - sick sheet waiting ' : 'Sick sheet waiting ') . $wait . ' for authorisation: ' . $who, $mail, true);
                break;

            case 'followup_submitted':
                $day = date('d M Y', strtotime((string)($ctx['followup']['attended_date'] ?: $ctx['followup']['visit_date'])));
                $toStaff('record_excuse_duty', 'Human Resource Officer', 'Follow-up proof to check: ' . $who,
                    $render('Follow-up visit proof submitted', "$who uploaded proof of the follow-up visit of $day. Please check it: accepting makes that day Sick leave.", $base + ['Visit day' => $day], 'sicksheet-excuse-duty.php', 'Open Excuse Duty'));
                break;

            case 'followup_accepted':
                $day = date('d M Y', strtotime((string)($ctx['followup']['attended_date'] ?: $ctx['followup']['visit_date'])));
                $fv = $ctx['followup']; $granted = ss_followup_outcome($fv);
                $toEmployee('Follow-up outcome recorded', $render('Your follow-up outcome has been recorded', "The proof of your follow-up visit of $day was accepted and that day is Sick leave.", $base + ['Visit day' => $day, 'Granted at this visit' => $granted] + (!empty($fv['ed_restriction']) ? ['Restriction' => (string)$fv['ed_restriction']] : []) + ['Comment' => $comment], 'sicksheet-my.php', 'View my sick sheets'));
                if (in_array($fv['ed_type'] ?? '', ['light', 'excuse'], true)) {   // the head of section gives out the work, as at the first visit
                    $light = $fv['ed_type'] === 'light'; $back = date('d M Y', strtotime($fv['ed_end'] . ' +1 day'));
                    $mail = $render($light ? 'A member of your section is on light duty' : 'A member of your section is on excuse duty',
                        $light ? "$who comes to work but must only be given lighter tasks, as the Medical Officer instructed at a follow-up visit. Please confirm on Section Duty that you have seen it." : "$who is away on excuse duty granted by the Medical Officer at a follow-up visit and resumes duty on $back.",
                        ['Sick sheet number' => $no, 'Employee' => $who, 'Check number' => (string)$r['check_no'], 'Outcome' => $granted] + ($light ? ['Restriction' => (string)$fv['ed_restriction']] : []) + ['Resumes full duty on' => $back],
                        'sicksheet-section.php', 'Open Section Duty', ['The medical details stay private: only the dates and the work restriction are shared with you.']);
                    foreach (ss_section_heads($pdo, (int)$r['employee_department'], (int)$r['employee_id']) as $h)
                        ss_mail_dispatch($pdo, $sheetId, $mailEvent . '_h', 'Head of section', (string)$h['email'], (string)$h['name'], "[$no] " . ($light ? 'Light duty: ' : 'Excuse duty: ') . $who, $mail);
                }
                break;

            case 'followup_rejected':
                $day = date('d M Y', strtotime((string)($ctx['followup']['attended_date'] ?: $ctx['followup']['visit_date'])));
                $toEmployee('Follow-up proof not accepted', $render('Your follow-up proof was not accepted', "The proof of your follow-up visit of $day was not accepted, so that day counts as absent. You can upload a correct proof.", $base + ['Visit day' => $day, 'Reason' => $comment], 'sicksheet-my.php', 'Upload the correct proof'));
                break;

            case 'form_rejected':
                $toEmployee('Uploaded form not accepted',
                    $render('Your uploaded form was not accepted', "The Human Resource Officer could not accept the form you uploaded for sick sheet $no. Please upload the sick sheet form completed and signed by the Medical Officer at $fac.", $base + ['Reason' => $comment], 'sicksheet-my.php', 'Upload the correct form',
                        ['The sick sheet stays valid until ' . $d($r['valid_until'], 'd M Y') . '. A new sick sheet cannot be authorised until this form is accepted.']));
                break;

            case 'ed_recorded':
                $toEmployee(['light' => 'Light duty recorded', 'none' => 'Fit to resume recorded'][$r['ed_type']] ?? 'Excuse duty recorded',
                    $render(['light' => 'Your light duty has been recorded', 'none' => 'Your sick sheet outcome has been recorded'][$r['ed_type']] ?? 'Your excuse duty has been recorded', "The Human Resource Officer recorded the outcome of sick sheet $no. The sick sheet is now completed.", $base + ['Outcome' => ss_ed_text($r)] + ($r['ed_restriction'] ? ['Restriction' => (string)$r['ed_restriction']] : []) + ['Comment' => $comment], 'sicksheet-my.php', 'View my sick sheets'));
                // the head of section gives out the work: he/she must know who is away (excuse duty) or on lighter tasks (light duty)
                if (in_array($r['ed_type'], ['light', 'excuse'], true)) {
                    $light = $r['ed_type'] === 'light';
                    $mail = $render($light ? 'A member of your section is on light duty' : 'A member of your section is on excuse duty',
                        $light ? "$who comes to work but must only be given lighter tasks, as the Medical Officer instructed. Please confirm on Section Duty that you have seen it."
                               : "$who is away on excuse duty granted by the Medical Officer and resumes duty on " . date('d M Y', strtotime($r['ed_end'] . ' +1 day')) . '.',
                        ['Sick sheet number' => $no, 'Employee' => $who, 'Check number' => (string)$r['check_no'], 'Outcome' => ss_ed_text($r)] + ($light ? ['Restriction' => (string)$r['ed_restriction']] : []) + ['Resumes full duty on' => date('d M Y', strtotime($r['ed_end'] . ' +1 day'))],
                        'sicksheet-section.php', 'Open Section Duty', ['The medical details stay private: only the dates and the work restriction are shared with you.']);
                    foreach (ss_section_heads($pdo, (int)$r['employee_department'], (int)$r['employee_id']) as $h)
                        ss_mail_dispatch($pdo, $sheetId, $mailEvent . '_head', 'Head of section', (string)$h['email'], (string)$h['name'], "[$no] " . ($light ? 'Light duty: ' : 'Excuse duty: ') . $who, $mail);
                }
                break;
        }
    } catch (Throwable $e) {
        error_log('PRIMIS sicksheet notification failed (' . $event . ' #' . $sheetId . '): ' . $e->getMessage());
    }
}

/** E-mails of an emergency treatment report: 'reported'|'submitted'|'accepted'|'resend'|'not_accepted'. $ctx: 'comment'. Never throws. */
function em_notify(PDO $pdo, int $id, string $event, array $ctx = []): void
{
    try {
        $r = em_rows($pdo, 'm.id=?', [$id])[0] ?? null;
        if (!$r) return;
        $no = (string)$r['ref_no']; $who = (string)$r['employee_name']; $fac = $r['facility_name'] . ' (' . $r['facility_type'] . ')';
        $comment = trim((string)($ctx['comment'] ?? ''));
        $base = ['Reference' => $no, 'Employee' => $who, 'Check number' => (string)$r['check_no'], 'Section/Unit' => (string)$r['department_name'], 'Health facility' => $fac, 'Days away (reported)' => em_days($r['from_date'], $r['to_date']),
            'Document type' => EM_DOC_TYPES[(string)$r['document_type']] ?? '-', 'Employer informed' => date('d M Y', strtotime((string)$r['notice_date'])) . ($r['late'] ? ' (LATE NOTICE)' : '')];
        if (in_array($event, ['reported', 'submitted'], true) && (int)$r['count_12m'] >= EM_FREQUENT) $base['Warning'] = 'Emergency number ' . (int)$r['count_12m'] . ' of this employee in 12 months';
        $render = fn(string $heading, string $intro, array $det, string $btn, array $extra = []) =>
            hd_mail_render($heading, $intro, $det, ss_mail_url('sicksheet-emergency.php'), $btn, $extra, 'STAFF PERMISSIONS', 'Staff Permissions > Sicksheet > Emergency Treatment');
        // a document can be sent back and submitted again: each round is its own e-mail
        $c = $pdo->prepare("SELECT COUNT(*) FROM sp_emergency_history WHERE emergency_id=? AND action='Document not accepted'"); $c->execute([$id]);
        $mailEvent = 'em_' . $event . (($n = (int)$c->fetchColumn()) && in_array($event, ['submitted', 'resend'], true) ? '#' . $n : '');
        $toEmployee = fn(string $subject, array $mail) => ss_mail_dispatch($pdo, $id, $mailEvent, 'Employee', (string)$r['email_address'], $who, "[$no] " . $subject, $mail, true);
        $toHro = function (string $subject, array $mail) use ($pdo, $id, $mailEvent, $r, $no): void {
            foreach (ss_mail_staff_with($pdo, 'record_emergency_treatment', (int)$r['employee_id']) as $p) ss_mail_dispatch($pdo, $id, $mailEvent, 'Human Resource Officer', (string)$p['email'], (string)$p['name'], "[$no] " . $subject, $mail, true);
        };
        $due = date('d M Y', strtotime((string)$r['document_due']));
        switch ($event) {
            case 'reported':
                $toHro('Emergency treatment reported: ' . $who, $render('Emergency treatment reported', "Emergency treatment of $who was reported" . ($r['reported_by_employee'] && (int)$r['reported_by_employee'] !== (int)$r['employee_id'] ? ' by ' . $r['reported_by_name'] : '') . '. The days count as absent until the hospital document is accepted.', $base + ['What happened' => (string)$r['description'], 'Document due by' => $due], 'Open Emergency Treatment'));
                if ((int)($r['reported_by_employee'] ?? 0) !== (int)$r['employee_id'])
                    $toEmployee('Emergency treatment reported for you', $render('Your emergency treatment was reported', "The Human Resource Officer reported your emergency treatment ($no). Upload the hospital document (admission note, discharge summary or medical certificate) by $due.", $base, 'Upload the hospital document', ['Until the document is accepted, the days count as absent.']));
                break;
            case 'submitted':
                $toHro('Hospital document to check: ' . $who, $render('Hospital document submitted', "$who uploaded the hospital document of emergency report $no. Please check it and accept the days as Sick leave or not.", $base, 'Check the document'));
                break;
            case 'accepted':
                $toEmployee('Hospital document accepted', $render('Your hospital document was accepted', "The days of emergency report $no are now Sick leave in Attendance.", $base + ['Accepted as Sick leave' => em_days($r['accepted_from'], $r['accepted_to']), 'Comment' => $comment], 'View my reports'));
                break;
            case 'resend':
                $toEmployee('Hospital document not accepted: upload the correct one', $render('Upload the correct hospital document', "The Human Resource Officer could not accept the document of emergency report $no. Please upload the correct hospital document by $due.", $base + ['Reason' => $comment], 'Upload the hospital document', ['Until it is accepted, the days count as absent.']));
                break;
            case 'sicksheet_required':
                $toEmployee('Not an emergency: a sick sheet was required', $render('Your emergency report was not accepted', "The Human Resource Officer found that emergency report $no was planned treatment, not an emergency. Planned treatment needs a sick sheet requested in PRIMIS and signed by the Human Resource Officer before the visit. The days count as absent.", $base + ['Reason' => $comment], 'View my reports', ['Next time, request a sick sheet first (Staff Permissions > Sicksheet > My Sick Sheets).']));
                break;
            case 'not_accepted':
                $toEmployee('Emergency report not accepted', $render('Your emergency report was not accepted', "The Human Resource Officer closed emergency report $no as not accepted: there is no valid proof of treatment, so the days count as absent.", $base + ['Reason' => $comment], 'View my reports'));
                break;
        }
    } catch (Throwable $e) {
        error_log('PRIMIS emergency notification failed (' . $event . ' #' . $id . '): ' . $e->getMessage());
    }
}
