<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();
$currentQs = !empty($_GET) ? '?' . http_build_query($_GET) : '';

// Handle Publish / Unpublish / Pin / Delete POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');
    $noticeId = (int)($_POST['notice_id'] ?? 0);

    if ($noticeId > 0) {
        if ($action === 'publish') {
            $pdo->prepare("UPDATE notices SET status = 'active' WHERE id = :id AND building_id = :bid")
                ->execute([':id' => $noticeId, ':bid' => $buildingId]);
            set_flash('success', 'Notice published.');
        } elseif ($action === 'unpublish') {
            $pdo->prepare("UPDATE notices SET status = 'draft' WHERE id = :id AND building_id = :bid")
                ->execute([':id' => $noticeId, ':bid' => $buildingId]);
            set_flash('success', 'Notice unpublished (moved to Draft).');
        } elseif ($action === 'toggle_pin') {
            $pdo->prepare('UPDATE notices SET is_pinned = 1 - is_pinned WHERE id = :id AND building_id = :bid')
                ->execute([':id' => $noticeId, ':bid' => $buildingId]);
            set_flash('success', 'Notice pin status updated.');
        } elseif ($action === 'delete') {
            $pdo->prepare('DELETE FROM notices WHERE id = :id AND building_id = :bid')
                ->execute([':id' => $noticeId, ':bid' => $buildingId]);
            set_flash('success', 'Notice deleted.');
        }
    }
    redirect('admin/notices.php' . $currentQs);
}

// KPIs
$kpiStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS published_cnt,
        SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) AS draft_cnt,
        SUM(CASE WHEN priority = 'urgent' OR is_pinned = 1 THEN 1 ELSE 0 END) AS highlighted_cnt
     FROM notices
     WHERE building_id = :bid"
);
$kpiStmt->execute([':bid' => $buildingId]);
$kpis = $kpiStmt->fetch() ?: ['total' => 0, 'published_cnt' => 0, 'draft_cnt' => 0, 'highlighted_cnt' => 0];

