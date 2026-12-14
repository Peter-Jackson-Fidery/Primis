<?php
declare(strict_types=1);
// Run from cron / Task Scheduler every few minutes, e.g.:  php /path/to/primis/tasks/auto-close-resolved.php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}
require_once __DIR__ . '/../config/database.php';   // provides $pdo (the old script never loaded it, so nothing was closed)
require_once __DIR__ . '/../includes/functions.php';

$closed = auto_close_resolved_tickets();
require_once __DIR__ . '/../includes/sicksheet_mail.php';
require_once __DIR__ . '/../includes/tasks_mail.php';
require_once __DIR__ . '/../includes/official_permission_mail.php';
[$opMail, $opSms] = op_retry_failed($pdo);   // official permission e-mails / SMS that failed earlier
// e-mails that failed earlier (mail server down) get another chance: Help Desk, sick sheets and Tasks Management
$retried = hd_mail_retry_failed($pdo) + ss_mail_retry_failed($pdo) + tm_mail_retry_failed($pdo) + $opMail; $retriedSms = hd_sms_retry_failed($pdo) + tm_sms_retry_failed($pdo) + ss_sms_retry_failed($pdo) + $opSms;
$reminded = ss_remind_pending($pdo);   // sick sheets unsigned for 2 / 4 working hours: reminder to the HROs, then the deputy authorisers
$tasksFallback = tm_deadline_fallback($pdo);   // Tasks: task deadline passed -> HoS/HoU still not told; 48 h later -> AAS PC
ss_mail_run_queue();
tm_mail_run_queue();
echo "Automatic ticket closure check completed. Closed: {$closed}. E-mails re-sent: {$retried}. SMS re-sent: {$retriedSms}. Sick sheet reminders: {$reminded}. Tasks deadline e-mails: {$tasksFallback}" . PHP_EOL;
