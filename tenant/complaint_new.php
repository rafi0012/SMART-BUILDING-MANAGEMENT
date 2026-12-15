<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('tenant');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$tenantId = (int)($user['tenant_id'] ?? 0);

// Fetch tenant's current flat assignment directly from DB
$tStmt = $pdo->prepare(
    'SELECT t.id, t.unit_id, un.unit_number
     FROM tenants t
     LEFT JOIN units un ON un.id = t.unit_id
     WHERE t.id = :tid AND t.user_id = :uid AND t.building_id = :bid
     LIMIT 1'
);
$tStmt->execute([':tid' => $tenantId, ':uid' => $user['id'], ':bid' => $buildingId]);
$tenantRow = $tStmt->fetch();

if (!$tenantRow) {
    http_response_code(403);
    exit('Tenant profile not found.');
}

$categories = complaint_categories();
$priorities = ['low', 'medium', 'high', 'urgent'];

$form = [
    'title'       => '',
    'category'    => $categories[0],
    'priority'    => 'medium',
    'description' => '',
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    if (empty($tenantRow['unit_id'])) {
        $errors[] = 'You cannot submit a flat complaint until a flat is assigned to your account.';
    }

    $form['title']       = trim((string)($_POST['title'] ?? ''));
    $form['category']    = trim((string)($_POST['category'] ?? ''));
    $form['priority']    = strtolower(trim((string)($_POST['priority'] ?? 'medium')));
    $form['description'] = trim((string)($_POST['description'] ?? ''));

    if ($form['title'] === '' || strlen($form['title']) > 180) {
        $errors[] = 'Complaint title is required (max 180 characters).';
    }
    if (!in_array($form['category'], $categories, true)) {
        $errors[] = 'Please select a valid complaint category.';
    }
    if (!in_array($form['priority'], $priorities, true)) {
        $errors[] = 'Please select a valid priority.';
    }
    if ($form['description'] === '') {
        $errors[] = 'Please provide a detailed description of the issue.';
    }

    $photoPath = null;
    if (empty($errors) && isset($_FILES['photo']) && $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
        $upload = handle_image_upload($_FILES['photo'], 'complaints');
        if (!$upload['ok']) {
            $errors[] = $upload['error'];
        } else {
            $photoPath = $upload['path'];
        }
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            $ins = $pdo->prepare(
                "INSERT INTO complaints (building_id, tenant_id, unit_id, title, category, description, photo_path, priority, status)
                 VALUES (:bid, :tid, :uid, :title, :cat, :descr, :photo, :prio, 'pending')"
            );
            $ins->execute([
                ':bid'   => $buildingId,
                ':tid'   => $tenantId,
                ':uid'   => (int)$tenantRow['unit_id'],
                ':title' => $form['title'],
                ':cat'   => $form['category'],
                ':descr' => $form['description'],
                ':photo' => $photoPath,
                ':prio'  => $form['priority'],
            ]);
            $complaintId = (int)$pdo->lastInsertId();

            $updLog = $pdo->prepare(
                "INSERT INTO complaint_updates (building_id, complaint_id, user_id, status, comment, is_internal)
                 VALUES (:bid, :cid, :uid, 'pending', :comment, 0)"
            );
            $updLog->execute([
                ':bid'     => $buildingId,
                ':cid'     => $complaintId,
                ':uid'     => $user['id'],
                ':comment' => 'Complaint submitted by resident.',
            ]);

            // Notify building admins
            $adminStmt = $pdo->prepare("SELECT id FROM users WHERE building_id = :bid AND role = 'admin' AND status = 'active'");
            $adminStmt->execute([':bid' => $buildingId]);
            foreach ($adminStmt->fetchAll(PDO::FETCH_COLUMN) as $adminId) {
                create_notification(
                    $buildingId,
                    (int)$adminId,
                    'complaint_update',
                    'New Complaint: Flat ' . $tenantRow['unit_number'],
                    $user['name'] . ' reported: ' . $form['title'],
                    'admin/complaint_view.php?id=' . $complaintId
                );
            }

            $pdo->commit();
            set_flash('success', 'Your complaint has been submitted and assigned ticket #' . $complaintId . '.');
            redirect('tenant/complaint_view.php?id=' . $complaintId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Submit complaint error: ' . $e->getMessage());
            $errors[] = 'Unable to submit complaint right now. Please try again.';
        }
    }
}

$pageTitle = 'Submit Complaint';
$pageHeading = 'Submit a Complaint';
$pageSubtitle = $tenantRow['unit_number'] ? 'Flat ' . $tenantRow['unit_number'] : 'Resident Portal';
$activePage = 'complaint_new';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="mb-3">
    <a href="<?= e(url('tenant/complaints.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>My Complaint History
    </a>
</div>

<div class="card border-0 shadow-sm" style="max-width: 760px;">
    <div class="card-header bg-white border-0 pt-3 pb-2">
        <h2 class="h6 fw-bold mb-0">Report an Issue</h2>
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

        <form method="post" action="<?= e(url('tenant/complaint_new.php')) ?>" enctype="multipart/form-data" novalidate>
            <?= csrf_field() ?>

            <div class="row g-3">
                <div class="col-md-6">
                    <label for="category" class="form-label small fw-semibold">Category <span class="text-danger">*</span></label>
                    <select id="category" name="category" class="form-select" required>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= e($cat) ?>" <?= $form['category'] === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-6">
                    <label for="priority" class="form-label small fw-semibold">Priority <span class="text-danger">*</span></label>
                    <select id="priority" name="priority" class="form-select" required>
                        <?php foreach ($priorities as $prio): ?>
                            <option value="<?= e($prio) ?>" <?= $form['priority'] === $prio ? 'selected' : '' ?>><?= e(ucfirst($prio)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-12">
                    <label for="title" class="form-label small fw-semibold">Complaint Title <span class="text-danger">*</span></label>
                    <input type="text" id="title" name="title" class="form-control" value="<?= e($form['title']) ?>" placeholder="Brief summary of the issue" required>
                </div>

                <div class="col-12">
                    <label for="description" class="form-label small fw-semibold">Detailed Description <span class="text-danger">*</span></label>
                    <textarea id="description" name="description" rows="4" class="form-control" placeholder="Describe the location, symptoms, and when it started..." required><?= e($form['description']) ?></textarea>
                </div>

                <div class="col-12">
                    <label for="photo" class="form-label small fw-semibold">Optional Photo (JPG, PNG, WEBP, GIF &middot; max 5 MB)</label>
                    <input type="file" id="photo" name="photo" class="form-control" accept="image/jpeg,image/png,image/webp,image/gif">
                </div>
            </div>

            <div class="d-flex gap-2 mt-4">
                <button type="submit" class="btn btn-primary px-4">
                    <i class="bi bi-send me-1"></i>Submit Complaint
                </button>
                <a href="<?= e(url('tenant/complaints.php')) ?>" class="btn btn-light border px-4">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
