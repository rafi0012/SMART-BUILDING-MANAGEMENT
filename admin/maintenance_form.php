<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();

$editId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$isEdit = $editId > 0;
$linkedComplaintId = isset($_GET['complaint_id']) && ctype_digit((string)$_GET['complaint_id']) ? (int)$_GET['complaint_id'] : 0;

$categories = maintenance_categories();

$form = [
    'title'          => '',
    'description'    => '',
    'category'       => $categories[0],
    'unit_id'        => '',
    'complaint_id'   => $linkedComplaintId > 0 ? (string)$linkedComplaintId : '',
    'assigned_to'    => '',
    'priority'       => 'medium',
    'status'         => 'pending',
    'scheduled_date' => date('Y-m-d'),
    'deadline'       => date('Y-m-d', strtotime('+3 days')),
    'repair_cost'    => '0.00',
    'notes'          => '',
];
$oldAssignedTo = null;

if ($isEdit) {
    $stmt = $pdo->prepare('SELECT * FROM maintenance_tasks WHERE id = :id AND building_id = :bid LIMIT 1');
    $stmt->execute([':id' => $editId, ':bid' => $buildingId]);
    $row = $stmt->fetch();
    if (!$row) {
        set_flash('danger', 'Maintenance task not found.');
        redirect('admin/maintenance.php');
    }
    $oldAssignedTo = $row['assigned_to'] !== null ? (int)$row['assigned_to'] : null;
    $form = [
        'title'          => $row['title'],
        'description'    => (string)($row['description'] ?? ''),
        'category'       => $row['category'],
        'unit_id'        => $row['unit_id'] !== null ? (string)$row['unit_id'] : '',
        'complaint_id'   => $row['complaint_id'] !== null ? (string)$row['complaint_id'] : '',
        'assigned_to'    => $row['assigned_to'] !== null ? (string)$row['assigned_to'] : '',
        'priority'       => $row['priority'],
        'status'         => $row['status'],
        'scheduled_date' => (string)($row['scheduled_date'] ?? ''),
        'deadline'       => (string)($row['deadline'] ?? ''),
        'repair_cost'    => (string)$row['repair_cost'],
        'notes'          => (string)($row['notes'] ?? ''),
    ];
} elseif ($linkedComplaintId > 0) {
    $cStmt = $pdo->prepare('SELECT id, unit_id, title, description, priority, assigned_to FROM complaints WHERE id = :cid AND building_id = :bid LIMIT 1');
    $cStmt->execute([':cid' => $linkedComplaintId, ':bid' => $buildingId]);
    $comp = $cStmt->fetch();
    if ($comp) {
        $form['title']       = 'Repair: ' . $comp['title'];
        $form['description'] = $comp['description'];
        $form['unit_id']     = (string)$comp['unit_id'];
        $form['priority']    = $comp['priority'];
        $form['assigned_to'] = $comp['assigned_to'] !== null ? (string)$comp['assigned_to'] : '';
    }
}

$unitsStmt = $pdo->prepare("SELECT id, unit_number, floor_number FROM units WHERE building_id = :bid AND status != 'inactive' ORDER BY floor_number ASC, unit_number ASC");
$unitsStmt->execute([':bid' => $buildingId]);
$units = $unitsStmt->fetchAll();

