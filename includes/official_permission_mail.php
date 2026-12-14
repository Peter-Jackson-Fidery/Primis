<?php
declare(strict_types=1);
/**
 * Staff Permissions > Official Permission: e-mail notifications, each followed by an SMS to the same person.
 *   op_notify($pdo, $permissionId, 'sent'|'returned'|'decided'|'report_attached'|'report_checked'|'cancelled', [...])
 *
 *   sent             (also sent again after corrections)  -> the approver: the HoS/HoU of the section at the employee's work
 *                                                            station, or the RAS for a head of section's own request
 *   returned         (for corrections)                    -> the employee
 *   decided          (Approved / Not approved)            -> the employee
 *   report_attached                                       -> the approver who decided (to check it)
 *   report_checked   (accepted / returned)                -> the employee
 *   cancelled        (while waiting for the HoS/HoU)      -> that HoS/HoU   ($ctx['was'] = the status before cancelling)
 *
 * Uses the Help Desk mail transport and template (settings in config/mail.php) and the shared SMS gateway (config/sms.php,
 * e.g. eGA mGov). Every e-mail / SMS is recorded (sp_official_permission_emails / _sms), sent after the page has been
 * delivered, never sent twice (a dedupe key per request, event, round and person) and retried by the scheduled task.
 * Never throws: a mail problem must not break the official permission flow.
 */
require_once __DIR__ . '/helpdesk_mail.php';
require_once __DIR__ . '/official_permission.php';

function op_mail_url(string $page): string
{
    $t = hd_ticket_url(1);   // same base address as the Help Desk links
    return $t === '' ? '' : substr($t, 0, (int)strrpos($t, '/') + 1) . $page;
}

function op_queue_register(): void
{
    static $registered = false;
    if ($registered) return;
    $registered = true;
    if (PHP_SAPI !== 'cli' && !headers_sent() && ob_get_level() === 0) ob_start();   // hold the output so it can be released before sending
    register_shutdown_function('op_mail_run_queue');
}

/** Record one e-mail and its SMS (same person) and queue both. $round makes a repeated event (e.g. sent again) a new message. */
function op_mail_dispatch(PDO $pdo, int $id, string $event, string $round, string $role, string $toEmail, string $toName, string $subject, array $mail): void
{
    $toEmail = trim($toEmail);
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) return;
    $key = sha1('op|' . $id . '|' . $event . '|' . $round . '|' . strtolower($toEmail));
    try {
        $ins = $pdo->prepare("INSERT IGNORE INTO sp_official_permission_emails (permission_id,event_type,recipient_role,recipient_name,recipient_email,subject,body_html,body_text,dedupe_key,status,attempts) VALUES (?,?,?,?,?,?,?,?,?,'Pending',0)");
        $ins->execute([$id, $event, $role, $toName, $toEmail, mb_substr($subject, 0, 255), $mail[0], $mail[1], $key]);
        if ($ins->rowCount() === 0) return;   // already recorded: never sent twice
        $GLOBALS['__op_mail_queue'][] = (int)$pdo->lastInsertId();
        op_queue_register();
        // the SMS follows the e-mail: same person (found by the e-mail address), same moment
        $ph = $pdo->prepare('SELECT phone_number FROM employees WHERE email_address=? LIMIT 1'); $ph->execute([$toEmail]);
        $phone = hd_sms_normalize((string)$ph->fetchColumn());
        $sms = hd_sms_clean('PRIMIS: ' . trim(preg_replace('/^\[[^\]]*\]\s*/', '', $subject)) . (preg_match('/^\[([^\]]+)\]/', $subject, $no) ? ' (' . $no[1] . ')' : '') . '. Open PRIMIS > Staff Permissions.');
        if ($phone !== '' && $sms !== '') {
            $s = $pdo->prepare("INSERT IGNORE INTO sp_official_permission_sms (permission_id,event_type,recipient_role,recipient_name,recipient_phone,message,dedupe_key,status,attempts) VALUES (?,?,?,?,?,?,?,'Pending',0)");
            $s->execute([$id, $event, $role, $toName, $phone, $sms, sha1('sms|' . $key)]);
            if ($s->rowCount() === 1) $GLOBALS['__op_sms_queue'][] = (int)$pdo->lastInsertId();
        }
    } catch (Throwable $e) { error_log('PRIMIS official permission mail record failed: ' . $e->getMessage()); }
}

