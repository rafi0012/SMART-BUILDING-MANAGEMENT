<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();

$editId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$isEdit = $editId > 0;

function generate_caretaker_temp_password(int $length = 12): string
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
    'name'           => '',
    'email'          => '',
    'phone'          => '',
    'address'        => '',
    'specialty'      => '',
    'monthly_salary' => '18000.00',
    'joining_date'   => date('Y-m-d'),
    'status'         => 'active',
];

if ($isEdit) {
    $stmt = $pdo->prepare(
        "SELECT id, name, email, phone, address, specialty, monthly_salary, joining_date, status
         FROM users
         WHERE id = :id AND building_id = :bid AND role = 'caretaker'
         LIMIT 1"
    );
    $stmt->execute([':id' => $editId, ':bid' => $buildingId]);
    $row = $stmt->fetch();
    if (!$row) {
        set_flash('danger', 'Caretaker not found.');
        redirect('admin/caretakers.php');
    }
    $form = [
        'name'           => $row['name'],
        'email'          => $row['email'],
        'phone'          => $row['phone'],
        'address'        => (string)($row['address'] ?? ''),
        'specialty'      => (string)($row['specialty'] ?? ''),
        'monthly_salary' => (string)($row['monthly_salary'] ?? '0.00'),
        'joining_date'   => (string)($row['joining_date'] ?? date('Y-m-d')),
        'status'         => $row['status'],
    ];
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $form['name']           = trim((string)($_POST['name'] ?? ''));
    $form['email']          = strtolower(trim((string)($_POST['email'] ?? '')));
    $form['phone']          = trim((string)($_POST['phone'] ?? ''));
    $form['address']        = trim((string)($_POST['address'] ?? ''));
    $form['specialty']      = trim((string)($_POST['specialty'] ?? ''));
    $form['monthly_salary'] = trim((string)($_POST['monthly_salary'] ?? '0'));
    $form['joining_date']   = trim((string)($_POST['joining_date'] ?? ''));
    $form['status']         = strtolower(trim((string)($_POST['status'] ?? 'active')));

    $passwordMode = (string)($_POST['password_mode'] ?? 'auto');
    $customPass = (string)($_POST['password'] ?? '');

    if ($form['name'] === '' || strlen($form['name']) > 120) {
        $errors[] = 'Caretaker name is required.';
    }
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }
    if (!preg_match('/^[0-9+\-\s()]{7,20}$/', $form['phone'])) {
        $errors[] = 'Please enter a valid phone number.';
    }
    if ($form['monthly_salary'] !== '' && (!is_numeric($form['monthly_salary']) || (float)$form['monthly_salary'] < 0)) {
        $errors[] = 'Monthly salary must be a valid non-negative number.';
    }
    if (!in_array($form['status'], ['active', 'inactive'], true)) {
        $errors[] = 'Invalid employment status.';
    }

    $newPlainPassword = null;
    if (!$isEdit) {
        if ($passwordMode === 'custom') {
            if (strlen($customPass) < 8) {
                $errors[] = 'Temporary password must be at least 8 characters.';
            } else {
                $newPlainPassword = $customPass;
            }
        } else {
            $newPlainPassword = generate_caretaker_temp_password(12);
        }
    } elseif ($customPass !== '') {
        if (strlen($customPass) < 8) {
            $errors[] = 'New password must be at least 8 characters.';
        } else {
            $newPlainPassword = $customPass;
        }
    }

    if (filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $dup = $pdo->prepare('SELECT id FROM users WHERE email = :email AND id != :eid LIMIT 1');
        $dup->execute([':email' => $form['email'], ':eid' => $editId]);
        if ($dup->fetch()) {
            $errors[] = 'Email address is already registered to another user.';
        }
    }

    if (empty($errors)) {
        $salaryVal = $form['monthly_salary'] !== '' ? number_format((float)$form['monthly_salary'], 2, '.', '') : null;
        $joinVal = $form['joining_date'] !== '' ? $form['joining_date'] : date('Y-m-d');

        if ($isEdit) {
            if ($newPlainPassword !== null) {
                $upd = $pdo->prepare(
                    "UPDATE users
                     SET name = :name, email = :email, phone = :phone, address = :addr,
                         specialty = :spec, monthly_salary = :sal, joining_date = :jdate, status = :status,
                         password_hash = :hash
                     WHERE id = :id AND building_id = :bid AND role = 'caretaker'"
                );
                $upd->execute([
                    ':name'   => $form['name'],
                    ':email'  => $form['email'],
                    ':phone'  => $form['phone'],
                    ':addr'   => $form['address'] !== '' ? $form['address'] : null,
                    ':spec'   => $form['specialty'] !== '' ? $form['specialty'] : null,
                    ':sal'    => $salaryVal,
                    ':jdate'  => $joinVal,
                    ':status' => $form['status'],
                    ':hash'   => password_hash($newPlainPassword, PASSWORD_BCRYPT),
                    ':id'     => $editId,
                    ':bid'    => $buildingId,
                ]);
            } else {
                $upd = $pdo->prepare(
                    "UPDATE users
                     SET name = :name, email = :email, phone = :phone, address = :addr,
                         specialty = :spec, monthly_salary = :sal, joining_date = :jdate, status = :status
                     WHERE id = :id AND building_id = :bid AND role = 'caretaker'"
                );
                $upd->execute([
                    ':name'   => $form['name'],
                    ':email'  => $form['email'],
                    ':phone'  => $form['phone'],
                    ':addr'   => $form['address'] !== '' ? $form['address'] : null,
                    ':spec'   => $form['specialty'] !== '' ? $form['specialty'] : null,
                    ':sal'    => $salaryVal,
                    ':jdate'  => $joinVal,
                    ':status' => $form['status'],
                    ':id'     => $editId,
                    ':bid'    => $buildingId,
                ]);
            }

            if ($newPlainPassword !== null) {
                $_SESSION['_created_caretaker_creds'] = ['email' => $form['email'], 'password' => $newPlainPassword, 'action' => 'reset'];
            }
            set_flash('success', 'Caretaker ' . $form['name'] . ' updated successfully.');
            redirect('admin/caretaker_view.php?id=' . $editId);
        } else {
            $ins = $pdo->prepare(
                "INSERT INTO users (building_id, name, email, phone, address, password_hash, role, specialty, monthly_salary, joining_date, status)
                 VALUES (:bid, :name, :email, :phone, :addr, :hash, 'caretaker', :spec, :sal, :jdate, :status)"
            );
            $ins->execute([
                ':bid'    => $buildingId,
                ':name'   => $form['name'],
                ':email'  => $form['email'],
                ':phone'  => $form['phone'],
                ':addr'   => $form['address'] !== '' ? $form['address'] : null,
                ':hash'   => password_hash((string)$newPlainPassword, PASSWORD_BCRYPT),
                ':spec'   => $form['specialty'] !== '' ? $form['specialty'] : null,
                ':sal'    => $salaryVal,
                ':jdate'  => $joinVal,
                ':status' => $form['status'],
            ]);
            $newId = (int)$pdo->lastInsertId();

            $_SESSION['_created_caretaker_creds'] = ['email' => $form['email'], 'password' => $newPlainPassword, 'action' => 'created'];
            set_flash('success', 'Caretaker ' . $form['name'] . ' and login account created.');
            redirect('admin/caretaker_view.php?id=' . $newId);
        }
    }
}

