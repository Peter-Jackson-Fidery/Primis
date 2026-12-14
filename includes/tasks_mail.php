<?php
declare(strict_types=1);
/**
 * Tasks Management: e-mail notifications for fund requests and implementation reports - as FEW as possible.
 *
 *   tm_notify($pdo, 'request'|'report', $event, $toStatus, $taskCodes, $actorUserId, $comment)   (after every workflow action)
 *   tm_deadline_fallback($pdo)                                                                 (scheduled task)
 *
 * A person is e-mailed when his/her BATCH is complete, not each time one item moves (the notification bell still shows every
 * waiting item live). Milestone e-mails are sent once per month (and per department where it applies): the row in
 * tasksmis_email_milestones is written first, so a milestone can never be e-mailed twice.
 *
 *   Fund requests                                   e-mail to                     when
 *     1  Budget Officer submits                     HoS/HoU of the department     once per department: no Draft left, at least one submitted
 *                                                                                 (fallback: at the task deadline, if requests wait for HoS/HoU)
 *     2  HoS/HoU forwards                           AAS PC                        once per month: no department has a request left before AAS PC
 *                                                                                 (fallback: 48 hours after the task deadline, naming who is missing)
 *     3  HoS/HoU returns                            Budget Officer of the dept    each return action (one e-mail)
 *     4  AAS PC forwards                            RAS                           once per month: AAS PC has nothing left
 *     5  AAS PC returns                             HoS/HoU of the department     each return action
 *     6  RAS forwards to the Chief Accountant       Chief Accountant              once per month: RAS has nothing left
 *                                                   Budget Officer of the dept    once per department: all its requests approved
 *     7  RAS returns                                AAS PC                        each return action
 *     8  Fully paid                                 Budget Officer of the dept    once per department: all its requests paid
 *   Implementation reports
 *     R1 Budget Officer submits                     HoS/HoU of the department     once per department: no Draft left, every paid task reported
 *     R2 HoS/HoU forwards                           AAS PC                        once per month: every department has sent at least one report
 *     R3 AAS PC forwards                            RAS                           once per month: AAS PC has nothing left
 *     R4 RAS approves                               Budget Officer of the dept    once per department: all its reports approved
 *     R5 any return                                 whoever it goes back to       each return action
 *   After a return, when the corrected items are sent on, the next person gets ONE "sent again after correction" e-mail.
 *
 * Uses the Help Desk mail transport and template (includes/helpdesk_mail.php, settings in config/mail.php). Every e-mail is
 * recorded in tasksmis_emails and sent after the page has been delivered; failures are retried by the scheduled task.
 * Never throws: a mail problem must never break the workflow.
 */
require_once __DIR__ . '/helpdesk_mail.php';

const TM_AAS_FALLBACK_HOURS = 48;   // rule 2 fallback: hours after the task deadline

/* ------------------------------------------------------------------ recording and sending */

/** Link to a Tasks Management page inside PRIMIS ('' when the public address is unknown). */
function tm_mail_url(string $page): string
{
    $t = hd_ticket_url(1);   // same base address as the Help Desk links
    return $t === '' ? '' : substr($t, 0, (int)strrpos($t, '/') + 1) . $page;
}

/** Record one e-mail and queue it for sending once the page has been delivered. */
function tm_mail_dispatch(PDO $pdo, string $kind, string $event, array $codes, string $role, string $toEmail, string $toName, string $subject, array $mail, string $batch, int $actor): void
{
    $toEmail = trim($toEmail);
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) return;
    $key = sha1($batch . '|' . strtolower($toEmail));
    try {
        $ins = $pdo->prepare("INSERT IGNORE INTO tasksmis_emails (kind,event_type,task_codes,recipient_role,recipient_name,recipient_email,subject,body_html,body_text,dedupe_key,status,attempts,created_by) VALUES (?,?,?,?,?,?,?,?,?,?,'Pending',0,?)");
        $ins->execute([$kind, $event, implode(',', $codes), $role, $toName, $toEmail, mb_substr($subject, 0, 255), $mail[0], $mail[1], $key, $actor > 0 ? $actor : null]);
        if ($ins->rowCount() === 0) return;   // already recorded: never sent twice
        $GLOBALS['__tm_mail_queue'][] = (int)$pdo->lastInsertId();
        tm_queue_register();
    } catch (Throwable $e) { error_log('PRIMIS tasks mail record failed: ' . $e->getMessage()); }
}

/** Send this request's queued e-mails and SMS once the page has been delivered to the browser. */
function tm_queue_register(): void
{
    static $registered = false;
    if ($registered) return;
    $registered = true;
    if (PHP_SAPI !== 'cli' && !headers_sent() && ob_get_level() === 0) ob_start();   // hold the output so it can be released before sending
    register_shutdown_function('tm_mail_run_queue');
}

function tm_mail_run_queue(): void
{
    global $pdo;
    $ids = $GLOBALS['__tm_mail_queue'] ?? []; $GLOBALS['__tm_mail_queue'] = [];
    $sms = $GLOBALS['__tm_sms_queue'] ?? []; $GLOBALS['__tm_sms_queue'] = [];
    if ((!$ids && !$sms) || !($pdo instanceof PDO)) return;
    hd_mail_release_browser();
    foreach ($sms as $id) {   // SMS first: they are short and reach people sooner
        try {
            $c = $pdo->prepare("UPDATE tasksmis_sms SET status='Sending' WHERE id=? AND status='Pending'"); $c->execute([$id]);
            if ($c->rowCount() === 1) tm_sms_attempt($pdo, (int)$id);
        } catch (Throwable $e) { error_log('PRIMIS tasks sms queue failed: ' . $e->getMessage()); }
    }
    foreach ($ids as $id) {
        try {
            $c = $pdo->prepare("UPDATE tasksmis_emails SET status='Sending' WHERE id=? AND status='Pending'"); $c->execute([$id]);
            if ($c->rowCount() === 1) tm_mail_attempt($pdo, $id);
        } catch (Throwable $e) { error_log('PRIMIS tasks mail queue failed: ' . $e->getMessage()); }
    }
}