function op_mail_run_queue(): void
{
    global $pdo;
    $ids = $GLOBALS['__op_mail_queue'] ?? []; $GLOBALS['__op_mail_queue'] = [];
    $sms = $GLOBALS['__op_sms_queue'] ?? []; $GLOBALS['__op_sms_queue'] = [];
    if ((!$ids && !$sms) || !($pdo instanceof PDO)) return;
    hd_mail_release_browser();
    foreach ($sms as $id) op_send_claimed($pdo, 'sms', (int)$id, "status='Pending'");
    foreach ($ids as $id) op_send_claimed($pdo, 'email', (int)$id, "status='Pending'");
}

/** Claim one stored e-mail / SMS (status Sending) and send it; the outcome is stored. Returns 'Sent' / 'Failed' / 'Skipped' / ''. */
function op_send_claimed(PDO $pdo, string $kind, int $id, string $claimable): string
{
    $table = $kind === 'sms' ? 'sp_official_permission_sms' : 'sp_official_permission_emails';
    try {
        $c = $pdo->prepare("UPDATE $table SET status='Sending' WHERE id=? AND $claimable"); $c->execute([$id]);
        if ($c->rowCount() !== 1) return '';
        $st = $pdo->prepare("SELECT * FROM $table WHERE id=?"); $st->execute([$id]); $m = $st->fetch(PDO::FETCH_ASSOC);
        if (!$m) return '';
        $ready = $kind === 'sms' ? hd_sms_configured() : hd_mail_configured();
        if (!$ready) {
            $pdo->prepare("UPDATE $table SET status='Skipped', last_error=? WHERE id=?")->execute([$kind === 'sms' ? 'SMS is not configured (see config/sms.php)' : 'Mail is not configured (see config/mail.php)', $id]);
            return 'Skipped';
        }
        try {
            if ($kind === 'sms') hd_sms_deliver((string)$m['recipient_phone'], (string)$m['message']);
            else hd_mail_deliver((string)$m['recipient_email'], (string)$m['recipient_name'], (string)$m['subject'], (string)$m['body_html'], (string)$m['body_text']);
            $pdo->prepare("UPDATE $table SET status='Sent', attempts=attempts+1, last_error=NULL, sent_at=NOW() WHERE id=?")->execute([$id]);
            return 'Sent';
        } catch (Throwable $e) {
            $pdo->prepare("UPDATE $table SET status='Failed', attempts=attempts+1, last_error=? WHERE id=?")->execute([mb_substr($e->getMessage(), 0, 240), $id]);
            error_log('PRIMIS official permission ' . $kind . ' send failed (#' . $id . '): ' . $e->getMessage());
            return 'Failed';
        }
    } catch (Throwable $e) { error_log('PRIMIS official permission ' . $kind . ' queue failed: ' . $e->getMessage()); return ''; }
}

/** Retry e-mails and SMS that failed (or were skipped while switched off); used by the scheduled task. Returns [e-mails sent, SMS sent]. */
function op_retry_failed(PDO $pdo, int $limit = 50): array
{
    $out = [0, 0];
    foreach (['email' => ['sp_official_permission_emails', 3, hd_mail_configured()], 'sms' => ['sp_official_permission_sms', 1, hd_sms_configured()]] as $kind => [$table, $days, $ready]) {
        if (!$ready) continue;
        try {
            $ids = $pdo->query("SELECT id FROM $table WHERE (status IN ('Failed','Skipped') OR (status IN ('Pending','Sending') AND created_at < (NOW() - INTERVAL 5 MINUTE))) AND attempts<3 AND created_at > (NOW() - INTERVAL $days DAY) ORDER BY id LIMIT " . (int)$limit)->fetchAll(PDO::FETCH_COLUMN);
            foreach ($ids as $id) if (op_send_claimed($pdo, $kind, (int)$id, "status IN ('Failed','Skipped','Pending','Sending')") === 'Sent') $out[$kind === 'sms' ? 1 : 0]++;
        } catch (Throwable $e) { error_log('PRIMIS official permission retry failed: ' . $e->getMessage()); }
    }
    return $out;
}

