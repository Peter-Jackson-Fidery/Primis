<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/attendance_config.php';
require_login();

/* Proof document of a leave / absence (?id=), for those who manage Leaves & Absence. ?inline=1 opens it in the browser. */
if (!user_can_any(['view_att_leaves', 'add_att_leaves', 'edit_att_leaves', 'deactivate_att_leaves'])) { http_response_code(403); exit('Access denied.'); }
$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$q = $pdo->prepare('SELECT proof_name, proof_stored, proof_mime FROM att_leaves WHERE id=? AND proof_stored IS NOT NULL LIMIT 1');
$q->execute([$id]); $a = $q->fetch(PDO::FETCH_ASSOC);
if (!$a) { http_response_code(404); exit('File not found.'); }
$path = dirname(__DIR__) . ATC_PROOF_STORAGE . '/' . basename((string)$a['proof_stored']);
if (!is_file($path)) { http_response_code(404); exit('The file is missing.'); }
$mime = isset(ATC_PROOF_TYPES[$a['proof_mime']]) ? (string)$a['proof_mime'] : 'application/octet-stream';
$inline = isset($_GET['inline']) && $mime !== 'application/octet-stream';
$name = str_replace(["\r", "\n", '"'], ['', '', "'"], basename((string)$a['proof_name']));
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
exit;
