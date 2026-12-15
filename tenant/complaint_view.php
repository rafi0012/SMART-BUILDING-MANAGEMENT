<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('tenant');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$tenantId = (int)($user['tenant_id'] ?? 0);
$complaintId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

if ($complaintId <= 0) {
    set_flash('danger', 'Invalid complaint ID.');
    redirect('tenant/complaints.php');
}

// Strict ownership check: tenant can only view their own complaints
$stmt = $pdo->prepare(
    'SELECT c.*, un.unit_number, cu.name AS caretaker_name, cu.phone AS caretaker_phone
     FROM complaints c
     INNER JOIN units un ON un.id = c.unit_id
     LEFT JOIN users cu ON cu.id = c.assigned_to
     WHERE c.id = :cid AND c.tenant_id = :tid AND c.building_id = :bid
     LIMIT 1'
);
$stmt->execute([':cid' => $complaintId, ':tid' => $tenantId, ':bid' => $buildingId]);
$complaint = $stmt->fetch();

if (!$complaint) {
    http_response_code(403);
    exit('Access denied: Complaint not found in your account.');
}

// Fetch only public updates (exclude internal admin/caretaker notes)
$updStmt = $pdo->prepare(
    'SELECT cu.status, cu.comment, cu.created_at, u.name AS author_name, u.role AS author_role
     FROM complaint_updates cu
     LEFT JOIN users u ON u.id = cu.user_id
     WHERE cu.complaint_id = :cid AND cu.building_id = :bid AND cu.is_internal = 0
     ORDER BY cu.created_at ASC'
);
$updStmt->execute([':cid' => $complaintId, ':bid' => $buildingId]);
$updates = $updStmt->fetchAll();

$pageTitle = 'Complaint #' . $complaintId;
$pageHeading = 'Complaint #' . $complaintId . ': ' . $complaint['title'];
$pageSubtitle = 'Flat ' . $complaint['unit_number'] . ' · ' . $complaint['category'];
$activePage = 'complaints';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="mb-3">
    <a href="<?= e(url('tenant/complaints.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to My Complaints
    </a>
</div>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0">Complaint Details</h2>
                <div class="d-flex gap-2">
                    <?= status_badge($complaint['priority']) ?>
                    <?= status_badge($complaint['status']) ?>
                </div>
            </div>
            <div class="card-body">
                <div class="mb-3">
                    <div class="text-muted small">Category</div>
                    <div class="fw-semibold"><?= e($complaint['category']) ?></div>
                </div>
                <div class="mb-3">
                    <div class="text-muted small">Description</div>
                    <p class="mb-0" style="white-space: pre-line;"><?= e($complaint['description']) ?></p>
                </div>
                <?php if (!empty($complaint['resolution_notes'])): ?>
                    <div class="alert alert-success small mb-3">
                        <strong>Resolution Summary:</strong><br>
                        <?= e($complaint['resolution_notes']) ?>
                    </div>
                <?php endif; ?>
                <?php if (!empty($complaint['photo_path'])): ?>
                    <div>
                        <div class="text-muted small mb-2">Attached Photo</div>
                        <a href="<?= e(url($complaint['photo_path'])) ?>" target="_blank" rel="noopener">
                            <img src="<?= e(url($complaint['photo_path'])) ?>" alt="Complaint attachment" class="img-fluid rounded-3 border" style="max-height: 320px;">
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white border-0 pt-3 pb-2">
                <h2 class="h6 fw-bold mb-0">Assignment &amp; Timeline</h2>
            </div>
            <div class="card-body small">
                <dl class="row mb-0">
                    <dt class="col-5 text-muted">Submitted On</dt>
                    <dd class="col-7"><?= e(format_date($complaint['created_at'], 'd M Y, h:i A')) ?></dd>

                    <dt class="col-5 text-muted">Assigned Caretaker</dt>
                    <dd class="col-7"><?= e($complaint['caretaker_name'] ?: 'Not assigned yet') ?></dd>

                    <?php if (!empty($complaint['caretaker_phone'])): ?>
                        <dt class="col-5 text-muted">Caretaker Phone</dt>
                        <dd class="col-7"><?= e($complaint['caretaker_phone']) ?></dd>
                    <?php endif; ?>

                    <dt class="col-5 text-muted">Resolved On</dt>
                    <dd class="col-7"><?= e(format_date($complaint['resolved_at'], 'd M Y, h:i A')) ?></dd>
                </dl>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white border-0 pt-3 pb-2">
                <h2 class="h6 fw-bold mb-0">Updates &amp; Responses</h2>
            </div>
            <div class="card-body">
                <?php if (empty($updates)): ?>
                    <p class="text-muted small mb-0">No responses posted yet. Management will update you shortly.</p>
                <?php else: ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($updates as $upd): ?>
                            <div class="p-3 rounded-3 bg-light border">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="fw-semibold small">
                                        <?= e($upd['author_name'] ?: 'Management') ?>
                                        <span class="text-muted fw-normal text-capitalize">(<?= e($upd['author_role'] ?: 'system') ?>)</span>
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
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
