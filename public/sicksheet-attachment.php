<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/sicksheet.php';
require_login();

/* Completed sick sheet form (?id=) or emergency hospital document (?em=): the owner, or the HRO / register viewers. ?inline=1 opens it in the browser. */
$me = ss_employee_of_user($pdo, (int)(current_user_id() ?? 0));
if (isset($_GET['fu'])) {   // proof of a follow-up visit
    $id = ctype_digit((string)$_GET['fu']) ? (int)$_GET['fu'] : 0;
    $q = $pdo->prepare('SELECT f.original_name, f.stored_name, f.mime_type, s.employee_id FROM sp_sicksheet_followups f JOIN sp_sicksheets s ON s.id=f.sicksheet_id WHERE f.id=? AND f.stored_name IS NOT NULL LIMIT 1');
    $q->execute([$id]); $a = $q->fetch(PDO::FETCH_ASSOC);
    if (!$a) { http_response_code(404); exit('File not found.'); }
    $own = $me && (int)$me['id'] === (int)$a['employee_id'] && user_can('view_own_sick_sheets');
    if (!$own && (!user_can_any(['view_returned_sick_sheet_forms', 'record_excuse_duty', 'view_sick_sheet_register']) || !ws_same($pdo, (int)current_user_id(), (int)$a['employee_id']))) { http_response_code(403); exit('Access denied.'); }
} elseif (isset($_GET['em'])) {
    $id = ctype_digit((string)$_GET['em']) ? (int)$_GET['em'] : 0;
    $q = $pdo->prepare('SELECT a.*, m.employee_id FROM sp_emergency_attachments a JOIN sp_emergencies m ON m.id=a.emergency_id WHERE a.id=? LIMIT 1');
    $q->execute([$id]); $a = $q->fetch(PDO::FETCH_ASSOC);
    if (!$a) { http_response_code(404); exit('File not found.'); }
    $own = $me && (int)$me['id'] === (int)$a['employee_id'] && user_can('report_emergency_treatment');
    if (!$own && (!user_can('record_emergency_treatment') || !ws_same($pdo, (int)current_user_id(), (int)$a['employee_id']))) { http_response_code(403); exit('Access denied.'); }
} else {
    $id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
    $q = $pdo->prepare('SELECT a.*, s.employee_id, s.sheet_no FROM sp_sicksheet_attachments a JOIN sp_sicksheets s ON s.id=a.sicksheet_id WHERE a.id=? LIMIT 1');
    $q->execute([$id]); $a = $q->fetch(PDO::FETCH_ASSOC);
    if (!$a) { http_response_code(404); exit('File not found.'); }
    $own = $me && (int)$me['id'] === (int)$a['employee_id'] && user_can('view_own_sick_sheets');
    if (!$own && (!user_can_any(['view_returned_sick_sheet_forms', 'record_excuse_duty', 'view_sick_sheet_register', 'view_sick_sheet_requests']) || !ws_same($pdo, (int)current_user_id(), (int)$a['employee_id']))) { http_response_code(403); exit('Access denied.'); }
}
$path = ss_storage_dir() . '/' . basename((string)$a['stored_name']);
if (!is_file($path)) { http_response_code(404); exit('The file is missing.'); }
$mime = isset(SS_UPLOAD_TYPES[$a['mime_type']]) ? (string)$a['mime_type'] : 'application/octet-stream';
$inline = isset($_GET['inline']) && $mime !== 'application/octet-stream';
$name = str_replace(["\r", "\n", '"'], ['', '', "'"], basename((string)$a['original_name']));
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
exit;
