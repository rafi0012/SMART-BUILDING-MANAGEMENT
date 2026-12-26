<?php
declare(strict_types=1);

/**
 * Smart Building Management - Top Navigation Bar
 * Expects $pageHeading (string) and optional $pageSubtitle (string).
 */
$user = current_user();
if ($user === null) {
    return;
}

$pageHeading = $pageHeading ?? 'Dashboard';
$pageSubtitle = $pageSubtitle ?? '';
$unreadCount = count_unread_notifications($user['id']);
$notifications = get_user_notifications($user['id'], 5);
$flashes = get_flashes();
?>
<header class="app-topbar sticky-top bg-white border-bottom px-3 px-lg-4 py-2 d-print-none">
    <div class="d-flex align-items-center justify-content-between gap-3">
        <div class="d-flex align-items-center gap-3 min-w-0">
            <button type="button" class="btn btn-light border d-lg-none" id="sidebarToggleBtn" aria-label="Toggle navigation">
                <i class="bi bi-list fs-5"></i>
            </button>
            <div class="min-w-0">
                <h1 class="h5 fw-bold mb-0 text-truncate"><?= e($pageHeading) ?></h1>
                <?php if ($pageSubtitle !== ''): ?>
                    <p class="text-muted small mb-0 text-truncate"><?= e($pageSubtitle) ?></p>
                <?php endif; ?>
            </div>
        </div>

        <div class="d-flex align-items-center gap-2 gap-md-3">
            <!-- Notifications Dropdown -->
            <div class="dropdown">
                <button class="btn btn-light border position-relative rounded-circle p-2" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Notifications">
                    <i class="bi bi-bell fs-6"></i>
                    <?php if ($unreadCount > 0): ?>
                        <span id="notifBadge" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size: 0.65rem;">
                            <?= $unreadCount > 9 ? '9+' : $unreadCount ?>
                        </span>
                    <?php endif; ?>
                </button>
                <div class="dropdown-menu dropdown-menu-end shadow-lg border-0 p-0 notif-dropdown">
                    <div class="d-flex align-items-center justify-content-between px-3 py-2 border-bottom bg-light rounded-top">
                        <span class="fw-semibold small">Notifications</span>
                        <?php if ($unreadCount > 0): ?>
                            <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" id="markAllReadBtn">Mark all read</button>
                        <?php endif; ?>
                    </div>
                    <div class="list-group list-group-flush" id="notifList" style="max-height: 300px; overflow-y: auto;">
                        <?php if (empty($notifications)): ?>
                            <div class="p-3 text-center text-muted small">No notifications yet.</div>
                        <?php else: ?>
                            <?php foreach ($notifications as $notif): ?>
                                <a href="<?= e(url($notif['link_url'] ?: dashboard_path_for_role($user['role']))) ?>"
                                   class="list-group-item list-group-item-action py-2 px-3 <?= (int)$notif['is_read'] === 0 ? 'bg-primary-subtle bg-opacity-25' : '' ?>">
                                    <div class="d-flex justify-content-between align-items-start gap-2">
                                        <span class="fw-semibold small text-dark"><?= e($notif['title']) ?></span>
                                        <?php if ((int)$notif['is_read'] === 0): ?>
                                            <span class="badge bg-primary rounded-pill" style="font-size: 0.6rem;">New</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="text-muted small mt-1" style="font-size: 0.78rem;"><?= e($notif['message']) ?></div>
                                    <div class="text-secondary mt-1" style="font-size: 0.7rem;"><?= e(format_date($notif['created_at'], 'd M, h:i A')) ?></div>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- User Profile Dropdown -->
            <div class="dropdown">
                <button class="btn btn-light border d-flex align-items-center gap-2 py-1 px-2 rounded-pill" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                    <span class="avatar-circle bg-primary text-white fw-bold">
                        <?= e(strtoupper(substr($user['name'], 0, 1))) ?>
                    </span>
                    <span class="d-none d-md-inline text-start lh-sm me-1">
                        <span class="d-block fw-semibold small text-dark"><?= e($user['name']) ?></span>
                        <span class="d-block text-muted text-capitalize" style="font-size: 0.7rem;"><?= e($user['role']) ?></span>
                    </span>
                    <i class="bi bi-chevron-down small text-muted d-none d-md-inline"></i>
                </button>
                <ul class="dropdown-menu dropdown-menu-end shadow border-0">
                    <li class="px-3 py-2 border-bottom">
                        <div class="fw-semibold small"><?= e($user['name']) ?></div>
                        <div class="text-muted small"><?= e($user['email']) ?></div>
                    </li>
                    <li>
                        <a class="dropdown-item py-2" href="<?= e(url(dashboard_path_for_role($user['role']))) ?>">
                            <i class="bi bi-speedometer2 me-2 text-primary"></i>My Dashboard
                        </a>
                    </li>
                    <li><hr class="dropdown-divider my-1"></li>
                    <li>
                        <form action="<?= e(url('logout.php')) ?>" method="post">
                            <?= csrf_field() ?>
                            <button type="submit" class="dropdown-item py-2 text-danger">
                                <i class="bi bi-box-arrow-right me-2"></i>Sign Out
                            </button>
                        </form>
                    </li>
                </ul>
            </div>
        </div>
    </div>
</header>

<main class="flex-grow-1 p-3 p-lg-4">
    <?php foreach ($flashes as $flash): ?>
        <?php
        $alertType = match ($flash['type']) {
            'success' => 'success',
            'danger', 'error' => 'danger',
            'warning' => 'warning',
            default => 'info',
        };
        ?>
        <div class="alert alert-<?= e($alertType) ?> alert-dismissible fade show shadow-sm border-0" role="alert">
            <?= e($flash['message']) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endforeach; ?>
