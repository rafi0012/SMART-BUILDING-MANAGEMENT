<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$taskId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

if ($taskId <= 0) {
    set_flash('danger', 'Invalid maintenance task ID.');
    redirect('admin/maintenance.php');
}

$stmt = $pdo->prepare(
    'SELECT m.*, un.unit_number, cu.name AS caretaker_name, cu.phone AS caretaker_phone
     FROM maintenance_tasks m
     LEFT JOIN units un ON un.id = m.unit_id
     LEFT JOIN users cu ON cu.id = m.assigned_to
     WHERE m.id = :tid AND m.building_id = :bid
     LIMIT 1'
);
$stmt->execute([':tid' => $taskId, ':bid' => $buildingId]);
$task = $stmt->fetch();

if (!$task) {
    set_flash('danger', 'Maintenance task not found.');
    redirect('admin/maintenance.php');
}

// Quick status & cost update POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $newStatus = strtolower(trim((string)($_POST['status'] ?? $task['status'])));
    $repairCostRaw = trim((string)($_POST['repair_cost'] ?? $task['repair_cost']));
    $note = trim((string)($_POST['notes'] ?? ''));

    if (!in_array($newStatus, ['pending', 'assigned', 'in_progress', 'completed', 'cancelled'], true)) {
        set_flash('danger', 'Invalid status.');
        redirect('admin/maintenance_view.php?id=' . $taskId);
    }
    if (!is_numeric($repairCostRaw) || (float)$repairCostRaw < 0) {
        set_flash('danger', 'Invalid repair cost.');
        redirect('admin/maintenance_view.php?id=' . $taskId);
    }

    $completedDate = $newStatus === 'completed' ? ($task['completed_date'] ?: date('Y-m-d')) : null;
    $upd = $pdo->prepare(
        'UPDATE maintenance_tasks
         SET status = :status, repair_cost = :cost, completed_date = :cdate
         WHERE id = :tid AND building_id = :bid'
    );
    $upd->execute([
        ':status' => $newStatus,
        ':cost'   => number_format((float)$repairCostRaw, 2, '.', ''),
        ':cdate'  => $completedDate,
        ':tid'    => $taskId,
        ':bid'    => $buildingId,
    ]);

    $log = $pdo->prepare(
        'INSERT INTO maintenance_updates (building_id, task_id, user_id, status, notes)
         VALUES (:bid, :tid, :uid, :status, :notes)'
    );
    $log->execute([
        ':bid'    => $buildingId,
        ':tid'    => $taskId,
        ':uid'    => $user['id'],
        ':status' => $newStatus,
        ':notes'  => $note !== '' ? $note : 'Status updated to ' . ucwords(str_replace('_', ' ', $newStatus)) . '.',
    ]);

    set_flash('success', 'Maintenance task updated.');
    redirect('admin/maintenance_view.php?id=' . $taskId);
}

$updStmt = $pdo->prepare(
    'SELECT mu.*, u.name AS author_name, u.role AS author_role
     FROM maintenance_updates mu
     LEFT JOIN users u ON u.id = mu.user_id
     WHERE mu.task_id = :tid AND mu.building_id = :bid
     ORDER BY mu.created_at ASC'
);
$updStmt->execute([':tid' => $taskId, ':bid' => $buildingId]);
$updates = $updStmt->fetchAll();

$pageTitle = 'Task #' . $taskId;
$pageHeading = 'Maintenance Task #' . $taskId . ': ' . $task['title'];
$pageSubtitle = ($task['unit_number'] ? 'Flat ' . $task['unit_number'] : 'Building Common Area') . ' · ' . $task['category'];
$activePage = 'maintenance';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <a href="<?= e(url('admin/maintenance.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Maintenance
    </a>
    <a href="<?= e(url('admin/maintenance_form.php?id=' . $taskId)) ?>" class="btn btn-primary btn-sm px-3">
        <i class="bi bi-pencil me-1"></i>Edit Task
    </a>
