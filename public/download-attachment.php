<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php'; require_login();
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
if ($id < 1) { http_response_code(404); exit('Attachment not found.'); }
$stmt = $pdo->prepare('SELECT a.*, t.assigned_to, t.requester_id FROM hd_ticket_attachments a INNER JOIN hd_tickets t ON t.id=a.ticket_id WHERE a.id=? LIMIT 1');
$stmt->execute([$id]);
$a = $stmt->fetch();
if (!$a) { http_response_code(404); exit('Attachment not found.'); }
$user = auth_user();
$role = $user['role'] ?? '';
$scope = hd_ticket_scope();
$allowed = $scope === 'all'
    || ($scope === 'agent' && (int)($a['assigned_to'] ?? 0) === (int)($user['id'] ?? 0))
    || ((int)($a['requester_id'] ?? 0) > 0 && (int)($a['requester_id'] ?? 0) === hd_my_employee_id());
if (!$allowed) { http_response_code(403); exit('Access denied. Attachments are available only to the Help Desk Manager/HICT, the assigned Helpdesk Agent and the requester.'); }
$path = dirname(__DIR__) . '/storage/ticket-attachments/' . basename((string)$a['stored_name']);
if (!is_file($path)) { http_response_code(404); exit('Attachment file is missing.'); }
$name = str_replace(["
", "
", '"'], ['', '', "'"], basename((string)$a['original_name']));
header('Content-Type: ' . ($a['mime_type'] ?: 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('Content-Disposition: attachment; filename="' . $name . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
exit;
