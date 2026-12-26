<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

if (is_logged_in()) {
    $user = current_user();
    redirect(dashboard_path_for_role($user['role']));
}

$allowedRoles = ['admin', 'tenant', 'caretaker'];
$selectedRole = strtolower(trim((string)($_GET['role'] ?? 'admin')));
if (!in_array($selectedRole, $allowedRoles, true)) {
    $selectedRole = 'admin';
}

$roleMeta = [
    'admin' => [
        'title'       => 'Admin / Owner Portal',
        'subtitle'    => 'Full building operations, billing, payments & staff control.',
        'icon'        => 'bi-shield-lock-fill',
        'badgeClass'  => 'text-bg-primary',
        'placeholder' => 'admin@rentease.local',
    ],
    'tenant' => [
        'title'       => 'Tenant Resident Portal',
        'subtitle'    => 'View your flat details, rent & utility bills, receipts, and complaints.',
        'icon'        => 'bi-house-heart-fill',
        'badgeClass'  => 'text-bg-success',
        'placeholder' => 'nusrat@rentease.local',
    ],
    'caretaker' => [
        'title'       => 'Caretaker Staff Portal',
        'subtitle'    => 'Track assigned complaints, maintenance schedules, and repair status.',
        'icon'        => 'bi-wrench-adjustable-circle-fill',
        'badgeClass'  => 'text-bg-warning',
        'placeholder' => 'caretaker@rentease.local',
    ],
];

$flashes = get_flashes();
$oldEmail = $_SESSION['_old_login_email'] ?? '';
unset($_SESSION['_old_login_email']);

$pageTitle = 'Sign In';
$bodyClass = 'auth-body';
require_once __DIR__ . '/includes/header.php';
?>