/** Send the stored e-mail with this id (already claimed) and store the outcome. */
function tm_mail_attempt(PDO $pdo, int $id): string
{
    $st = $pdo->prepare('SELECT * FROM tasksmis_emails WHERE id=?'); $st->execute([$id]); $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) return 'Failed';
    if (!hd_mail_configured()) {
        $pdo->prepare("UPDATE tasksmis_emails SET status='Skipped', last_error='Mail is not configured (see config/mail.php)' WHERE id=?")->execute([$id]);
        return 'Skipped';
    }
    try {
        hd_mail_deliver((string)$m['recipient_email'], (string)$m['recipient_name'], (string)$m['subject'], (string)$m['body_html'], (string)$m['body_text']);
        $pdo->prepare("UPDATE tasksmis_emails SET status='Sent', attempts=attempts+1, last_error=NULL, sent_at=NOW() WHERE id=?")->execute([$id]);
        return 'Sent';
    } catch (Throwable $e) {
        $pdo->prepare("UPDATE tasksmis_emails SET status='Failed', attempts=attempts+1, last_error=? WHERE id=?")->execute([mb_substr($e->getMessage(), 0, 240), $id]);
        error_log('PRIMIS tasks mail send failed (#' . $id . '): ' . $e->getMessage());
        return 'Failed';
    }
}

/** Retry e-mails that failed (or were skipped while mail was off); used by the scheduled task. Returns how many were sent. */
function tm_mail_retry_failed(PDO $pdo, int $limit = 50): int
{
    if (!hd_mail_configured()) return 0;
    $n = 0;
    try {
        $ids = $pdo->query("SELECT id FROM tasksmis_emails WHERE (status IN ('Failed','Skipped') OR (status IN ('Pending','Sending') AND created_at < (NOW() - INTERVAL 5 MINUTE))) AND attempts<3 AND created_at > (NOW() - INTERVAL 3 DAY) ORDER BY id LIMIT " . (int)$limit)->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $c = $pdo->prepare("UPDATE tasksmis_emails SET status='Sending' WHERE id=? AND status IN ('Failed','Skipped','Pending','Sending')"); $c->execute([(int)$id]);
            if ($c->rowCount() && tm_mail_attempt($pdo, (int)$id) === 'Sent') $n++;
        }
    } catch (Throwable $e) { error_log('PRIMIS tasks mail retry failed: ' . $e->getMessage()); }
    return $n;
}

/* ------------------------------------------------------------------ SMS (follows the e-mail) */

/** Record one SMS (sent to the same person as an e-mail) and queue it. Uses the shared SMS gateway (config/sms.php). */
function tm_sms_dispatch(PDO $pdo, string $kind, string $event, array $codes, string $role, string $phone, string $name, string $message, string $batch, int $actor): void
{
    $phone = hd_sms_normalize($phone); $message = hd_sms_clean($message);
    if ($phone === '' || $message === '') return;
    try {
        $ins = $pdo->prepare("INSERT IGNORE INTO tasksmis_sms (kind,event_type,task_codes,recipient_role,recipient_name,recipient_phone,message,dedupe_key,status,attempts,created_by) VALUES (?,?,?,?,?,?,?,?,'Pending',0,?)");
        $ins->execute([$kind, $event, implode(',', $codes), $role, $name, $phone, $message, sha1('sms|' . $batch . '|' . $phone), $actor > 0 ? $actor : null]);
        if ($ins->rowCount() === 0) return;   // already recorded: never sent twice
        $GLOBALS['__tm_sms_queue'][] = (int)$pdo->lastInsertId();
        tm_queue_register();
    } catch (Throwable $e) { error_log('PRIMIS tasks sms record failed: ' . $e->getMessage()); }
}

/** Send the stored SMS with this id (already claimed) and store the outcome. */
function tm_sms_attempt(PDO $pdo, int $id): string
{
    $st = $pdo->prepare('SELECT * FROM tasksmis_sms WHERE id=?'); $st->execute([$id]); $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) return 'Failed';
    if (!hd_sms_configured()) {
        $pdo->prepare("UPDATE tasksmis_sms SET status='Skipped', last_error='SMS is not configured (see config/sms.php)' WHERE id=?")->execute([$id]);
        return 'Skipped';
    }
    try {
        hd_sms_deliver((string)$m['recipient_phone'], (string)$m['message']);
        $pdo->prepare("UPDATE tasksmis_sms SET status='Sent', attempts=attempts+1, last_error=NULL, sent_at=NOW() WHERE id=?")->execute([$id]);
        return 'Sent';
    } catch (Throwable $e) {
        $pdo->prepare("UPDATE tasksmis_sms SET status='Failed', attempts=attempts+1, last_error=? WHERE id=?")->execute([mb_substr($e->getMessage(), 0, 240), $id]);
        error_log('PRIMIS tasks sms send failed (#' . $id . '): ' . $e->getMessage());
        return 'Failed';
    }
}

/** Retry SMS that failed (or were skipped while SMS was off); used by the scheduled task. Returns how many were sent. */
function tm_sms_retry_failed(PDO $pdo, int $limit = 50): int
{
    if (!hd_sms_configured()) return 0;
    $n = 0;
    try {
        $ids = $pdo->query("SELECT id FROM tasksmis_sms WHERE (status IN ('Failed','Skipped') OR (status IN ('Pending','Sending') AND created_at < (NOW() - INTERVAL 5 MINUTE))) AND attempts<3 AND created_at > (NOW() - INTERVAL 1 DAY) ORDER BY id LIMIT " . (int)$limit)->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $c = $pdo->prepare("UPDATE tasksmis_sms SET status='Sending' WHERE id=? AND status IN ('Failed','Skipped','Pending','Sending')"); $c->execute([(int)$id]);
            if ($c->rowCount() && tm_sms_attempt($pdo, (int)$id) === 'Sent') $n++;
        }
    } catch (Throwable $e) { error_log('PRIMIS tasks sms retry failed: ' . $e->getMessage()); }
    return $n;
}

/* ------------------------------------------------------------------ who and what */

/**
 * Active users holding $permission (through an active role) who have an e-mail address. $dept > 0: only that department's
 * staff (Budget Officer, HoS/HoU); 0: everyone (AAS PC, RAS, Chief Accountant). Never the user who acted.
 */
