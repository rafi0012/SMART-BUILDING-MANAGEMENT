<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('caretaker');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$caretakerId = (int)$user['id'];

// Fetch Caretaker Profile
$profileStmt = $pdo->prepare(
    "SELECT id, name, email, phone, specialty, status
     FROM users
     WHERE id = :uid AND role = 'caretaker' AND building_id = :bid
     LIMIT 1"
);
$profileStmt->execute([':uid' => $caretakerId, ':bid' => $buildingId]);
$caretaker = $profileStmt->fetch();

if (!$caretaker) {
    http_response_code(403);
    exit('Caretaker profile not found.');
}

// Assigned Complaints ONLY (strict caretaker scope)
$compStmt = $pdo->prepare(
    "SELECT c.id, c.title, c.category, c.description, c.priority, c.status, c.assigned_at, c.created_at,
            un.unit_number, un.floor_number, tu.name AS tenant_name, tu.phone AS tenant_phone
     FROM complaints c
     INNER JOIN units un ON un.id = c.unit_id
     INNER JOIN tenants t ON t.id = c.tenant_id
     INNER JOIN users tu ON tu.id = t.user_id
     WHERE c.building_id = :bid AND c.assigned_to = :cid
     ORDER BY FIELD(c.status, 'assigned', 'in_progress', 'pending', 'resolved', 'rejected'), c.created_at DESC"
);
$compStmt->execute([':bid' => $buildingId, ':cid' => $caretakerId]);
$assignedComplaints = $compStmt->fetchAll();

// Assigned Maintenance Tasks ONLY
$taskStmt = $pdo->prepare(
    "SELECT m.id, m.title, m.description, m.category, m.priority, m.status, m.scheduled_date, m.completed_date, m.repair_cost,
            un.unit_number
     FROM maintenance_tasks m
     LEFT JOIN units un ON un.id = m.unit_id
     WHERE m.building_id = :bid AND m.assigned_to = :cid
     ORDER BY FIELD(m.status, 'in_progress', 'pending', 'completed', 'cancelled'), m.scheduled_date ASC"
);
$taskStmt->execute([':bid' => $buildingId, ':cid' => $caretakerId]);
$assignedTasks = $taskStmt->fetchAll();

$openComplaints = 0;
$resolvedComplaints = 0;
foreach ($assignedComplaints as $c) {
    if (in_array($c['status'], ['assigned', 'in_progress', 'pending'], true)) {
        $openComplaints++;
    } elseif ($c['status'] === 'resolved') {
        $resolvedComplaints++;
    }
}

$openTasks = 0;
$completedTasks = 0;
foreach ($assignedTasks as $t) {
    if (in_array($t['status'], ['pending', 'in_progress'], true)) {
        $openTasks++;
    } elseif ($t['status'] === 'completed') {
        $completedTasks++;
    }
}

// Building Notices for Caretakers
$noticeStmt = $pdo->prepare(
    "SELECT id, title, content, is_urgent, created_at
     FROM notices
     WHERE building_id = :bid AND status = 'active' AND target_audience IN ('all', 'caretakers')
     ORDER BY is_urgent DESC, created_at DESC
     LIMIT 4"
);
$noticeStmt->execute([':bid' => $buildingId]);
$notices = $noticeStmt->fetchAll();

$pageTitle = 'Caretaker Dashboard';
$pageHeading = 'Caretaker Operations';
$pageSubtitle = 'Specialty: ' . ($caretaker['specialty'] ?: 'General Maintenance');
$activePage = 'dashboard';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<!-- KPI Row -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="card stat-card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <span class="text-muted small fw-semibold text-uppercase">Assigned Complaints</span>
                        <div class="fs-2 fw-bold mt-1 text-warning"><?= $openComplaints ?></div>
                    </div>
                    <span class="stat-icon bg-warning-subtle text-warning rounded-3">
                        <i class="bi bi-wrench-adjustable"></i>
                    </span>
                </div>
                <div class="mt-3 small text-muted">Active tenant issues assigned to you</div>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="card stat-card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <span class="text-muted small fw-semibold text-uppercase">Resolved Complaints</span>
                        <div class="fs-2 fw-bold mt-1 text-success"><?= $resolvedComplaints ?></div>
                    </div>
                    <span class="stat-icon bg-success-subtle text-success rounded-3">
                        <i class="bi bi-check-circle-fill"></i>
                    </span>
                </div>
                <div class="mt-3 small text-muted">Completed complaint tickets</div>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="card stat-card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <span class="text-muted small fw-semibold text-uppercase">Maintenance Queue</span>
                        <div class="fs-2 fw-bold mt-1 text-primary"><?= $openTasks ?></div>
                    </div>
                    <span class="stat-icon bg-primary-subtle text-primary rounded-3">
                        <i class="bi bi-clipboard2-check"></i>
                    </span>
                </div>
                <div class="mt-3 small text-muted">Pending or in-progress building tasks</div>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="card stat-card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <span class="text-muted small fw-semibold text-uppercase">Completed Tasks</span>
                        <div class="fs-2 fw-bold mt-1"><?= $completedTasks ?></div>
                    </div>
                    <span class="stat-icon bg-info-subtle text-info rounded-3">
                        <i class="bi bi-award"></i>
                    </span>
                </div>
                <div class="mt-3 small text-muted">Finished maintenance assignments</div>
            </div>
        </div>
    </div>
