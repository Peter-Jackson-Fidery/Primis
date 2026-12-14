<?php
declare(strict_types=1);
/**
 * Help Desk e-mail notifications.
 *   hd_notify($pdo, $ticketId, 'created'|'reopened'|'assigned'|'status'|'resolved'|'closed', [...])
 * Every e-mail is recorded in hd_ticket_emails (status Sent / Failed / Skipped). A unique dedupe_key per
 * (ticket, event, recipient, occurrence) guarantees the same notification is never sent twice. Sending never
 * throws: a mail problem must not break ticket handling.
 */

function hd_mail_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = dirname(__DIR__) . '/config/mail.php';
        $c = is_file($file) ? (array)(include $file) : [];
        $cfg = $c + ['driver' => 'smtp', 'host' => '', 'port' => 587, 'encryption' => 'tls', 'username' => '', 'password' => '', 'from_email' => '', 'from_name' => 'PRIMIS Help Desk', 'reply_to' => '', 'reply_to_name' => '', 'base_url' => '', 'timeout' => 8];
    }
    return $cfg;
}

/** The Reply-To mailbox ('' when replies are not wanted): e.g. send from noreply@ but let replies reach ictsupport@. */
function hd_mail_reply_to(): string
{
    $r = trim((string)hd_mail_config()['reply_to']);
    return filter_var($r, FILTER_VALIDATE_EMAIL) ? $r : '';
}

/** The line at the bottom of every e-mail: where replies go, or "do not reply". */
function hd_mail_footer_note(): string
{
    $r = hd_mail_reply_to();
    return $r !== '' ? 'This is an automatic message from PRIMIS. If you need help, reply to this e-mail and it will reach ' . $r . '.'
                     : 'This is an automatic message from PRIMIS. Please do not reply to this e-mail.';
}

function hd_mail_configured(): bool
{
    $c = hd_mail_config();
    if ($c['driver'] === 'log') return true;
    if (!filter_var($c['from_email'], FILTER_VALIDATE_EMAIL) && !filter_var($c['username'], FILTER_VALIDATE_EMAIL)) return false;
    return $c['driver'] === 'mail' || trim((string)$c['host']) !== '';
}

