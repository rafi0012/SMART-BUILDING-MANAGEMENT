<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('caretaker');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$caretakerId = (int)$user['id'];
$taskId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

if ($taskId <= 0) {
    set_flash('danger', 'Invalid task ID.');
    redirect('caretaker/tasks.php');
}

// Strict caretaker ownership enforcement
$stmt = $pdo->prepare(
    'SELECT m.*, un.unit_number, un.floor_number
     FROM maintenance_tasks m
     LEFT JOIN units un ON un.id = m.unit_id
     WHERE m.id = :tid AND m.building_id = :bid AND m.assigned_to = :cid
     LIMIT 1'
);
$stmt->execute([':tid' => $taskId, ':bid' => $buildingId, ':cid' => $caretakerId]);
$task = $stmt->fetch();

if (!$task) {
    http_response_code(403);
    exit('Access denied: This maintenance task is not assigned to you.');
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $newStatus = strtolower(trim((string)($_POST['status'] ?? $task['status'])));
    $workNotes = trim((string)($_POST['notes'] ?? ''));

    $allowedStatuses = ['assigned', 'in_progress', 'completed'];
    if (!in_array($newStatus, $allowedStatuses, true)) {
        $errors[] = 'Invalid progress status selected.';
    }
    if ($workNotes === '') {
        $errors[] = 'Please enter work notes describing the progress or completion.';
    }

    $photoPath = null;
    if (empty($errors) && isset($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
        $upload = handle_image_upload($_FILES['photo'], 'maintenance');
        if (!$upload['ok']) {
            $errors[] = $upload['error'];
        } else {
            $photoPath = $upload['path'];
        }
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            $completedDate = $newStatus === 'completed' ? date('Y-m-d') : $task['completed_date'];
            $finalPhoto = $photoPath ?? $task['completion_photo'];

            $upd = $pdo->prepare(
                'UPDATE maintenance_tasks
                 SET status = :status, completed_date = :cdate, completion_photo = :cphoto
                 WHERE id = :tid AND building_id = :bid AND assigned_to = :cid'
            );
            $upd->execute([
                ':status' => $newStatus,
                ':cdate'  => $completedDate,
                ':cphoto' => $finalPhoto,
                ':tid'    => $taskId,
                ':bid'    => $buildingId,
                ':cid'    => $caretakerId,
            ]);

            $insLog = $pdo->prepare(
                'INSERT INTO maintenance_updates (building_id, task_id, user_id, status, notes, photo_path)
                 VALUES (:bid, :tid, :uid, :status, :notes, :photo)'
            );
            $insLog->execute([
                ':bid'    => $buildingId,
                ':tid'    => $taskId,
                ':uid'    => $caretakerId,
                ':status' => $newStatus,
                ':notes'  => $workNotes,
                ':photo'  => $photoPath,
            ]);

            // Notify Admin(s)
            $adminStmt = $pdo->prepare("SELECT id FROM users WHERE building_id = :bid AND role = 'admin' AND status = 'active'");
            $adminStmt->execute([':bid' => $buildingId]);
            foreach ($adminStmt->fetchAll(PDO::FETCH_COLUMN) as $adminId) {
                create_notification(
                    $buildingId,
                    (int)$adminId,
                    'maintenance_task',
                    'Task #' . $taskId . ' ' . ucwords(str_replace('_', ' ', $newStatus)),
                    $user['name'] . ': ' . $workNotes,
                    'admin/maintenance_view.php?id=' . $taskId
                );
            }

            $pdo->commit();
            set_flash('success', 'Task progress updated successfully.');
            redirect('caretaker/task_view.php?id=' . $taskId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Caretaker task update error: ' . $e->getMessage());
            $errors[] = 'Failed to update task progress.';
        }
    }
}

$histStmt = $pdo->prepare(
    'SELECT mu.*, u.name AS author_name
     FROM maintenance_updates mu
     LEFT JOIN users u ON u.id = mu.user_id
     WHERE mu.task_id = :tid AND mu.building_id = :bid
     ORDER BY mu.created_at ASC'
);
$histStmt->execute([':tid' => $taskId, ':bid' => $buildingId]);
$updates = $histStmt->fetchAll();

$pageTitle = 'Task #' . $taskId;
$pageHeading = 'Task #' . $taskId . ': ' . $task['title'];
$pageSubtitle = ($task['unit_number'] ? 'Flat ' . $task['unit_number'] : 'Building Common Area') . ' · ' . $task['category'];
$activePage = 'tasks';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="mb-3">
    <a href="<?= e(url('caretaker/tasks.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Assigned Tasks
    </a>
</div>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0">Task Instructions</h2>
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
                    <dd class="col-8"><?= $task['unit_number'] ? 'Flat ' . e($task['unit_number']) . ' (Floor ' . (int)$task['floor_number'] . ')' : 'Building Common Area' ?></dd>

                    <dt class="col-4 text-muted">Deadline</dt>
                    <dd class="col-8 fw-semibold"><?= e(format_date($task['deadline'] ?: $task['scheduled_date'])) ?></dd>

                    <dt class="col-4 text-muted">Completed Date</dt>
                    <dd class="col-8"><?= e(format_date($task['completed_date'])) ?></dd>
                </dl>

                <?php if (!empty($task['description'])): ?>
                    <div class="mb-3">
                        <div class="text-muted small mb-1">Work Scope</div>
                        <p class="bg-light p-3 rounded-3 small mb-0" style="white-space: pre-line;"><?= e($task['description']) ?></p>
                    </div>
                <?php endif; ?>

                <?php if (!empty($task['completion_photo'])): ?>
                    <div>
                        <div class="text-muted small mb-2">Latest Completion Photo</div>
                        <a href="<?= e(url($task['completion_photo'])) ?>" target="_blank" rel="noopener">
                            <img src="<?= e(url($task['completion_photo'])) ?>" alt="Completion photo" class="img-fluid rounded-3 border" style="max-height: 300px;">
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white border-0 pt-3 pb-2">
                <h2 class="h6 fw-bold mb-0">Work History</h2>
            </div>
            <div class="card-body">
                <?php if (empty($updates)): ?>
                    <p class="text-muted small mb-0">No work updates recorded yet.</p>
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
                                    <a href="<?= e(url($upd['photo_path'])) ?>" target="_blank" rel="noopener" class="small text-decoration-none">
                                        <i class="bi bi-image me-1"></i>View uploaded photo
                                    </a>
                                <?php endif; ?>
                                <div><small class="text-muted" style="font-size: 0.72rem;"><?= e(format_date($upd['created_at'], 'd M Y, h:i A')) ?></small></div>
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
                <h2 class="h6 fw-bold mb-0">Update Progress</h2>
            </div>
            <div class="card-body">
                <?php if (!empty($errors)): ?>
                    <div class="alert alert-danger small">
                        <ul class="mb-0 ps-3">
                            <?php foreach ($errors as $err): ?>
                                <li><?= e($err) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>

                <form method="post" action="<?= e(url('caretaker/task_view.php?id=' . $taskId)) ?>" enctype="multipart/form-data">
                    <?= csrf_field() ?>

                    <div class="mb-3">
                        <label for="status" class="form-label small fw-semibold">Task Status</label>
                        <select id="status" name="status" class="form-select">
                            <option value="assigned" <?= $task['status'] === 'assigned' ? 'selected' : '' ?>>Assigned</option>
                            <option value="in_progress" <?= $task['status'] === 'in_progress' ? 'selected' : '' ?>>In Progress</option>
                            <option value="completed" <?= $task['status'] === 'completed' ? 'selected' : '' ?>>Completed</option>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="notes" class="form-label small fw-semibold">Work Notes <span class="text-danger">*</span></label>
                        <textarea id="notes" name="notes" rows="4" class="form-control" placeholder="Describe work completed, parts used, or current status..." required></textarea>
                    </div>

                    <div class="mb-3">
                        <label for="photo" class="form-label small fw-semibold">Completion / Progress Photo (Optional)</label>
                        <input type="file" id="photo" name="photo" class="form-control" accept="image/jpeg,image/png,image/webp,image/gif">
                    </div>

                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-check2-circle me-1"></i>Save Progress
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
