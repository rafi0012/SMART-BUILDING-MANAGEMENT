<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();

$editId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$isEdit = $editId > 0;
$preselectedUnitId = isset($_GET['unit_id']) && ctype_digit((string)$_GET['unit_id']) ? (int)$_GET['unit_id'] : 0;

/**
 * Generate a secure random temporary password for new tenant accounts.
 */
function generate_temp_password(int $length = 12): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$';
    $max = strlen($chars) - 1;
    $out = '';
    for ($i = 0; $i < $length; $i++) {
        $out .= $chars[random_int(0, $max)];
    }
    return $out;
}

$form = [
    'name'                    => '',
    'email'                   => '',
    'phone'                   => '',
    'nid_number'              => '',
    'present_address'         => '',
    'permanent_address'       => '',
    'emergency_contact_name'  => '',
    'emergency_contact_phone' => '',
    'unit_id'                 => $preselectedUnitId > 0 ? (string)$preselectedUnitId : '',
    'move_in_date'            => date('Y-m-d'),
    'move_out_date'           => '',
    'security_deposit'        => '0.00',
    'status'                  => 'active',
];
$existingUserId = 0;
$oldUnitId = null;

if ($isEdit) {
    $stmt = $pdo->prepare(
        'SELECT t.*, u.name, u.email, u.phone
         FROM tenants t
         INNER JOIN users u ON u.id = t.user_id
         WHERE t.id = :tid AND t.building_id = :bid
         LIMIT 1'
    );
    $stmt->execute([':tid' => $editId, ':bid' => $buildingId]);
    $row = $stmt->fetch();

    if (!$row) {
        set_flash('danger', 'Tenant record not found.');
        redirect('admin/tenants.php');
    }

    $existingUserId = (int)$row['user_id'];
    $oldUnitId = $row['unit_id'] !== null ? (int)$row['unit_id'] : null;

    $form = [
        'name'                    => $row['name'],
        'email'                   => $row['email'],
        'phone'                   => $row['phone'],
        'nid_number'              => $row['nid_number'],
        'present_address'         => (string)($row['present_address'] ?? ''),
        'permanent_address'       => $row['permanent_address'],
        'emergency_contact_name'  => (string)($row['emergency_contact_name'] ?? ''),
        'emergency_contact_phone' => (string)($row['emergency_contact_phone'] ?? ''),
        'unit_id'                 => $row['unit_id'] !== null ? (string)$row['unit_id'] : '',
        'move_in_date'            => $row['move_in_date'],
        'move_out_date'           => (string)($row['move_out_date'] ?? ''),
        'security_deposit'        => (string)$row['security_deposit'],
        'status'                  => $row['status'],
    ];
}

