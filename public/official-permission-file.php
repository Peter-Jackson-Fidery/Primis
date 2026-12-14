<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/official_permission.php';
require_login();

/* The attachment of a request (?id=) or its report (&report=1), for those who may read the request; or a signature (?signature=1): your own, or anyone's for the System Administrator (&user=). ?inline=1 opens the attachment in the browser. */
$userId = (int)(current_user_id() ?? 0);
if (isset($_GET['signature'])) {
    $target = ctype_digit((string)($_GET['user'] ?? '')) ? (int)$_GET['user'] : $userId;
    if ($target !== $userId && !primis_is_admin($userId)) { http_response_code(403); exit('Access denied.'); }
    if (!op_has_signature($target)) { http_response_code(404); exit('File not found.'); }
    header('Content-Type: image/png'); header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store');
    readfile(op_signature_path($target));
    exit;
}
$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$rows = $id > 0 ? op_rows($pdo, 'p.id=?', [$id]) : [];
$r = $rows[0] ?? null;
if (!$r) { http_response_code(404); exit('File not found.'); }
if (!op_can_view($pdo, $userId, $r)) { http_response_code(403); exit('Access denied.'); }
$isReport = isset($_GET['report']);
$stored = (string)($isReport ? $r['report_stored'] : $r['file_stored']);
$path = op_storage_dir() . '/' . basename($stored);
if ($stored === '' || !is_file($path)) { http_response_code(404); exit('The file is missing.'); }
$fileMime = (string)($isReport ? $r['report_mime'] : $r['file_mime']);
$mime = isset(OP_FILE_TYPES[$fileMime]) ? $fileMime : 'application/octet-stream';
$inline = isset($_GET['inline']) && $mime !== 'application/octet-stream';
$name = str_replace(["\r", "\n", '"'], ['', '', "'"], basename((string)($isReport ? $r['report_name'] : $r['file_name'])));
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
exit;
