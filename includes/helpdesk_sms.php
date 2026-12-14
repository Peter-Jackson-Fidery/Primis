<?php
declare(strict_types=1);
/**
 * Help Desk SMS notifications (same events and recipients as the e-mails, see hd_notify() in helpdesk_mail.php).
 * Every SMS is recorded in hd_ticket_sms (Sent / Failed / Skipped) with a unique dedupe_key so it is never sent twice,
 * and is sent after the page has been delivered to the browser so tickets stay fast.
 */

function hd_sms_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = dirname(__DIR__) . '/config/sms.php';
        $c = is_file($file) ? (array)(include $file) : [];
        $cfg = $c + ['driver' => '', 'sender' => 'PRIMIS', 'country_code' => '255', 'timeout' => 8];
    }
    return $cfg;
}

function hd_sms_configured(): bool
{
    $c = hd_sms_config(); $d = (string)$c['driver'];
    return match ($d) {
        'log' => true,
        'mgov' => !empty($c['mgov']['api_key']) && !empty($c['mgov']['system_id']) && !empty($c['mgov']['sender_id']) && !empty($c['mgov']['service_id']),
        'beem' => !empty($c['beem']['api_key']) && !empty($c['beem']['secret_key']),
        'nextsms' => !empty($c['nextsms']['username']) && !empty($c['nextsms']['password']),
        'africastalking' => !empty($c['africastalking']['username']) && !empty($c['africastalking']['api_key']),
        'http' => !empty($c['http']['url']),
        default => false,
    };
}

/** 0712 345 678 / 712345678 / +255712345678 -> 255712345678 ('' when it cannot be a valid mobile number). */
function hd_sms_normalize(?string $phone): string
{
    $d = preg_replace('/\D+/', '', (string)$phone) ?? '';
    if ($d === '') return '';
    $cc = preg_replace('/\D+/', '', (string)hd_sms_config()['country_code']) ?: '255';
    if (str_starts_with($d, '00')) $d = substr($d, 2);
    if (str_starts_with($d, $cc) && strlen($d) === strlen($cc) + 9) return $d;
    if (str_starts_with($d, '0')) $d = substr($d, 1);
    return strlen($d) === 9 ? $cc . $d : '';
}

/** Plain GSM-friendly text, at most 300 characters (two SMS parts). */
function hd_sms_clean(string $m): string
{
    $m = strtr($m, ["\u{2013}" => '-', "\u{2014}" => '-', "\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"', "\u{2026}" => '...']);
    $m = trim(preg_replace('/\s+/u', ' ', $m) ?? '');
    return mb_strlen($m) > 300 ? mb_substr($m, 0, 297) . '...' : $m;
}

/** POST helper (cURL when available, otherwise streams). Returns [httpCode, body]. */
function hd_sms_http(string $method, string $url, array $headers, string $body, int $timeout): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => $timeout, CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => $body]);
        $out = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
        if ($out === false) throw new RuntimeException('Cannot reach the SMS gateway (' . $err . ')');
        return [$code, (string)$out];
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => $timeout, 'ignore_errors' => true]]);
    $out = @file_get_contents($url, false, $ctx);
    if ($out === false) throw new RuntimeException('Cannot reach the SMS gateway');
    $code = 0; foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int)$m[1];
    return [$code, (string)$out];
}

/**
 * The mGov request for one SMS: [url, headers, body]. The JSON body is signed with the API key (HMAC-SHA256, Base64) in the
 * "hash" header, and the System ID goes in "sysId" (eGA mGov Push SMS documentation). The exact body string that is signed
 * is the one sent.
 */