</div>

<!-- Assigned Complaints & Notices -->
<div class="row g-4 mb-4">
    <div class="col-lg-8" id="assigned-complaints">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0">My Assigned Complaints</h2>
                <span class="badge bg-light text-dark border"><?= count($assignedComplaints) ?> Assigned</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Complaint</th>
                                <th>Flat / Resident</th>
                                <th>Priority</th>
                                <th>Assigned</th>
                                <th class="pe-3">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($assignedComplaints)): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">No complaints currently assigned to you.</td></tr>
                            <?php else: ?>
                                <?php foreach ($assignedComplaints as $comp): ?>
                                    <tr>
                                        <td class="ps-3">
                                            <div class="fw-semibold"><?= e($comp['title']) ?></div>
                                            <small class="text-muted text-capitalize"><?= e($comp['category']) ?></small>
                                        </td>
                                        <td>
                                            <div class="fw-semibold">Flat <?= e($comp['unit_number']) ?> (Floor <?= (int)$comp['floor_number'] ?>)</div>
                                            <small class="text-muted"><?= e($comp['tenant_name']) ?> &middot; <?= e($comp['tenant_phone']) ?></small>
                                        </td>
                                        <td><?= status_badge($comp['priority']) ?></td>
                                        <td><?= e(format_date($comp['assigned_at'] ?: $comp['created_at'])) ?></td>
                                        <td class="pe-3"><?= status_badge($comp['status']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-4" id="building-notices">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 pt-3 pb-2">
                <h2 class="h6 fw-bold mb-0"><i class="bi bi-megaphone text-primary me-2"></i>Staff Notices</h2>
            </div>
            <div class="card-body pt-2">
                <?php if (empty($notices)): ?>
                    <p class="text-muted small mb-0">No active notices for caretakers.</p>
                <?php else: ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($notices as $notice): ?>
                            <div class="p-3 rounded-3 border <?= (int)$notice['is_urgent'] === 1 ? 'border-danger bg-danger-subtle bg-opacity-25' : 'bg-light' ?>">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                                    <span class="fw-semibold small"><?= e($notice['title']) ?></span>
                                    <?php if ((int)$notice['is_urgent'] === 1): ?>
                                        <span class="badge text-bg-danger">Urgent</span>
                                    <?php endif; ?>
                                </div>
                                <p class="text-muted small mb-1"><?= e($notice['content']) ?></p>
                                <small class="text-secondary" style="font-size: 0.72rem;"><?= e(format_date($notice['created_at'])) ?></small>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Assigned Maintenance Tasks -->
<div class="card border-0 shadow-sm" id="assigned-tasks">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">My Assigned Maintenance Tasks</h2>
        <span class="badge bg-light text-dark border"><?= count($assignedTasks) ?> Total</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle small mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Task</th>
                        <th>Location</th>
                        <th>Category</th>
                        <th>Priority</th>
                        <th>Scheduled Date</th>
                        <th>Est. Cost</th>
                        <th class="pe-3">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($assignedTasks)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-4">No maintenance tasks assigned to you yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($assignedTasks as $task): ?>
                            <tr>
                                <td class="ps-3">
                                    <div class="fw-semibold"><?= e($task['title']) ?></div>
                                    <?php if (!empty($task['description'])): ?>
                                        <small class="text-muted"><?= e($task['description']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><?= $task['unit_number'] ? 'Flat ' . e($task['unit_number']) : 'Common Area' ?></td>
                                <td><?= e($task['category']) ?></td>
                                <td><?= status_badge($task['priority']) ?></td>
                                <td><?= e(format_date($task['scheduled_date'])) ?></td>
                                <td><?= e(format_money($task['repair_cost'])) ?></td>
                                <td class="pe-3"><?= status_badge($task['status']) ?></td>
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
