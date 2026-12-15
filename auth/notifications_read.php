<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$token = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
if (!verify_csrf_token(is_string($token) ? $token : null)) {
    http_response_code(419);
    echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

$user = current_user();
$pdo = get_db();
$stmt = $pdo->prepare(
    'UPDATE notifications
     SET is_read = 1, read_at = NOW()
     WHERE user_id = :user_id AND is_read = 0'
);
$stmt->execute([':user_id' => $user['id']]);

echo json_encode([
    'ok'      => true,
    'updated' => $stmt->rowCount(),
]);
