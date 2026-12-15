<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();

// KPIs
$kpiStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_cnt,
        SUM(CASE WHEN status IN ('assigned', 'in_progress') THEN 1 ELSE 0 END) AS active_cnt,
        SUM(CASE WHEN status = 'resolved' THEN 1 ELSE 0 END) AS resolved_cnt,
        SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) AS rejected_cnt
     FROM complaints
     WHERE building_id = :bid"
);
$kpiStmt->execute([':bid' => $buildingId]);
$kpis = $kpiStmt->fetch() ?: ['total' => 0, 'pending_cnt' => 0, 'active_cnt' => 0, 'resolved_cnt' => 0, 'rejected_cnt' => 0];

$search = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$categoryFilter = trim((string)($_GET['category'] ?? ''));
$priorityFilter = trim((string)($_GET['priority'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;

$where = ['c.building_id = :bid'];
$params = [':bid' => $buildingId];

if ($search !== '') {
    $where[] = '(c.title LIKE :q1 OR c.description LIKE :q2 OR tu.name LIKE :q3 OR un.unit_number LIKE :q4)';
    $like = '%' . $search . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
    $params[':q4'] = $like;
}
if (in_array($statusFilter, ['pending', 'assigned', 'in_progress', 'resolved', 'rejected'], true)) {
    $where[] = 'c.status = :status';
    $params[':status'] = $statusFilter;
}
if ($categoryFilter !== '') {
    $where[] = 'c.category = :cat';
    $params[':cat'] = $categoryFilter;
}
if (in_array($priorityFilter, ['low', 'medium', 'high', 'urgent'], true)) {
    $where[] = 'c.priority = :prio';
    $params[':prio'] = $priorityFilter;
}

$whereSql = implode(' AND ', $where);

$countStmt = $pdo->prepare(
    "SELECT COUNT(*)
     FROM complaints c
     INNER JOIN tenants t ON t.id = c.tenant_id
     INNER JOIN users tu ON tu.id = t.user_id
     INNER JOIN units un ON un.id = c.unit_id
     WHERE $whereSql"
);
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listStmt = $pdo->prepare(
    "SELECT c.id, c.title, c.category, c.priority, c.status, c.photo_path, c.created_at,
            un.unit_number, tu.name AS tenant_name, cu.name AS caretaker_name
     FROM complaints c
     INNER JOIN tenants t ON t.id = c.tenant_id
     INNER JOIN users tu ON tu.id = t.user_id
     INNER JOIN units un ON un.id = c.unit_id
     LEFT JOIN users cu ON cu.id = c.assigned_to
     WHERE $whereSql
     ORDER BY FIELD(c.status, 'pending', 'assigned', 'in_progress', 'resolved', 'rejected'), c.created_at DESC
     LIMIT :lim OFFSET :off"
);
foreach ($params as $k => $v) {
    $listStmt->bindValue($k, $v);
}
$listStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':off', $offset, PDO::PARAM_INT);
$listStmt->execute();
$complaints = $listStmt->fetchAll();

$pageTitle = 'Complaint Management';
$pageHeading = 'Complaint Management';
$pageSubtitle = 'Review tenant issues, assign caretakers, and track resolution progress';
$activePage = 'complaints';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Pending</div>
                <div class="fs-3 fw-bold mt-1 text-warning"><?= (int)$kpis['pending_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Assigned / Active</div>
                <div class="fs-3 fw-bold mt-1 text-primary"><?= (int)$kpis['active_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Resolved</div>
                <div class="fs-3 fw-bold mt-1 text-success"><?= (int)$kpis['resolved_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Rejected</div>
                <div class="fs-3 fw-bold mt-1 text-danger"><?= (int)$kpis['rejected_cnt'] ?></div>
            </div>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <form method="get" action="<?= e(url('admin/complaints.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-1" for="q">Search</label>
                <input type="text" id="q" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Title, tenant, flat...">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="status">Status</label>
                <select id="status" name="status" class="form-select form-select-sm">
                    <option value="">All Statuses</option>
                    <?php foreach (['pending', 'assigned', 'in_progress', 'resolved', 'rejected'] as $st): ?>
                        <option value="<?= e($st) ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= e(ucwords(str_replace('_', ' ', $st))) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold mb-1" for="category">Category</label>
                <select id="category" name="category" class="form-select form-select-sm">
                    <option value="">All Categories</option>
                    <?php foreach (complaint_categories() as $cat): ?>
                        <option value="<?= e($cat) ?>" <?= $categoryFilter === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="priority">Priority</label>
                <select id="priority" name="priority" class="form-select form-select-sm">
                    <option value="">All</option>
                    <?php foreach (['low', 'medium', 'high', 'urgent'] as $pr): ?>
                        <option value="<?= e($pr) ?>" <?= $priorityFilter === $pr ? 'selected' : '' ?>><?= e(ucfirst($pr)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2 d-flex gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-primary btn-sm px-3">Filter</button>
                <a href="<?= e(url('admin/complaints.php')) ?>" class="btn btn-light border btn-sm">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">All Complaints (<?= $totalRows ?>)</h2>
        <span class="text-muted small">Page <?= $page ?> of <?= $totalPages ?></span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Complaint</th>
                        <th>Flat / Resident</th>
                        <th>Priority</th>
                        <th>Caretaker</th>
                        <th>Submitted</th>
                        <th>Status</th>
                        <th class="text-end pe-3">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($complaints)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-5">No complaints match your filters.</td></tr>
                    <?php else: ?>
                        <?php foreach ($complaints as $c): ?>
                            <tr>
                                <td class="ps-3">
                                    <a href="<?= e(url('admin/complaint_view.php?id=' . (int)$c['id'])) ?>" class="fw-bold text-decoration-none">
                                        #<?= (int)$c['id'] ?> &middot; <?= e($c['title']) ?>
                                    </a>
                                    <div class="text-muted" style="font-size: 0.75rem;">
                                        <?= e($c['category']) ?>
                                        <?php if (!empty($c['photo_path'])): ?>
                                            &middot; <i class="bi bi-paperclip"></i> Photo
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td>
                                    <div class="fw-semibold">Flat <?= e($c['unit_number']) ?></div>
                                    <small class="text-muted"><?= e($c['tenant_name']) ?></small>
                                </td>
                                <td><?= status_badge($c['priority']) ?></td>
                                <td><?= e($c['caretaker_name'] ?: 'Unassigned') ?></td>
                                <td><?= e(format_date($c['created_at'])) ?></td>
                                <td><?= status_badge($c['status']) ?></td>
                                <td class="text-end pe-3">
                                    <a href="<?= e(url('admin/complaint_view.php?id=' . (int)$c['id'])) ?>" class="btn btn-sm btn-primary">
                                        Manage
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
                        <?php $qs = http_build_query(['q' => $search, 'status' => $statusFilter, 'category' => $categoryFilter, 'priority' => $priorityFilter, 'page' => $p]); ?>
                        <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                            <a class="page-link" href="<?= e(url('admin/complaints.php?' . $qs)) ?>"><?= $p ?></a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
