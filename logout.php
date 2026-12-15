<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    logout_user();
    init_secure_session();
    set_flash('success', 'You have been signed out safely.');
    redirect('login.php');
}

if (!is_logged_in()) {
    redirect('login.php');
}

$user = current_user();
$pageTitle = 'Sign Out';
$bodyClass = 'auth-body';
require_once __DIR__ . '/includes/header.php';
?>
<div class="min-vh-100 d-flex align-items-center justify-content-center p-3">
    <div class="card border-0 shadow-lg p-4 text-center" style="max-width: 420px; width: 100%;">
        <div class="mb-3">
            <span class="d-inline-flex align-items-center justify-content-center rounded-circle bg-danger-subtle text-danger" style="width: 56px; height: 56px;">
                <i class="bi bi-box-arrow-right fs-4"></i>
            </span>
        </div>
        <h1 class="h5 fw-bold mb-2">Sign Out of <?= e(APP_NAME) ?>?</h1>
        <p class="text-muted small mb-4">Signed in as <strong><?= e($user['name']) ?></strong> (<?= e(ucfirst($user['role'])) ?>).</p>
        <form action="<?= e(url('logout.php')) ?>" method="post" class="d-flex gap-2 justify-content-center">
            <?= csrf_field() ?>
            <a href="<?= e(url(dashboard_path_for_role($user['role']))) ?>" class="btn btn-light border px-4">Cancel</a>
            <button type="submit" class="btn btn-danger px-4">Sign Out</button>
        </form>
    </div>
</div>
<?php
require_once __DIR__ . '/includes/footer.php';