// Fetch selectable flats: vacant flats + currently assigned flat (if editing)
$flatsStmt = $pdo->prepare(
    "SELECT id, unit_number, floor_number, monthly_rent, status
     FROM units
     WHERE building_id = :bid AND (status = 'vacant' OR id = :current_uid)
     ORDER BY floor_number ASC, unit_number ASC"
);
$flatsStmt->execute([
    ':bid'         => $buildingId,
    ':current_uid' => $oldUnitId ?? 0,
]);
$availableFlats = $flatsStmt->fetchAll();

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $form['name']                    = trim((string)($_POST['name'] ?? ''));
    $form['email']                   = strtolower(trim((string)($_POST['email'] ?? '')));
    $form['phone']                   = trim((string)($_POST['phone'] ?? ''));
    $form['nid_number']              = trim((string)($_POST['nid_number'] ?? ''));
    $form['present_address']         = trim((string)($_POST['present_address'] ?? ''));
    $form['permanent_address']       = trim((string)($_POST['permanent_address'] ?? ''));
    $form['emergency_contact_name']  = trim((string)($_POST['emergency_contact_name'] ?? ''));
    $form['emergency_contact_phone'] = trim((string)($_POST['emergency_contact_phone'] ?? ''));
    $form['unit_id']                 = trim((string)($_POST['unit_id'] ?? ''));
    $form['move_in_date']            = trim((string)($_POST['move_in_date'] ?? ''));
    $form['move_out_date']           = trim((string)($_POST['move_out_date'] ?? ''));
    $form['security_deposit']        = trim((string)($_POST['security_deposit'] ?? '0'));
    $form['status']                  = strtolower(trim((string)($_POST['status'] ?? 'active')));

    $passwordMode  = (string)($_POST['password_mode'] ?? 'auto');
    $customPass    = (string)($_POST['password'] ?? '');

    // Server-side validation
    if ($form['name'] === '' || strlen($form['name']) > 120) {
        $errors[] = 'Full name is required (max 120 characters).';
    }
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }
    if (!preg_match('/^[0-9+\-\s()]{7,20}$/', $form['phone'])) {
        $errors[] = 'Please enter a valid phone number (7–20 digits/characters).';
    }
    if ($form['nid_number'] === '' || strlen($form['nid_number']) > 50) {
        $errors[] = 'NID number is required.';
    }
    if ($form['present_address'] === '') {
        $errors[] = 'Present address is required.';
    }
    if ($form['permanent_address'] === '') {
        $errors[] = 'Permanent address is required.';
    }
    if ($form['emergency_contact_phone'] !== '' && !preg_match('/^[0-9+\-\s()]{7,20}$/', $form['emergency_contact_phone'])) {
        $errors[] = 'Emergency contact phone number format is invalid.';
    }
    if ($form['move_in_date'] === '' || strtotime($form['move_in_date']) === false) {
        $errors[] = 'Valid move-in date is required.';
    }
    if ($form['move_out_date'] !== '' && strtotime($form['move_out_date']) === false) {
        $errors[] = 'Move-out date format is invalid.';
    }
    if ($form['security_deposit'] === '' || !is_numeric($form['security_deposit']) || (float)$form['security_deposit'] < 0) {
        $errors[] = 'Security deposit must be a valid non-negative number.';
    }
    if (!in_array($form['status'], ['active', 'inactive', 'former'], true)) {
        $errors[] = 'Invalid tenant status selected.';
    }

    // Password validation
    $newPlainPassword = null;
    if (!$isEdit) {
        if ($passwordMode === 'custom') {
            if (strlen($customPass) < 8) {
                $errors[] = 'Temporary password must be at least 8 characters long.';
            } else {
                $newPlainPassword = $customPass;
            }
        } else {
            $newPlainPassword = generate_temp_password(12);
        }
    } elseif ($customPass !== '') {
        if (strlen($customPass) < 8) {
            $errors[] = 'New password must be at least 8 characters long.';
        } else {
            $newPlainPassword = $customPass;
        }
    }

    // Duplicate email check
    if (filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $emailDup = $pdo->prepare('SELECT id FROM users WHERE email = :email AND id != :uid LIMIT 1');
        $emailDup->execute([':email' => $form['email'], ':uid' => $existingUserId]);
        if ($emailDup->fetch()) {
            $errors[] = 'Email address "' . $form['email'] . '" is already registered to another user.';
        }
    }

    // Duplicate NID check within building
    if ($form['nid_number'] !== '') {
        $nidDup = $pdo->prepare(
            'SELECT id FROM tenants WHERE building_id = :bid AND nid_number = :nid AND id != :tid LIMIT 1'
        );
        $nidDup->execute([':bid' => $buildingId, ':nid' => $form['nid_number'], ':tid' => $editId]);
        if ($nidDup->fetch()) {
            $errors[] = 'NID number "' . $form['nid_number'] . '" is already registered to another tenant.';
        }
    }

    $selectedUnitId = ($form['unit_id'] !== '' && ctype_digit($form['unit_id'])) ? (int)$form['unit_id'] : null;

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            // Verify selected flat belongs to building and is not occupied by another active tenant
            if ($selectedUnitId !== null) {
                $uCheck = $pdo->prepare('SELECT id, unit_number, status FROM units WHERE id = :id AND building_id = :bid LIMIT 1 FOR UPDATE');
                $uCheck->execute([':id' => $selectedUnitId, ':bid' => $buildingId]);
                $targetUnit = $uCheck->fetch();

                if (!$targetUnit) {
                    throw new RuntimeException('Selected flat does not exist in this building.');
                }

                if ($form['status'] === 'active') {
                    $occCheck = $pdo->prepare(
                        "SELECT id FROM tenants
                         WHERE unit_id = :unit_id AND building_id = :bid AND status = 'active' AND id != :tid
                         LIMIT 1 FOR UPDATE"
                    );
                    $occCheck->execute([':unit_id' => $selectedUnitId, ':bid' => $buildingId, ':tid' => $editId]);
                    if ($occCheck->fetch()) {
                        throw new RuntimeException('Flat ' . $targetUnit['unit_number'] . ' already has an active tenant. Two active tenants cannot occupy the same flat.');
                    }
                    if ($targetUnit['status'] === 'inactive' || $targetUnit['status'] === 'maintenance') {
                        throw new RuntimeException('Flat ' . $targetUnit['unit_number'] . ' is currently ' . $targetUnit['status'] . ' and cannot be assigned.');
                    }
                }
            }

            $userAccountStatus = $form['status'] === 'active' ? 'active' : 'inactive';
            $moveOutVal = $form['move_out_date'] !== '' ? $form['move_out_date'] : ($form['status'] === 'former' ? date('Y-m-d') : null);
            $depositVal = number_format((float)$form['security_deposit'], 2, '.', '');

            if ($isEdit) {
                // Update users row
                if ($newPlainPassword !== null) {
                    $uUpd = $pdo->prepare(
                        'UPDATE users SET name = :name, email = :email, phone = :phone, status = :status, password_hash = :hash WHERE id = :uid'
                    );
                    $uUpd->execute([
                        ':name'   => $form['name'],
                        ':email'  => $form['email'],
                        ':phone'  => $form['phone'],
                        ':status' => $userAccountStatus,
                        ':hash'   => password_hash($newPlainPassword, PASSWORD_BCRYPT),
                        ':uid'    => $existingUserId,
                    ]);
                } else {
                    $uUpd = $pdo->prepare(
                        'UPDATE users SET name = :name, email = :email, phone = :phone, status = :status WHERE id = :uid'
                    );
                    $uUpd->execute([
                        ':name'   => $form['name'],
                        ':email'  => $form['email'],
                        ':phone'  => $form['phone'],
                        ':status' => $userAccountStatus,
                        ':uid'    => $existingUserId,
                    ]);
                }

                // Update tenants row
                $tUpd = $pdo->prepare(
                    'UPDATE tenants
                     SET unit_id = :unit_id, nid_number = :nid, present_address = :present, permanent_address = :perm,
                         emergency_contact_name = :ec_name, emergency_contact_phone = :ec_phone,
                         move_in_date = :move_in, move_out_date = :move_out, security_deposit = :deposit, status = :status
                     WHERE id = :tid AND building_id = :bid'
                );
                $tUpd->execute([
                    ':unit_id'  => $selectedUnitId,
                    ':nid'      => $form['nid_number'],
                    ':present'  => $form['present_address'],
                    ':perm'     => $form['permanent_address'],
                    ':ec_name'  => $form['emergency_contact_name'] !== '' ? $form['emergency_contact_name'] : null,
                    ':ec_phone' => $form['emergency_contact_phone'] !== '' ? $form['emergency_contact_phone'] : null,
                    ':move_in'  => $form['move_in_date'],
                    ':move_out' => $moveOutVal,
                    ':deposit'  => $depositVal,
                    ':status'   => $form['status'],
                    ':tid'      => $editId,
                    ':bid'      => $buildingId,
                ]);

                // Sync previous flat to vacant if vacated/deactivated
                if ($oldUnitId !== null && ($oldUnitId !== $selectedUnitId || $form['status'] !== 'active')) {
                    $remStmt = $pdo->prepare(
                        "SELECT COUNT(*) FROM tenants WHERE unit_id = :uid AND building_id = :bid AND status = 'active'"
                    );
                    $remStmt->execute([':uid' => $oldUnitId, ':bid' => $buildingId]);
                    if ((int)$remStmt->fetchColumn() === 0) {
                        $pdo->prepare("UPDATE units SET status = 'vacant' WHERE id = :uid AND building_id = :bid AND status = 'occupied'")
                            ->execute([':uid' => $oldUnitId, ':bid' => $buildingId]);
                    }
                }

                // Sync newly assigned flat to occupied if tenant is active
                if ($selectedUnitId !== null && $form['status'] === 'active') {
                    $pdo->prepare("UPDATE units SET status = 'occupied' WHERE id = :uid AND building_id = :bid")
                        ->execute([':uid' => $selectedUnitId, ':bid' => $buildingId]);
                }

                $pdo->commit();

                if ($newPlainPassword !== null) {
                    $_SESSION['_created_tenant_creds'] = [
                        'email'    => $form['email'],
                        'password' => $newPlainPassword,
                        'action'   => 'reset',
                    ];
                }
                set_flash('success', 'Tenant ' . $form['name'] . ' updated successfully.');
                redirect('admin/tenant_view.php?id=' . $editId);
            } else {
                // Create user login account + tenant profile atomically
                $uIns = $pdo->prepare(
                    "INSERT INTO users (building_id, name, email, phone, password_hash, role, status)
                     VALUES (:bid, :name, :email, :phone, :hash, 'tenant', :status)"
                );
                $uIns->execute([
                    ':bid'    => $buildingId,
                    ':name'   => $form['name'],
                    ':email'  => $form['email'],
                    ':phone'  => $form['phone'],
                    ':hash'   => password_hash((string)$newPlainPassword, PASSWORD_BCRYPT),
                    ':status' => $userAccountStatus,
                ]);
                $newUserId = (int)$pdo->lastInsertId();

                $tIns = $pdo->prepare(
                    'INSERT INTO tenants
                        (building_id, user_id, unit_id, nid_number, present_address, permanent_address,
                         emergency_contact_name, emergency_contact_phone, move_in_date, move_out_date, security_deposit, status)
                     VALUES
                        (:bid, :uid, :unit_id, :nid, :present, :perm, :ec_name, :ec_phone, :move_in, :move_out, :deposit, :status)'
                );
                $tIns->execute([
                    ':bid'      => $buildingId,
                    ':uid'      => $newUserId,
                    ':unit_id'  => $selectedUnitId,
                    ':nid'      => $form['nid_number'],
                    ':present'  => $form['present_address'],
                    ':perm'     => $form['permanent_address'],
                    ':ec_name'  => $form['emergency_contact_name'] !== '' ? $form['emergency_contact_name'] : null,
                    ':ec_phone' => $form['emergency_contact_phone'] !== '' ? $form['emergency_contact_phone'] : null,
                    ':move_in'  => $form['move_in_date'],
                    ':move_out' => $moveOutVal,
                    ':deposit'  => $depositVal,
                    ':status'   => $form['status'],
                ]);
                $newTenantId = (int)$pdo->lastInsertId();

                if ($selectedUnitId !== null && $form['status'] === 'active') {
                    $pdo->prepare("UPDATE units SET status = 'occupied' WHERE id = :uid AND building_id = :bid")
                        ->execute([':uid' => $selectedUnitId, ':bid' => $buildingId]);
                }

                $pdo->commit();

                $_SESSION['_created_tenant_creds'] = [
                    'email'    => $form['email'],
                    'password' => $newPlainPassword,
                    'action'   => 'created',
                ];
                set_flash('success', 'Tenant ' . $form['name'] . ' and login account created successfully.');
                redirect('admin/tenant_view.php?id=' . $newTenantId);
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'Database error while saving tenant. Please verify inputs.';
        }
    }
}

