<?php
declare(strict_types=1);

/**
 * Smart Building Management - Authentication & Role-Based Authorization
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/functions.php';

init_secure_session();

/**
 * Returns dashboard path for a given user role.
 */
function dashboard_path_for_role(string $role): string
{
    return match ($role) {
        'admin'     => 'admin/dashboard.php',
        'tenant'    => 'tenant/dashboard.php',
        'caretaker' => 'caretaker/dashboard.php',
        default     => 'login.php',
    };
}

/**
 * Check if a user is authenticated.
 */
function is_logged_in(): bool
{
    return isset($_SESSION['user_id'], $_SESSION['role']) && (int)$_SESSION['user_id'] > 0;
}

/**
 * Returns the currently logged-in user summary from session, or null.
 */
function current_user(): ?array
{
    if (!is_logged_in()) {
        return null;
    }

    return [
        'id'          => (int)$_SESSION['user_id'],
        'building_id' => (int)($_SESSION['building_id'] ?? DEFAULT_BUILDING_ID),
        'name'        => (string)($_SESSION['user_name'] ?? ''),
        'email'       => (string)($_SESSION['user_email'] ?? ''),
        'role'        => (string)$_SESSION['role'],
        'tenant_id'   => isset($_SESSION['tenant_id']) ? (int)$_SESSION['tenant_id'] : null,
        'unit_id'     => isset($_SESSION['unit_id']) ? (int)$_SESSION['unit_id'] : null,
    ];
}

/**
 * Active building ID for multi-building isolation.
 */
function current_building_id(): int
{
    return (int)($_SESSION['building_id'] ?? DEFAULT_BUILDING_ID);
}

/**
 * Attempt user login with optional strict role portal enforcement.
 *
 * @return array{ok: bool, error?: string, redirect?: string, user?: array}
 */
function attempt_login(string $email, string $password, ?string $expectedRole = null): array
{
    $email = strtolower(trim($email));
    if ($email === '' || $password === '') {
        return ['ok' => false, 'error' => 'Please enter both email address and password.'];
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Please enter a valid email address.'];
    }

    $pdo = get_db();
    $stmt = $pdo->prepare(
        'SELECT id, building_id, name, email, phone, password_hash, role, specialty, status
         FROM users
         WHERE email = :email
         LIMIT 1'
    );
    $stmt->execute([':email' => $email]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        return ['ok' => false, 'error' => 'Invalid email or password.'];
    }

    if ($user['status'] !== 'active') {
        return ['ok' => false, 'error' => 'Your account is currently ' . $user['status'] . '. Contact building management.'];
    }

    if ($expectedRole !== null && $expectedRole !== '' && $user['role'] !== $expectedRole) {
        $portalLabel = ucfirst($expectedRole);
        return [
            'ok'    => false,
            'error' => sprintf('Access denied on %s portal. Please sign in through the %s login tab.', $portalLabel, ucfirst($user['role'])),
        ];
    }

    $tenantId = null;
    $unitId = null;
    if ($user['role'] === 'tenant') {
        $tStmt = $pdo->prepare('SELECT id, unit_id, status FROM tenants WHERE user_id = :uid LIMIT 1');
        $tStmt->execute([':uid' => (int)$user['id']]);
        $tenant = $tStmt->fetch();
        if (!$tenant) {
            return ['ok' => false, 'error' => 'Tenant profile not found. Please contact the building administrator.'];
        }
        $tenantId = (int)$tenant['id'];
        $unitId = $tenant['unit_id'] !== null ? (int)$tenant['unit_id'] : null;
    }

    // Regenerate session ID upon authentication
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }

    $_SESSION['user_id']     = (int)$user['id'];
    $_SESSION['building_id'] = (int)($user['building_id'] ?? DEFAULT_BUILDING_ID);
    $_SESSION['user_name']   = $user['name'];
    $_SESSION['user_email']  = $user['email'];
    $_SESSION['role']        = $user['role'];
    $_SESSION['tenant_id']   = $tenantId;
    $_SESSION['unit_id']     = $unitId;
    $_SESSION['_created_at'] = time();

    $upd = $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id');
    $upd->execute([':id' => (int)$user['id']]);

    return [
        'ok'       => true,
        'redirect' => dashboard_path_for_role($user['role']),
        'user'     => current_user(),
    ];
}

/**
 * Require authenticated user; redirect to login otherwise.
 */
function require_auth(): void
{
    if (!is_logged_in()) {
        set_flash('warning', 'Please sign in to access that page.');
        redirect('login.php');
    }
}

/**
 * Enforce role-based authorization on protected routes.
 */
function require_role(string|array $roles): void
{
    require_auth();

    $allowed = is_array($roles) ? $roles : [$roles];
    $user = current_user();

    if ($user === null || !in_array($user['role'], $allowed, true)) {
        http_response_code(403);
        $homeUrl = $user ? url(dashboard_path_for_role($user['role'])) : url('login.php');
        ?>
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1.0">
            <title>403 Forbidden - <?= e(APP_NAME) ?></title>
            <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        </head>
        <body class="bg-light d-flex align-items-center justify-content-center min-vh-100">
            <div class="card border-0 shadow-sm p-4 text-center" style="max-width: 440px;">
                <div class="display-5 fw-bold text-danger mb-2">403</div>
                <h1 class="h5 fw-semibold mb-2">Access Restricted</h1>
                <p class="text-muted small mb-4">You do not have permission to view this area with your current role.</p>
                <a href="<?= e($homeUrl) ?>" class="btn btn-primary">Return to My Dashboard</a>
            </div>
        </body>
        </html>
        <?php
        exit;
    }
}

/**
 * Destroy session cleanly on logout.
 */
function logout_user(): void
{
    $_SESSION = [];

    if (PHP_SAPI !== 'cli' && ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}
