<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();
$noticeId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

if ($noticeId <= 0) {
    set_flash('danger', 'Invalid notice ID.');
    redirect('admin/notices.php');
}

$stmt = $pdo->prepare(
    'SELECT n.*, u.name AS publisher_name
     FROM notices n
     LEFT JOIN users u ON u.id = n.published_by
     WHERE n.id = :id AND n.building_id = :bid
     LIMIT 1'
);
$stmt->execute([':id' => $noticeId, ':bid' => $buildingId]);
$notice = $stmt->fetch();

if (!$notice) {
    set_flash('danger', 'Notice not found.');
    redirect('admin/notices.php');
}

$isExpired = !empty($notice['expires_at']) && $notice['expires_at'] < date('Y-m-d');
$pageTitle = $notice['title'];
$pageHeading = 'Notice Details';
$pageSubtitle = 'Published by ' . ($notice['publisher_name'] ?: 'Admin');
$activePage = 'notices';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <a href="<?= e(url('admin/notices.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Notices
    </a>
    <a href="<?= e(url('admin/notice_form.php?id=' . $noticeId)) ?>" class="btn btn-primary btn-sm px-3">
        <i class="bi bi-pencil me-1"></i>Edit Notice
    </a>
</div>

<div class="card border-0 shadow-sm" style="max-width: 820px;">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h2 class="h5 fw-bold mb-0">
            <?php if ((int)$notice['is_pinned'] === 1): ?>
                <i class="bi bi-pin-angle-fill text-danger me-1"></i>
            <?php endif; ?>
            <?= e($notice['title']) ?>
        </h2>
        <div class="d-flex gap-2">
            <?= status_badge($notice['priority']) ?>
            <?= status_badge($notice['status']) ?>
            <?php if ($isExpired): ?>
                <span class="badge rounded-pill text-bg-secondary">Expired</span>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-body">
        <div class="d-flex flex-wrap gap-4 text-muted small mb-3 pb-3 border-bottom">
            <span><strong>Audience:</strong> <?= e(ucfirst($notice['target_audience'])) ?></span>
            <span><strong>Publish Date:</strong> <?= e(format_date($notice['publish_date'] ?: $notice['created_at'])) ?></span>
            <span><strong>Expiry Date:</strong> <?= e(format_date($notice['expires_at'])) ?></span>
            <span><strong>Created:</strong> <?= e(format_date($notice['created_at'], 'd M Y, h:i A')) ?></span>
        </div>
        <div style="white-space: pre-line; line-height: 1.65;"><?= e($notice['content']) ?></div>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