/** Link to a ticket inside PRIMIS ('' when the public address is unknown). */
function hd_ticket_url(int $ticketId): string
{
    $base = rtrim(trim((string)hd_mail_config()['base_url']), '/');
    if ($base === '' && !empty($_SERVER['HTTP_HOST'])) {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $dir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
        if (basename($dir) === 'api') $dir = dirname($dir);
        $base = ($https ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . rtrim($dir === '.' ? '' : $dir, '/');
    }
    return $base === '' ? '' : $base . '/tickets.php?ticket=' . $ticketId;
}

/* ------------------------------------------------------------------ transport */

function hd_mail_encode_header(string $s): string { return preg_match('/[^\x20-\x7E]/', $s) ? '=?UTF-8?B?' . base64_encode($s) . '?=' : $s; }

/** Build the full RFC 5322 message (multipart/alternative, UTF-8, base64). */
function hd_mail_build(string $fromEmail, string $fromName, string $to, string $toName, string $subject, string $html, string $text): array
{
    $b = 'primis_' . bin2hex(random_bytes(8));
    $domain = substr(strrchr($fromEmail, '@') ?: '@primis.local', 1);
    $h = ['Date: ' . date('r'), 'From: ' . hd_mail_encode_header($fromName) . ' <' . $fromEmail . '>'];
    $replyTo = hd_mail_reply_to();   // replies go to a real mailbox (e.g. ictsupport@) while the sender is noreply@
    if ($replyTo !== '' && strcasecmp($replyTo, $fromEmail) !== 0) {
        $rn = trim((string)hd_mail_config()['reply_to_name']);
        $h[] = 'Reply-To: ' . ($rn !== '' ? hd_mail_encode_header($rn) . ' <' . $replyTo . '>' : $replyTo);
    }
    array_push($h, 'To: ' . ($toName !== '' ? hd_mail_encode_header($toName) . ' <' . $to . '>' : $to),
        'Subject: ' . hd_mail_encode_header($subject), 'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . $domain . '>',
        'MIME-Version: 1.0', 'Auto-Submitted: auto-generated', 'X-Auto-Response-Suppress: All',
        'Content-Type: multipart/alternative; boundary="' . $b . '"');
    $body = '--' . $b . "\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text)) .
        '--' . $b . "\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . '--' . $b . "--\r\n";
    return [$h, $body];
}

/** Minimal SMTP client (STARTTLS / implicit TLS, AUTH LOGIN/PLAIN). Throws RuntimeException on any failure. */
function hd_smtp_send(array $c, string $to, string $toName, string $subject, string $html, string $text): void
{
    $from = filter_var($c['from_email'], FILTER_VALIDATE_EMAIL) ? $c['from_email'] : $c['username'];
    [$headers, $body] = hd_mail_build($from, (string)$c['from_name'], $to, $toName, $subject, $html, $text);
    $host = (string)$c['host']; $port = (int)$c['port']; $enc = strtolower((string)$c['encryption']); $timeout = max(3, (int)$c['timeout']);
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
    $fp = @stream_socket_client(($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) throw new RuntimeException("Cannot connect to the mail server ($errstr)");
    stream_set_timeout($fp, $timeout);
    $read = function () use ($fp): array {
        $code = 0; $all = '';
        while (($line = fgets($fp, 1024)) !== false) { $all .= $line; $code = (int)substr($line, 0, 3); if (strlen($line) < 4 || $line[3] !== '-') break; }
        return [$code, trim($all)];
    };
    $cmd = function (string $line, array $ok) use ($fp, $read): string {
        fwrite($fp, $line . "\r\n"); [$code, $msg] = $read();
        if (!in_array($code, $ok, true)) throw new RuntimeException('Mail server replied: ' . substr($msg, 0, 160));
        return $msg;
    };
    try {
        [$code, $msg] = $read(); if ($code !== 220) throw new RuntimeException('Mail server not ready: ' . substr($msg, 0, 120));
        $name = $_SERVER['SERVER_NAME'] ?? 'localhost';
        $cmd('EHLO ' . $name, [250]);
        if ($enc === 'tls') {
            $cmd('STARTTLS', [220]);
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('Could not start the encrypted (TLS) connection');
            $cmd('EHLO ' . $name, [250]);
        }
        if ((string)$c['username'] !== '') {
            $cmd('AUTH LOGIN', [334]); $cmd(base64_encode((string)$c['username']), [334]); $cmd(base64_encode((string)$c['password']), [235]);
        }
        $cmd('MAIL FROM:<' . $from . '>', [250]);
        $cmd('RCPT TO:<' . $to . '>', [250, 251]);
        $cmd('DATA', [354]);
        $data = implode("\r\n", $headers) . "\r\n\r\n" . $body;
        $data = preg_replace('/^\./m', '..', str_replace(["\r\n", "\r"], "\n", $data)); $data = str_replace("\n", "\r\n", $data);
        fwrite($fp, $data . "\r\n.\r\n"); [$code, $msg] = $read();
        if ($code !== 250) throw new RuntimeException('Message rejected: ' . substr($msg, 0, 160));
        @fwrite($fp, "QUIT\r\n");
    } finally { @fclose($fp); }
}

function hd_mail_deliver(string $to, string $toName, string $subject, string $html, string $text): void
{
    $c = hd_mail_config();
    if ($c['driver'] === 'log') {
        $dir = dirname(__DIR__) . '/storage/logs'; if (!is_dir($dir)) @mkdir($dir, 0700, true);
        @file_put_contents($dir . '/mail.log', '[' . date('Y-m-d H:i:s') . "] To: $to | Subject: $subject\n" . $text . "\n----\n", FILE_APPEND);
        return;
    }
    if ($c['driver'] === 'mail') {
        $from = filter_var($c['from_email'], FILTER_VALIDATE_EMAIL) ? $c['from_email'] : $c['username'];
        [$headers, $body] = hd_mail_build($from, (string)$c['from_name'], $to, $toName, $subject, $html, $text);
        $skip = ['To:', 'Subject:'];
        $hdr = implode("\r\n", array_filter($headers, fn($l) => !in_array(substr($l, 0, strpos($l, ':') + 1), $skip, true)));
        if (!@mail($toName !== '' ? '"' . addcslashes($toName, '"\\') . '" <' . $to . '>' : $to, hd_mail_encode_header($subject), $body, $hdr)) throw new RuntimeException('PHP mail() could not hand over the message');
        return;
    }
    hd_smtp_send($c, $to, $toName, $subject, $html, $text);
}

/* ------------------------------------------------------------------ recording + dedupe */

/** E-mails recorded during this request, sent after the page has been delivered to the browser. */
$GLOBALS['__hd_mail_queue'] = $GLOBALS['__hd_mail_queue'] ?? [];

/** Send the response to the browser now (so the user is not kept waiting), then keep the script running for the e-mails. */
function hd_mail_release_browser(): void
{
    ignore_user_abort(true); @set_time_limit(120);
    if (PHP_SAPI === 'cli') return;
    if (function_exists('session_write_close') && session_status() === PHP_SESSION_ACTIVE) @session_write_close();
    if (function_exists('fastcgi_finish_request')) { @fastcgi_finish_request(); return; }          // PHP-FPM / FastCGI
    if (headers_sent()) return;                                                                      // too late to close the connection cleanly
    $out = ''; while (ob_get_level() > 0) $out = ob_get_clean() . $out;                              // Apache mod_php (XAMPP): close with an exact Content-Length
    header('Content-Length: ' . strlen($out)); header('Connection: close');
    echo $out; @flush();
}

/** Make sure queued e-mails/SMS are sent once this request has been delivered to the browser. */
function hd_mail_register_queue(): void
{
    static $registered = false;
    if ($registered) return;
    $registered = true;
    if (PHP_SAPI !== 'cli' && !headers_sent() && ob_get_level() === 0) ob_start();   // hold this request's output so it can be released before sending
    register_shutdown_function('hd_mail_run_queue');
}

function hd_mail_run_queue(): void
{
    global $pdo;
    $ids = $GLOBALS['__hd_mail_queue'] ?? []; $GLOBALS['__hd_mail_queue'] = [];
    $sms = $GLOBALS['__hd_sms_queue'] ?? []; $GLOBALS['__hd_sms_queue'] = [];
    if ((!$ids && !$sms) || !($pdo instanceof PDO)) return;
    hd_mail_release_browser();
    if ($sms && function_exists('hd_sms_run')) hd_sms_run($pdo, $sms);
    foreach ($ids as $id) {
        try {
            $c = $pdo->prepare("UPDATE hd_ticket_emails SET status='Sending' WHERE id=? AND status='Pending'"); $c->execute([$id]);
            if ($c->rowCount() === 1) hd_mail_attempt($pdo, $id);
        } catch (Throwable $e) { error_log('PRIMIS mail queue failed: ' . $e->getMessage()); }
    }
}

/**
 * Record one e-mail and queue it for sending after the page response (so tickets stay fast). Returns 'Queued', 'Skipped' or 'Duplicate'.
 * The unique dedupe_key makes sure the same notification is never queued/sent twice.
 */
function hd_mail_dispatch(PDO $pdo, int $ticketId, string $event, string $role, string $toEmail, string $toName, string $marker, string $subject, string $html, string $text): string
{
    $toEmail = trim($toEmail);
    if (!filter_var($toEmail, FILTER_VALIDATE_EMAIL)) return 'Skipped';
    $key = sha1($ticketId . '|' . $event . '|' . strtolower($toEmail) . '|' . $marker);
    try {
        $ins = $pdo->prepare("INSERT IGNORE INTO hd_ticket_emails (ticket_id,event_type,recipient_role,recipient_name,recipient_email,subject,body_html,body_text,dedupe_key,status,attempts) VALUES (?,?,?,?,?,?,?,?,?,'Pending',0)");
        $ins->execute([$ticketId, $event, $role, $toName, $toEmail, $subject, $html, $text, $key]);
        if ($ins->rowCount() === 0) {   // already recorded: only a previous Failed/Skipped attempt may be retried
            $claim = $pdo->prepare("UPDATE hd_ticket_emails SET status='Pending' WHERE dedupe_key=? AND status IN ('Failed','Skipped') AND attempts<3");
            $claim->execute([$key]);
            if ($claim->rowCount() === 0) return 'Duplicate';
        }
        $id = (int)$pdo->query("SELECT id FROM hd_ticket_emails WHERE dedupe_key=" . $pdo->quote($key))->fetchColumn();
        hd_mail_register_queue();
        $GLOBALS['__hd_mail_queue'][] = $id;
        return 'Queued';
    } catch (Throwable $e) {
        error_log('PRIMIS mail record failed: ' . $e->getMessage());
        return 'Failed';
    }
}

/** Send the stored e-mail with this id (already claimed) and store the outcome. */
function hd_mail_attempt(PDO $pdo, int $id): string
{
    $st = $pdo->prepare('SELECT * FROM hd_ticket_emails WHERE id=?'); $st->execute([$id]); $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) return 'Failed';
    if (!hd_mail_configured()) {
        $pdo->prepare("UPDATE hd_ticket_emails SET status='Skipped', last_error='Mail is not configured (see config/mail.php)' WHERE id=?")->execute([$id]);
        return 'Skipped';
    }
    try {
        hd_mail_deliver((string)$m['recipient_email'], (string)$m['recipient_name'], (string)$m['subject'], (string)$m['body_html'], (string)$m['body_text']);
        $pdo->prepare("UPDATE hd_ticket_emails SET status='Sent', attempts=attempts+1, last_error=NULL, sent_at=NOW() WHERE id=?")->execute([$id]);
        return 'Sent';
    } catch (Throwable $e) {
        $pdo->prepare("UPDATE hd_ticket_emails SET status='Failed', attempts=attempts+1, last_error=? WHERE id=?")->execute([mb_substr($e->getMessage(), 0, 240), $id]);
        error_log('PRIMIS mail send failed (#' . $id . '): ' . $e->getMessage());
        return 'Failed';
    }
}

/** Retry e-mails that failed (or were skipped while mail was off); used by the scheduled task. Returns how many were sent. */
function hd_mail_retry_failed(PDO $pdo, int $limit = 50): int
{
    if (!hd_mail_configured()) return 0;
    $n = 0;
    try {
        $ids = $pdo->query("SELECT id FROM hd_ticket_emails WHERE (status IN ('Failed','Skipped') OR (status IN ('Pending','Sending') AND created_at < (NOW() - INTERVAL 5 MINUTE))) AND attempts<3 AND created_at > (NOW() - INTERVAL 3 DAY) ORDER BY id LIMIT " . (int)$limit)->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $c = $pdo->prepare("UPDATE hd_ticket_emails SET status='Sending' WHERE id=? AND status IN ('Failed','Skipped','Pending','Sending')"); $c->execute([(int)$id]);
            if ($c->rowCount() && hd_mail_attempt($pdo, (int)$id) === 'Sent') $n++;
        }
    } catch (Throwable $e) { error_log('PRIMIS mail retry failed: ' . $e->getMessage()); }
    return $n;
}

