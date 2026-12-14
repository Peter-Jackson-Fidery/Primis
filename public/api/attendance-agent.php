<?php
declare(strict_types=1);
/**
 * Endpoint of the office PC attendance agent (agent/primis-agent.php). See includes/attendance_agent.php.
 * POST, JSON body, headers X-Primis-Time (unix time) and X-Primis-Signature (Base64 HMAC-SHA256 of "<time>\n<body>").
 *   {"action":"poll", "agent":"OFFICE-PC", "version":"1.0"}
 *        -> the active devices and the queued device actions (now marked Running)
 *   {"action":"punches", "device_id":3, "ok":true, "serial":"...", "read":120, "punches":[{"pin":"111833506","punched_at":"2026-11-14 07:31:02","verify":1,"state":0}, ...]}
 *   {"action":"punches", "device_id":3, "ok":false, "message":"Device did not answer"}
 *        -> punches stored (duplicates ignored); the device's last sync recorded
 *   {"action":"result", "command_id":12, "ok":true, "message":"..."}
 *        -> the outcome of a queued action
 * Only works when config/attendance.php has 'mode' => 'agent'.
 */
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/attendance_agent.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
function aa_reply(int $code, array $data): never { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') aa_reply(405, ['ok' => false, 'error' => 'POST only']);
if (!att_agent_mode()) aa_reply(403, ['ok' => false, 'error' => 'The office PC agent is not switched on for this server (config/attendance.php)']);
$body = (string)file_get_contents('php://input', false, null, 0, 20 * 1024 * 1024 + 1);
if (strlen($body) > 20 * 1024 * 1024) aa_reply(413, ['ok' => false, 'error' => 'Request too large']);
try { att_agent_verify((string)($_SERVER['HTTP_X_PRIMIS_TIME'] ?? ''), $body, (string)($_SERVER['HTTP_X_PRIMIS_SIGNATURE'] ?? '')); }
catch (RuntimeException $e) { error_log('PRIMIS attendance agent refused from ' . ($_SERVER['REMOTE_ADDR'] ?? '?') . ': ' . $e->getMessage()); aa_reply(401, ['ok' => false, 'error' => $e->getMessage()]); }

$in = json_decode($body, true);
if (!is_array($in)) aa_reply(400, ['ok' => false, 'error' => 'Invalid JSON']);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$device = static function (PDO $pdo, $id): array {
    $q = $pdo->prepare('SELECT * FROM att_devices WHERE id=? AND is_active=1'); $q->execute([(int)$id]); $d = $q->fetch(PDO::FETCH_ASSOC);
    if (!$d) aa_reply(404, ['ok' => false, 'error' => 'Unknown or inactive device ' . (int)$id]);
    return $d;
};

try {
    switch ((string)($in['action'] ?? '')) {
        case 'poll':
            $pdo->prepare('REPLACE INTO att_agent_status (id, agent_name, last_seen_at, last_ip, version) VALUES (1, ?, NOW(), ?, ?)')
                ->execute([mb_substr((string)($in['agent'] ?? 'Office PC'), 0, 80), mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45), mb_substr((string)($in['version'] ?? ''), 0, 20)]);
            // an action the agent took but never answered (PC switched off half-way): close it so it does not stay "Running"
            $pdo->exec("UPDATE att_agent_commands SET status='Failed', result='No answer from the office PC', done_at=NOW() WHERE status='Running' AND picked_at < NOW() - INTERVAL " . ATT_AGENT_STALE_MINUTES . ' MINUTE');
            $cmds = [];
            foreach ($pdo->query("SELECT id, command, device_id, payload FROM att_agent_commands WHERE status='Pending' ORDER BY id LIMIT 20")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $claim = $pdo->prepare("UPDATE att_agent_commands SET status='Running', picked_at=NOW() WHERE id=? AND status='Pending'"); $claim->execute([(int)$c['id']]);
                if ($claim->rowCount() === 1) $cmds[] = ['id' => (int)$c['id'], 'command' => (string)$c['command'], 'device_id' => $c['device_id'] !== null ? (int)$c['device_id'] : null, 'payload' => $c['payload'] !== null ? json_decode((string)$c['payload'], true) : null];
            }
            $devs = $pdo->query("SELECT id, name, ip_address, port, protocol, comm_key FROM att_devices WHERE is_active=1 AND ip_address<>'0.0.0.0' AND port>0 ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($devs as &$d) { $d['id'] = (int)$d['id']; $d['port'] = (int)$d['port']; $d['comm_key'] = (int)$d['comm_key']; }
            unset($d);
            aa_reply(200, ['ok' => true, 'server_time' => date('Y-m-d H:i:s'), 'devices' => $devs, 'commands' => $cmds]);

        case 'punches':
            $d = $device($pdo, $in['device_id'] ?? 0);
            if (empty($in['ok'])) {
                $pdo->prepare("UPDATE att_devices SET last_sync_at=NOW(), last_sync_status='Failed', last_sync_message=? WHERE id=?")
                    ->execute([mb_substr('Office PC: ' . (string)($in['message'] ?? 'the device could not be read'), 0, 250), $d['id']]);
                aa_reply(200, ['ok' => true, 'new' => 0]);
            }
            $raw = (array)($in['punches'] ?? []);
            if (count($raw) > 50000) aa_reply(413, ['ok' => false, 'error' => 'At most 50000 punches per request']);
            $rows = []; $bad = 0;
            foreach ($raw as $p) {
                $pin = (string)($p['pin'] ?? ''); $at = (string)($p['punched_at'] ?? '');
                if (!preg_match('/^[A-Za-z0-9_\-]{1,24}$/', $pin) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at) || strtotime($at) === false) { $bad++; continue; }
                $num = static fn($v): ?int => is_numeric($v) && (int)$v >= 0 && (int)$v <= 255 ? (int)$v : null;
                $rows[] = ['pin' => $pin, 'punched_at' => $at, 'verify' => $num($p['verify'] ?? null), 'state' => $num($p['state'] ?? null)];
            }
            $new = $rows ? att_store_punches($pdo, (int)$d['id'], $rows, 'agent') : 0;
            $msg = 'Office PC: ' . (int)($in['read'] ?? count($raw)) . ' punches read, ' . count($rows) . ' sent, ' . $new . ' new' . ($bad ? ', ' . $bad . ' invalid skipped' : '');
            $pdo->prepare("UPDATE att_devices SET last_sync_at=NOW(), last_sync_status='Success', last_sync_message=?, serial_number=COALESCE(NULLIF(?, ''), serial_number) WHERE id=?")
                ->execute([mb_substr($msg, 0, 250), mb_substr((string)($in['serial'] ?? ''), 0, 60), $d['id']]);
            aa_reply(200, ['ok' => true, 'new' => $new, 'skipped' => $bad]);

        case 'result':
            $q = $pdo->prepare("SELECT * FROM att_agent_commands WHERE id=?"); $q->execute([(int)($in['command_id'] ?? 0)]); $c = $q->fetch(PDO::FETCH_ASSOC);
            if (!$c) aa_reply(404, ['ok' => false, 'error' => 'Unknown command']);
            $ok = !empty($in['ok']);
            $pdo->prepare('UPDATE att_agent_commands SET status=?, result=?, done_at=NOW() WHERE id=?')->execute([$ok ? 'Done' : 'Failed', mb_substr((string)($in['message'] ?? ''), 0, 2000), (int)$c['id']]);
            if ($ok && $c['command'] === 'push_users' && $c['payload']) {
                $ids = array_filter(array_map(static fn($u) => (int)($u['id'] ?? 0), (array)json_decode((string)$c['payload'], true)));
                if ($ids) $pdo->exec('UPDATE att_enrolments SET last_pushed_at=NOW() WHERE id IN (' . implode(',', $ids) . ')');
            }
            if ($ok && $c['command'] === 'test' && !empty($in['serial']) && $c['device_id']) $pdo->prepare("UPDATE att_devices SET serial_number=? WHERE id=?")->execute([mb_substr((string)$in['serial'], 0, 60), (int)$c['device_id']]);
            aa_reply(200, ['ok' => true]);

        default:
            aa_reply(400, ['ok' => false, 'error' => 'Unknown action']);
    }
} catch (Throwable $e) {
    error_log('PRIMIS attendance agent endpoint: ' . $e->getMessage());
    aa_reply(500, ['ok' => false, 'error' => 'Server error']);
}