$ctStmt = $pdo->prepare("SELECT id, name, specialty FROM users WHERE building_id = :bid AND role = 'caretaker' AND status = 'active' ORDER BY name ASC");
$ctStmt->execute([':bid' => $buildingId]);
$caretakers = $ctStmt->fetchAll();

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $form['title']          = trim((string)($_POST['title'] ?? ''));
    $form['description']    = trim((string)($_POST['description'] ?? ''));
    $form['category']       = trim((string)($_POST['category'] ?? ''));
    $form['unit_id']        = trim((string)($_POST['unit_id'] ?? ''));
    $form['complaint_id']   = trim((string)($_POST['complaint_id'] ?? ''));
    $form['assigned_to']    = trim((string)($_POST['assigned_to'] ?? ''));
    $form['priority']       = strtolower(trim((string)($_POST['priority'] ?? 'medium')));
    $form['status']         = strtolower(trim((string)($_POST['status'] ?? 'pending')));
    $form['scheduled_date'] = trim((string)($_POST['scheduled_date'] ?? ''));
    $form['deadline']       = trim((string)($_POST['deadline'] ?? ''));
    $form['repair_cost']    = trim((string)($_POST['repair_cost'] ?? '0'));
    $form['notes']          = trim((string)($_POST['notes'] ?? ''));

    if ($form['title'] === '' || strlen($form['title']) > 180) {
        $errors[] = 'Task title is required (max 180 characters).';
    }
    if (!in_array($form['category'], $categories, true)) {
        $errors[] = 'Please select a valid maintenance category.';
    }
    if (!in_array($form['priority'], ['low', 'medium', 'high', 'urgent'], true)) {
        $errors[] = 'Invalid priority.';
    }
    if (!in_array($form['status'], ['pending', 'assigned', 'in_progress', 'completed', 'cancelled'], true)) {
        $errors[] = 'Invalid task status.';
    }
    if ($form['repair_cost'] === '' || !is_numeric($form['repair_cost']) || (float)$form['repair_cost'] < 0) {
        $errors[] = 'Repair cost must be a valid non-negative number.';
    }

    $unitIdVal = ($form['unit_id'] !== '' && ctype_digit($form['unit_id'])) ? (int)$form['unit_id'] : null;
    $compIdVal = ($form['complaint_id'] !== '' && ctype_digit($form['complaint_id'])) ? (int)$form['complaint_id'] : null;
    $caretakerIdVal = ($form['assigned_to'] !== '' && ctype_digit($form['assigned_to'])) ? (int)$form['assigned_to'] : null;

    if ($caretakerIdVal !== null && $form['status'] === 'pending') {
        $form['status'] = 'assigned';
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            $completedDate = $form['status'] === 'completed' ? date('Y-m-d') : null;
            $costFormatted = number_format((float)$form['repair_cost'], 2, '.', '');

            if ($isEdit) {
                $upd = $pdo->prepare(
                    'UPDATE maintenance_tasks
                     SET unit_id = :uid, complaint_id = :cid, title = :title, description = :descr,
                         category = :cat, priority = :prio, assigned_to = :ct, status = :status,
                         scheduled_date = :sdate, deadline = :dl, completed_date = :cdate,
                         repair_cost = :cost, notes = :notes
                     WHERE id = :id AND building_id = :bid'
                );
                $upd->execute([
                    ':uid'    => $unitIdVal,
                    ':cid'    => $compIdVal,
                    ':title'  => $form['title'],
                    ':descr'  => $form['description'] !== '' ? $form['description'] : null,
                    ':cat'    => $form['category'],
                    ':prio'   => $form['priority'],
                    ':ct'     => $caretakerIdVal,
                    ':status' => $form['status'],
                    ':sdate'  => $form['scheduled_date'] !== '' ? $form['scheduled_date'] : null,
                    ':dl'     => $form['deadline'] !== '' ? $form['deadline'] : null,
                    ':cdate'  => $completedDate,
                    ':cost'   => $costFormatted,
                    ':notes'  => $form['notes'] !== '' ? $form['notes'] : null,
                    ':id'     => $editId,
                    ':bid'    => $buildingId,
                ]);
                $taskId = $editId;
                $logMsg = 'Task details updated by Admin.';
            } else {
                $ins = $pdo->prepare(
                    'INSERT INTO maintenance_tasks
                        (building_id, unit_id, complaint_id, title, description, category, priority,
                         assigned_to, status, scheduled_date, deadline, completed_date, repair_cost, notes, created_by)
                     VALUES
                        (:bid, :uid, :cid, :title, :descr, :cat, :prio, :ct, :status, :sdate, :dl, :cdate, :cost, :notes, :creator)'
                );
                $ins->execute([
                    ':bid'     => $buildingId,
                    ':uid'     => $unitIdVal,
                    ':cid'     => $compIdVal,
                    ':title'   => $form['title'],
                    ':descr'   => $form['description'] !== '' ? $form['description'] : null,
                    ':cat'     => $form['category'],
                    ':prio'    => $form['priority'],
                    ':ct'      => $caretakerIdVal,
                    ':status'  => $form['status'],
                    ':sdate'   => $form['scheduled_date'] !== '' ? $form['scheduled_date'] : null,
                    ':dl'      => $form['deadline'] !== '' ? $form['deadline'] : null,
                    ':cdate'   => $completedDate,
                    ':cost'    => $costFormatted,
                    ':notes'   => $form['notes'] !== '' ? $form['notes'] : null,
                    ':creator' => $user['id'],
                ]);
                $taskId = (int)$pdo->lastInsertId();
                $logMsg = 'Maintenance task created.';
            }

            $logStmt = $pdo->prepare(
                'INSERT INTO maintenance_updates (building_id, task_id, user_id, status, notes)
                 VALUES (:bid, :tid, :uid, :status, :notes)'
            );
            $logStmt->execute([
                ':bid'    => $buildingId,
                ':tid'    => $taskId,
                ':uid'    => $user['id'],
                ':status' => $form['status'],
                ':notes'  => $logMsg,
            ]);

            if ($caretakerIdVal !== null && $caretakerIdVal !== $oldAssignedTo) {
                create_notification(
                    $buildingId,
                    $caretakerIdVal,
                    'maintenance_task',
                    'New Maintenance Task Assigned',
                    $form['title'] . ($form['deadline'] !== '' ? ' (Deadline: ' . $form['deadline'] . ')' : ''),
                    'caretaker/task_view.php?id=' . $taskId
                );
            }

            $pdo->commit();
            set_flash('success', 'Maintenance task #' . $taskId . ' saved successfully.');
            redirect('admin/maintenance_view.php?id=' . $taskId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Maintenance save error: ' . $e->getMessage());
            $errors[] = 'Failed to save maintenance task.';
        }
    }
}

