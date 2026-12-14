<?php
declare(strict_types=1);
/**
 * Attendance through the office PC agent (agent/primis-agent.php).
 *
 * The live server cannot reach the fingerprint devices on the office network. With config/attendance.php 'mode' => 'agent',
 * a PC in the office reads the devices and talks to PRIMIS over HTTPS (public/api/attendance-agent.php):
 *   - every minute it checks in ("poll") and does any queued device action: download punches now, test connection,
 *     send employees to the device;
 *   - every few minutes it downloads new punches by itself and sends them.
 * Every request is signed with the shared key (HMAC-SHA256 of "<unix time>\n<body>", Base64) and must be at most
 * 5 minutes old, so it cannot be forged or replayed. The PC only makes outgoing connections: nothing is opened in the office.
 * With 'mode' => 'direct' (or no config/attendance.php) PRIMIS reads the devices itself, as on a server inside the office.
 */
require_once __DIR__ . '/attendance.php';

const ATT_AGENT_MAX_AGE = 300;        // seconds: a signed request older (or newer) than this is refused
const ATT_AGENT_STALE_MINUTES = 15;   // a command the agent took but never answered is closed as failed after this

function att_agent_config(): array
{
    static $c = null;
    if ($c === null) {
        $f = dirname(__DIR__) . '/config/attendance.php';
        $c = (is_file($f) ? (array)(include $f) : []) + ['mode' => 'direct', 'agent_key' => ''];
    }
    return $c;
}

/** True when the devices are read by the office PC agent (the live server). */
function att_agent_mode(): bool { return att_agent_config()['mode'] === 'agent'; }

/** The signature of a request: Base64(HMAC-SHA256("<time>\n<body>", key)). */
function att_agent_sign(string $time, string $body, string $key): string
{
    return base64_encode(hash_hmac('sha256', $time . "\n" . $body, $key, true));
}

/** Checks a signed request. Throws RuntimeException with a short reason when it is not valid. */
function att_agent_verify(string $time, string $body, string $signature): void
{
    $key = (string)att_agent_config()['agent_key'];
    if (strlen($key) < 32) throw new RuntimeException('The agent key is not set on the server (config/attendance.php, at least 32 characters).');
    if (!ctype_digit($time) || abs(time() - (int)$time) > ATT_AGENT_MAX_AGE) throw new RuntimeException('The request time is missing or more than 5 minutes off: check the office PC clock.');
    if ($signature === '' || !hash_equals(att_agent_sign($time, $body, $key), $signature)) throw new RuntimeException('The signature does not match: check the agent key on the office PC.');
}

/**
 * Queue a device action for the agent. $command: sync | test | push_users. $deviceId null = every active device.
 * For push_users the employees to send (User ID + name) are taken now and travel with the command.
 */
function att_agent_queue(PDO $pdo, string $command, ?int $deviceId, int $userId, ?array $payload = null): int
{
    if (!in_array($command, ['sync', 'test', 'push_users'], true)) throw new RuntimeException('Unknown device action.');
    $pdo->prepare('INSERT INTO att_agent_commands (device_id, command, payload, requested_by) VALUES (?,?,?,?)')
        ->execute([$deviceId ?: null, $command, $payload !== null ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null, $userId ?: null]);
    return (int)$pdo->lastInsertId();
}

/** The employees to send to the devices (as atc_push_users() does directly): [['id','pin','name'], ...]. */
function att_agent_users(PDO $pdo, int $employeeId = 0): array
{
    $q = "SELECT en.id, en.pin, TRIM(CONCAT_WS(' ', e.firstname, NULLIF(e.middlename,''), e.surname)) AS name FROM att_enrolments en JOIN employees e ON e.id=en.employee_id WHERE en.is_active=1 AND e.is_active=1";
    $args = []; if ($employeeId > 0) { $q .= ' AND en.employee_id=?'; $args[] = $employeeId; }
    $st = $pdo->prepare($q . ' ORDER BY en.id'); $st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** When the office PC last checked in, and the latest device actions with their results (for the Devices screen). */
function att_agent_overview(PDO $pdo): array
{
    $s = $pdo->query('SELECT * FROM att_agent_status WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: null;
    $cmds = $pdo->query("SELECT c.*, d.name AS device_name FROM att_agent_commands c LEFT JOIN att_devices d ON d.id=c.device_id ORDER BY c.id DESC LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);
    $mins = $s && $s['last_seen_at'] ? (int)floor((time() - strtotime((string)$s['last_seen_at'])) / 60) : null;
    return ['status' => $s, 'minutes' => $mins, 'online' => $mins !== null && $mins <= 5, 'commands' => $cmds];
}

/** The flash message after queuing an action. */
function att_agent_queued_text(string $what): string
{
    return $what . ' was sent to the office PC. It is done within about a minute: the result appears under "Office PC" on Configuration > Devices.';
}