$pageTitle = $isEdit ? 'Edit Tenant: ' . $form['name'] : 'Add New Tenant';
$pageHeading = $isEdit ? 'Edit Tenant Profile' : 'Register New Tenant';
$pageSubtitle = $isEdit ? 'Update resident info, flat assignment, or portal access' : 'Create resident profile, assign a flat, and provision login credentials';
$activePage = 'tenants';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="mb-3">
    <a href="<?= e(url('admin/tenants.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Tenants
    </a>
</div>

<div class="card border-0 shadow-sm" style="max-width: 900px;">
    <div class="card-header bg-white border-0 pt-3 pb-2">
        <h2 class="h6 fw-bold mb-0"><?= $isEdit ? 'Tenant & Account Information' : 'New Tenant Registration' ?></h2>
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

        <form method="post" action="<?= e(url('admin/tenant_form.php' . ($isEdit ? '?id=' . $editId : ''))) ?>" novalidate>
            <?= csrf_field() ?>

            <h3 class="small fw-bold text-uppercase text-muted mb-3">1. Personal &amp; Contact Details</h3>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label for="name" class="form-label small fw-semibold">Full Name <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="name" name="name" value="<?= e($form['name']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label for="email" class="form-label small fw-semibold">Email Address (Login ID) <span class="text-danger">*</span></label>
                    <input type="email" class="form-control" id="email" name="email" value="<?= e($form['email']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label for="phone" class="form-label small fw-semibold">Phone Number <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="phone" name="phone" value="<?= e($form['phone']) ?>" placeholder="+880 1711-000000" required>
                </div>
                <div class="col-md-6">
                    <label for="nid_number" class="form-label small fw-semibold">NID Number <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="nid_number" name="nid_number" value="<?= e($form['nid_number']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label for="present_address" class="form-label small fw-semibold">Present Address <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="present_address" name="present_address" value="<?= e($form['present_address']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label for="permanent_address" class="form-label small fw-semibold">Permanent Address <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="permanent_address" name="permanent_address" value="<?= e($form['permanent_address']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label for="emergency_contact_name" class="form-label small fw-semibold">Emergency Contact Name</label>
                    <input type="text" class="form-control" id="emergency_contact_name" name="emergency_contact_name" value="<?= e($form['emergency_contact_name']) ?>">
                </div>
                <div class="col-md-6">
                    <label for="emergency_contact_phone" class="form-label small fw-semibold">Emergency Contact Phone</label>
                    <input type="text" class="form-control" id="emergency_contact_phone" name="emergency_contact_phone" value="<?= e($form['emergency_contact_phone']) ?>">
                </div>
            </div>

            <h3 class="small fw-bold text-uppercase text-muted mb-3">2. Flat Assignment &amp; Lease</h3>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label for="unit_id" class="form-label small fw-semibold">Assigned Flat</label>
                    <select id="unit_id" name="unit_id" class="form-select">
                        <option value="">— Unassigned —</option>
                        <?php foreach ($availableFlats as $fl): ?>
                            <option value="<?= (int)$fl['id'] ?>" <?= (string)$fl['id'] === $form['unit_id'] ? 'selected' : '' ?>>
                                Flat <?= e($fl['unit_number']) ?> (Floor <?= (int)$fl['floor_number'] ?> &middot; <?= e(format_money($fl['monthly_rent'])) ?>/mo)
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="form-text">Only vacant flats (plus current flat on edit) are shown.</div>
                </div>
                <div class="col-md-6">
                    <label for="status" class="form-label small fw-semibold">Tenant Status</label>
                    <select id="status" name="status" class="form-select">
                        <option value="active" <?= $form['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= $form['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                        <option value="former" <?= $form['status'] === 'former' ? 'selected' : '' ?>>Former</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label for="move_in_date" class="form-label small fw-semibold">Move-in Date <span class="text-danger">*</span></label>
                    <input type="date" class="form-control" id="move_in_date" name="move_in_date" value="<?= e($form['move_in_date']) ?>" required>
                </div>
                <div class="col-md-4">
                    <label for="move_out_date" class="form-label small fw-semibold">Move-out Date</label>
                    <input type="date" class="form-control" id="move_out_date" name="move_out_date" value="<?= e($form['move_out_date']) ?>">
                </div>
                <div class="col-md-4">
                    <label for="security_deposit" class="form-label small fw-semibold">Security Deposit (<?= e(CURRENCY_SYMBOL) ?>)</label>
                    <input type="number" step="0.01" min="0" class="form-control" id="security_deposit" name="security_deposit" value="<?= e($form['security_deposit']) ?>">
                </div>
            </div>

            <h3 class="small fw-bold text-uppercase text-muted mb-3">3. Tenant Portal Login Credentials</h3>
            <div class="row g-3 mb-4">
                <?php if (!$isEdit): ?>
                    <div class="col-md-6">
                        <label for="password_mode" class="form-label small fw-semibold">Password Option</label>
                        <select id="password_mode" name="password_mode" class="form-select">
                            <option value="auto" selected>Auto-generate secure temporary password</option>
                            <option value="custom">Set custom temporary password</option>
                        </select>
                    </div>
                    <div class="col-md-6" id="customPassGroup" style="display: none;">
                        <label for="password" class="form-label small fw-semibold">Temporary Password (min 8 chars)</label>
                        <input type="password" class="form-control" id="password" name="password" autocomplete="new-password">
                    </div>
                <?php else: ?>
                    <div class="col-md-6">
                        <label for="password" class="form-label small fw-semibold">Reset Password (Optional)</label>
                        <input type="password" class="form-control" id="password" name="password" placeholder="Leave blank to keep current password" autocomplete="new-password">
                    </div>
                <?php endif; ?>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary px-4">
                    <i class="bi bi-check-lg me-1"></i><?= $isEdit ? 'Save Changes' : 'Create Tenant & Account' ?>
                </button>
                <a href="<?= e(url($isEdit ? 'admin/tenant_view.php?id=' . $editId : 'admin/tenants.php')) ?>" class="btn btn-light border px-4">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php
if (!$isEdit) {
    $pageScripts = <<<'HTML'
<script>
document.addEventListener('DOMContentLoaded', function () {
    const modeSelect = document.getElementById('password_mode');
    const customGroup = document.getElementById('customPassGroup');
    if (modeSelect && customGroup) {
        modeSelect.addEventListener('change', function () {
            customGroup.style.display = this.value === 'custom' ? 'block' : 'none';
        });
    }
});
</script>
HTML;
}
require_once __DIR__ . '/../includes/footer.php';