function tm_people(PDO $pdo, string $permission, int $dept, int $exceptUser): array
{
    $q = $pdo->prepare("SELECT DISTINCT u.id, TRIM(CONCAT_WS(' ',e.firstname,NULLIF(e.middlename,''),e.surname)) AS name, e.email_address AS email, e.phone_number AS phone, e.department
        FROM users u JOIN employees e ON e.id=u.employee_id
        JOIN user_roles ur ON ur.user_id=u.id AND ur.is_active=1 JOIN roles r ON r.id=ur.role_id AND r.is_active=1
        JOIN role_permissions rp ON rp.role_id=r.id AND rp.is_active=1 JOIN permissions p ON p.id=rp.permission_id AND p.is_active=1
        WHERE u.is_active=1 AND e.is_active=1 AND p.permission_name=? AND u.id<>? AND e.email_address IS NOT NULL AND e.email_address<>''" . ($dept > 0 ? ' AND e.department=?' : ''));
    $q->execute(array_merge([$permission, $exceptUser], $dept > 0 ? [$dept] : []));
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

/** One row per task code: task, department, financial year, month and the fund amounts (sum of its budget lines), plus the report's completion. */
function tm_rows(PDO $pdo, array $codes): array
{
    $out = [];
    foreach (array_chunk(array_values(array_unique($codes)), 400) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $q = $pdo->prepare("SELECT t.task_code, MAX(t.task) AS task, MAX(t.department) AS dept, MAX(d.name) AS dept_name, MAX(d.abbreviation) AS dept_abbr, MAX(t.financial_year) AS fy, MAX(t.month) AS m, MAX(t.year) AS y,
                SUM(t.amount_requested) AS req, SUM(t.analyzed_fund) AS ana, SUM(t.approved_fund) AS app, SUM(t.disbursed_fund) AS paid,
                (SELECT MAX(r.percentage) FROM tasksmis_implementation_reports r WHERE r.task_code=t.task_code) AS pct
            FROM tasksmis_tasks t LEFT JOIN departments d ON d.id=t.department WHERE t.task_code IN ($in) GROUP BY t.task_code ORDER BY MAX(d.name), t.task_code");
        $q->execute($chunk);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['task_code']] = $r;
    }
    return $out;
}

/** The event of a move to status $to from $from (statuses are numbered in workflow order): back = returned, the final stage = approved/paid. */
function tm_event(string $kind, int $to, array $from): string
{
    if ($from && $to < min($from)) return 'returned';
    if ($kind === 'request') return $to === TASK_ST_PAID ? 'paid' : ($to === TASK_ST_UNDER_PAYMENT ? 'approved' : ($to === TASK_ST_UNDER_REVIEW && $from === [TASK_ST_DRAFT] ? 'submitted' : 'forwarded'));
    return $to === IMP_ST_APPROVED ? 'approved' : ($to === IMP_ST_UNDER_REVIEW && $from === [IMP_ST_DRAFT] ? 'submitted' : 'forwarded');
}

/** [recipient label, permission, per department?, page, button] of each recipient group. */
function tm_route(string $name): array
{
    return [
        'req_bo'      => ['Budget Officer', 'submit_fund_requests_to_hos', true, 'task-creation.php', 'Open Fund Requests'],
        'req_bo_impl' => ['Budget Officer', 'submit_fund_requests_to_hos', true, 'implementation-creation.php', 'Open Implementation Reports'],
        'req_hos'     => ['HoS/HoU', 'review_fund_requests', true, 'task-review.php', 'Open Fund Review'],
        'req_aas'     => ['AAS PC', 'analyze_fund_requests', false, 'task-analysis.php', 'Open Fund Analysis'],
        'req_ras'     => ['RAS', 'approve_fund_requests', false, 'task-approval.php', 'Open Fund Approval'],
        'req_ca'      => ['Chief Accountant', 'update_payment_details', false, 'task-payment.php', 'Open Fund Payment'],
        'rep_bo'      => ['Budget Officer', 'submit_implementation_report_to_hos', true, 'implementation-creation.php', 'Open Implementation Reports'],
        'rep_hos'     => ['HoS/HoU', 'review_implementation_report', true, 'implementation-review.php', 'Open Report Review'],
        'rep_aas'     => ['AAS PC', 'analyze_implementation_report', false, 'implementation-analysis.php', 'Open Report Analysis'],
        'rep_ras'     => ['RAS', 'approve_implementation_report', false, 'implementation-approval.php', 'Open Report Approval'],
    ][$name];
}

/* ------------------------------------------------------------------ the state of a month */

/** Fund requests per status (distinct requests) for a month; $dept 0 = all departments. Keys 1..9. */
function tm_req_counts(PDO $pdo, int $fy, int $m, int $y, int $dept = 0): array
{
    $q = $pdo->prepare('SELECT request_status, COUNT(DISTINCT task_code) FROM tasksmis_tasks WHERE financial_year=? AND month=? AND year=?' . ($dept > 0 ? ' AND department=?' : '') . ' GROUP BY request_status');
    $q->execute(array_merge([$fy, $m, $y], $dept > 0 ? [$dept] : []));
    return array_replace(array_fill(1, 9, 0), array_map('intval', $q->fetchAll(PDO::FETCH_KEY_PAIR)));
}
function tm_req_codes(PDO $pdo, int $fy, int $m, int $y, int $dept, array $statuses): array
{
    $in = implode(',', array_map('intval', $statuses));
    $q = $pdo->prepare("SELECT DISTINCT task_code FROM tasksmis_tasks WHERE financial_year=? AND month=? AND year=? AND request_status IN ($in)" . ($dept > 0 ? ' AND department=?' : ''));
    $q->execute(array_merge([$fy, $m, $y], $dept > 0 ? [$dept] : []));
    return $q->fetchAll(PDO::FETCH_COLUMN);
}
/** Implementation reports per status for a month (keys 1..7) plus 'missing' = paid / under-payment tasks that have no report yet. */
function tm_rep_counts(PDO $pdo, int $fy, int $m, int $y, int $dept = 0): array
{
    $w = 't.financial_year=? AND t.month=? AND t.year=?' . ($dept > 0 ? ' AND t.department=?' : ''); $a = array_merge([$fy, $m, $y], $dept > 0 ? [$dept] : []);
    $q = $pdo->prepare("SELECT r.status_id, COUNT(DISTINCT r.id) FROM tasksmis_implementation_reports r JOIN tasksmis_tasks t ON t.task_code=r.task_code WHERE $w GROUP BY r.status_id"); $q->execute($a);
    $c = array_replace(array_fill(1, 7, 0), array_map('intval', $q->fetchAll(PDO::FETCH_KEY_PAIR)));
    $q = $pdo->prepare("SELECT COUNT(DISTINCT t.task_code) FROM tasksmis_tasks t WHERE $w AND t.request_status>=" . TASK_ST_UNDER_PAYMENT . " AND NOT EXISTS (SELECT 1 FROM tasksmis_implementation_reports r WHERE r.task_code=t.task_code)"); $q->execute($a);
    $c['missing'] = (int)$q->fetchColumn();
    return $c;
}
function tm_rep_codes(PDO $pdo, int $fy, int $m, int $y, int $dept, array $statuses): array
{
    $in = implode(',', array_map('intval', $statuses));
    $q = $pdo->prepare("SELECT DISTINCT r.task_code FROM tasksmis_implementation_reports r JOIN tasksmis_tasks t ON t.task_code=r.task_code WHERE t.financial_year=? AND t.month=? AND t.year=? AND r.status_id IN ($in)" . ($dept > 0 ? ' AND t.department=?' : ''));
    $q->execute(array_merge([$fy, $m, $y], $dept > 0 ? [$dept] : []));
    return $q->fetchAll(PDO::FETCH_COLUMN);
}
function tm_sum(array $counts, array $statuses): int { $n = 0; foreach ($statuses as $s) $n += (int)($counts[$s] ?? 0); return $n; }

/** The task deadline of a month (null when none is configured). After it no request can be created or submitted. */
function tm_deadline(PDO $pdo, int $m, int $y): ?int
{
    $q = $pdo->prepare('SELECT task_deadline FROM tasksmis_month WHERE `month`=? AND `year`=? ORDER BY id DESC LIMIT 1'); $q->execute([$m, $y]);
    $v = $q->fetchColumn();
    return $v ? (strtotime((string)$v) ?: null) : null;
}
/** No Draft can still be submitted: none left, or the deadline has passed (the Drafts left can never move). */
function tm_drafts_settled(PDO $pdo, int $drafts, int $m, int $y): bool
{
    if ($drafts === 0) return true;
    $d = tm_deadline($pdo, $m, $y);
    return $d !== null && $d <= time();
}
function tm_month_label(int $m, int $y): string { return $m >= 1 && $m <= 12 ? date('F', mktime(0, 0, 0, $m, 1)) . ' ' . $y : ''; }

/* ------------------------------------------------------------------ milestones (sent once) */

/** Claim a milestone: true only for the one call that writes its row (so its e-mail is sent exactly once). */
function tm_ms_claim(PDO $pdo, string $kind, string $ms, int $fy, int $m, int $y, int $dept = 0): bool
{
    $q = $pdo->prepare('INSERT IGNORE INTO tasksmis_email_milestones (kind, milestone, financial_year, month, year, department) VALUES (?,?,?,?,?,?)');
    $q->execute([$kind, $ms, $fy, $m, $y, $dept]);
    return $q->rowCount() === 1;
}
/** Take a "returned" mark away; true when it was there (the items are now being sent on again after correction). */
function tm_ms_take(PDO $pdo, string $kind, string $ms, int $fy, int $m, int $y, int $dept): bool
{
    $q = $pdo->prepare('DELETE FROM tasksmis_email_milestones WHERE kind=? AND milestone=? AND financial_year=? AND month=? AND year=? AND department=?');
    $q->execute([$kind, $ms, $fy, $m, $y, $dept]);
    return $q->rowCount() > 0;
}

/* ------------------------------------------------------------------ one e-mail to a recipient group */

/**
 * E-mail the people of route $route about $codes. $text: [heading, intro] where the intro may use {count} ("12 fund requests"),
 * {dept} and {month}. $o: actor (int), comment (string), show_actor (bool), notes (list), batch (dedupe key: a fixed key
 * for a milestone, so it can never be sent twice), amount ('req'|'ana'|'app'|'paid').
 */
function tm_send(PDO $pdo, string $kind, string $route, string $event, array $codes, array $text, array $o): int
{
    $rows = tm_rows($pdo, $codes);
    if (!$rows) return 0;
    [$label, $perm, $perDept, $target, $button] = tm_route($route);
    $req = $kind === 'request'; $noun = $req ? 'fund request' : 'implementation report';
    $amt = $o['amount'] ?? ($req ? 'req' : 'app'); $actor = (int)($o['actor'] ?? 0);
    $who = !empty($o['show_actor']) ? (hd_person_by_user($pdo, $actor)['name'] ?? '') : '';
    $money = static fn($v): string => 'Tsh ' . number_format((float)$v, 0, '.', ',') . '/=';
    $short = static fn(array $r, int $len = 90): string => mb_strimwidth(trim(preg_replace('/\s+/u', ' ', (string)$r['task'])), 0, $len, '...');
    $amountLabel = ['req' => 'Requested', 'ana' => 'Analysed', 'app' => 'Approved', 'paid' => 'Paid'][$amt];

    // department staff receive only their department's items; AAS PC / RAS / Chief Accountant receive them all
    $byDept = [];
    foreach ($rows as $code => $r) $byDept[(int)$r['dept']][$code] = $r;
    $recipients = [];
    foreach ($perDept ? array_keys($byDept) : [0] as $d) {
        foreach (tm_people($pdo, $perm, $d, $actor) as $p) {
            $k = strtolower((string)$p['email']);
            $recipients[$k] ??= ['p' => $p, 'items' => []];
            $recipients[$k]['items'] += $perDept ? $byDept[$d] : $rows;
        }
    }
    $sent = 0;
    foreach ($recipients as $rc) {
        $items = $rc['items']; $n = count($items); $first = reset($items);
        $depts = [];
        foreach ($items as $r) { $dn = (string)($r['dept_name'] ?: '-'); $depts[$dn] ??= ['n' => 0, 'sum' => 0.0]; $depts[$dn]['n']++; $depts[$dn]['sum'] += (float)$r[$amt]; }
        ksort($depts);
        $month = tm_month_label((int)$first['m'], (int)$first['y']);
        $count = $n . ' ' . $noun . ($n === 1 ? '' : 's');
        $intro = strtr($text[1], ['{count}' => $count, '{dept}' => count($depts) === 1 ? (string)array_key_first($depts) : 'the sections/units', '{month}' => $month]);
        $details = [($req ? 'Fund requests' : 'Implementation reports') => (string)$n,
            'Section/Unit' => count($depts) === 1 ? (string)array_key_first($depts) : count($depts) . ' sections/units', 'Month' => $month,
            $amountLabel . ' amount' => $money(array_sum(array_map(static fn($r) => (float)$r[$amt], $items)))];
        if ($who !== '') $details['Action by'] = $who;
        if (trim((string)($o['comment'] ?? '')) !== '') $details['Comment'] = trim((string)$o['comment']);
        // the list: one line per section/unit when there are several, otherwise one line per task (up to 25)
        $list = []; $i = 0;
        if (count($depts) > 1) {
            foreach ($depts as $dn => $s) $list[] = $dn . ': ' . $s['n'] . ' ' . $noun . ($s['n'] === 1 ? '' : 's') . ' - ' . $money($s['sum']);
            $listTitle = 'Per section/unit:';
        } else {
            foreach ($items as $r) {
                if (++$i > 25) { $list[] = '... and ' . ($n - 25) . ' more in PRIMIS.'; break; }
                $list[] = $i . '. ' . $short($r, 140) . ' - ' . $money($r[$amt]) . (!$req && $r['pct'] !== null ? ' - ' . rtrim(rtrim(number_format((float)$r['pct'], 1), '0'), '.') . '% complete' : '');
            }
            $listTitle = $n === 1 ? 'Task:' : 'Tasks:';
        }
        $mail = hd_mail_render($text[0], $intro, $details, tm_mail_url($target), $button, array_merge([$listTitle . "\n" . implode("\n", $list)], $o['notes'] ?? []), 'TASKS MANAGEMENT', 'Tasks Management');
        $subject = 'PRIMIS: ' . $text[0] . ' - ' . ($n === 1 ? $short($first, 60) : (count($depts) === 1 ? array_key_first($depts) . ', ' : '') . $count) . ($month !== '' ? ' (' . $month . ')' : '');
        $batch = (string)($o['batch'] ?? bin2hex(random_bytes(8)));
        tm_mail_dispatch($pdo, $kind, $event, array_keys($items), $label, (string)$rc['p']['email'], (string)$rc['p']['name'], $subject, $mail, $batch, $actor);
        // the SMS follows the e-mail: same person, same moment, short text (section/unit by its abbreviation)
        $abbr = count($depts) === 1 ? (string)($first['dept_abbr'] ?: array_key_first($depts)) : count($depts) . ' sections/units';
        $sms = 'PRIMIS: ' . $text[0] . ': ' . ($n === 1 ? '"' . $short($first, 50) . '" (' . $abbr . ')' : $count . ' of ' . $abbr)
             . ($month !== '' ? ', ' . $month : '') . ($who !== '' ? '. By ' . $who : '') . '. Open PRIMIS > Tasks Management.';
        tm_sms_dispatch($pdo, $kind, $event, array_keys($items), $label, (string)($rc['p']['phone'] ?? ''), (string)$rc['p']['name'], $sms, $batch, $actor);
        $sent++;
    }
    return $sent;
}

/* ------------------------------------------------------------------ the rules */

/**
 * Call after every workflow action has been committed. $event: submitted | forwarded | returned | approved | paid.
 * $to: the status the requests/reports moved to (TASK_ST_* for 'request', IMP_ST_* for 'report'). Never throws.
 */
function tm_notify(PDO $pdo, string $kind, string $event, int $to, array $codes, int $actor, string $comment = ''): void
{
    try {
        $codes = array_values(array_unique(array_filter(array_map('strval', $codes), 'strlen')));
        if (!$codes) return;
        $req = $kind === 'request';
        $rows = tm_rows($pdo, $codes);
        if (!$rows) return;
        // the month(s) and departments this action touched
        $groups = [];
        foreach ($rows as $code => $r) {
            $g = (int)$r['fy'] . '|' . (int)$r['m'] . '|' . (int)$r['y'];
            $groups[$g]['codes'][(int)$r['dept']][] = $code;
        }

        // 3 / 5 / 7 / R5 - a return: one e-mail per action to whoever gets the items back, and a mark per department
        if ($event === 'returned') {
            $back = $req ? [TASK_ST_DRAFT => ['req_bo', 'Fund requests returned to you', '{count} of {dept} were returned to you by HoS/HoU for correction. Please correct them and submit them again.', 'req'],
                             TASK_ST_UNDER_REVIEW => ['req_hos', 'Fund requests returned to you by AAS PC', '{count} of {dept} were returned to you by AAS PC. Please review them again and forward them.', 'req'],
                             TASK_ST_UNDER_ANALYSIS => ['req_aas', 'Fund requests returned to you by RAS', '{count} were returned to you by RAS. Please analyse them again and forward them.', 'ana']]
                         : [IMP_ST_DRAFT => ['rep_bo', 'Implementation reports returned to you', '{count} of {dept} were returned to you by HoS/HoU for correction. Please correct them and submit them again.', 'app'],
                             IMP_ST_UNDER_REVIEW => ['rep_hos', 'Implementation reports returned to you by AAS PC', '{count} of {dept} were returned to you by AAS PC. Please review them again and forward them.', 'app'],
                             IMP_ST_UNDER_ANALYSIS => ['rep_aas', 'Implementation reports returned to you by RAS', '{count} were returned to you by RAS. Please analyse them again and forward them.', 'app']];
            if (!isset($back[$to])) return;
            [$route, $heading, $intro, $amt] = $back[$to];
            tm_send($pdo, $kind, $route, 'returned', $codes, [$heading, $intro], ['actor' => $actor, 'show_actor' => true, 'comment' => $comment, 'amount' => $amt]);
            foreach ($groups as $g => $grp) { [$fy, $m, $y] = array_map('intval', explode('|', $g)); foreach (array_keys($grp['codes']) as $d) tm_ms_claim($pdo, $kind, 'ret_' . $to, $fy, $m, $y, $d); }
            return;
        }

        // the stage the items were sent on FROM (its "returned" mark), and who receives them now
        $resend = $req ? [TASK_ST_UNDER_REVIEW => [TASK_ST_DRAFT, 'req_hos', 'req'], TASK_ST_UNDER_ANALYSIS => [TASK_ST_UNDER_REVIEW, 'req_aas', 'req'], TASK_ST_PENDING_APPROVAL => [TASK_ST_UNDER_ANALYSIS, 'req_ras', 'ana']]
                       : [IMP_ST_UNDER_REVIEW => [IMP_ST_DRAFT, 'rep_hos', 'app'], IMP_ST_UNDER_ANALYSIS => [IMP_ST_UNDER_REVIEW, 'rep_aas', 'app'], IMP_ST_PENDING_APPROVAL => [IMP_ST_UNDER_ANALYSIS, 'rep_ras', 'app']];
        foreach ($groups as $g => $grp) {
            [$fy, $m, $y] = array_map('intval', explode('|', $g));
            $covered = $req ? tm_request_milestones($pdo, $to, $fy, $m, $y, array_keys($grp['codes']), $actor)
                            : tm_report_milestones($pdo, $to, $fy, $m, $y, array_keys($grp['codes']), $actor);
            // corrected items sent on again after a return: one e-mail for this action, unless a milestone e-mail just told them
            if (isset($resend[$to])) {
                [$markStatus, $route, $amt] = $resend[$to];
                foreach ($grp['codes'] as $d => $dCodes) {
                    if (!tm_ms_take($pdo, $kind, 'ret_' . $markStatus, $fy, $m, $y, $d)) continue;
                    if (in_array(0, $covered, true) || in_array($d, $covered, true)) continue;
                    tm_send($pdo, $kind, $route, 'resent', $dCodes, [($req ? 'Corrected fund requests' : 'Corrected implementation reports') . ' sent again',
                        '{count} of {dept} were corrected after being returned and have been sent to you again.'], ['actor' => $actor, 'show_actor' => true, 'comment' => $comment, 'amount' => $amt]);
                }
            }
        }
    } catch (Throwable $e) {
        error_log('PRIMIS tasks notification failed (' . $kind . ' ' . $event . '): ' . $e->getMessage());
    }
}

/** Fund request milestones reached by a move to $to. Returns the departments told (0 = the whole month). */
function tm_request_milestones(PDO $pdo, int $to, int $fy, int $m, int $y, array $depts, int $actor): array
{
    $covered = [];
    $batch = static fn(string $ms, int $d): string => 'ms|request|' . $ms . '|' . $fy . '|' . $m . '|' . $y . '|' . $d;
    switch ($to) {
        case TASK_ST_UNDER_REVIEW:     // 1: no Draft left in the department, at least one submitted -> HoS/HoU
            foreach ($depts as $d) {
                $c = tm_req_counts($pdo, $fy, $m, $y, $d);
                if ($c[TASK_ST_DRAFT] === 0 && tm_sum($c, [TASK_ST_UNDER_REVIEW, TASK_ST_REVIEWED]) > 0 && tm_ms_claim($pdo, 'request', 'hos_ready', $fy, $m, $y, $d)) {
                    tm_send($pdo, 'request', 'req_hos', 'milestone', tm_req_codes($pdo, $fy, $m, $y, $d, [TASK_ST_UNDER_REVIEW, TASK_ST_REVIEWED]),
                        ['Fund requests ready for your review', 'All fund requests of {dept} for {month} have been submitted. {count} are waiting for your review.'],
                        ['actor' => $actor, 'batch' => $batch('hos_ready', $d), 'amount' => 'req']);
                    $covered[] = $d;
                }
            }
            break;
        case TASK_ST_UNDER_ANALYSIS:   // 2: no department has a request left before AAS PC -> AAS PC
            $c = tm_req_counts($pdo, $fy, $m, $y);
            if (tm_sum($c, [TASK_ST_DRAFT, TASK_ST_UNDER_REVIEW, TASK_ST_REVIEWED]) === 0 && tm_sum($c, [TASK_ST_UNDER_ANALYSIS, TASK_ST_ANALYSED]) > 0 && tm_ms_claim($pdo, 'request', 'aas_ready', $fy, $m, $y)) {
                tm_send($pdo, 'request', 'req_aas', 'milestone', tm_req_codes($pdo, $fy, $m, $y, 0, [TASK_ST_UNDER_ANALYSIS, TASK_ST_ANALYSED]),
                    ['Fund requests ready for your analysis', 'Every section/unit has sent its fund requests for {month}. {count} are waiting for your analysis.'],
                    ['actor' => $actor, 'batch' => $batch('aas_ready', 0), 'amount' => 'req']);
                $covered[] = 0;
            }
            break;
        case TASK_ST_PENDING_APPROVAL: // 4: AAS PC has nothing left -> RAS
            $c = tm_req_counts($pdo, $fy, $m, $y);
            if (tm_drafts_settled($pdo, $c[TASK_ST_DRAFT], $m, $y) && tm_sum($c, [TASK_ST_UNDER_REVIEW, TASK_ST_REVIEWED, TASK_ST_UNDER_ANALYSIS, TASK_ST_ANALYSED]) === 0
                && tm_sum($c, [TASK_ST_PENDING_APPROVAL, TASK_ST_APPROVED]) > 0 && tm_ms_claim($pdo, 'request', 'ras_ready', $fy, $m, $y)) {
                tm_send($pdo, 'request', 'req_ras', 'milestone', tm_req_codes($pdo, $fy, $m, $y, 0, [TASK_ST_PENDING_APPROVAL, TASK_ST_APPROVED]),
                    ['Fund requests ready for your approval', 'AAS PC has analysed all fund requests for {month}. {count} are waiting for your approval.'],
                    ['actor' => $actor, 'batch' => $batch('ras_ready', 0), 'amount' => 'ana']);
                $covered[] = 0;
            }
            break;
        case TASK_ST_UNDER_PAYMENT:    // 6: RAS has nothing left -> Chief Accountant; a department fully approved -> its Budget Officer
            $c = tm_req_counts($pdo, $fy, $m, $y);
            if (tm_drafts_settled($pdo, $c[TASK_ST_DRAFT], $m, $y) && tm_sum($c, range(TASK_ST_UNDER_REVIEW, TASK_ST_APPROVED)) === 0 && $c[TASK_ST_UNDER_PAYMENT] > 0 && tm_ms_claim($pdo, 'request', 'ca_ready', $fy, $m, $y)) {
                tm_send($pdo, 'request', 'req_ca', 'milestone', tm_req_codes($pdo, $fy, $m, $y, 0, [TASK_ST_UNDER_PAYMENT]),
                    ['Approved fund requests ready for payment', 'RAS has approved all fund requests for {month}. {count} are waiting for payment.'],
                    ['actor' => $actor, 'batch' => $batch('ca_ready', 0), 'amount' => 'app']);
            }
            foreach ($depts as $d) {
                $cd = tm_req_counts($pdo, $fy, $m, $y, $d);
                if (tm_drafts_settled($pdo, $cd[TASK_ST_DRAFT], $m, $y) && tm_sum($cd, range(TASK_ST_UNDER_REVIEW, TASK_ST_APPROVED)) === 0
                    && tm_sum($cd, [TASK_ST_UNDER_PAYMENT, TASK_ST_PAID]) > 0 && tm_ms_claim($pdo, 'request', 'bo_approved', $fy, $m, $y, $d)) {
                    tm_send($pdo, 'request', 'req_bo_impl', 'milestone', tm_req_codes($pdo, $fy, $m, $y, $d, [TASK_ST_UNDER_PAYMENT, TASK_ST_PAID]),
                        ['Your fund requests have been approved', 'All fund requests of {dept} for {month} have been approved by RAS and sent to the Chief Accountant for payment ({count}).'],
                        ['actor' => $actor, 'batch' => $batch('bo_approved', $d), 'amount' => 'app', 'notes' => ['You can now start the implementation report of each task (Tasks Management > Implementation Report).']]);
                }
            }
            break;
        case TASK_ST_PAID:             // 8: a department fully paid -> its Budget Officer
            foreach ($depts as $d) {
                $cd = tm_req_counts($pdo, $fy, $m, $y, $d);
                if (tm_drafts_settled($pdo, $cd[TASK_ST_DRAFT], $m, $y) && tm_sum($cd, range(TASK_ST_UNDER_REVIEW, TASK_ST_UNDER_PAYMENT)) === 0
                    && $cd[TASK_ST_PAID] > 0 && tm_ms_claim($pdo, 'request', 'bo_paid', $fy, $m, $y, $d)) {
                    tm_send($pdo, 'request', 'req_bo_impl', 'milestone', tm_req_codes($pdo, $fy, $m, $y, $d, [TASK_ST_PAID]),
                        ['Your fund requests have been paid', 'All fund requests of {dept} for {month} have been paid in full ({count}).'],
                        ['actor' => $actor, 'batch' => $batch('bo_paid', $d), 'amount' => 'paid', 'notes' => ['Remember to complete and submit the implementation report of each task.']]);
                }
            }
            break;
    }
    return $covered;
}

/** Implementation report milestones reached by a move to $to. Returns the departments told (0 = the whole month). */
function tm_report_milestones(PDO $pdo, int $to, int $fy, int $m, int $y, array $depts, int $actor): array
{
    $covered = [];
    $batch = static fn(string $ms, int $d): string => 'ms|report|' . $ms . '|' . $fy . '|' . $m . '|' . $y . '|' . $d;
    switch ($to) {
        case IMP_ST_UNDER_REVIEW:      // R1: no Draft left, every paid task reported -> HoS/HoU
            foreach ($depts as $d) {
                $c = tm_rep_counts($pdo, $fy, $m, $y, $d);
                if ($c[IMP_ST_DRAFT] === 0 && $c['missing'] === 0 && tm_sum($c, [IMP_ST_UNDER_REVIEW, IMP_ST_REVIEWED]) > 0 && tm_ms_claim($pdo, 'report', 'hos_ready', $fy, $m, $y, $d)) {
                    tm_send($pdo, 'report', 'rep_hos', 'milestone', tm_rep_codes($pdo, $fy, $m, $y, $d, [IMP_ST_UNDER_REVIEW, IMP_ST_REVIEWED]),
                        ['Implementation reports ready for your review', 'All implementation reports of {dept} for {month} have been submitted. {count} are waiting for your review.'],
                        ['actor' => $actor, 'batch' => $batch('hos_ready', $d)]);
                    $covered[] = $d;
                }
            }
            break;
        case IMP_ST_UNDER_ANALYSIS:    // R2: every department (with paid tasks) has sent at least one report to AAS PC
            $q = $pdo->prepare('SELECT COUNT(DISTINCT t.department) FROM tasksmis_tasks t WHERE t.financial_year=? AND t.month=? AND t.year=? AND t.request_status>=' . TASK_ST_UNDER_PAYMENT . '
                AND NOT EXISTS (SELECT 1 FROM tasksmis_implementation_reports r JOIN tasksmis_tasks t2 ON t2.task_code=r.task_code WHERE t2.department=t.department AND t2.financial_year=t.financial_year AND t2.month=t.month AND t2.year=t.year AND r.status_id>=' . IMP_ST_UNDER_ANALYSIS . ')');
            $q->execute([$fy, $m, $y]);
            $c = tm_rep_counts($pdo, $fy, $m, $y);
            if ((int)$q->fetchColumn() === 0 && tm_sum($c, [IMP_ST_UNDER_ANALYSIS, IMP_ST_ANALYSED]) > 0 && tm_ms_claim($pdo, 'report', 'aas_ready', $fy, $m, $y)) {
                tm_send($pdo, 'report', 'rep_aas', 'milestone', tm_rep_codes($pdo, $fy, $m, $y, 0, [IMP_ST_UNDER_ANALYSIS, IMP_ST_ANALYSED]),
                    ['Implementation reports ready for your analysis', 'Every section/unit has sent implementation reports for {month}. {count} are waiting for your analysis.'],
                    ['actor' => $actor, 'batch' => $batch('aas_ready', 0)]);
                $covered[] = 0;
            }
            break;
        case IMP_ST_PENDING_APPROVAL:  // R3: AAS PC has nothing left -> RAS (once every department has reached AAS PC)
            $c = tm_rep_counts($pdo, $fy, $m, $y);
            $q = $pdo->prepare("SELECT COUNT(*) FROM tasksmis_email_milestones WHERE kind='report' AND milestone='aas_ready' AND financial_year=? AND month=? AND year=?"); $q->execute([$fy, $m, $y]);
            if ((int)$q->fetchColumn() > 0 && tm_sum($c, [IMP_ST_UNDER_ANALYSIS, IMP_ST_ANALYSED]) === 0 && $c[IMP_ST_PENDING_APPROVAL] > 0 && tm_ms_claim($pdo, 'report', 'ras_ready', $fy, $m, $y)) {
                tm_send($pdo, 'report', 'rep_ras', 'milestone', tm_rep_codes($pdo, $fy, $m, $y, 0, [IMP_ST_PENDING_APPROVAL]),
                    ['Implementation reports ready for your approval', 'AAS PC has analysed the implementation reports for {month}. {count} are waiting for your approval.'],
                    ['actor' => $actor, 'batch' => $batch('ras_ready', 0)]);
                $covered[] = 0;
            }
            break;
        case IMP_ST_APPROVED:          // R4: all the department's reports approved -> its Budget Officer
            foreach ($depts as $d) {
                $c = tm_rep_counts($pdo, $fy, $m, $y, $d);
                if (tm_sum($c, range(IMP_ST_DRAFT, IMP_ST_PENDING_APPROVAL)) === 0 && $c['missing'] === 0 && $c[IMP_ST_APPROVED] > 0 && tm_ms_claim($pdo, 'report', 'bo_approved', $fy, $m, $y, $d)) {
                    tm_send($pdo, 'report', 'rep_bo', 'milestone', tm_rep_codes($pdo, $fy, $m, $y, $d, [IMP_ST_APPROVED]),
                        ['Your implementation reports have been approved', 'All implementation reports of {dept} for {month} have been approved by RAS ({count}). No further action is needed.'],
                        ['actor' => $actor, 'batch' => $batch('bo_approved', $d)]);
                }
            }
            break;
    }
    return $covered;
}

/**
 * The task creation window has opened for a month: every Budget Officer gets ONE e-mail + SMS (month, deadline, where).
 * Called after the Tasks Month is saved. Sent once per month (milestone 'window_open'); nothing when the deadline has passed.
 * Returns how many people were told.
 */
function tm_window_open(PDO $pdo, int $actor): int
{
    $n = 0;
    try {
        $mo = $pdo->query("SELECT tm.month, tm.year, tm.task_deadline FROM tasksmis_month tm JOIN activity_statuses s ON s.id=tm.is_active AND s.status='Active' ORDER BY tm.year DESC, tm.month DESC, tm.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $fy = (int)$pdo->query("SELECT fy.id FROM financial_years fy JOIN activity_statuses s ON s.id=fy.is_active WHERE s.status='Active' ORDER BY fy.id DESC LIMIT 1")->fetchColumn();
        if (!$mo || empty($mo['task_deadline'])) return 0;
        $deadline = strtotime((string)$mo['task_deadline']);
        if (!$deadline || $deadline <= time()) return 0;   // closed: nothing to announce
        $m = (int)$mo['month']; $y = (int)$mo['year'];
        if (!tm_ms_claim($pdo, 'request', 'window_open', $fy, $m, $y)) return 0;   // this month was already announced
        $month = tm_month_label($m, $y); $until = date('l, d F Y \a\t H:i', $deadline); $short = date('d M Y H:i', $deadline);
        [$label, $perm, , $page, $button] = tm_route('req_bo');
        $mail = hd_mail_render('Task creation is open for ' . $month,
            'You can now create and submit the fund requests of your section/unit for ' . $month . ' in PRIMIS. The deadline is ' . $until . '.',
            ['Month' => $month, 'Deadline' => $until], tm_mail_url($page), $button,
            ['After the deadline no fund request can be created, edited or submitted for ' . $month . '.', 'Submit all your requests to the HoS/HoU: your HoS/HoU is told once none is left as Draft.'],
            'TASKS MANAGEMENT', 'Tasks Management > Fund Request');
        $sms = 'PRIMIS: Task creation for ' . $month . ' is open. Deadline: ' . $short . '. Create and submit your fund requests in PRIMIS > Tasks Management.';
        $batch = 'ms|request|window_open|' . $fy . '|' . $m . '|' . $y;
        foreach (tm_people($pdo, $perm, 0, $actor) as $p) {
            tm_mail_dispatch($pdo, 'request', 'window_open', [], $label, (string)$p['email'], (string)$p['name'], 'PRIMIS: Task creation is open for ' . $month . ' (deadline ' . $short . ')', $mail, $batch, $actor);
            tm_sms_dispatch($pdo, 'request', 'window_open', [], $label, (string)($p['phone'] ?? ''), (string)$p['name'], $sms, $batch, $actor);
            $n++;
        }
    } catch (Throwable $e) { error_log('PRIMIS tasks window-open notification failed: ' . $e->getMessage()); }
    return $n;
}

/**
 * Scheduled task: the fallbacks of rules 1 and 2 for the active task month, so no stage waits for ever.
 *   1  at the task deadline: every department with requests waiting for HoS/HoU that has not been told yet -> HoS/HoU
 *   2  TM_AAS_FALLBACK_HOURS after the deadline, if AAS PC has not been told yet -> AAS PC, naming the departments still holding requests
 * Only within 14 days after the deadline (old months are never e-mailed). Returns how many e-mails were recorded.
 */
function tm_deadline_fallback(PDO $pdo): int
{
    $n = 0;
    try {
        $mo = $pdo->query("SELECT tm.month, tm.year, tm.task_deadline FROM tasksmis_month tm JOIN activity_statuses s ON s.id=tm.is_active AND s.status='Active' ORDER BY tm.year DESC, tm.month DESC, tm.id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $fy = (int)$pdo->query("SELECT fy.id FROM financial_years fy JOIN activity_statuses s ON s.id=fy.is_active WHERE s.status='Active' ORDER BY fy.id DESC LIMIT 1")->fetchColumn();
        if (!$mo || $fy < 1 || empty($mo['task_deadline'])) return 0;
        $m = (int)$mo['month']; $y = (int)$mo['year']; $deadline = strtotime((string)$mo['task_deadline']);
        if (!$deadline || $deadline > time() || $deadline < time() - 14 * 86400) return 0;
        $month = tm_month_label($m, $y);

        // rule 1 fallback: requests waiting for HoS/HoU in a department whose HoS/HoU has not been told
        $q = $pdo->prepare('SELECT DISTINCT department FROM tasksmis_tasks WHERE financial_year=? AND month=? AND year=? AND request_status IN (' . TASK_ST_UNDER_REVIEW . ',' . TASK_ST_REVIEWED . ')');
        $q->execute([$fy, $m, $y]);
        foreach (array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN)) as $d) {
            if (!tm_ms_claim($pdo, 'request', 'hos_ready', $fy, $m, $y, $d)) continue;
            $drafts = tm_req_counts($pdo, $fy, $m, $y, $d)[TASK_ST_DRAFT];
            $n += tm_send($pdo, 'request', 'req_hos', 'deadline', tm_req_codes($pdo, $fy, $m, $y, $d, [TASK_ST_UNDER_REVIEW, TASK_ST_REVIEWED]),
                ['Fund requests waiting for your review', 'The deadline for submitting fund requests for {month} has passed. {count} of {dept} are waiting for your review.'],
                ['batch' => 'ms|request|hos_ready|' . $fy . '|' . $m . '|' . $y . '|' . $d, 'amount' => 'req',
                 'notes' => $drafts ? [$drafts . ' request(s) were left as Draft and can no longer be submitted.'] : []]);
        }

        // rule 2 fallback: some departments still hold requests before AAS PC
        if (time() >= $deadline + TM_AAS_FALLBACK_HOURS * 3600) {
            $c = tm_req_counts($pdo, $fy, $m, $y);
            if (tm_sum($c, [TASK_ST_UNDER_ANALYSIS, TASK_ST_ANALYSED]) > 0 && tm_ms_claim($pdo, 'request', 'aas_ready', $fy, $m, $y)) {
                $q = $pdo->prepare('SELECT d.name FROM tasksmis_tasks t JOIN departments d ON d.id=t.department WHERE t.financial_year=? AND t.month=? AND t.year=? AND t.request_status IN (' . TASK_ST_UNDER_REVIEW . ',' . TASK_ST_REVIEWED . ') GROUP BY d.id, d.name ORDER BY d.name');
                $q->execute([$fy, $m, $y]); $missing = $q->fetchAll(PDO::FETCH_COLUMN);
                $n += tm_send($pdo, 'request', 'req_aas', 'deadline', tm_req_codes($pdo, $fy, $m, $y, 0, [TASK_ST_UNDER_ANALYSIS, TASK_ST_ANALYSED]),
                    ['Fund requests waiting for your analysis', 'The deadline for {month} passed ' . TM_AAS_FALLBACK_HOURS . ' hours ago. {count} are waiting for your analysis.'],
                    ['batch' => 'ms|request|aas_ready|' . $fy . '|' . $m . '|' . $y . '|0', 'amount' => 'req',
                     'notes' => $missing ? ['Sections/units whose HoS/HoU still holds requests: ' . implode(', ', $missing) . '.'] : []]);
            }
        }
    } catch (Throwable $e) { error_log('PRIMIS tasks deadline fallback failed: ' . $e->getMessage()); }
    return $n;
}
