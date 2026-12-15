<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('caretaker');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$caretakerId = (int)$user['id'];

$statusFilter = trim((string)($_GET['status'] ?? ''));

$where = ['m.building_id = :bid', 'm.assigned_to = :cid'];
$params = [':bid' => $buildingId, ':cid' => $caretakerId];

if (in_array($statusFilter, ['pending', 'assigned', 'in_progress', 'completed', 'cancelled'], true)) {
    $where[] = 'm.status = :status';
    $params[':status'] = $statusFilter;
}

$whereSql = implode(' AND ', $where);

$taskStmt = $pdo->prepare(
    "SELECT m.id, m.title, m.category, m.priority, m.status, m.scheduled_date, m.deadline, m.completed_date,
            un.unit_number
     FROM maintenance_tasks m
     LEFT JOIN units un ON un.id = m.unit_id
     WHERE $whereSql
     ORDER BY FIELD(m.status, 'in_progress', 'assigned', 'pending', 'completed', 'cancelled'), m.deadline ASC"
);
$taskStmt->execute($params);
$tasks = $taskStmt->fetchAll();

// Assigned Complaints (strictly assigned to this caretaker)
$compStmt = $pdo->prepare(
    'SELECT c.id, c.title, c.category, c.priority, c.status, c.assigned_at, un.unit_number
     FROM complaints c
     INNER JOIN units un ON un.id = c.unit_id
     WHERE c.building_id = :bid AND c.assigned_to = :cid
     ORDER BY FIELD(c.status, "assigned", "in_progress", "pending", "resolved", "rejected"), c.created_at DESC'
);
$compStmt->execute([':bid' => $buildingId, ':cid' => $caretakerId]);
$complaints = $compStmt->fetchAll();

$pageTitle = 'My Assigned Tasks';
$pageHeading = 'Assigned Tasks & Complaints';
$pageSubtitle = 'Manage your assigned maintenance tasks and view progress history';
$activePage = 'tasks';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <form method="get" action="<?= e(url('caretaker/tasks.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label small fw-semibold mb-1" for="status">Filter Maintenance Tasks by Status</label>
                <select id="status" name="status" class="form-select form-select-sm">
                    <option value="">All Assigned Tasks</option>
                    <?php foreach (['assigned', 'in_progress', 'completed', 'pending', 'cancelled'] as $st): ?>
                        <option value="<?= e($st) ?>" <?= $statusFilter === $st ? 'selected' : '' ?>><?= e(ucwords(str_replace('_', ' ', $st))) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4 d-flex gap-2">
                <button type="submit" class="btn btn-primary btn-sm px-3">Filter</button>
                <a href="<?= e(url('caretaker/tasks.php')) ?>" class="btn btn-light border btn-sm">Reset</a>
            </div>
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">My Maintenance Tasks (<?= count($tasks) ?>)</h2>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle small mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Task</th>
                        <th>Location</th>
                        <th>Priority</th>
                        <th>Deadline</th>
                        <th>Status</th>
                        <th class="text-end pe-3">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($tasks)): ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">No maintenance tasks assigned to you.</td></tr>
                    <?php else: ?>
                        <?php foreach ($tasks as $t): ?>
                            <tr>
                                <td class="ps-3">
                                    <a href="<?= e(url('caretaker/task_view.php?id=' . (int)$t['id'])) ?>" class="fw-bold text-decoration-none">
                                        #<?= (int)$t['id'] ?> &middot; <?= e($t['title']) ?>
                                    </a>
                                    <div class="text-muted" style="font-size: 0.75rem;"><?= e($t['category']) ?></div>
                                </td>
                                <td><?= $t['unit_number'] ? 'Flat ' . e($t['unit_number']) : 'Common Area' ?></td>
                                <td><?= status_badge($t['priority']) ?></td>
                                <td><?= e(format_date($t['deadline'] ?: $t['scheduled_date'])) ?></td>
                                <td><?= status_badge($t['status']) ?></td>
                                <td class="text-end pe-3">
                                    <a href="<?= e(url('caretaker/task_view.php?id=' . (int)$t['id'])) ?>" class="btn btn-sm btn-primary">
                                        Update Progress
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 pt-3 pb-2">
        <h2 class="h6 fw-bold mb-0">My Assigned Complaints (<?= count($complaints) ?>)</h2>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle small mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Complaint</th>
                        <th>Flat</th>
                        <th>Priority</th>
                        <th>Assigned Date</th>
                        <th class="pe-3">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($complaints)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-4">No complaints assigned to you.</td></tr>
                    <?php else: ?>
                        <?php foreach ($complaints as $c): ?>
                            <tr>
                                <td class="ps-3">
                                    <div class="fw-semibold">#<?= (int)$c['id'] ?> &middot; <?= e($c['title']) ?></div>
                                    <small class="text-muted"><?= e($c['category']) ?></small>
                                </td>
                                <td>Flat <?= e($c['unit_number']) ?></td>
                                <td><?= status_badge($c['priority']) ?></td>
                                <td><?= e(format_date($c['assigned_at'])) ?></td>
                                <td class="pe-3"><?= status_badge($c['status']) ?></td>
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
