<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$complaintId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

if ($complaintId <= 0) {
    set_flash('danger', 'Invalid complaint ID.');
    redirect('admin/complaints.php');
}

$stmt = $pdo->prepare(
    'SELECT c.*, un.unit_number, un.floor_number,
            t.user_id AS tenant_user_id, tu.name AS tenant_name, tu.phone AS tenant_phone, tu.email AS tenant_email,
            cu.name AS caretaker_name
     FROM complaints c
     INNER JOIN units un ON un.id = c.unit_id
     INNER JOIN tenants t ON t.id = c.tenant_id
     INNER JOIN users tu ON tu.id = t.user_id
     LEFT JOIN users cu ON cu.id = c.assigned_to
     WHERE c.id = :cid AND c.building_id = :bid
     LIMIT 1'
);
$stmt->execute([':cid' => $complaintId, ':bid' => $buildingId]);
$complaint = $stmt->fetch();

if (!$complaint) {
    set_flash('danger', 'Complaint not found.');
    redirect('admin/complaints.php');
}

// Active Caretakers for assignment dropdown
$ctStmt = $pdo->prepare(
    "SELECT id, name, specialty FROM users WHERE building_id = :bid AND role = 'caretaker' AND status = 'active' ORDER BY name ASC"
);
$ctStmt->execute([':bid' => $buildingId]);
$caretakers = $ctStmt->fetchAll();

// Handle Admin assignment, status change, response & internal note
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $assignedToRaw = trim((string)($_POST['assigned_to'] ?? ''));
    $newAssignedTo = ($assignedToRaw !== '' && ctype_digit($assignedToRaw)) ? (int)$assignedToRaw : null;
    $newStatus = strtolower(trim((string)($_POST['status'] ?? $complaint['status'])));
    $comment = trim((string)($_POST['comment'] ?? ''));
    $isInternal = isset($_POST['is_internal']) ? 1 : 0;
    $resolutionNotes = trim((string)($_POST['resolution_notes'] ?? ''));

    $allowedStatuses = ['pending', 'assigned', 'in_progress', 'resolved', 'rejected'];
    if (!in_array($newStatus, $allowedStatuses, true)) {
        set_flash('danger', 'Invalid status selected.');
        redirect('admin/complaint_view.php?id=' . $complaintId);
    }

    // If assigning a caretaker while status is still 'pending', auto-promote to 'assigned'
    if ($newAssignedTo !== null && $newStatus === 'pending') {
        $newStatus = 'assigned';
    }

    // Validate caretaker belongs to this building
    if ($newAssignedTo !== null) {
        $chkCt = $pdo->prepare("SELECT id, name FROM users WHERE id = :id AND building_id = :bid AND role = 'caretaker' LIMIT 1");
        $chkCt->execute([':id' => $newAssignedTo, ':bid' => $buildingId]);
        $ctRow = $chkCt->fetch();
        if (!$ctRow) {
            set_flash('danger', 'Selected caretaker not found.');
            redirect('admin/complaint_view.php?id=' . $complaintId);
        }
    }

    try {
        $pdo->beginTransaction();

        $assignedAt = $complaint['assigned_at'];
        if ($newAssignedTo !== null && (int)$complaint['assigned_to'] !== $newAssignedTo) {
            $assignedAt = date('Y-m-d H:i:s');
        }

        $resolvedAt = $complaint['resolved_at'];
        if (in_array($newStatus, ['resolved', 'rejected'], true) && empty($resolvedAt)) {
            $resolvedAt = date('Y-m-d H:i:s');
        } elseif (!in_array($newStatus, ['resolved', 'rejected'], true)) {
            $resolvedAt = null;
        }

        $finalResNotes = $resolutionNotes !== '' ? $resolutionNotes : $complaint['resolution_notes'];

        $upd = $pdo->prepare(
            'UPDATE complaints
             SET assigned_to = :ct, assigned_at = :aat, status = :status, resolved_at = :rat, resolution_notes = :rnotes
             WHERE id = :cid AND building_id = :bid'
        );
        $upd->execute([
            ':ct'     => $newAssignedTo,
            ':aat'    => $assignedAt,
            ':status' => $newStatus,
            ':rat'    => $resolvedAt,
            ':rnotes' => $finalResNotes,
            ':cid'    => $complaintId,
            ':bid'    => $buildingId,
        ]);

        $logText = $comment !== '' ? $comment : ('Status updated to ' . ucwords(str_replace('_', ' ', $newStatus)) . '.');
        $insLog = $pdo->prepare(
            'INSERT INTO complaint_updates (building_id, complaint_id, user_id, status, comment, is_internal)
             VALUES (:bid, :cid, :uid, :status, :comment, :internal)'
        );
        $insLog->execute([
            ':bid'      => $buildingId,
            ':cid'      => $complaintId,
            ':uid'      => $user['id'],
            ':status'   => $newStatus,
            ':comment'  => $logText,
            ':internal' => $isInternal,
        ]);

        // Notify caretaker if newly assigned
        if ($newAssignedTo !== null && (int)$complaint['assigned_to'] !== $newAssignedTo) {
            create_notification(
                $buildingId,
                $newAssignedTo,
                'complaint_update',
                'Complaint Assigned: Flat ' . $complaint['unit_number'],
                $complaint['title'],
                'caretaker/tasks.php'
            );
        }

        // Notify tenant for non-internal updates
        if ($isInternal === 0) {
            create_notification(
                $buildingId,
                (int)$complaint['tenant_user_id'],
                'complaint_update',
                'Complaint #' . $complaintId . ' Updated',
                'Status: ' . ucwords(str_replace('_', ' ', $newStatus)) . ' — ' . $logText,
                'tenant/complaint_view.php?id=' . $complaintId
            );
        }

        $pdo->commit();
        set_flash('success', 'Complaint #' . $complaintId . ' updated successfully.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Complaint update error: ' . $e->getMessage());
        set_flash('danger', 'Failed to update complaint.');
    }

    redirect('admin/complaint_view.php?id=' . $complaintId);
}