$pageTitle = $isEdit ? 'Edit Caretaker' : 'Add Caretaker';
$pageHeading = $isEdit ? 'Edit Caretaker: ' . $form['name'] : 'Add New Caretaker';
$pageSubtitle = 'Manage caretaker profile and portal login credentials';
$activePage = 'caretakers';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="mb-3">
    <a href="<?= e(url('admin/caretakers.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Caretakers
    </a>
</div>

<div class="card border-0 shadow-sm" style="max-width: 820px;">
    <div class="card-header bg-white border-0 pt-3 pb-2">
        <h2 class="h6 fw-bold mb-0">Caretaker Information</h2>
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

        <form method="post" action="<?= e(url('admin/caretaker_form.php' . ($isEdit ? '?id=' . $editId : ''))) ?>" novalidate>
            <?= csrf_field() ?>

            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label for="name" class="form-label small fw-semibold">Full Name <span class="text-danger">*</span></label>
                    <input type="text" id="name" name="name" class="form-control" value="<?= e($form['name']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label for="email" class="form-label small fw-semibold">Email (Login ID) <span class="text-danger">*</span></label>
                    <input type="email" id="email" name="email" class="form-control" value="<?= e($form['email']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label for="phone" class="form-label small fw-semibold">Phone Number <span class="text-danger">*</span></label>
                    <input type="text" id="phone" name="phone" class="form-control" value="<?= e($form['phone']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label for="specialty" class="form-label small fw-semibold">Specialty / Role</label>
                    <input type="text" id="specialty" name="specialty" class="form-control" value="<?= e($form['specialty']) ?>" placeholder="e.g. Plumbing, Electrical, Lift & Generator">
                </div>
                <div class="col-12">
                    <label for="address" class="form-label small fw-semibold">Address</label>
                    <input type="text" id="address" name="address" class="form-control" value="<?= e($form['address']) ?>">
                </div>
                <div class="col-md-4">
                    <label for="joining_date" class="form-label small fw-semibold">Joining Date</label>
                    <input type="date" id="joining_date" name="joining_date" class="form-control" value="<?= e($form['joining_date']) ?>">
                </div>
                <div class="col-md-4">
                    <label for="monthly_salary" class="form-label small fw-semibold">Monthly Salary (<?= e(CURRENCY_SYMBOL) ?>)</label>
                    <input type="number" step="0.01" min="0" id="monthly_salary" name="monthly_salary" class="form-control" value="<?= e($form['monthly_salary']) ?>">
                </div>
                <div class="col-md-4">
                    <label for="status" class="form-label small fw-semibold">Employment Status</label>
                    <select id="status" name="status" class="form-select">
                        <option value="active" <?= $form['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="inactive" <?= $form['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                </div>
            </div>

            <h3 class="small fw-bold text-uppercase text-muted mb-3">Caretaker Portal Login</h3>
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
                        <input type="password" id="password" name="password" class="form-control" autocomplete="new-password">
                    </div>
                <?php else: ?>
                    <div class="col-md-6">
                        <label for="password" class="form-label small fw-semibold">Reset Password (Optional)</label>
                        <input type="password" id="password" name="password" class="form-control" placeholder="Leave blank to keep current password" autocomplete="new-password">
                    </div>
                <?php endif; ?>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn btn-primary px-4">
                    <i class="bi bi-check-lg me-1"></i><?= $isEdit ? 'Save Caretaker' : 'Create Caretaker' ?>
                </button>
                <a href="<?= e(url('admin/caretakers.php')) ?>" class="btn btn-light border px-4">Cancel</a>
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
