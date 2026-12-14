<?php
declare(strict_types=1);
/**
 * PRIMIS office attendance agent - runs on a PC in the office that is on the same network as the fingerprint devices.
 *
 * Every run (Windows Task Scheduler, every minute):
 *   1. checks in with PRIMIS ("poll"): gets the list of devices and any device action asked from PRIMIS
 *      (download punches now, test connection, send employees to the device) and does it;
 *   2. every 'full_sync_minutes' it downloads the punches of every device and sends the new ones to PRIMIS.
 * Every request is signed with the shared key (HMAC-SHA256 of "<unix time>\n<body>") and goes out over HTTPS: nothing is
 * opened on the office network. Punches already sent are sent again only for the last 'overlap_days' (PRIMIS ignores
 * duplicates), so nothing is lost if the internet or the server was down.
 *
 * Files (all in this folder): primis-agent.php, zk_client.php, agent-config.php (from agent-config.example.php),
 * run-agent.bat; it writes agent.log, agent-state.json and agent.lock. See README.txt.
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
const PRIMIS_AGENT_VERSION = '1.0';
date_default_timezone_set('Africa/Dar_es_Salaam');
$dir = __DIR__;

function agent_log(string $msg): void
{
    $f = __DIR__ . '/agent.log';
    if (is_file($f) && filesize($f) > 1024 * 1024) @rename($f, $f . '.1');   // keep it small: one old copy
    @file_put_contents($f, '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL, FILE_APPEND);
    echo $msg, PHP_EOL;
}

$zkFile = is_file("$dir/zk_client.php") ? "$dir/zk_client.php" : dirname($dir) . '/includes/zk_client.php';
if (!is_file($zkFile)) { agent_log('ERROR: zk_client.php is missing next to primis-agent.php.'); exit(1); }
require $zkFile;
if (!is_file("$dir/agent-config.php")) { agent_log('ERROR: copy agent-config.example.php to agent-config.php and fill it in.'); exit(1); }
$cfg = (array)(include "$dir/agent-config.php") + ['server' => '', 'key' => '', 'name' => (string)gethostname(), 'full_sync_minutes' => 5, 'overlap_days' => 2, 'verify_ssl' => true, 'timeout' => 30];
if ($cfg['server'] === '' || strlen((string)$cfg['key']) < 32) { agent_log('ERROR: agent-config.php needs the server address and the key (at least 32 characters).'); exit(1); }

$lock = fopen("$dir/agent.lock", 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { echo "Another run is still busy.\n"; exit(0); }

/** One signed request to PRIMIS. Returns the decoded reply; throws RuntimeException on any failure. */
function agent_api(array $cfg, array $data): array
{
    $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $t = (string)time();
    $sig = base64_encode(hash_hmac('sha256', $t . "\n" . $body, (string)$cfg['key'], true));
    $url = rtrim((string)$cfg['server'], '/') . '/api/attendance-agent.php';
    $headers = ['Content-Type: application/json', 'Accept: application/json', 'X-Primis-Time: ' . $t, 'X-Primis-Signature: ' . $sig];
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => (int)$cfg['timeout'], CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_SSL_VERIFYPEER => (bool)$cfg['verify_ssl'], CURLOPT_SSL_VERIFYHOST => $cfg['verify_ssl'] ? 2 : 0]);
        $out = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
        if ($out === false) throw new RuntimeException('Cannot reach PRIMIS (' . $err . ')');
    } else {
        $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => (int)$cfg['timeout'], 'ignore_errors' => true],
            'ssl' => ['verify_peer' => (bool)$cfg['verify_ssl'], 'verify_peer_name' => (bool)$cfg['verify_ssl']]]);
        $out = @file_get_contents($url, false, $ctx);
        if ($out === false) throw new RuntimeException('Cannot reach PRIMIS (check the internet and the server address)');
        $code = 0; foreach ($http_response_header ?? [] as $h) if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) $code = (int)$m[1];
    }
    $j = json_decode((string)$out, true);
    if ($code !== 200 || !is_array($j) || empty($j['ok'])) throw new RuntimeException('PRIMIS answered HTTP ' . $code . ': ' . (is_array($j) ? (string)($j['error'] ?? '') : mb_substr(trim(strip_tags((string)$out)), 0, 160)));
    return $j;
}

$stateFile = "$dir/agent-state.json";
$state = is_file($stateFile) ? (json_decode((string)file_get_contents($stateFile), true) ?: []) : [];
$state += ['last_full' => 0, 'max' => []];
$saveState = static function () use (&$state, $stateFile): void { @file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT)); };

$client = static fn(array $d, int $timeout = 8): ZkClient => new ZkClient((string)$d['ip_address'], (int)$d['port'], (string)$d['protocol'], (int)$d['comm_key'], $timeout);