$pageTitle = $isEdit ? 'Edit Maintenance Task' : 'Create Maintenance Task';
$pageHeading = $isEdit ? 'Edit Maintenance Task #' . $editId : 'Create Maintenance Task';
$pageSubtitle = 'Assign work, set deadlines, and record estimated or actual repair costs';
$activePage = 'maintenance';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="mb-3">
    <a href="<?= e(url('admin/maintenance.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Maintenance
    </a>
</div>

<div class="card border-0 shadow-sm" style="max-width: 860px;">
    <div class="card-header bg-white border-0 pt-3 pb-2">
        <h2 class="h6 fw-bold mb-0">Task Details</h2>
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

        <form method="post" action="<?= e(url('admin/maintenance_form.php' . ($isEdit ? '?id=' . $editId : ''))) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="complaint_id" value="<?= e($form['complaint_id']) ?>">

            <div class="row g-3">
                <div class="col-md-8">
                    <label for="title" class="form-label small fw-semibold">Task Title <span class="text-danger">*</span></label>
                    <input type="text" id="title" name="title" class="form-control" value="<?= e($form['title']) ?>" required>
                </div>
                <div class="col-md-4">
                    <label for="category" class="form-label small fw-semibold">Category <span class="text-danger">*</span></label>
                    <select id="category" name="category" class="form-select" required>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= e($cat) ?>" <?= $form['category'] === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12">
                    <label for="description" class="form-label small fw-semibold">Description &amp; Scope of Work</label>
                    <textarea id="description" name="description" rows="3" class="form-control"><?= e($form['description']) ?></textarea>
                </div>

                <div class="col-md-4">
                    <label for="unit_id" class="form-label small fw-semibold">Location (Flat / Common)</label>
                    <select id="unit_id" name="unit_id" class="form-select">
                        <option value="">Building Common Area</option>
                        <?php foreach ($units as $un): ?>
                            <option value="<?= (int)$un['id'] ?>" <?= (string)$un['id'] === $form['unit_id'] ? 'selected' : '' ?>>
                                Flat <?= e($un['unit_number']) ?> (Floor <?= (int)$un['floor_number'] ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-4">
                    <label for="assigned_to" class="form-label small fw-semibold">Assign Caretaker</label>
                    <select id="assigned_to" name="assigned_to" class="form-select">
                        <option value="">— Unassigned —</option>
                        <?php foreach ($caretakers as $ct): ?>
                            <option value="<?= (int)$ct['id'] ?>" <?= (string)$ct['id'] === $form['assigned_to'] ? 'selected' : '' ?>>
                                <?= e($ct['name']) ?><?= $ct['specialty'] ? ' (' . e($ct['specialty']) . ')' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-4">
                    <label for="priority" class="form-label small fw-semibold">Priority</label>
                    <select id="priority" name="priority" class="form-select">
                        <?php foreach (['low', 'medium', 'high', 'urgent'] as $pr): ?>
                            <option value="<?= e($pr) ?>" <?= $form['priority'] === $pr ? 'selected' : '' ?>><?= e(ucfirst($pr)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-3">
                    <label for="status" class="form-label small fw-semibold">Status</label>
                    <select id="status" name="status" class="form-select">
                        <?php foreach (['pending', 'assigned', 'in_progress', 'completed', 'cancelled'] as $st): ?>
                            <option value="<?= e($st) ?>" <?= $form['status'] === $st ? 'selected' : '' ?>><?= e(ucwords(str_replace('_', ' ', $st))) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-3">
                    <label for="scheduled_date" class="form-label small fw-semibold">Scheduled Date</label>
                    <input type="date" id="scheduled_date" name="scheduled_date" class="form-control" value="<?= e($form['scheduled_date']) ?>">
                </div>

                <div class="col-md-3">
                    <label for="deadline" class="form-label small fw-semibold">Deadline</label>
                    <input type="date" id="deadline" name="deadline" class="form-control" value="<?= e($form['deadline']) ?>">
                </div>

                <div class="col-md-3">
                    <label for="repair_cost" class="form-label small fw-semibold">Repair Cost (<?= e(CURRENCY_SYMBOL) ?>)</label>
                    <input type="number" step="0.01" min="0" id="repair_cost" name="repair_cost" class="form-control" value="<?= e($form['repair_cost']) ?>">
                </div>

                <div class="col-12">
                    <label for="notes" class="form-label small fw-semibold">Internal / Cost Notes</label>
                    <textarea id="notes" name="notes" rows="2" class="form-control"><?= e($form['notes']) ?></textarea>
                </div>
            </div>

            <div class="d-flex gap-2 mt-4">
                <button type="submit" class="btn btn-primary px-4">
                    <i class="bi bi-check-lg me-1"></i><?= $isEdit ? 'Save Task' : 'Create Task' ?>
                </button>
                <a href="<?= e(url('admin/maintenance.php')) ?>" class="btn btn-light border px-4">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