function hd_sms_mgov_request(array $c, string $to, string $message): array
{
    $g = (array)($c['mgov'] ?? []);
    $tz = new DateTimeZone('Africa/Dar_es_Salaam');
    $body = json_encode([
        'recipients'      => $to,
        'message'         => $message,
        'datetime'        => (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s'),
        'mobileServiceId' => (string)$g['service_id'],
        'senderId'        => (string)$g['sender_id'],
        'messageId'       => bin2hex(random_bytes(16)),   // unique per SMS
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    // eGA: HMAC-SHA256 of the body with the API key, then Base64. 'hash_hex' => true signs the hex digest instead (only if eGA asks).
    $sig = hash_hmac('sha256', (string)$body, (string)$g['api_key'], empty($g['hash_hex']));
    return [(string)($g['url'] ?? '') ?: 'https://mgov.gov.go.tz/gateway/sms/v2/send-sms',
        ['Content-Type: application/json', 'Accept: application/json', 'hash: ' . base64_encode($sig), 'sysId: ' . (string)$g['system_id']], (string)$body];
}

/** A short reason for an mGov status code (from eGA's response code table). */
function hd_sms_mgov_reason(int $code, string $fallback): string
{
    $reasons = [48206 => 'SMS balance is insufficient', 48207 => 'the message contains restricted words', 48225 => 'invalid phone number',
        48228 => 'unexpected error at mGov', 48229 => 'not authorised to use this Service ID', 48231 => 'Sender ID not registered',
        48241 => 'API key or credentials invalid', 48242 => 'a required field is missing', 48243 => 'API user invalid',
        48244 => 'Sender ID not whitelisted', 48245 => 'wrong date-time format', 48246 => 'mandatory headers missing',
        48247 => 'no SMS account found for the balance', 48248 => 'Sender ID deactivated', 48249 => 'validation error in the request',
        48250 => 'authentication failed', 48251 => 'unauthorised access', 48252 => 'gateway timeout at mGov',
        48253 => 'balance could not be deducted', 48259 => 'System ID invalid', 48260 => 'hash does not match (check the API key)',
        48261 => 'mGov internal error'];
    return $reasons[$code] ?? mb_substr(trim($fallback), 0, 160);
}

/** Deliver one SMS through the configured gateway. Throws RuntimeException with a short reason on failure. */
function hd_sms_deliver(string $to, string $message): void
{
    $c = hd_sms_config(); $drv = (string)$c['driver']; $to = preg_replace('/\D+/', '', $to) ?? ''; $timeout = max(3, (int)$c['timeout']); $sender = (string)$c['sender'];
    if ($drv === 'log') {
        $dir = dirname(__DIR__) . '/storage/logs'; if (!is_dir($dir)) @mkdir($dir, 0700, true);
        @file_put_contents($dir . '/sms.log', '[' . date('Y-m-d H:i:s') . "] To: $to | $message\n", FILE_APPEND); return;
    }
    $fail = static fn(int $code, string $body): RuntimeException => new RuntimeException('Gateway replied HTTP ' . $code . ': ' . mb_substr(trim(strip_tags($body)), 0, 160));
    if ($drv === 'mgov') {   // eGA mGov (Government Mobile Platform), Push SMS API v2
        [$url, $headers, $payload] = hd_sms_mgov_request($c, $to, $message);
        [$code, $body] = hd_sms_http('POST', $url, $headers, $payload, $timeout);
        $j = json_decode($body, true);
        $st = (int)($j['statusCode'] ?? 0);
        if ($code < 200 || $code >= 300 || !is_array($j) || empty($j['success']) || ($st !== 0 && $st !== 48200)) {
            throw new RuntimeException('mGov ' . ($st ?: 'HTTP ' . $code) . ': ' . hd_sms_mgov_reason($st, (string)($j['statusMessage'] ?? strip_tags($body))));
        }
        return;
    }
    if ($drv === 'beem') {
        $b = $c['beem'];
        [$code, $body] = hd_sms_http('POST', (string)$b['url'], ['Content-Type: application/json', 'Authorization: Basic ' . base64_encode($b['api_key'] . ':' . $b['secret_key'])],
            json_encode(['source_addr' => $sender, 'schedule_time' => '', 'encoding' => 0, 'message' => $message, 'recipients' => [['recipient_id' => 1, 'dest_addr' => $to]]]), $timeout);
        $j = json_decode($body, true);
        if ($code < 200 || $code >= 300 || (isset($j['successful']) && !$j['successful'])) throw $fail($code, $body);
        return;
    }
    if ($drv === 'nextsms') {
        $b = $c['nextsms'];
        [$code, $body] = hd_sms_http('POST', (string)$b['url'], ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Basic ' . base64_encode($b['username'] . ':' . $b['password'])],
            json_encode(['from' => $sender, 'to' => $to, 'text' => $message]), $timeout);
        if ($code < 200 || $code >= 300) throw $fail($code, $body);
        return;
    }
    if ($drv === 'africastalking') {
        $b = $c['africastalking'];
        [$code, $body] = hd_sms_http('POST', (string)$b['url'], ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded', 'apiKey: ' . $b['api_key']],
            http_build_query(array_filter(['username' => $b['username'], 'to' => '+' . $to, 'message' => $message, 'from' => $sender])), $timeout);
        $j = json_decode($body, true); $st = (string)($j['SMSMessageData']['Recipients'][0]['status'] ?? '');
        if ($code < 200 || $code >= 300 || ($st !== '' && $st !== 'Success')) throw $fail($code, $body);
        return;
    }
    if ($drv === 'http') {
        $b = $c['http']; $num = !empty($b['plus']) ? '+' . $to : $to;
        $sub = fn($v) => is_string($v) ? strtr($v, ['{to}' => $num, '{message}' => $message, '{sender}' => $sender]) : $v;
        $fields = array_map($sub, (array)($b['body'] ?? []));
        $headers = array_map($sub, (array)($b['headers'] ?? []));
        $method = strtoupper((string)($b['method'] ?? 'POST')); $url = (string)$sub($b['url']);
        if (!empty($b['basic_auth'])) $headers[] = 'Authorization: Basic ' . base64_encode((string)$b['basic_auth']);
        if (($b['format'] ?? 'json') === 'form') { $headers[] = 'Content-Type: application/x-www-form-urlencoded'; $payload = http_build_query($fields); }
        else { $headers[] = 'Content-Type: application/json'; $payload = json_encode($fields); }
        if ($method === 'GET') { $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($fields); $payload = ''; }
        [$code, $body] = hd_sms_http($method, $url, $headers, $payload, $timeout);
        if ($code < 200 || $code >= 300) throw $fail($code, $body);
        return;
    }
    throw new RuntimeException('SMS gateway not configured');
}

/* ------------------------------------------------------------------ recording + queue */

$GLOBALS['__hd_sms_queue'] = $GLOBALS['__hd_sms_queue'] ?? [];

/** Record one SMS and queue it for sending after the page response. Returns 'Queued', 'Skipped' or 'Duplicate'. */
function hd_sms_dispatch(PDO $pdo, int $ticketId, string $event, string $role, string $phone, string $name, string $marker, string $message): string
{
    $phone = hd_sms_normalize($phone); $message = hd_sms_clean($message);
    if ($phone === '' || $message === '') return 'Skipped';
    $key = sha1($ticketId . '|' . $event . '|' . $phone . '|' . $marker);
    try {
        $ins = $pdo->prepare("INSERT IGNORE INTO hd_ticket_sms (ticket_id,event_type,recipient_role,recipient_name,recipient_phone,message,dedupe_key,status,attempts) VALUES (?,?,?,?,?,?,?,'Pending',0)");
        $ins->execute([$ticketId, $event, $role, $name, $phone, $message, $key]);
        if ($ins->rowCount() === 0) {
            $claim = $pdo->prepare("UPDATE hd_ticket_sms SET status='Pending' WHERE dedupe_key=? AND status IN ('Failed','Skipped') AND attempts<3");
            $claim->execute([$key]);
            if ($claim->rowCount() === 0) return 'Duplicate';
        }
        $id = (int)$pdo->query("SELECT id FROM hd_ticket_sms WHERE dedupe_key=" . $pdo->quote($key))->fetchColumn();
        hd_mail_register_queue();
        $GLOBALS['__hd_sms_queue'][] = $id;
        return 'Queued';
    } catch (Throwable $e) {
        error_log('PRIMIS sms record failed: ' . $e->getMessage());
        return 'Failed';
    }
}

/** Send the stored SMS with this id (already claimed as Sending) and store the outcome. */
function hd_sms_attempt(PDO $pdo, int $id): string
{
    $st = $pdo->prepare('SELECT * FROM hd_ticket_sms WHERE id=?'); $st->execute([$id]); $m = $st->fetch(PDO::FETCH_ASSOC);
    if (!$m) return 'Failed';
    if (!hd_sms_configured()) {
        $pdo->prepare("UPDATE hd_ticket_sms SET status='Skipped', last_error='SMS is not configured (see config/sms.php)' WHERE id=?")->execute([$id]);
        return 'Skipped';
    }
    try {
        hd_sms_deliver((string)$m['recipient_phone'], (string)$m['message']);
        $pdo->prepare("UPDATE hd_ticket_sms SET status='Sent', attempts=attempts+1, last_error=NULL, sent_at=NOW() WHERE id=?")->execute([$id]);
        return 'Sent';
    } catch (Throwable $e) {
        $pdo->prepare("UPDATE hd_ticket_sms SET status='Failed', attempts=attempts+1, last_error=? WHERE id=?")->execute([mb_substr($e->getMessage(), 0, 240), $id]);
        error_log('PRIMIS sms send failed (#' . $id . '): ' . $e->getMessage());
        return 'Failed';
    }
}

/** Called from the shutdown queue: send the SMS recorded during this request. */
function hd_sms_run(PDO $pdo, array $ids): void
{
    foreach ($ids as $id) {
        try {
            $c = $pdo->prepare("UPDATE hd_ticket_sms SET status='Sending' WHERE id=? AND status='Pending'"); $c->execute([$id]);
            if ($c->rowCount() === 1) hd_sms_attempt($pdo, (int)$id);
        } catch (Throwable $e) { error_log('PRIMIS sms queue failed: ' . $e->getMessage()); }
    }
}

/** Retry SMS that failed (or were skipped while SMS was off / stuck); used by the scheduled task. Returns how many were sent. */
function hd_sms_retry_failed(PDO $pdo, int $limit = 50): int
{
    if (!hd_sms_configured()) return 0;
    $n = 0;
    try {
        $ids = $pdo->query("SELECT id FROM hd_ticket_sms WHERE (status IN ('Failed','Skipped') OR (status IN ('Pending','Sending') AND created_at < (NOW() - INTERVAL 5 MINUTE))) AND attempts<3 AND created_at > (NOW() - INTERVAL 1 DAY) ORDER BY id LIMIT " . (int)$limit)->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $c = $pdo->prepare("UPDATE hd_ticket_sms SET status='Sending' WHERE id=? AND status IN ('Failed','Skipped','Pending','Sending')"); $c->execute([(int)$id]);
            if ($c->rowCount() && hd_sms_attempt($pdo, (int)$id) === 'Sent') $n++;
        }
    } catch (Throwable $e) { error_log('PRIMIS sms retry failed: ' . $e->getMessage()); }
    return $n;
}