/** Read one device and send its new punches. Returns a short summary; failures are reported to PRIMIS too. */
$syncDevice = function (array $d) use ($cfg, &$state, $saveState, $client): string {
    $id = (int)$d['id']; $name = (string)$d['name'];
    try {
        $zk = $client($d);
        try {
            $zk->connect(); $serial = '';
            try { $serial = trim($zk->getOption('~SerialNumber')); } catch (Throwable $e) {}
            try { $zk->disableDevice(); } catch (Throwable $e) {}
            try { $rows = $zk->getAttendance(); } finally { try { $zk->enableDevice(); } catch (Throwable $e) {} }
        } finally { $zk->disconnect(); }
    } catch (Throwable $e) {
        try { agent_api($cfg, ['action' => 'punches', 'device_id' => $id, 'ok' => false, 'message' => $e->getMessage()]); } catch (Throwable $e2) {}
        throw new RuntimeException($name . ': ' . $e->getMessage());
    }
    // only what is newer than what was already sent, minus a safety overlap (PRIMIS ignores duplicates)
    $since = isset($state['max'][$id]) ? date('Y-m-d H:i:s', strtotime($state['max'][$id]) - (int)$cfg['overlap_days'] * 86400) : '';
    $send = array_values(array_filter($rows, static fn($r) => $since === '' || $r['punched_at'] >= $since));
    usort($send, static fn($a, $b) => strcmp($a['punched_at'], $b['punched_at']));
    $new = 0; $chunks = array_chunk($send, 5000) ?: [[]];
    foreach ($chunks as $i => $chunk) {
        $r = agent_api($cfg, ['action' => 'punches', 'device_id' => $id, 'ok' => true, 'serial' => $serial, 'read' => count($rows), 'punches' => $chunk]);
        $new += (int)($r['new'] ?? 0);
        if ($chunk) { $state['max'][$id] = max($state['max'][$id] ?? '', end($chunk)['punched_at']); $saveState(); }
    }
    return $name . ': ' . count($rows) . ' punches read, ' . count($send) . ' sent, ' . $new . ' new';
};

try {
    $poll = agent_api($cfg, ['action' => 'poll', 'agent' => (string)$cfg['name'], 'version' => PRIMIS_AGENT_VERSION]);
} catch (Throwable $e) { agent_log('ERROR: ' . $e->getMessage()); exit(1); }
$devices = []; foreach ((array)($poll['devices'] ?? []) as $d) $devices[(int)$d['id']] = $d;
$synced = [];

// 1. the actions asked from PRIMIS
foreach ((array)($poll['commands'] ?? []) as $c) {
    $cid = (int)$c['id']; $targets = $c['device_id'] ? array_filter([$devices[(int)$c['device_id']] ?? null]) : $devices;
    $ok = true; $lines = [];
    try {
        if (!$targets) throw new RuntimeException('The device is not active in PRIMIS.');
        foreach ($targets as $d) {
            try {
                if ($c['command'] === 'sync') { $lines[] = $syncDevice($d); $synced[(int)$d['id']] = true; }
                elseif ($c['command'] === 'test') {
                    $zk = $client($d, 6);
                    try { $zk->connect(); $serial = ''; try { $serial = trim($zk->getOption('~SerialNumber')); } catch (Throwable $e) {}
                        $time = $zk->getTime(); $sz = $zk->getSizes();
                        $lines[] = $d['name'] . ' is reachable from the office PC. ' . ($serial !== '' ? 'Serial ' . $serial . '. ' : '') . 'Device clock: ' . $time . '. Users: ' . $sz['users'] . ', punches stored: ' . $sz['records'] . '.';
                    } finally { $zk->disconnect(); }
                } elseif ($c['command'] === 'push_users') {
                    $users = (array)($c['payload'] ?? []);
                    $zk = $client($d, 8);
                    try {
                        $zk->connect(); $zk->disableDevice();
                        $have = []; $maxUid = 0;
                        foreach ($zk->getUsers() as $u) { $have[$u['pin']] = $u['uid']; $maxUid = max($maxUid, $u['uid']); }
                        $n = 0; foreach ($users as $u) { $uid = $have[$u['pin']] ?? ++$maxUid; $zk->setUser((int)$uid, (string)$u['pin'], (string)$u['name']); $n++; }
                        try { $zk->enableDevice(); } catch (Throwable $e) {}
                        $lines[] = $d['name'] . ': ' . $n . ' employee(s) sent. Now enrol each fingerprint on the device (Menu > User Mgt > select the user > Enroll FP).';
                    } finally { $zk->disconnect(); }
                } else throw new RuntimeException('Unknown action ' . $c['command']);
            } catch (Throwable $e) { $ok = false; $lines[] = (str_contains($e->getMessage(), (string)$d['name']) ? '' : $d['name'] . ': ') . $e->getMessage(); }
        }
    } catch (Throwable $e) { $ok = false; $lines[] = $e->getMessage(); }
    try { agent_api($cfg, ['action' => 'result', 'command_id' => $cid, 'ok' => $ok, 'message' => implode(' | ', $lines)] + (isset($serial) && $serial !== '' && $c['command'] === 'test' ? ['serial' => $serial] : [])); }
    catch (Throwable $e) { agent_log('ERROR reporting action #' . $cid . ': ' . $e->getMessage()); }
    agent_log('Action #' . $cid . ' ' . $c['command'] . ': ' . ($ok ? 'done' : 'FAILED') . ' - ' . implode(' | ', $lines));
}

// 2. the regular download of every device
if (time() - (int)$state['last_full'] >= (int)$cfg['full_sync_minutes'] * 60) {
    foreach ($devices as $id => $d) {
        if (isset($synced[$id])) continue;
        try { agent_log($syncDevice($d)); } catch (Throwable $e) { agent_log('ERROR ' . $e->getMessage()); }
    }
    $state['last_full'] = time(); $saveState();
}
