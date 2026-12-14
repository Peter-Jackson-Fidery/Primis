<?php
declare(strict_types=1);
// Downloads new punches from every active attendance terminal over the LAN.
// Run every 5 minutes:
//   Linux cron:               every 5 min ->  php /path/to/primis/tasks/attendance-sync.php
//   Windows Task Scheduler:   php.exe C:\path\to\primis\tasks\attendance-sync.php  (repeat every 5 minutes)
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require_once __DIR__ . '/../config/database.php';   // provides $pdo
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/attendance.php';
require_once __DIR__ . '/../includes/attendance_agent.php';
if (att_agent_mode()) { echo "Attendance devices are read by the office PC agent (config/attendance.php 'mode' => 'agent'): nothing to do here.\n"; exit(0); }

$lock = fopen(sys_get_temp_dir() . '/primis_attendance_sync.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { echo "Another sync is still running.\n"; exit(0); }
try {
    $res = att_sync_all($pdo);
    if (!$res) echo "No active attendance device.\n";
    foreach ($res as $r) echo date('Y-m-d H:i:s'), ' ', $r['device'], ': ', ($r['ok'] ? 'OK ' : 'FAILED '), $r['message'], "\n";
} catch (Throwable $e) { fwrite(STDERR, 'Sync error: ' . $e->getMessage() . "\n"); exit(1); }
