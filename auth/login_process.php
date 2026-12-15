<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('login.php');
}

require_csrf();

$allowedRoles = ['admin', 'tenant', 'caretaker'];
$loginRole = strtolower(trim((string)($_POST['login_role'] ?? 'admin')));
if (!in_array($loginRole, $allowedRoles, true)) {
    $loginRole = 'admin';
}

$email = trim((string)($_POST['email'] ?? ''));
$password = (string)($_POST['password'] ?? '');

$result = attempt_login($email, $password, $loginRole);

if (!$result['ok']) {
    $_SESSION['_old_login_email'] = $email;
    set_flash('danger', $result['error'] ?? 'Authentication failed.');
    redirect('login.php?role=' . urlencode($loginRole));
}

set_flash('success', 'Welcome back, ' . $result['user']['name'] . '!');
redirect($result['redirect']);