// Fetch full history (including internal notes for Admin)
$histStmt = $pdo->prepare(
    'SELECT cu.*, u.name AS author_name, u.role AS author_role
     FROM complaint_updates cu
     LEFT JOIN users u ON u.id = cu.user_id
     WHERE cu.complaint_id = :cid AND cu.building_id = :bid
     ORDER BY cu.created_at ASC'
);
$histStmt->execute([':cid' => $complaintId, ':bid' => $buildingId]);
$updates = $histStmt->fetchAll();

$pageTitle = 'Complaint #' . $complaintId;
$pageHeading = 'Complaint #' . $complaintId . ': ' . $complaint['title'];
$pageSubtitle = 'Flat ' . $complaint['unit_number'] . ' · ' . $complaint['tenant_name'];
$activePage = 'complaints';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <a href="<?= e(url('admin/complaints.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Complaints
    </a>
    <a href="<?= e(url('admin/maintenance_form.php?complaint_id=' . $complaintId)) ?>" class="btn btn-outline-primary btn-sm">
        <i class="bi bi-tools me-1"></i>Create Linked Maintenance Task
    </a>
</div>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0">Complaint Information</h2>
                <div class="d-flex gap-2">
                    <?= status_badge($complaint['priority']) ?>
                    <?= status_badge($complaint['status']) ?>
                </div>
            </div>
            <div class="card-body">
                <dl class="row small mb-3">
                    <dt class="col-4 text-muted">Resident</dt>
                    <dd class="col-8 fw-semibold"><?= e($complaint['tenant_name']) ?> (<?= e($complaint['tenant_phone']) ?>)</dd>

                    <dt class="col-4 text-muted">Flat</dt>
                    <dd class="col-8">Flat <?= e($complaint['unit_number']) ?> (Floor <?= (int)$complaint['floor_number'] ?>)</dd>

                    <dt class="col-4 text-muted">Category</dt>
                    <dd class="col-8"><?= e($complaint['category']) ?></dd>

                    <dt class="col-4 text-muted">Submitted</dt>
                    <dd class="col-8"><?= e(format_date($complaint['created_at'], 'd M Y, h:i A')) ?></dd>
                </dl>

                <div class="mb-3">
                    <div class="text-muted small mb-1">Description</div>
                    <p class="bg-light p-3 rounded-3 small mb-0" style="white-space: pre-line;"><?= e($complaint['description']) ?></p>
                </div>

                <?php if (!empty($complaint['photo_path'])): ?>
                    <div>
                        <div class="text-muted small mb-2">Uploaded Photo</div>
                        <a href="<?= e(url($complaint['photo_path'])) ?>" target="_blank" rel="noopener">
                            <img src="<?= e(url($complaint['photo_path'])) ?>" alt="Complaint photo" class="img-fluid rounded-3 border" style="max-height: 320px;">
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white border-0 pt-3 pb-2">
                <h2 class="h6 fw-bold mb-0">Complaint Timeline &amp; Notes</h2>
            </div>
            <div class="card-body">
                <?php if (empty($updates)): ?>
                    <p class="text-muted small mb-0">No activity recorded yet.</p>
                <?php else: ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($updates as $upd): ?>
                            <div class="p-3 rounded-3 border <?= (int)$upd['is_internal'] === 1 ? 'border-warning bg-warning-subtle bg-opacity-25' : 'bg-light' ?>">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="fw-semibold small">
                                        <?= e($upd['author_name'] ?: 'System') ?>
                                        <?php if ((int)$upd['is_internal'] === 1): ?>
                                            <span class="badge text-bg-warning ms-1">Internal Note</span>
                                        <?php endif; ?>
                                    </span>
                                    <?php if (!empty($upd['status'])): ?>
                                        <?= status_badge($upd['status']) ?>
                                    <?php endif; ?>
                                </div>
                                <p class="small mb-1"><?= e($upd['comment']) ?></p>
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
                <h2 class="h6 fw-bold mb-0">Assign &amp; Update Status</h2>
            </div>
            <div class="card-body">
                <form method="post" action="<?= e(url('admin/complaint_view.php?id=' . $complaintId)) ?>">
                    <?= csrf_field() ?>

                    <div class="mb-3">
                        <label for="assigned_to" class="form-label small fw-semibold">Assign Caretaker</label>
                        <select id="assigned_to" name="assigned_to" class="form-select">
                            <option value="">— Unassigned —</option>
                            <?php foreach ($caretakers as $ct): ?>
                                <option value="<?= (int)$ct['id'] ?>" <?= (int)$complaint['assigned_to'] === (int)$ct['id'] ? 'selected' : '' ?>>
                                    <?= e($ct['name']) ?><?= $ct['specialty'] ? ' (' . e($ct['specialty']) . ')' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="status" class="form-label small fw-semibold">Complaint Status</label>
                        <select id="status" name="status" class="form-select">
                            <?php foreach (['pending', 'assigned', 'in_progress', 'resolved', 'rejected'] as $st): ?>
                                <option value="<?= e($st) ?>" <?= $complaint['status'] === $st ? 'selected' : '' ?>>
                                    <?= e(ucwords(str_replace('_', ' ', $st))) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="comment" class="form-label small fw-semibold">Response / Update Note</label>
                        <textarea id="comment" name="comment" rows="3" class="form-control" placeholder="Add an update for the resident or an internal note..."></textarea>
                    </div>

                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="is_internal" name="is_internal" value="1">
                        <label class="form-check-label small" for="is_internal">
                            Internal note only (hide from tenant)
                        </label>
                    </div>

                    <div class="mb-3">
                        <label for="resolution_notes" class="form-label small fw-semibold">Resolution / Rejection Summary</label>
                        <textarea id="resolution_notes" name="resolution_notes" rows="2" class="form-control" placeholder="Optional final summary shown when resolved or rejected"><?= e($complaint['resolution_notes']) ?></textarea>
                    </div>

                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-check-lg me-1"></i>Save Update
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
