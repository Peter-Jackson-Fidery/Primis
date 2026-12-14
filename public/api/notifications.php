<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/notifications.php';
require_login(false); // polling must not keep the session alive: idle timeout still applies
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
try {
    $u = auth_user();
    if (!$u) { http_response_code(401); echo json_encode(['error' => 'Authentication required']); exit; }
    echo json_encode(notifications_for_user($pdo, (int)$u['id']), JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Could not load notifications', 'total' => 0, 'modules' => []]);
}
