<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('tenant');

$pdo = get_db();
$buildingId = current_building_id();
$view = (string)($_GET['view'] ?? 'active');
$priorityFilter = trim((string)($_GET['priority'] ?? ''));
$search = trim((string)($_GET['q'] ?? ''));

$where = [
    'n.building_id = :bid',
    "n.status = 'active'",
    "n.target_audience IN ('all', 'tenants')",
    '(n.publish_date IS NULL OR n.publish_date <= CURDATE())',
];
$params = [':bid' => $buildingId];

if ($view === 'history') {
    $where[] = '(n.expires_at IS NOT NULL AND n.expires_at < CURDATE())';
} else {
    $where[] = '(n.expires_at IS NULL OR n.expires_at >= CURDATE())';
}

if ($search !== '') {
    $where[] = '(n.title LIKE :q1 OR n.content LIKE :q2)';
    $like = '%' . $search . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
}
if (in_array($priorityFilter, ['normal', 'important', 'urgent'], true)) {
    $where[] = 'n.priority = :prio';
    $params[':prio'] = $priorityFilter;
}

$whereSql = implode(' AND ', $where);

$stmt = $pdo->prepare(
    "SELECT n.*, u.name AS publisher_name
     FROM notices n
     LEFT JOIN users u ON u.id = n.published_by
     WHERE $whereSql
     ORDER BY n.is_pinned DESC, FIELD(n.priority, 'urgent', 'important', 'normal'), n.created_at DESC"
);
$stmt->execute($params);
$notices = $stmt->fetchAll();

$pageTitle = 'Notice Board';
$pageHeading = 'Building Notice Board';
$pageSubtitle = 'Official announcements and alerts for residents';
$activePage = 'notices';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <div class="btn-group btn-group-sm" role="group">
        <a href="<?= e(url('tenant/notices.php')) ?>" class="btn <?= $view !== 'history' ? 'btn-primary' : 'btn-light border' ?>">
            Active Notices
        </a>
        <a href="<?= e(url('tenant/notices.php?view=history')) ?>" class="btn <?= $view === 'history' ? 'btn-primary' : 'btn-light border' ?>">
            Notice History (Expired)
        </a>
    </div>
</div>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <form method="get" action="<?= e(url('tenant/notices.php')) ?>" class="row g-2 align-items-end">
            <input type="hidden" name="view" value="<?= e($view) ?>">
            <div class="col-md-5">
                <label class="form-label small fw-semibold mb-1" for="q">Search Notices</label>
                <input type="text" id="q" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Search title or details...">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-1" for="priority">Priority</label>
                <select id="priority" name="priority" class="form-select form-select-sm">
                    <option value="">All Priorities</option>
                    <option value="urgent" <?= $priorityFilter === 'urgent' ? 'selected' : '' ?>>Urgent</option>
                    <option value="important" <?= $priorityFilter === 'important' ? 'selected' : '' ?>>Important</option>
                    <option value="normal" <?= $priorityFilter === 'normal' ? 'selected' : '' ?>>Normal</option>
                </select>
            </div>
            <div class="col-md-4 d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-sm px-3">Filter</button>
                <a href="<?= e(url('tenant/notices.php' . ($view === 'history' ? '?view=history' : ''))) ?>" class="btn btn-light border btn-sm">Reset</a>
            </div>
        </form>
    </div>
</div>

<?php if (empty($notices)): ?>
    <div class="card border-0 shadow-sm">
        <div class="card-body text-center text-muted py-5">
            <?= $view === 'history' ? 'No expired notices in history.' : 'No active notices published right now.' ?>
        </div>
    </div>
<?php else: ?>
    <div class="row g-3">
        <?php foreach ($notices as $n): ?>
            <?php
            $cardAccent = match ($n['priority']) {
                'urgent'    => 'border-danger bg-danger-subtle bg-opacity-10',
                'important' => 'border-warning bg-warning-subtle bg-opacity-10',
                default     => 'border-0',
            };
            ?>
            <div class="col-md-6">
                <div class="card shadow-sm h-100 <?= e($cardAccent) ?>">
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                            <h2 class="h6 fw-bold mb-0">
                                <?php if ((int)$n['is_pinned'] === 1): ?>
                                    <i class="bi bi-pin-angle-fill text-danger me-1"></i>
                                <?php endif; ?>
                                <a href="<?= e(url('tenant/notice_view.php?id=' . (int)$n['id'])) ?>" class="text-decoration-none text-dark">
                                    <?= e($n['title']) ?>
                                </a>
                            </h2>
                            <?= status_badge($n['priority']) ?>
                        </div>
                        <p class="text-muted small flex-grow-1 mb-3"><?= e(mb_strimwidth($n['content'], 0, 180, '...')) ?></p>
                        <div class="d-flex justify-content-between align-items-center pt-2 border-top small text-secondary">
                            <span>Published: <?= e(format_date($n['publish_date'] ?: $n['created_at'])) ?></span>
                            <a href="<?= e(url('tenant/notice_view.php?id=' . (int)$n['id'])) ?>" class="btn btn-sm btn-outline-primary">
                                Read Full Notice
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php
require_once __DIR__ . '/../includes/footer.php';
