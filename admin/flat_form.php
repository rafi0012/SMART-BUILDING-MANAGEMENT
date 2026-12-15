<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();

$editId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$isEdit = $editId > 0;

$unit = [
    'id'           => 0,
    'unit_number'  => '',
    'floor_number' => 1,
    'size_sqft'    => 1200,
    'bedrooms'     => 2,
    'bathrooms'    => 2,
    'monthly_rent' => '',
    'status'       => 'vacant',
    'notes'        => '',
];
$hasActiveTenant = false;
$activeTenantName = '';

if ($isEdit) {
    $stmt = $pdo->prepare('SELECT * FROM units WHERE id = :id AND building_id = :bid LIMIT 1');
    $stmt->execute([':id' => $editId, ':bid' => $buildingId]);
    $found = $stmt->fetch();

    if (!$found) {
        set_flash('danger', 'Flat not found.');
        redirect('admin/flats.php');
    }
    $unit = $found;

    $tStmt = $pdo->prepare(
        "SELECT t.id, u.name
         FROM tenants t
         INNER JOIN users u ON u.id = t.user_id
         WHERE t.unit_id = :uid AND t.building_id = :bid AND t.status = 'active'
         LIMIT 1"
    );
    $tStmt->execute([':uid' => $editId, ':bid' => $buildingId]);
    $activeTenant = $tStmt->fetch();
    if ($activeTenant) {
        $hasActiveTenant = true;
        $activeTenantName = $activeTenant['name'];
    }
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $unit['unit_number']  = strtoupper(trim((string)($_POST['unit_number'] ?? '')));
    $unit['floor_number'] = (int)($_POST['floor_number'] ?? 0);
    $unit['size_sqft']    = (int)($_POST['size_sqft'] ?? 0);
    $unit['bedrooms']     = (int)($_POST['bedrooms'] ?? 0);
    $unit['bathrooms']    = (int)($_POST['bathrooms'] ?? 0);
    $monthlyRentRaw       = trim((string)($_POST['monthly_rent'] ?? ''));
    $unit['monthly_rent'] = $monthlyRentRaw;
    $requestedStatus      = strtolower(trim((string)($_POST['status'] ?? 'vacant')));
    $unit['notes']        = trim((string)($_POST['notes'] ?? ''));

    // Validation
    if ($unit['unit_number'] === '' || strlen($unit['unit_number']) > 30) {
        $errors[] = 'Flat number is required and must be 30 characters or fewer.';
    }
    if ($unit['floor_number'] < 0 || $unit['floor_number'] > 200) {
        $errors[] = 'Floor number must be between 0 and 200.';
    }
    if ($unit['size_sqft'] <= 0 || $unit['size_sqft'] > 50000) {
        $errors[] = 'Flat size (sq ft) must be a positive number.';
    }
    if ($unit['bedrooms'] < 0 || $unit['bedrooms'] > 20) {
        $errors[] = 'Bedrooms must be between 0 and 20.';
    }
    if ($unit['bathrooms'] < 0 || $unit['bathrooms'] > 20) {
        $errors[] = 'Bathrooms must be between 0 and 20.';
    }
    if ($monthlyRentRaw === '' || !is_numeric($monthlyRentRaw) || (float)$monthlyRentRaw < 0) {
        $errors[] = 'Monthly rent must be a valid non-negative amount.';
    }

    $allowedStatuses = ['vacant', 'occupied', 'maintenance', 'inactive'];
    if (!in_array($requestedStatus, $allowedStatuses, true)) {
        $errors[] = 'Invalid flat status selected.';
    }

    // Rule: Prevent duplicate flat number within the building
    if ($unit['unit_number'] !== '') {
        $dupStmt = $pdo->prepare(
            'SELECT id FROM units WHERE building_id = :bid AND unit_number = :unum AND id != :eid LIMIT 1'
        );
        $dupStmt->execute([
            ':bid'  => $buildingId,
            ':unum' => $unit['unit_number'],
            ':eid'  => $editId,
        ]);
        if ($dupStmt->fetch()) {
            $errors[] = 'Flat number "' . $unit['unit_number'] . '" already exists in this building.';
        }
    }

    // Rule: Do not manually mark occupied without active tenant, and do not mark vacant/inactive/maintenance if occupied
    if ($hasActiveTenant && $requestedStatus !== 'occupied') {
        $errors[] = 'This flat has an active tenant (' . $activeTenantName . '). Reassign or deactivate the tenant before changing flat status from Occupied.';
    }
    if (!$hasActiveTenant && $requestedStatus === 'occupied') {
        $errors[] = 'A flat cannot be marked Occupied without an active tenant assignment. Assign a tenant from Tenant Management.';
    }

    $unit['status'] = $requestedStatus;

    if (empty($errors)) {
        if ($isEdit) {
            $upd = $pdo->prepare(
                'UPDATE units
                 SET unit_number = :unum, floor_number = :floor, size_sqft = :sqft,
                     bedrooms = :beds, bathrooms = :baths, monthly_rent = :rent,
                     status = :status, notes = :notes
                 WHERE id = :id AND building_id = :bid'
            );
            $upd->execute([
                ':unum'   => $unit['unit_number'],
                ':floor'  => $unit['floor_number'],
                ':sqft'   => $unit['size_sqft'],
                ':beds'   => $unit['bedrooms'],
                ':baths'  => $unit['bathrooms'],
                ':rent'   => number_format((float)$monthlyRentRaw, 2, '.', ''),
                ':status' => $unit['status'],
                ':notes'  => $unit['notes'] !== '' ? $unit['notes'] : null,
                ':id'     => $editId,
                ':bid'    => $buildingId,
            ]);
            set_flash('success', 'Flat ' . $unit['unit_number'] . ' updated successfully.');
            redirect('admin/flat_view.php?id=' . $editId);
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO units (building_id, unit_number, floor_number, size_sqft, bedrooms, bathrooms, monthly_rent, status, notes)
                 VALUES (:bid, :unum, :floor, :sqft, :beds, :baths, :rent, :status, :notes)'
            );
            $ins->execute([
                ':bid'    => $buildingId,
                ':unum'   => $unit['unit_number'],
                ':floor'  => $unit['floor_number'],
                ':sqft'   => $unit['size_sqft'],
                ':beds'   => $unit['bedrooms'],
                ':baths'  => $unit['bathrooms'],
                ':rent'   => number_format((float)$monthlyRentRaw, 2, '.', ''),
                ':status' => $unit['status'],
                ':notes'  => $unit['notes'] !== '' ? $unit['notes'] : null,
            ]);
            $newId = (int)$pdo->lastInsertId();
            set_flash('success', 'Flat ' . $unit['unit_number'] . ' created successfully.');
            redirect('admin/flat_view.php?id=' . $newId);
        }
    }
}

