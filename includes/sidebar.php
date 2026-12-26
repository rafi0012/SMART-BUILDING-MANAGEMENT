<?php
declare(strict_types=1);

/**
 * Smart Building Management - Role-Aware Sidebar Navigation
 * Expects $activePage (string) optional.
 */
$user = current_user();
if ($user === null) {
    return;
}

$role = $user['role'];
$activePage = $activePage ?? 'dashboard';
$building = current_building_info();

$navGroups = match ($role) {
    'admin' => [
        'Overview' => [
            ['id' => 'dashboard', 'label' => 'Admin Dashboard', 'icon' => 'bi-grid-1x2-fill', 'href' => url('admin/dashboard.php')],
            ['id' => 'analytics', 'label' => 'Income & Expenses', 'icon' => 'bi-bar-chart-line-fill', 'href' => url('admin/dashboard.php#financial-chart')],
            ['id' => 'payments', 'label' => 'Pending Approvals', 'icon' => 'bi-credit-card-2-front-fill', 'href' => url('admin/dashboard.php#pending-payments')],
        ],
        'Property & Residents' => [
            ['id' => 'tenants', 'label' => 'Tenant Management', 'icon' => 'bi-people-fill', 'href' => url('admin/tenants.php')],
            ['id' => 'flats', 'label' => 'Flat Management', 'icon' => 'bi-building-fill', 'href' => url('admin/flats.php')],
            ['id' => 'caretakers', 'label' => 'Caretakers', 'icon' => 'bi-person-badge-fill', 'href' => url('admin/caretakers.php')],
        ],
        'Billing & Finance' => [
            ['id' => 'rent_bills', 'label' => 'Rent Bills', 'icon' => 'bi-receipt', 'href' => url('admin/rent_bills.php')],
            ['id' => 'utility_bills', 'label' => 'Utility Bills', 'icon' => 'bi-lightning-charge-fill', 'href' => url('admin/utility_bills.php')],
            ['id' => 'payments', 'label' => 'Payments & Receipts', 'icon' => 'bi-credit-card-2-front-fill', 'href' => url('admin/payments.php')],
            ['id' => 'expenses', 'label' => 'Expenses', 'icon' => 'bi-cash-coin', 'href' => url('admin/expenses.php')],
        ],
        'Operations' => [
            ['id' => 'complaints', 'label' => 'Complaints', 'icon' => 'bi-exclamation-diamond-fill', 'href' => url('admin/complaints.php')],
            ['id' => 'maintenance', 'label' => 'Maintenance Tasks', 'icon' => 'bi-tools', 'href' => url('admin/maintenance.php')],
            ['id' => 'notices', 'label' => 'Notice Board', 'icon' => 'bi-megaphone-fill', 'href' => url('admin/notices.php')],
            ['id' => 'visitors', 'label' => 'Visitor Log', 'icon' => 'bi-person-check-fill', 'href' => url('admin/visitors.php')],
        ],
    ],
    'tenant' => [
        'My Residence' => [
            ['id' => 'dashboard', 'label' => 'Tenant Dashboard', 'icon' => 'bi-house-door-fill', 'href' => url('tenant/dashboard.php')],
            ['id' => 'bills', 'label' => 'My Bills', 'icon' => 'bi-receipt-cutoff', 'href' => url('tenant/my_bills.php')],
            ['id' => 'payments', 'label' => 'Payments & Receipts', 'icon' => 'bi-wallet2', 'href' => url('tenant/my_payments.php')],
            ['id' => 'visitors', 'label' => 'My Flat Visitors', 'icon' => 'bi-person-check-fill', 'href' => url('tenant/visitors.php')],
        ],
        'Building Services' => [
            ['id' => 'complaint_new', 'label' => 'Submit Complaint', 'icon' => 'bi-plus-circle-fill', 'href' => url('tenant/complaint_new.php')],
            ['id' => 'complaints', 'label' => 'My Complaints', 'icon' => 'bi-tools', 'href' => url('tenant/complaints.php')],
            ['id' => 'notices', 'label' => 'Notice Board', 'icon' => 'bi-megaphone-fill', 'href' => url('tenant/notices.php')],
        ],
    ],
    'caretaker' => [
        'Work Queue' => [
            ['id' => 'dashboard', 'label' => 'Caretaker Dashboard', 'icon' => 'bi-speedometer2', 'href' => url('caretaker/dashboard.php')],
            ['id' => 'tasks', 'label' => 'Assigned Tasks', 'icon' => 'bi-clipboard2-check-fill', 'href' => url('caretaker/tasks.php')],
        ],
        'Building' => [
            ['id' => 'notices', 'label' => 'Building Notices', 'icon' => 'bi-megaphone-fill', 'href' => url('caretaker/dashboard.php#building-notices')],
        ],
    ],
    default => [],
};
?>
<aside id="appSidebar" class="app-sidebar d-flex flex-column d-print-none">
    <div class="sidebar-brand d-flex align-items-center justify-content-between px-3 py-3">
        <a href="<?= e(url(dashboard_path_for_role($role))) ?>" class="d-flex align-items-center gap-2 text-decoration-none text-white">
            <span class="brand-icon d-inline-flex align-items-center justify-content-center rounded-3">
                <i class="bi bi-buildings-fill"></i>
            </span>
            <div>
                <div class="fw-bold lh-sm fs-6"><?= e(APP_NAME) ?></div>
                <small class="text-white-50" style="font-size: 0.7rem;">Operations Portal</small>
            </div>
        </a>
        <button type="button" class="btn btn-sm btn-link text-white-50 d-lg-none p-0" id="sidebarCloseBtn" aria-label="Close navigation">
            <i class="bi bi-x-lg fs-5"></i>
        </button>
    </div>

    <div class="px-3 pb-3">
        <div class="building-pill rounded-3 px-3 py-2">
            <div class="text-uppercase text-white-50 fw-semibold" style="font-size: 0.65rem; letter-spacing: 0.06em;">Active Property</div>
            <div class="text-white fw-semibold small text-truncate"><?= e($building['name']) ?></div>
            <div class="text-white-50" style="font-size: 0.72rem;"><?= e($building['code']) ?> &middot; <?= e($building['city']) ?></div>
        </div>
    </div>

    <nav class="flex-grow-1 overflow-auto px-2 pb-3">
        <?php foreach ($navGroups as $groupTitle => $items): ?>
            <div class="sidebar-group-label px-3 pt-2 pb-1"><?= e($groupTitle) ?></div>
            <ul class="nav flex-column gap-1 mb-2">
                <?php foreach ($items as $item): ?>
                    <?php $isActive = ($activePage === $item['id']); ?>
                    <li class="nav-item">
                        <a href="<?= e($item['href']) ?>" class="nav-link sidebar-link d-flex align-items-center gap-2 px-3 py-2 rounded-3 <?= $isActive ? 'active' : '' ?>">
                            <i class="bi <?= e($item['icon']) ?>"></i>
                            <span><?= e($item['label']) ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar-footer p-3 border-top border-white border-opacity-10">
        <div class="d-flex align-items-center justify-content-between mb-2">
            <span class="badge bg-primary bg-opacity-25 text-info text-uppercase"><?= e($role) ?></span>
            <small class="text-white-50">v<?= e(APP_VERSION) ?></small>
        </div>
        <form action="<?= e(url('logout.php')) ?>" method="post" class="d-grid">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-outline-light btn-sm d-flex align-items-center justify-content-center gap-2">
                <i class="bi bi-box-arrow-right"></i>
                <span>Sign Out</span>
            </button>
        </form>
    </div>
</aside>
<div class="sidebar-backdrop d-lg-none" id="sidebarBackdrop"></div>
<div class="app-main d-flex flex-column min-vh-100">
