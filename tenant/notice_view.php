<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('tenant');

$pdo = get_db();
$buildingId = current_building_id();
$noticeId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

if ($noticeId <= 0) {
    set_flash('danger', 'Invalid notice ID.');
    redirect('tenant/notices.php');
}

// Strict visibility check: must belong to tenant's building, be published ('active'), and audience match
$stmt = $pdo->prepare(
    "SELECT n.*, u.name AS publisher_name
     FROM notices n
     LEFT JOIN users u ON u.id = n.published_by
     WHERE n.id = :id
       AND n.building_id = :bid
       AND n.status = 'active'
       AND n.target_audience IN ('all', 'tenants')
       AND (n.publish_date IS NULL OR n.publish_date <= CURDATE())
     LIMIT 1"
);
$stmt->execute([':id' => $noticeId, ':bid' => $buildingId]);
$notice = $stmt->fetch();

if (!$notice) {
    http_response_code(403);
    exit('Access denied: Notice is not published or unavailable for your building.');
}

$isExpired = !empty($notice['expires_at']) && $notice['expires_at'] < date('Y-m-d');
$pageTitle = $notice['title'];
$pageHeading = 'Notice Details';
$pageSubtitle = 'Published by ' . ($notice['publisher_name'] ?: 'Building Management');
$activePage = 'notices';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="mb-3">
    <a href="<?= e(url('tenant/notices.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Notice Board
    </a>
</div>

<div class="card border-0 shadow-sm" style="max-width: 800px;">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h2 class="h5 fw-bold mb-0">
            <?php if ((int)$notice['is_pinned'] === 1): ?>
                <i class="bi bi-pin-angle-fill text-danger me-1"></i>
            <?php endif; ?>
            <?= e($notice['title']) ?>
        </h2>
        <div class="d-flex gap-2">
            <?= status_badge($notice['priority']) ?>
            <?php if ($isExpired): ?>
                <span class="badge rounded-pill text-bg-secondary">Expired</span>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-body">
        <div class="d-flex flex-wrap gap-4 text-muted small mb-3 pb-3 border-bottom">
            <span><strong>Published:</strong> <?= e(format_date($notice['publish_date'] ?: $notice['created_at'])) ?></span>
            <span><strong>Valid Until:</strong> <?= e(format_date($notice['expires_at'])) ?></span>
        </div>
        <div style="white-space: pre-line; line-height: 1.7;"><?= e($notice['content']) ?></div>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