/* ------------------------------------------------------------------ templates */

function hd_mail_h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/**
 * @param array<string,string> $details  label => value
 * $module / $where: the banner of the e-mail and where to look in PRIMIS when there is no link (other modules reuse this template).
 */
function hd_mail_render(string $heading, string $intro, array $details, string $url, string $buttonLabel, array $extra = [], string $module = 'HELP DESK', string $where = 'Help Desk > Tickets to view this ticket'): array
{
    $rows = ''; $txt = $heading . "\n\n" . $intro . "\n\n";
    foreach ($details as $k => $v) {
        if ($v === '' || $v === null) continue;
        $rows .= '<tr><td style="padding:7px 12px;background:#f1f5f9;color:#475569;font-size:13px;width:34%;border-bottom:1px solid #e2e8f0;">' . hd_mail_h($k) . '</td><td style="padding:7px 12px;color:#0f172a;font-size:14px;border-bottom:1px solid #e2e8f0;">' . nl2br(hd_mail_h((string)$v)) . '</td></tr>';
        $txt .= $k . ': ' . $v . "\n";
    }
    $notes = '';
    foreach ($extra as $n) { $notes .= '<p style="margin:14px 0 0;font-size:14px;color:#334155;line-height:1.5;">' . nl2br(hd_mail_h($n)) . '</p>'; $txt .= "\n" . $n . "\n"; }
    $btn = '';
    if ($url !== '') {
        $btn = '<p style="margin:22px 0 4px;"><a href="' . hd_mail_h($url) . '" style="background:#1769e0;color:#ffffff;text-decoration:none;padding:11px 20px;border-radius:6px;font-size:14px;font-weight:bold;display:inline-block;">' . hd_mail_h($buttonLabel) . '</a></p>'
             . '<p style="margin:6px 0 0;font-size:12px;color:#64748b;">Or copy this link: ' . hd_mail_h($url) . '</p>';
        $txt .= "\n" . $buttonLabel . ': ' . $url . "\n";
    } else {
        $txt .= "\nLog in to PRIMIS and open " . $where . ".\n";
    }
    $html = '<!doctype html><html><body style="margin:0;padding:0;background:#eef3fa;font-family:Segoe UI,Arial,sans-serif;"><div style="max-width:620px;margin:0 auto;padding:22px 12px;">'
        . '<div style="background:#0b2142;color:#ffffff;padding:16px 22px;border-radius:8px 8px 0 0;"><div style="font-size:12px;letter-spacing:1px;opacity:.8;">PRIMIS - ' . hd_mail_h($module) . '</div><div style="font-size:19px;font-weight:bold;margin-top:3px;">' . hd_mail_h($heading) . '</div></div>'
        . '<div style="background:#ffffff;padding:22px;border:1px solid #dbe3ee;border-top:0;border-radius:0 0 8px 8px;">'
        . '<p style="margin:0 0 16px;font-size:14px;color:#334155;line-height:1.55;">' . nl2br(hd_mail_h($intro)) . '</p>'
        . '<table role="presentation" cellspacing="0" cellpadding="0" style="width:100%;border:1px solid #e2e8f0;border-collapse:collapse;">' . $rows . '</table>' . $notes . $btn
        . '</div><p style="text-align:center;font-size:11px;color:#94a3b8;margin:14px 0 0;">' . hd_mail_h(hd_mail_footer_note()) . '</p></div></body></html>';
    return [$html, $txt . "\n" . hd_mail_footer_note() . "\n"];
}

