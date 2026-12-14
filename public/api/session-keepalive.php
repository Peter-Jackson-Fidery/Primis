<?php
declare(strict_types=1);
require_once __DIR__ . '/../../includes/functions.php';
require_login(false);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function expire_session_json(): never {
    $now = time();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', $now - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    http_response_code(401);
    echo json_encode(['ok' => false, 'expired' => true]);
    exit;
}

if (!auth_user()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'expired' => true]);
    exit;
}
$now = time();
$last = (int)($_SESSION['last_activity'] ?? 0);
if ($last <= 0 || $now - $last >= 900) expire_session_json();

$action = $_POST['action'] ?? 'check';
if ($action === 'extend') {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf'] ?? '', $token)) {
        http_response_code(419);
        echo json_encode(['ok' => false, 'error' => 'csrf']);
        exit;
    }
    $_SESSION['last_activity'] = $now;
    echo json_encode(['ok' => true, 'extended' => true]);
    exit;
}

echo json_encode(['ok' => true, 'expired' => false, 'remaining' => max(0, 900 - ($now - $last))]);
