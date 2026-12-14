<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/settings_employees.php';
require_login();

/* Passport photo of an employee (?id=): for those who manage employees, and the employee. */
$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$me = $pdo->prepare('SELECT employee_id FROM users WHERE id=?'); $me->execute([(int)(current_user_id() ?? 0)]);
if ((int)$me->fetchColumn() !== $id && !user_can_any(EMP_PERMS)) { http_response_code(403); exit('Access denied.'); }
$path = emp_photo_path($id);
if ($path === '') { http_response_code(404); exit('File not found.'); }
header('Content-Type: ' . (str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg'));
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
// A versioned address (&v=file time, see emp_photo_url) may be kept by this user's browser for a day: the top bar shows it on
// every page, and a replaced photo gets a new address. Unversioned requests (admin previews) are never stored.
header(isset($_GET['v']) ? 'Cache-Control: private, max-age=86400' : 'Cache-Control: private, no-store');
readfile($path);
exit;