<div class="auth-wrapper min-vh-100 d-flex align-items-center justify-content-center p-3 p-md-4">
    <div class="auth-card card border-0 shadow-lg overflow-hidden w-100" style="max-width: 980px;">
        <div class="row g-0">
            <!-- Left Branding Panel -->
            <div class="col-lg-5 auth-brand-panel text-white p-4 p-lg-5 d-flex flex-column justify-content-between">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-4">
                        <span class="brand-icon d-inline-flex align-items-center justify-content-center rounded-3">
                            <i class="bi bi-buildings-fill"></i>
                        </span>
                        <div>
                            <div class="fw-bold fs-4 lh-sm"><?= e(APP_NAME) ?></div>
                            <small class="text-white-50"><?= e(APP_TAGLINE) ?></small>
                        </div>
                    </div>

                    <h2 class="h3 fw-bold mb-3">Smart, transparent building operations in one workspace.</h2>
                    <p class="text-white-50 small mb-4">
                        Manage flats, tenants, monthly rent &amp; utility invoices, payment verifications,
                        complaints, maintenance, visitors, and financial reports effortlessly.
                    </p>

                    <div class="d-flex flex-column gap-3 small">
                        <div class="d-flex align-items-start gap-2">
                            <i class="bi bi-check-circle-fill text-emerald mt-1"></i>
                            <span>Strict role-isolated portals for Admin, Tenants, and Caretakers</span>
                        </div>
                        <div class="d-flex align-items-start gap-2">
                            <i class="bi bi-check-circle-fill text-emerald mt-1"></i>
                            <span>Real-time MySQL billing, occupancy &amp; expense analytics</span>
                        </div>
                        <div class="d-flex align-items-start gap-2">
                            <i class="bi bi-check-circle-fill text-emerald mt-1"></i>
                            <span>Multi-building ready database architecture</span>
                        </div>
                    </div>
                </div>

                <div class="pt-4 mt-4 border-top border-white border-opacity-10 small text-white-50">
                    Active Property: <strong class="text-white">Skyline Residency</strong> (SKY-01)
                </div>
            </div>

            <!-- Right Role Login Form Panel -->
            <div class="col-lg-7 bg-white p-4 p-lg-5">
                <div class="mb-4">
                    <span class="badge rounded-pill <?= e($roleMeta[$selectedRole]['badgeClass']) ?> mb-2" id="rolePortalBadge">
                        <i class="bi <?= e($roleMeta[$selectedRole]['icon']) ?> me-1"></i>
                        <span id="rolePortalBadgeText"><?= e($roleMeta[$selectedRole]['title']) ?></span>
                    </span>
                    <h1 class="h4 fw-bold mb-1">Welcome back</h1>
                    <p class="text-muted small mb-0" id="rolePortalSubtitle"><?= e($roleMeta[$selectedRole]['subtitle']) ?></p>
                </div>

                <!-- Separate Role Access Tabs -->
                <ul class="nav nav-pills nav-fill bg-light p-1 rounded-3 mb-4" id="roleTabs" role="tablist">
                    <?php foreach ($roleMeta as $roleKey => $meta): ?>
                        <li class="nav-item" role="presentation">
                            <a href="<?= e(url('login.php?role=' . $roleKey)) ?>"
                               class="nav-link py-2 fw-semibold small role-tab-btn <?= $selectedRole === $roleKey ? 'active' : 'text-dark' ?>"
                               data-role="<?= e($roleKey) ?>"
                               data-title="<?= e($meta['title']) ?>"
                               data-subtitle="<?= e($meta['subtitle']) ?>"
                               data-icon="<?= e($meta['icon']) ?>"
                               data-badge="<?= e($meta['badgeClass']) ?>"
                               data-placeholder="<?= e($meta['placeholder']) ?>">
                                <i class="bi <?= e($meta['icon']) ?> me-1"></i>
                                <?= e(ucfirst($roleKey)) ?>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>

                <?php foreach ($flashes as $flash): ?>
                    <?php $alertClass = $flash['type'] === 'success' ? 'success' : ($flash['type'] === 'warning' ? 'warning' : 'danger'); ?>
                    <div class="alert alert-<?= e($alertClass) ?> alert-dismissible fade show small" role="alert">
                        <?= e($flash['message']) ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                    </div>
                <?php endforeach; ?>

                <form action="<?= e(url('auth/login_process.php')) ?>" method="post" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="login_role" id="loginRoleInput" value="<?= e($selectedRole) ?>">

                    <div class="mb-3">
                        <label for="loginEmail" class="form-label fw-semibold small">Email Address</label>
                        <div class="input-group">
                            <span class="input-group-text bg-light border-end-0"><i class="bi bi-envelope text-muted"></i></span>
                            <input type="email"
                                   class="form-control border-start-0 ps-0"
                                   id="loginEmail"
                                   name="email"
                                   value="<?= e($oldEmail) ?>"
                                   placeholder="<?= e($roleMeta[$selectedRole]['placeholder']) ?>"
                                   required
                                   autocomplete="email">
                        </div>
                    </div>

                    <div class="mb-4">
                        <label for="loginPassword" class="form-label fw-semibold small">Password</label>
                        <div class="input-group">
                            <span class="input-group-text bg-light border-end-0"><i class="bi bi-key text-muted"></i></span>
                            <input type="password"
                                   class="form-control border-start-0 border-end-0 ps-0"
                                   id="loginPassword"
                                   name="password"
                                   placeholder="Enter your password"
                                   required
                                   autocomplete="current-password">
                            <button class="btn btn-outline-secondary border-start-0 bg-light text-muted" type="button" id="togglePasswordBtn" aria-label="Toggle password visibility">
                                <i class="bi bi-eye"></i>
                            </button>
                        </div>
                    </div>

                    <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold shadow-sm" id="loginSubmitBtn">
                        <i class="bi bi-box-arrow-in-right me-1"></i>
                        Sign In to <span id="submitRoleLabel"><?= e(ucfirst($selectedRole)) ?></span> Portal
                    </button>
                </form>

                <!-- Seeded Test Accounts Reference -->
                <div class="mt-4 pt-3 border-top">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <span class="text-muted small fw-semibold"><i class="bi bi-info-circle me-1"></i>Test Credentials</span>
                        <span class="text-muted" style="font-size: 0.72rem;">Click to autofill</span>
                    </div>
                    <div class="row g-2">
                        <div class="col-4">
                            <button type="button" class="btn btn-outline-primary btn-sm w-100 demo-fill-btn"
                                    data-role="admin" data-email="admin@rentease.local" data-pass="Admin@123">
                                Admin
                            </button>
                        </div>
                        <div class="col-4">
                            <button type="button" class="btn btn-outline-success btn-sm w-100 demo-fill-btn"
                                    data-role="tenant" data-email="nusrat@rentease.local" data-pass="Tenant@123">
                                Tenant
                            </button>
                        </div>
                        <div class="col-4">
                            <button type="button" class="btn btn-outline-warning text-dark btn-sm w-100 demo-fill-btn"
                                    data-role="caretaker" data-email="caretaker@rentease.local" data-pass="Caretaker@123">
                                Caretaker
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
$pageScripts = <<<'HTML'
<script>
document.addEventListener('DOMContentLoaded', function () {
    const roleTabs = document.querySelectorAll('.role-tab-btn');
    const loginRoleInput = document.getElementById('loginRoleInput');
    const badge = document.getElementById('rolePortalBadge');
    const badgeText = document.getElementById('rolePortalBadgeText');
    const subtitle = document.getElementById('rolePortalSubtitle');
    const emailInput = document.getElementById('loginEmail');
    const passInput = document.getElementById('loginPassword');
    const submitLabel = document.getElementById('submitRoleLabel');

    function activateRole(role) {
        const targetTab = document.querySelector('.role-tab-btn[data-role="' + role + '"]');
        if (!targetTab) return;

        roleTabs.forEach(tab => {
            tab.classList.remove('active');
            tab.classList.add('text-dark');
        });
        targetTab.classList.add('active');
        targetTab.classList.remove('text-dark');

        loginRoleInput.value = role;
        badge.className = 'badge rounded-pill mb-2 ' + targetTab.dataset.badge;
        badge.innerHTML = '<i class="bi ' + targetTab.dataset.icon + ' me-1"></i><span id="rolePortalBadgeText">' + targetTab.dataset.title + '</span>';
        subtitle.textContent = targetTab.dataset.subtitle;
        emailInput.placeholder = targetTab.dataset.placeholder;
        submitLabel.textContent = role.charAt(0).toUpperCase() + role.slice(1);
    }

    roleTabs.forEach(tab => {
        tab.addEventListener('click', function (e) {
            e.preventDefault();
            const role = this.dataset.role;
            activateRole(role);
            history.replaceState(null, '', '?role=' + encodeURIComponent(role));
        });
    });

    document.querySelectorAll('.demo-fill-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            activateRole(this.dataset.role);
            emailInput.value = this.dataset.email;
            passInput.value = this.dataset.pass;
        });
    });

    const togglePassBtn = document.getElementById('togglePasswordBtn');
    if (togglePassBtn) {
        togglePassBtn.addEventListener('click', function () {
            const isPwd = passInput.type === 'password';
            passInput.type = isPwd ? 'text' : 'password';
            this.innerHTML = isPwd ? '<i class="bi bi-eye-slash"></i>' : '<i class="bi bi-eye"></i>';
        });
    }
});
</script>
HTML;

require_once __DIR__ . '/includes/footer.php';
