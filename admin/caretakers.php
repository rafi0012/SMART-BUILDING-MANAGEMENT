<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();
$currentQs = !empty($_GET) ? '?' . http_build_query($_GET) : '';

// Handle Activate / Deactivate POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');
    $ctId = (int)($_POST['caretaker_id'] ?? 0);

    if ($ctId > 0 && in_array($action, ['activate', 'deactivate'], true)) {
        $newStatus = $action === 'activate' ? 'active' : 'inactive';
        $upd = $pdo->prepare(
            "UPDATE users SET status = :status WHERE id = :id AND building_id = :bid AND role = 'caretaker'"
        );
        $upd->execute([':status' => $newStatus, ':id' => $ctId, ':bid' => $buildingId]);
        if ($upd->rowCount() > 0) {
            set_flash('success', 'Caretaker account ' . ($newStatus === 'active' ? 'activated' : 'deactivated') . '.');
        }
    }
    redirect('admin/caretakers.php' . $currentQs);
}

// KPIs
$kpiStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_cnt,
        SUM(CASE WHEN status != 'active' THEN 1 ELSE 0 END) AS inactive_cnt
     FROM users
     WHERE building_id = :bid AND role = 'caretaker'"
);
$kpiStmt->execute([':bid' => $buildingId]);
$kpis = $kpiStmt->fetch() ?: ['total' => 0, 'active_cnt' => 0, 'inactive_cnt' => 0];

$search = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));

$where = ["u.building_id = :bid", "u.role = 'caretaker'"];
$params = [':bid' => $buildingId];

if ($search !== '') {
    $where[] = '(u.name LIKE :q1 OR u.email LIKE :q2 OR u.phone LIKE :q3 OR u.specialty LIKE :q4)';
    $like = '%' . $search . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
    $params[':q4'] = $like;
}
if (in_array($statusFilter, ['active', 'inactive', 'suspended'], true)) {
    $where[] = 'u.status = :status';
    $params[':status'] = $statusFilter;
}

$whereSql = implode(' AND ', $where);

$listStmt = $pdo->prepare(
    "SELECT u.id, u.name, u.email, u.phone, u.address, u.specialty, u.monthly_salary, u.joining_date, u.status,
            (SELECT COUNT(*) FROM complaints c WHERE c.assigned_to = u.id AND c.status IN ('assigned', 'in_progress')) AS open_complaints,
            (SELECT COUNT(*) FROM maintenance_tasks m WHERE m.assigned_to = u.id AND m.status IN ('pending', 'assigned', 'in_progress')) AS open_tasks,
            (SELECT COUNT(*) FROM maintenance_tasks m2 WHERE m2.assigned_to = u.id AND m2.status = 'completed') AS completed_tasks
     FROM users u
     WHERE $whereSql
     ORDER BY FIELD(u.status, 'active', 'inactive', 'suspended'), u.name ASC"
);
$listStmt->execute($params);
$caretakers = $listStmt->fetchAll();

$pageTitle = 'Caretaker Management';
$pageHeading = 'Caretaker Management';
$pageSubtitle = 'Manage building maintenance staff, login accounts, and current workload';
$activePage = 'caretakers';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Total Caretakers</div>
                <div class="fs-3 fw-bold mt-1"><?= (int)$kpis['total'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Active Staff</div>
                <div class="fs-3 fw-bold mt-1 text-success"><?= (int)$kpis['active_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Inactive / Suspended</div>
                <div class="fs-3 fw-bold mt-1 text-secondary"><?= (int)$kpis['inactive_cnt'] ?></div>
            </div>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <form method="get" action="<?= e(url('admin/caretakers.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-5">
                <label class="form-label small fw-semibold mb-1" for="q">Search Caretakers</label>
                <input type="text" id="q" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Name, email, phone, specialty...">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-1" for="status">Employment Status</label>
                <select id="status" name="status" class="form-select form-select-sm">
                    <option value="">All Statuses</option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                </select>
            </div>
            <div class="col-md-4 d-flex gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-primary btn-sm px-3">Filter</button>
                <a href="<?= e(url('admin/caretakers.php')) ?>" class="btn btn-light border btn-sm">Reset</a>
                <a href="<?= e(url('admin/caretaker_form.php')) ?>" class="btn btn-success btn-sm px-3">
                    <i class="bi bi-person-plus-fill me-1"></i>Add Caretaker
                </a>
            </div>
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 pt-3 pb-2">
        <h2 class="h6 fw-bold mb-0">Caretaker Directory (<?= count($caretakers) ?>)</h2>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Caretaker</th>
                        <th>Contact</th>
                        <th>Specialty &amp; Joined</th>
                        <th>Current Workload</th>
                        <th>Status</th>
                        <th class="text-end pe-3">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($caretakers)): ?>
                        <tr><td colspan="6" class="text-center text-muted py-5">No caretakers found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($caretakers as $ct): ?>
                            <tr>
                                <td class="ps-3">
                                    <a href="<?= e(url('admin/caretaker_view.php?id=' . (int)$ct['id'])) ?>" class="fw-bold text-decoration-none">
                                        <?= e($ct['name']) ?>
                                    </a>
                                    <div class="text-muted" style="font-size: 0.75rem;"><?= e($ct['email']) ?></div>
                                </td>
                                <td>
                                    <div><?= e($ct['phone']) ?></div>
                                    <small class="text-muted"><?= e($ct['address'] ?: '—') ?></small>
                                </td>
                                <td>
                                    <div><?= e($ct['specialty'] ?: 'General Maintenance') ?></div>
                                    <small class="text-muted">Joined: <?= e(format_date($ct['joining_date'])) ?></small>
                                </td>
                                <td>
                                    <span class="badge bg-warning-subtle text-dark border"><?= (int)$ct['open_complaints'] ?> Complaints</span>
                                    <span class="badge bg-primary-subtle text-primary border"><?= (int)$ct['open_tasks'] ?> Tasks</span>
                                    <div class="text-muted mt-1" style="font-size: 0.74rem;"><?= (int)$ct['completed_tasks'] ?> completed</div>
                                </td>
                                <td><?= status_badge($ct['status']) ?></td>
                                <td class="text-end pe-3">
                                    <div class="d-inline-flex gap-1">
                                        <a href="<?= e(url('admin/caretaker_view.php?id=' . (int)$ct['id'])) ?>" class="btn btn-sm btn-light border" title="View Details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        <a href="<?= e(url('admin/caretaker_form.php?id=' . (int)$ct['id'])) ?>" class="btn btn-sm btn-light border" title="Edit Caretaker">
                                            <i class="bi bi-pencil"></i>
                                        </a>
                                        <form method="post" action="<?= e(url('admin/caretakers.php' . $currentQs)) ?>" class="d-inline">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="caretaker_id" value="<?= (int)$ct['id'] ?>">
                                            <?php if ($ct['status'] === 'active'): ?>
                                                <input type="hidden" name="action" value="deactivate">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Deactivate Account" onclick="return confirm('Deactivate <?= e($ct['name']) ?>?');">
                                                    <i class="bi bi-pause-circle"></i>
                                                </button>
                                            <?php else: ?>
                                                <input type="hidden" name="action" value="activate">
                                                <button type="submit" class="btn btn-sm btn-outline-success" title="Activate Account">
                                                    <i class="bi bi-play-circle"></i>
                                                </button>
                                            <?php endif; ?>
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
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