$search = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$priorityFilter = trim((string)($_GET['priority'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;

$where = ['n.building_id = :bid'];
$params = [':bid' => $buildingId];

if ($search !== '') {
    $where[] = '(n.title LIKE :q1 OR n.content LIKE :q2)';
    $like = '%' . $search . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
}
if (in_array($statusFilter, ['active', 'draft', 'archived'], true)) {
    $where[] = 'n.status = :status';
    $params[':status'] = $statusFilter;
}
if (in_array($priorityFilter, ['normal', 'important', 'urgent'], true)) {
    $where[] = 'n.priority = :prio';
    $params[':prio'] = $priorityFilter;
}

$whereSql = implode(' AND ', $where);

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM notices n WHERE $whereSql");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listStmt = $pdo->prepare(
    "SELECT n.*, u.name AS publisher_name
     FROM notices n
     LEFT JOIN users u ON u.id = n.published_by
     WHERE $whereSql
     ORDER BY n.is_pinned DESC, FIELD(n.priority, 'urgent', 'important', 'normal'), n.created_at DESC
     LIMIT :lim OFFSET :off"
);
foreach ($params as $k => $v) {
    $listStmt->bindValue($k, $v);
}
$listStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':off', $offset, PDO::PARAM_INT);
$listStmt->execute();
$notices = $listStmt->fetchAll();

$today = date('Y-m-d');
$pageTitle = 'Notice Board';
$pageHeading = 'Notice Board Management';
$pageSubtitle = 'Publish announcements, pin urgent alerts, and manage notice schedules';
$activePage = 'notices';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Total Notices</div>
                <div class="fs-3 fw-bold mt-1"><?= (int)$kpis['total'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Published</div>
                <div class="fs-3 fw-bold mt-1 text-success"><?= (int)$kpis['published_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Unpublished (Draft)</div>
                <div class="fs-3 fw-bold mt-1 text-secondary"><?= (int)$kpis['draft_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Pinned / Urgent</div>
                <div class="fs-3 fw-bold mt-1 text-danger"><?= (int)$kpis['highlighted_cnt'] ?></div>
            </div>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <form method="get" action="<?= e(url('admin/notices.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label small fw-semibold mb-1" for="q">Search Notices</label>
                <input type="text" id="q" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Title or description...">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="status">Status</label>
                <select id="status" name="status" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Published</option>
                    <option value="draft" <?= $statusFilter === 'draft' ? 'selected' : '' ?>>Unpublished</option>
                    <option value="archived" <?= $statusFilter === 'archived' ? 'selected' : '' ?>>Archived</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="priority">Priority</label>
                <select id="priority" name="priority" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="urgent" <?= $priorityFilter === 'urgent' ? 'selected' : '' ?>>Urgent</option>
                    <option value="important" <?= $priorityFilter === 'important' ? 'selected' : '' ?>>Important</option>
                    <option value="normal" <?= $priorityFilter === 'normal' ? 'selected' : '' ?>>Normal</option>
                </select>
            </div>
            <div class="col-md-4 d-flex flex-wrap gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-primary btn-sm px-3">Filter</button>
                <a href="<?= e(url('admin/notices.php')) ?>" class="btn btn-light border btn-sm">Reset</a>
                <a href="<?= e(url('admin/notice_form.php')) ?>" class="btn btn-success btn-sm px-3">
                    <i class="bi bi-plus-lg me-1"></i>New Notice
                </a>
            </div>
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Notices (<?= $totalRows ?>)</h2>
        <span class="text-muted small">Page <?= $page ?> of <?= $totalPages ?></span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Title &amp; Audience</th>
                        <th>Priority</th>
                        <th>Publish / Expiry</th>
                        <th>Status</th>
                        <th class="text-end pe-3">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($notices)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-5">No notices found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($notices as $n): ?>
                            <?php $isExpired = !empty($n['expires_at']) && $n['expires_at'] < $today; ?>
                            <tr>
                                <td class="ps-3">
                                    <a href="<?= e(url('admin/notice_view.php?id=' . (int)$n['id'])) ?>" class="fw-bold text-decoration-none">
                                        <?php if ((int)$n['is_pinned'] === 1): ?>
                                            <i class="bi bi-pin-angle-fill text-danger me-1" title="Pinned"></i>
                                        <?php endif; ?>
                                        <?= e($n['title']) ?>
                                    </a>
                                    <div class="text-muted" style="font-size: 0.75rem;">
                                        Audience: <?= e(ucfirst($n['target_audience'])) ?> &middot; By <?= e($n['publisher_name'] ?: 'Admin') ?>
                                    </div>
                                </td>
                                <td><?= status_badge($n['priority']) ?></td>
                                <td>
                                    <div>Pub: <?= e(format_date($n['publish_date'] ?: $n['created_at'])) ?></div>
                                    <small class="<?= $isExpired ? 'text-danger fw-semibold' : 'text-muted' ?>">
                                        Exp: <?= e(format_date($n['expires_at'])) ?><?= $isExpired ? ' (Expired)' : '' ?>
                                    </small>
                                </td>
                                <td><?= status_badge($n['status']) ?></td>
                                <td class="text-end pe-3">
                                    <div class="d-inline-flex gap-1">
                                        <a href="<?= e(url('admin/notice_view.php?id=' . (int)$n['id'])) ?>" class="btn btn-sm btn-light border" title="View">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        <a href="<?= e(url('admin/notice_form.php?id=' . (int)$n['id'])) ?>" class="btn btn-sm btn-light border" title="Edit">
                                            <i class="bi bi-pencil"></i>
                                        </a>
                                        <form method="post" action="<?= e(url('admin/notices.php' . $currentQs)) ?>" class="d-inline">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="notice_id" value="<?= (int)$n['id'] ?>">
                                            <input type="hidden" name="action" value="toggle_pin">
                                            <button type="submit" class="btn btn-sm btn-light border" title="<?= (int)$n['is_pinned'] === 1 ? 'Unpin' : 'Pin to top' ?>">
                                                <i class="bi <?= (int)$n['is_pinned'] === 1 ? 'bi-pin-fill text-danger' : 'bi-pin' ?>"></i>
                                            </button>
                                        </form>
                                        <form method="post" action="<?= e(url('admin/notices.php' . $currentQs)) ?>" class="d-inline">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="notice_id" value="<?= (int)$n['id'] ?>">
                                            <?php if ($n['status'] === 'active'): ?>
                                                <input type="hidden" name="action" value="unpublish">
                                                <button type="submit" class="btn btn-sm btn-outline-warning text-dark" title="Unpublish">
                                                    <i class="bi bi-eye-slash"></i>
                                                </button>
                                            <?php else: ?>
                                                <input type="hidden" name="action" value="publish">
                                                <button type="submit" class="btn btn-sm btn-outline-success" title="Publish">
                                                    <i class="bi bi-megaphone"></i>
                                                </button>
                                            <?php endif; ?>
                                        </form>
                                        <form method="post" action="<?= e(url('admin/notices.php' . $currentQs)) ?>" class="d-inline" onsubmit="return confirm('Delete this notice permanently?');">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="notice_id" value="<?= (int)$n['id'] ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php if ($totalPages > 1): ?>
        <div class="card-footer bg-white border-0 py-3">
            <nav>
                <ul class="pagination pagination-sm justify-content-end mb-0">
                    <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                        <?php $qs = http_build_query(['q' => $search, 'status' => $statusFilter, 'priority' => $priorityFilter, 'page' => $p]); ?>
                        <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                            <a class="page-link" href="<?= e(url('admin/notices.php?' . $qs)) ?>"><?= $p ?></a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