$pageTitle = $isEdit ? 'Edit Flat ' . $unit['unit_number'] : 'Add New Flat';
$pageHeading = $isEdit ? 'Edit Flat ' . $unit['unit_number'] : 'Add New Flat';
$pageSubtitle = $isEdit ? 'Update flat specifications, monthly rent, or availability' : 'Register a new apartment unit in the building';
$activePage = 'flats';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="mb-3">
    <a href="<?= e(url('admin/flats.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Flats
    </a>
</div>

<div class="card border-0 shadow-sm" style="max-width: 780px;">
    <div class="card-header bg-white border-0 pt-3 pb-2">
        <h2 class="h6 fw-bold mb-0"><?= $isEdit ? 'Flat Specifications' : 'New Flat Details' ?></h2>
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

        <?php if ($hasActiveTenant): ?>
            <div class="alert alert-info small">
                <i class="bi bi-info-circle me-1"></i>
                Currently occupied by <strong><?= e($activeTenantName) ?></strong>. Status stays <strong>Occupied</strong> while this tenant is active.
            </div>
        <?php endif; ?>

        <form method="post" action="<?= e(url('admin/flat_form.php' . ($isEdit ? '?id=' . $editId : ''))) ?>" novalidate>
            <?= csrf_field() ?>

            <div class="row g-3">
                <div class="col-md-4">
                    <label for="unit_number" class="form-label small fw-semibold">Flat Number <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="unit_number" name="unit_number" value="<?= e($unit['unit_number']) ?>" placeholder="e.g. 4B" required>
                </div>

                <div class="col-md-4">
                    <label for="floor_number" class="form-label small fw-semibold">Floor Number <span class="text-danger">*</span></label>
                    <input type="number" class="form-control" id="floor_number" name="floor_number" min="0" max="200" value="<?= (int)$unit['floor_number'] ?>" required>
                </div>

                <div class="col-md-4">
                    <label for="size_sqft" class="form-label small fw-semibold">Flat Size (sq ft) <span class="text-danger">*</span></label>
                    <input type="number" class="form-control" id="size_sqft" name="size_sqft" min="100" max="50000" value="<?= (int)$unit['size_sqft'] ?>" required>
                </div>

                <div class="col-md-4">
                    <label for="bedrooms" class="form-label small fw-semibold">Bedrooms</label>
                    <input type="number" class="form-control" id="bedrooms" name="bedrooms" min="0" max="20" value="<?= (int)$unit['bedrooms'] ?>" required>
                </div>

                <div class="col-md-4">
                    <label for="bathrooms" class="form-label small fw-semibold">Bathrooms</label>
                    <input type="number" class="form-control" id="bathrooms" name="bathrooms" min="0" max="20" value="<?= (int)$unit['bathrooms'] ?>" required>
                </div>

                <div class="col-md-4">
                    <label for="monthly_rent" class="form-label small fw-semibold">Monthly Rent (<?= e(CURRENCY_SYMBOL) ?>) <span class="text-danger">*</span></label>
                    <input type="number" step="0.01" min="0" class="form-control" id="monthly_rent" name="monthly_rent" value="<?= e($unit['monthly_rent']) ?>" placeholder="25000.00" required>
                </div>

                <div class="col-md-6">
                    <label for="status" class="form-label small fw-semibold">Status</label>
                    <select id="status" name="status" class="form-select">
                        <?php if ($hasActiveTenant): ?>
                            <option value="occupied" selected>Occupied (Assigned to Active Tenant)</option>
                        <?php else: ?>
                            <option value="vacant" <?= $unit['status'] === 'vacant' ? 'selected' : '' ?>>Vacant</option>
                            <option value="maintenance" <?= $unit['status'] === 'maintenance' ? 'selected' : '' ?>>Maintenance</option>
                            <?php if ($isEdit): ?>
                                <option value="inactive" <?= $unit['status'] === 'inactive' ? 'selected' : '' ?>>Inactive (Archived)</option>
                            <?php endif; ?>
                        <?php endif; ?>
                    </select>
                </div>

                <div class="col-12">
                    <label for="notes" class="form-label small fw-semibold">Description / Notes</label>
                    <textarea id="notes" name="notes" rows="3" class="form-control" placeholder="Balcony view, parking info, recent renovations..."><?= e($unit['notes']) ?></textarea>
                </div>
            </div>

            <div class="d-flex gap-2 mt-4">
                <button type="submit" class="btn btn-primary px-4">
                    <i class="bi bi-check-lg me-1"></i><?= $isEdit ? 'Save Changes' : 'Create Flat' ?>
                </button>
                <a href="<?= e(url($isEdit ? 'admin/flat_view.php?id=' . $editId : 'admin/flats.php')) ?>" class="btn btn-light border px-4">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
