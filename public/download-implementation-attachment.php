<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php'; require_login();
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
if ($id < 1) { http_response_code(404); exit('Attachment not found.'); }
$stmt = $pdo->prepare('SELECT a.*, r.task_code FROM tasksmis_implementation_attachments a JOIN tasksmis_implementation_reports r ON r.id=a.report_id WHERE a.id=? LIMIT 1');
$stmt->execute([$id]); $a = $stmt->fetch();
if (!$a) { http_response_code(404); exit('Attachment not found.'); }
// Allowed: the owning department (Budget Officer / HoS-HoU of that department) or reviewers, analysts and approvers
$privileged = user_can_any(['view_implementation_report_awaiting_review','view_implementation_report_awaiting_analysis','view_implementation_report_pending_approval','review_implementation_report','analyze_implementation_report','approve_implementation_report']);
$allowed = $privileged;
if (!$allowed && user_can_any(['view_implementation_report','create_implementation_report','edit_implementation_report'])) {
    $d = $pdo->prepare('SELECT e.department FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=? LIMIT 1'); $d->execute([(int)(current_user_id() ?? 0)]); $mine = (int)$d->fetchColumn();
    $t = $pdo->prepare('SELECT department FROM tasksmis_tasks WHERE task_code=? LIMIT 1'); $t->execute([$a['task_code']]); $theirs = (int)$t->fetchColumn();
    $allowed = $mine > 0 && $mine === $theirs;
}
if (!$allowed) { http_response_code(403); exit('Access denied.'); }
$path = dirname(__DIR__) . '/storage/implementation-attachments/' . basename((string)$a['stored_name']);
if (!is_file($path)) { http_response_code(404); exit('Attachment file is missing.'); }
$name = str_replace(["\r", "\n", '"'], ['', '', "'"], basename((string)$a['original_name']));
header('Content-Type: ' . ($a['mime_type'] ?: 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('Content-Disposition: attachment; filename="' . $name . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
exit;
