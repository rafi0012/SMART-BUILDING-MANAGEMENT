<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('tenant');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$tenantId = (int)($user['tenant_id'] ?? 0);

$search = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;

$where = ['c.tenant_id = :tid', 'c.building_id = :bid'];
$params = [':tid' => $tenantId, ':bid' => $buildingId];

if ($search !== '') {
    $where[] = '(c.title LIKE :q1 OR c.category LIKE :q2 OR c.description LIKE :q3)';
    $like = '%' . $search . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
}

if (in_array($statusFilter, ['pending', 'assigned', 'in_progress', 'resolved', 'rejected'], true)) {
    $where[] = 'c.status = :status';
    $params[':status'] = $statusFilter;
}

$whereSql = implode(' AND ', $where);

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM complaints c WHERE $whereSql");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listStmt = $pdo->prepare(
    "SELECT c.id, c.title, c.category, c.priority, c.status, c.created_at, c.updated_at,
            cu.name AS caretaker_name
     FROM complaints c
     LEFT JOIN users cu ON cu.id = c.assigned_to
     WHERE $whereSql
     ORDER BY c.created_at DESC
     LIMIT :lim OFFSET :off"
);
foreach ($params as $k => $v) {
    $listStmt->bindValue($k, $v);
}
$listStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':off', $offset, PDO::PARAM_INT);
$listStmt->execute();
$complaints = $listStmt->fetchAll();

$pageTitle = 'My Complaints';
$pageHeading = 'My Complaint History';
$pageSubtitle = 'Track status updates and management responses for your submitted complaints';
$activePage = 'complaints';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <form method="get" action="<?= e(url('tenant/complaints.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-5">
                <label class="form-label small fw-semibold mb-1" for="q">Search</label>
                <input type="text" id="q" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Title, category, description...">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-1" for="status">Status</label>
                <select id="status" name="status" class="form-select form-select-sm">
                    <option value="">All Statuses</option>
                    <?php foreach (['pending', 'assigned', 'in_progress', 'resolved', 'rejected'] as $st): ?>
                        <option value="<?= e($st) ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= e(ucwords(str_replace('_', ' ', $st))) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4 d-flex gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-primary btn-sm px-3">Filter</button>
                <a href="<?= e(url('tenant/complaints.php')) ?>" class="btn btn-light border btn-sm">Reset</a>
                <a href="<?= e(url('tenant/complaint_new.php')) ?>" class="btn btn-success btn-sm px-3">
                    <i class="bi bi-plus-lg me-1"></i>New Complaint
                </a>
            </div>
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Submitted Complaints (<?= $totalRows ?>)</h2>
        <span class="text-muted small">Page <?= $page ?> of <?= $totalPages ?></span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Ticket</th>
                        <th>Category</th>
                        <th>Priority</th>
                        <th>Caretaker</th>
                        <th>Submitted</th>
                        <th>Status</th>
                        <th class="text-end pe-3">Details</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($complaints)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-5">No complaints found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($complaints as $c): ?>
                            <tr>
                                <td class="ps-3">
                                    <a href="<?= e(url('tenant/complaint_view.php?id=' . (int)$c['id'])) ?>" class="fw-bold text-decoration-none">
                                        #<?= (int)$c['id'] ?> &middot; <?= e($c['title']) ?>
                                    </a>
                                </td>
                                <td><?= e($c['category']) ?></td>
                                <td><?= status_badge($c['priority']) ?></td>
                                <td><?= e($c['caretaker_name'] ?: 'Awaiting assignment') ?></td>
                                <td><?= e(format_date($c['created_at'])) ?></td>
                                <td><?= status_badge($c['status']) ?></td>
                                <td class="text-end pe-3">
                                    <a href="<?= e(url('tenant/complaint_view.php?id=' . (int)$c['id'])) ?>" class="btn btn-sm btn-light border">
                                        <i class="bi bi-eye me-1"></i>View
                                    </a>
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
                        <?php $qs = http_build_query(['q' => $search, 'status' => $statusFilter, 'page' => $p]); ?>
                        <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                            <a class="page-link" href="<?= e(url('tenant/complaints.php?' . $qs)) ?>"><?= $p ?></a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