</div>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0">Task Specifications</h2>
                <div class="d-flex gap-2">
                    <?= status_badge($task['priority']) ?>
                    <?= status_badge($task['status']) ?>
                </div>
            </div>
            <div class="card-body">
                <dl class="row small mb-3">
                    <dt class="col-4 text-muted">Category</dt>
                    <dd class="col-8 fw-semibold"><?= e($task['category']) ?></dd>

                    <dt class="col-4 text-muted">Location</dt>
                    <dd class="col-8"><?= $task['unit_number'] ? 'Flat ' . e($task['unit_number']) : 'Building Common Area' ?></dd>

                    <dt class="col-4 text-muted">Assigned Caretaker</dt>
                    <dd class="col-8"><?= e($task['caretaker_name'] ?: 'Unassigned') ?></dd>

                    <dt class="col-4 text-muted">Scheduled / Deadline</dt>
                    <dd class="col-8"><?= e(format_date($task['scheduled_date'])) ?> &rarr; <strong><?= e(format_date($task['deadline'])) ?></strong></dd>

                    <dt class="col-4 text-muted">Repair Cost</dt>
                    <dd class="col-8 fw-bold text-primary"><?= e(format_money($task['repair_cost'])) ?></dd>

                    <dt class="col-4 text-muted">Completed Date</dt>
                    <dd class="col-8"><?= e(format_date($task['completed_date'])) ?></dd>
                </dl>

                <?php if (!empty($task['description'])): ?>
                    <div class="mb-3">
                        <div class="text-muted small mb-1">Description</div>
                        <p class="bg-light p-3 rounded-3 small mb-0" style="white-space: pre-line;"><?= e($task['description']) ?></p>
                    </div>
                <?php endif; ?>

                <?php if (!empty($task['completion_photo'])): ?>
                    <div>
                        <div class="text-muted small mb-2">Completion Photo</div>
                        <a href="<?= e(url($task['completion_photo'])) ?>" target="_blank" rel="noopener">
                            <img src="<?= e(url($task['completion_photo'])) ?>" alt="Completion photo" class="img-fluid rounded-3 border" style="max-height: 300px;">
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white border-0 pt-3 pb-2">
                <h2 class="h6 fw-bold mb-0">Progress History</h2>
            </div>
            <div class="card-body">
                <?php if (empty($updates)): ?>
                    <p class="text-muted small mb-0">No progress updates yet.</p>
                <?php else: ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($updates as $upd): ?>
                            <div class="p-3 rounded-3 bg-light border">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="fw-semibold small"><?= e($upd['author_name'] ?: 'System') ?></span>
                                    <?php if (!empty($upd['status'])): ?>
                                        <?= status_badge($upd['status']) ?>
                                    <?php endif; ?>
                                </div>
                                <p class="small mb-1"><?= e($upd['notes']) ?></p>
                                <?php if (!empty($upd['photo_path'])): ?>
                                    <div class="my-2">
                                        <a href="<?= e(url($upd['photo_path'])) ?>" target="_blank" rel="noopener" class="small text-decoration-none">
                                            <i class="bi bi-image me-1"></i>View uploaded photo
                                        </a>
                                    </div>
                                <?php endif; ?>
                                <small class="text-muted" style="font-size: 0.72rem;"><?= e(format_date($upd['created_at'], 'd M Y, h:i A')) ?></small>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white border-0 pt-3 pb-2">
                <h2 class="h6 fw-bold mb-0">Quick Status &amp; Cost Update</h2>
            </div>
            <div class="card-body">
                <form method="post" action="<?= e(url('admin/maintenance_view.php?id=' . $taskId)) ?>">
                    <?= csrf_field() ?>
                    <div class="mb-3">
                        <label for="status" class="form-label small fw-semibold">Status</label>
                        <select id="status" name="status" class="form-select">
                            <?php foreach (['pending', 'assigned', 'in_progress', 'completed', 'cancelled'] as $st): ?>
                                <option value="<?= e($st) ?>" <?= $task['status'] === $st ? 'selected' : '' ?>>
                                    <?= e(ucwords(str_replace('_', ' ', $st))) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="repair_cost" class="form-label small fw-semibold">Repair Cost (<?= e(CURRENCY_SYMBOL) ?>)</label>
                        <input type="number" step="0.01" min="0" id="repair_cost" name="repair_cost" class="form-control" value="<?= e($task['repair_cost']) ?>">
                    </div>
                    <div class="mb-3">
                        <label for="notes" class="form-label small fw-semibold">Update Note</label>
                        <textarea id="notes" name="notes" rows="3" class="form-control" placeholder="Record cost breakdown or status comment..."></textarea>
                    </div>
                    <button type="submit" class="btn btn-primary w-100">Update Task</button>
                </form>
            </div>
        </div>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