/** Active users holding $permission at the employee's work station (never the employee): name, email. */
function op_mail_staff_with(PDO $pdo, string $permission, int $employeeId): array
{
    $q = $pdo->prepare("SELECT DISTINCT e.id, TRIM(CONCAT_WS(' ',e.firstname,NULLIF(e.middlename,''),e.surname)) AS name, e.email_address AS email
        FROM users u JOIN employees e ON e.id=u.employee_id JOIN user_roles ur ON ur.user_id=u.id AND ur.is_active=1 JOIN roles r ON r.id=ur.role_id AND r.is_active=1
        JOIN role_permissions rp ON rp.role_id=r.id AND rp.is_active=1 JOIN permissions p ON p.id=rp.permission_id AND p.is_active=1
        WHERE u.is_active=1 AND p.permission_name=? AND e.id<>? AND e.email_address IS NOT NULL AND e.email_address<>''
          AND e.work_station <=> (SELECT x.work_station FROM employees x WHERE x.id=?)");
    $q->execute([$permission, $employeeId, $employeeId]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** The e-mails (and SMS) of one official permission event. Never throws. */
function op_notify(PDO $pdo, int $id, string $event, array $ctx = []): void
{
    try {
        $r = op_rows($pdo, 'p.id=?', [$id])[0] ?? null;
        if (!$r) return;
        $e = $pdo->prepare('SELECT email_address FROM employees WHERE id=?'); $e->execute([(int)$r['employee_id']]); $empEmail = (string)$e->fetchColumn();
        $no = (string)$r['ref_no']; $who = (string)$r['employee_name'];
        $d = static fn($v, string $f = 'd M Y'): string => $v ? date($f, strtotime((string)$v)) : '';
        $base = ['Reference' => $no, 'Employee' => $who, 'Check number' => (string)$r['check_no'], 'Section/Unit' => (string)$r['department_name'],
            'Purpose' => (string)$r['purpose'], 'Place' => (string)$r['place_to_go'], 'Days requested' => (int)$r['days_requested'] . ' (' . $d($r['start_date']) . ' to ' . $d($r['end_date']) . ')', 'Sponsor' => (string)$r['sponsor']];
        $render = static fn(string $heading, string $intro, array $det, string $page, string $btn, array $extra = []) =>
            hd_mail_render($heading, $intro, $det, op_mail_url($page), $btn, $extra, 'STAFF PERMISSIONS', 'Staff Permissions > Official Permission');
        $toEmployee = fn(string $subject, array $mail, string $round) => op_mail_dispatch($pdo, $id, $event, $round, 'Employee', $empEmail, $who, "[$no] " . $subject, $mail);
        $byRas = !empty($r['ras_decision']) || (string)$r['status'] === OP_ST_RAS || ((int)$r['direct_to_ras'] === 1 && empty($r['hos_decision']));
        // the approver(s): HoS/HoU of the section at the employee's work station, or the RAS
        $approvers = function () use ($pdo, $r, $byRas): array {
            return $byRas ? op_mail_staff_with($pdo, 'approve_hos_official_permission_ras', (int)$r['employee_id'])
                          : ss_section_heads($pdo, (int)$r['employee_department'], (int)$r['employee_id']);
        };
        $toApprovers = function (array $people, string $subject, array $mail, string $round) use ($pdo, $id, $event, $no, $byRas): void {
            foreach ($people as $p) op_mail_dispatch($pdo, $id, $event, $round, $byRas ? 'RAS' : 'HoS/HoU', (string)$p['email'], (string)$p['name'], "[$no] " . $subject, $mail);
        };
        $approverPage = $byRas ? 'official-permission-approve.php' : 'official-permission-recommend.php';

        switch ($event) {
            case 'sent':
                $again = (int)$r['return_count'] > 0;
                $toApprovers($approvers(), ($again ? 'Corrected official permission to approve: ' : 'Official permission to approve: ') . $who,
                    $render($again ? 'Corrected official permission waiting for your decision' : 'Official permission waiting for your decision',
                        $again ? "$who corrected request $no after it was returned and sent it again. Please decide on it." : "$who requested permission to travel outside the work station. Please approve it, refuse it or return it for corrections.",
                        $base + ($again && $r['last_return_reason'] ? ['Earlier reason for return' => (string)$r['last_return_reason']] : []), $approverPage, 'Open the request'),
                    'r' . (int)$r['return_count']);
                break;

            case 'returned':
                $toEmployee('Official permission returned for corrections',
                    $render('Your official permission was returned for corrections', "The " . ($r['return_stage'] ?: 'approver') . " returned request $no to you. Please correct it and send it again.", $base + ['What to correct' => (string)$r['return_reason']], 'official-permission-my.php', 'Correct my request'),
                    'r' . (int)$r['return_count']);
                break;

            case 'decided':
                $ok = (string)$r['status'] === OP_ST_APPROVED;
                $days = $byRas ? $r['ras_days'] : $r['hos_days']; $from = $byRas ? $r['ras_start'] : $r['hos_start']; $to = $byRas ? $r['ras_end'] : $r['hos_end'];
                $det = $base + ['Decision' => $ok ? 'Approved' : 'Not approved', 'Decided by' => (string)($byRas ? $r['ras_name'] : $r['hos_name']) . ($byRas ? ' (RAS)' : ' (HoS/HoU)')]
                     + ($ok && $days ? ['Approved days' => (int)$days . ' (' . $d($from) . ' to ' . $d($to) . ')'] : []) + ['Reason' => (string)($byRas ? $r['ras_reason'] : $r['hos_reason'])];
                $toEmployee($ok ? 'Official permission approved' : 'Official permission not approved',
                    $render($ok ? 'Your official permission has been approved' : 'Your official permission was not approved',
                        $ok ? "Request $no has been approved. Print the signed form. After your trip, attach your report in PRIMIS for checking." : "Request $no was not approved. You can print the signed form for your records.",
                        $det, 'official-permission-my.php', 'Print the form', $ok ? ['Your attendance shows these days as absent until your report is accepted.'] : []),
                    (string)($byRas ? $r['ras_at'] : $r['hos_at']));
                break;

            case 'report_attached':
                $decider = hd_person_by_user($pdo, (int)($byRas ? $r['ras_user_id'] : $r['hos_user_id']));
                $people = $decider && ($decider['email'] ?? '') !== '' ? [$decider] : $approvers();
                $toApprovers($people, 'Official permission report to check: ' . $who,
                    $render('Official permission report waiting to be checked', "$who attached the report of being outside the office for request $no. Please accept it or return it for corrections.", $base, $approverPage, 'Check the report',
                        ['Accepting the report records these days as Official permission in Attendance.']),
                    (string)$r['report_at']);
                break;

            case 'report_checked':
                $ok = (string)$r['report_status'] === OP_RP_ACCEPTED;
                $toEmployee($ok ? 'Official permission report accepted' : 'Official permission report returned',
                    $render($ok ? 'Your report has been accepted' : 'Your report was returned for corrections',
                        $ok ? "The report of request $no was accepted. Attendance now shows these days as Official permission." : "The report of request $no was returned. Please correct it and attach it again.",
                        $base + ($r['report_reason'] ? [$ok ? 'Comment' : 'What to correct' => (string)$r['report_reason']] : []), 'official-permission-my.php', $ok ? 'View my requests' : 'Attach the report again'),
                    (string)$r['report_checked_at']);
                break;

            case 'cancelled':
                if (($ctx['was'] ?? '') !== OP_ST_HOS) break;   // only a request that was waiting for the HoS/HoU concerns anyone
                $toApprovers(ss_section_heads($pdo, (int)$r['employee_department'], (int)$r['employee_id']), 'Official permission cancelled by the employee: ' . $who,
                    $render('Official permission cancelled', "$who cancelled request $no before your decision. No action is needed.", $base, 'official-permission-recommend.php', 'Open the requests'), 'c');
                break;
        }
    } catch (Throwable $e) {
        error_log('PRIMIS official permission notification failed (' . $event . ' #' . $id . '): ' . $e->getMessage());
    }
}