/* ------------------------------------------------------------------ notification entry point */

function hd_person_by_user(PDO $pdo, int $userId): ?array
{
    if ($userId < 1) return null;
    $st = $pdo->prepare("SELECT TRIM(CONCAT_WS(' ',e.firstname,NULLIF(e.middlename,''),e.surname)) AS name, e.email_address AS email, e.phone_number AS phone FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=?");
    $st->execute([$userId]); $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

/**
 * Send the e-mails for a ticket event. $ctx: 'reason' (reopen reason), 'summary' (resolution summary), 'closed_by' ('requester'|'auto'|'staff').
 * Never throws.
 */
function hd_notify(PDO $pdo, int $ticketId, string $event, array $ctx = []): void
{
    try {
        $st = $pdo->prepare("SELECT t.*, TRIM(CONCAT_WS(' ',e.firstname,NULLIF(e.middlename,''),e.surname)) AS requester_name, e.email_address AS requester_email, e.phone_number AS requester_phone, c.name AS category_name
            FROM hd_tickets t LEFT JOIN employees e ON e.id=t.requester_id LEFT JOIN hd_ticket_categories c ON c.id=t.category_id WHERE t.id=?");
        $st->execute([$ticketId]); $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) return;
        $no = (string)$t['ticket_number']; $url = hd_ticket_url($ticketId); $subj = (string)$t['subject'];
        $d = fn(string $s): string => date('d M Y, H:i', strtotime($s));
        $base = ['Ticket number' => $no, 'Subject' => $subj, 'Category' => (string)$t['category_name'], 'Priority' => (string)$t['priority'], 'Status' => (string)$t['status']];
        $reqName = (string)($t['requester_name'] ?: 'Colleague'); $reqEmail = (string)($t['requester_email'] ?? '');
        $sent = [];   // lower-case e-mail addresses already served for this event (one e-mail per person)
        $sentSms = [];
        // one e-mail and one SMS per person per event; $sms is the short text message, $phone the recipient's mobile number
        $send = function (string $role, string $email, string $name, string $marker, string $subject, array $mail, string $sms = '', string $phone = '') use ($pdo, $ticketId, $event, &$sent, &$sentSms): void {
            $k = strtolower(trim($email));
            if ($k !== '' && !isset($sent[$k])) { $sent[$k] = 1; hd_mail_dispatch($pdo, $ticketId, $event, $role, $email, $name, $marker, $subject, $mail[0], $mail[1]); }
            $p = hd_sms_normalize($phone);
            if ($sms !== '' && $p !== '' && !isset($sentSms[$p])) { $sentSms[$p] = 1; hd_sms_dispatch($pdo, $ticketId, $event, $role, $p, $name, $marker, $sms); }
        };
        $managers = static function () use ($pdo): array {
            $q = $pdo->query("SELECT DISTINCT u.id, TRIM(CONCAT_WS(' ',e.firstname,NULLIF(e.middlename,''),e.surname)) AS name, e.email_address AS email, e.phone_number AS phone FROM users u JOIN employees e ON e.id=u.employee_id
                JOIN user_roles ur ON ur.user_id=u.id AND ur.is_active=1 JOIN roles r ON r.id=ur.role_id AND r.is_active=1
                WHERE u.is_active=1 AND r.role='Help Desk Manager/HICT' AND ((e.email_address IS NOT NULL AND e.email_address<>'') OR (e.phone_number IS NOT NULL AND e.phone_number<>''))");
            return $q->fetchAll(PDO::FETCH_ASSOC);
        };
        $cycle = (int)($t['reopen_count'] ?? 0);
        $sj = mb_strimwidth($subj, 0, 45, '...'); $reqPhone = (string)($t['requester_phone'] ?? '');

        switch ($event) {
            case 'created':
            case 'reopened':
                $re = $event === 'reopened'; $marker = $re ? 'r' . $cycle : 'c';
                $det = $base + ['Raised by' => $reqName, 'Created' => $d((string)$t['created_at'])];
                if ($re) { $det['Reopened'] = $d((string)($t['reopened_at'] ?: date('Y-m-d H:i:s'))); $det['Times reopened'] = (string)$cycle; $det['Reason for reopening'] = (string)($ctx['reason'] ?? ''); }
                // requester
                $m = $re
                    ? hd_mail_render('Your ticket has been reopened', "Your ticket $no has been reopened and is back in the Open stage. It will follow the normal workflow again and the Help Desk Manager has been notified.", $det, $url, 'View ticket')
                    : hd_mail_render('Your ticket has been registered', "Your ticket was successfully registered in PRIMIS. Please keep the ticket number $no for follow-up.", $det, $url, 'View ticket');
                $send('Requester', $reqEmail, $reqName, $marker, ($re ? "[$no] Ticket REOPENED: " : "[$no] Ticket registered: ") . $subj, $m,
                    $re ? "PRIMIS: Your ticket $no has been reopened and is back at the Open stage. Subject: $sj" : "PRIMIS: Your ticket $no has been registered. Subject: $sj. Keep this number for follow-up.", $reqPhone);
                // help desk managers
                foreach ($managers() as $mg) {
                    $m = $re
                        ? hd_mail_render('Ticket reopened - needs attention', "Ticket $no was reopened by $reqName because the issue was not resolved to their satisfaction. It is back in the Open stage and requires attention.", $det, $url, 'Open ticket')
                        : hd_mail_render('New ticket requires attention', "A new ticket was submitted by $reqName and requires attention.", $det, $url, 'Open ticket');
                    $send('Help Desk Manager', (string)$mg['email'], (string)$mg['name'], $marker, ($re ? "[$no] Ticket REOPENED - needs attention: " : "[$no] New ticket - needs attention: ") . $subj, $m,
                        $re ? "PRIMIS: Ticket $no was REOPENED by $reqName and needs attention. Subject: $sj" : "PRIMIS: New ticket $no from $reqName needs attention. Subject: $sj", (string)($mg['phone'] ?? ''));
                }
                break;

            case 'assigned':
                $agentId = (int)($t['assigned_to'] ?? 0); $agent = hd_person_by_user($pdo, $agentId);
                if (!$agent) return;
                $hid = (int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM hd_ticket_history WHERE ticket_id=' . $ticketId)->fetchColumn();
                $marker = 'a' . $agentId . ':' . $cycle . ':' . $hid;
                $det = $base + ['Requester' => $reqName, 'Requester phone' => (string)($t['requester_phone'] ?? ''), 'Requester email' => $reqEmail, 'Issue details' => (string)$t['description']];
                $send('Assigned Helpdesk Agent', (string)$agent['email'], (string)$agent['name'], $marker, "[$no] Ticket assigned to you: " . $subj,
                    hd_mail_render('A ticket has been assigned to you', "Ticket $no has been assigned to you. Please attend to it and update its status in PRIMIS.", $det, $url, 'Open ticket'),
                    "PRIMIS: Ticket $no is assigned to you. $sj. Requester: $reqName" . ($reqPhone !== '' ? ' (' . $reqPhone . ')' : ''), (string)$agent['phone']);
                $adet = $base + ['Assigned Helpdesk Agent' => (string)$agent['name'], 'Agent email' => (string)$agent['email'], 'Agent phone' => (string)$agent['phone']];
                $send('Requester', $reqEmail, $reqName, $marker, "[$no] Your ticket has been assigned: " . $subj,
                    hd_mail_render('Your ticket has been assigned', "Your ticket $no is now being handled by " . $agent['name'] . '. You can contact the Helpdesk Agent using the details below.', $adet, $url, 'View ticket'),
                    "PRIMIS: Your ticket $no is assigned to " . $agent['name'] . '.' . ((string)$agent['phone'] !== '' ? ' Tel: ' . $agent['phone'] . '.' : '') . ((string)$agent['email'] !== '' ? ' Email: ' . $agent['email'] : ''), $reqPhone);
                break;

            case 'resolved':
                $summary = trim((string)($ctx['summary'] ?? ''));
                if ($summary === '') { $q = $pdo->prepare('SELECT comment FROM hd_ticket_comments WHERE ticket_id=? ORDER BY id DESC LIMIT 1'); $q->execute([$ticketId]); $summary = trim((string)$q->fetchColumn()); }
                $agent = hd_person_by_user($pdo, (int)($t['assigned_to'] ?? 0));
                $det = $base + ['Resolved on' => $d((string)($t['resolved_at'] ?: date('Y-m-d H:i:s'))), 'Resolved by' => (string)($agent['name'] ?? ''), 'Resolution summary' => $summary !== '' ? $summary : 'The issue has been resolved.'];
                $send('Requester', $reqEmail, $reqName, 'v' . $cycle . ':' . (string)$t['resolved_at'], "[$no] Ticket resolved: " . $subj,
                    hd_mail_render('Your ticket has been resolved', "Ticket $no has been resolved.", $det, $url, 'Open ticket', [
                        'If you are satisfied, you can close the ticket in PRIMIS. If the issue persists, open the ticket in PRIMIS and choose "Reopen ticket" (give a short reason) and it will be handled again from the start.',
                        'If you take no action within 24 hours, the ticket will be closed automatically.']),
                    "PRIMIS: Your ticket $no has been resolved. Close it in PRIMIS if satisfied, or reopen it if the issue persists. It closes automatically after 24 hours.", $reqPhone);
                break;

            case 'status':   // In Progress / Pending / Cancelled: the requester is told about the new status
                $ns = (string)($ctx['status'] ?? (string)$t['status']);
                $info = [
                    'In Progress' => ['Your ticket is in progress', 'Ticket %s is now being worked on.', 'is now in progress', 'in progress', 'Work on your ticket has started. You will be notified when it is resolved.'],
                    'Pending'     => ['Your ticket is pending', 'Ticket %s has been put on hold (Pending).', 'is now pending', 'pending', 'Work on the ticket is temporarily on hold. The Helpdesk Agent will continue as soon as possible.'],
                    'Cancelled'   => ['Your ticket has been cancelled', 'Ticket %s has been cancelled.', 'has been cancelled', 'cancelled', 'This ticket will not be worked on further. If you still need help, please submit a new ticket.'],
                ][$ns] ?? null;
                if (!$info) return;
                $note = trim((string)($ctx['comment'] ?? ''));
                $agent = hd_person_by_user($pdo, (int)($t['assigned_to'] ?? 0));
                $det = $base + ['Updated on' => $d(date('Y-m-d H:i:s'))] + (($agent['name'] ?? '') !== '' ? ['Helpdesk Agent' => (string)$agent['name']] : []) + ($note !== '' ? [$ns === 'Cancelled' ? 'Reason' : 'Update' => $note] : []);
                $send('Requester', $reqEmail, $reqName, 's' . $cycle . ':' . $ns . ':' . date('YmdHis'), "[$no] Ticket " . $info[3] . ': ' . $subj,
                    hd_mail_render($info[0], sprintf($info[1], $no), $det, $url, 'View ticket', [$info[4]]),
                    "PRIMIS: Your ticket $no " . $info[2] . '.' . ($note !== '' ? ' ' . mb_strimwidth($note, 0, 80, '...') : ''), $reqPhone);
                break;

            case 'closed':
                $by = (string)($ctx['closed_by'] ?? 'staff');
                $how = $by === 'requester' ? 'You closed this ticket.' : ($by === 'auto' ? 'The ticket was closed automatically because it stayed in Resolved status for 24 hours without any action.' : 'The ticket was closed by the Help Desk.');
                $det = $base + ['Closed on' => $d((string)($t['closed_at'] ?: date('Y-m-d H:i:s')))];
                $send('Requester', $reqEmail, $reqName, 'x' . $cycle . ':' . (string)$t['closed_at'], "[$no] Ticket closed: " . $subj,
                    hd_mail_render('Your ticket has been closed', "This confirms that ticket $no has been closed. $how", $det, $url, 'View ticket'),
                    "PRIMIS: Your ticket $no has been closed on " . date('d M Y', strtotime((string)($t['closed_at'] ?: 'now'))) . '.' . ($by === 'auto' ? ' (Closed automatically after 24 hours.)' : ''), $reqPhone);
                break;
        }
    } catch (Throwable $e) {
        error_log('PRIMIS notification failed (' . $event . ' #' . $ticketId . '): ' . $e->getMessage());
    }
}
