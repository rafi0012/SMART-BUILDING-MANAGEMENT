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
        SUM(CASE WHEN status IN ('pending', 'assigned') THEN 1 ELSE 0 END) AS queued_cnt,
        SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) AS progress_cnt,
        SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_cnt,
        COALESCE(SUM(repair_cost), 0) AS total_cost
     FROM maintenance_tasks
     WHERE building_id = :bid"
);
$kpiStmt->execute([':bid' => $buildingId]);
$kpis = $kpiStmt->fetch() ?: ['total' => 0, 'queued_cnt' => 0, 'progress_cnt' => 0, 'completed_cnt' => 0, 'total_cost' => 0];

$search = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$categoryFilter = trim((string)($_GET['category'] ?? ''));
$caretakerFilter = trim((string)($_GET['caretaker_id'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;

$where = ['m.building_id = :bid'];
$params = [':bid' => $buildingId];

if ($search !== '') {
    $where[] = '(m.title LIKE :q1 OR m.description LIKE :q2 OR un.unit_number LIKE :q3)';
    $like = '%' . $search . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
}
if (in_array($statusFilter, ['pending', 'assigned', 'in_progress', 'completed', 'cancelled'], true)) {
    $where[] = 'm.status = :status';
    $params[':status'] = $statusFilter;
}
if ($categoryFilter !== '') {
    $where[] = 'm.category = :cat';
    $params[':cat'] = $categoryFilter;
}
if ($caretakerFilter !== '' && ctype_digit($caretakerFilter)) {
    $where[] = 'm.assigned_to = :ctid';
    $params[':ctid'] = (int)$caretakerFilter;
}

$whereSql = implode(' AND ', $where);

$ctStmt = $pdo->prepare("SELECT id, name FROM users WHERE building_id = :bid AND role = 'caretaker' ORDER BY name ASC");
$ctStmt->execute([':bid' => $buildingId]);
$caretakers = $ctStmt->fetchAll();

$countStmt = $pdo->prepare(
    "SELECT COUNT(*)
     FROM maintenance_tasks m
     LEFT JOIN units un ON un.id = m.unit_id
     WHERE $whereSql"
);
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listStmt = $pdo->prepare(
    "SELECT m.id, m.title, m.category, m.priority, m.status, m.scheduled_date, m.deadline, m.repair_cost,
            un.unit_number, cu.name AS caretaker_name
     FROM maintenance_tasks m
     LEFT JOIN units un ON un.id = m.unit_id
     LEFT JOIN users cu ON cu.id = m.assigned_to
     WHERE $whereSql
     ORDER BY FIELD(m.status, 'in_progress', 'assigned', 'pending', 'completed', 'cancelled'), m.created_at DESC
     LIMIT :lim OFFSET :off"
);
foreach ($params as $k => $v) {
    $listStmt->bindValue($k, $v);
}
$listStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':off', $offset, PDO::PARAM_INT);
$listStmt->execute();
$tasks = $listStmt->fetchAll();

$pageTitle = 'Maintenance Management';
$pageHeading = 'Maintenance Management';
$pageSubtitle = 'Schedule repairs, assign caretakers, set deadlines, and track maintenance costs';
$activePage = 'maintenance';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Pending / Assigned</div>
                <div class="fs-3 fw-bold mt-1 text-warning"><?= (int)$kpis['queued_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">In Progress</div>
                <div class="fs-3 fw-bold mt-1 text-primary"><?= (int)$kpis['progress_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Completed</div>
                <div class="fs-3 fw-bold mt-1 text-success"><?= (int)$kpis['completed_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Recorded Costs</div>
                <div class="fs-4 fw-bold mt-1"><?= e(format_money($kpis['total_cost'])) ?></div>
            </div>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <form method="get" action="<?= e(url('admin/maintenance.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-1" for="q">Search</label>
                <input type="text" id="q" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Task title, flat...">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="status">Status</label>
                <select id="status" name="status" class="form-select form-select-sm">
                    <option value="">All Statuses</option>
                    <?php foreach (['pending', 'assigned', 'in_progress', 'completed', 'cancelled'] as $st): ?>
                        <option value="<?= e($st) ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= e(ucwords(str_replace('_', ' ', $st))) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="category">Category</label>
                <select id="category" name="category" class="form-select form-select-sm">
                    <option value="">All Categories</option>
                    <?php foreach (maintenance_categories() as $cat): ?>
                        <option value="<?= e($cat) ?>" <?= $categoryFilter === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="caretaker_id">Caretaker</label>
                <select id="caretaker_id" name="caretaker_id" class="form-select form-select-sm">
                    <option value="">All Caretakers</option>
                    <?php foreach ($caretakers as $ct): ?>
                        <option value="<?= (int)$ct['id'] ?>" <?= $caretakerFilter === (string)$ct['id'] ? 'selected' : '' ?>><?= e($ct['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3 d-flex flex-wrap gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-primary btn-sm px-3">Filter</button>
                <a href="<?= e(url('admin/maintenance.php')) ?>" class="btn btn-light border btn-sm">Reset</a>
                <a href="<?= e(url('admin/maintenance_form.php')) ?>" class="btn btn-success btn-sm px-3">
                    <i class="bi bi-plus-lg me-1"></i>New Task
                </a>
            </div>
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Maintenance Tasks (<?= $totalRows ?>)</h2>
        <span class="text-muted small">Page <?= $page ?> of <?= $totalPages ?></span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Task</th>
                        <th>Location</th>
                        <th>Caretaker</th>
                        <th>Priority</th>
                        <th>Deadline</th>
                        <th>Cost</th>
                        <th>Status</th>
                        <th class="text-end pe-3">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($tasks)): ?>
                        <tr><td colspan="8" class="text-center text-muted py-5">No maintenance tasks found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($tasks as $t): ?>
                            <tr>
                                <td class="ps-3">
                                    <a href="<?= e(url('admin/maintenance_view.php?id=' . (int)$t['id'])) ?>" class="fw-bold text-decoration-none">
                                        #<?= (int)$t['id'] ?> &middot; <?= e($t['title']) ?>
                                    </a>
                                    <div class="text-muted" style="font-size: 0.75rem;"><?= e($t['category']) ?></div>
                                </td>
                                <td><?= $t['unit_number'] ? 'Flat ' . e($t['unit_number']) : 'Common Area' ?></td>
                                <td><?= e($t['caretaker_name'] ?: 'Unassigned') ?></td>
                                <td><?= status_badge($t['priority']) ?></td>
                                <td><?= e(format_date($t['deadline'] ?: $t['scheduled_date'])) ?></td>
                                <td class="fw-semibold"><?= e(format_money($t['repair_cost'])) ?></td>
                                <td><?= status_badge($t['status']) ?></td>
                                <td class="text-end pe-3">
                                    <div class="d-inline-flex gap-1">
                                        <a href="<?= e(url('admin/maintenance_view.php?id=' . (int)$t['id'])) ?>" class="btn btn-sm btn-light border" title="View Task">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        <a href="<?= e(url('admin/maintenance_form.php?id=' . (int)$t['id'])) ?>" class="btn btn-sm btn-light border" title="Edit Task">
                                            <i class="bi bi-pencil"></i>
                                        </a>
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
                        <?php $qs = http_build_query(['q' => $search, 'status' => $statusFilter, 'category' => $categoryFilter, 'caretaker_id' => $caretakerFilter, 'page' => $p]); ?>
                        <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                            <a class="page-link" href="<?= e(url('admin/maintenance.php?' . $qs)) ?>"><?= $p ?></a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
