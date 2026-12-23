<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$categories = utility_categories();

$editId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$isEdit = $editId > 0;

$form = [
    'tenant_id'         => '',
    'utility_category'  => $categories[0],
    'bill_month'        => date('n'),
    'bill_year'         => date('Y'),
    'amount'            => '',
    'issue_date'        => date('Y-m-d'),
    'due_date'          => date('Y-m-15'),
    'other_description' => '',
    'bill_reference'    => '',
];
$lockedUnitLabel = '';

if ($isEdit) {
    $stmt = $pdo->prepare(
        'SELECT ub.*, u.name AS tenant_name, un.unit_number
         FROM utility_bills ub
         INNER JOIN tenants t ON t.id = ub.tenant_id
         INNER JOIN users u ON u.id = t.user_id
         INNER JOIN units un ON un.id = ub.unit_id
         WHERE ub.id = :id AND ub.building_id = :bid
         LIMIT 1'
    );
    $stmt->execute([':id' => $editId, ':bid' => $buildingId]);
    $row = $stmt->fetch();

    if (!$row) {
        set_flash('danger', 'Utility bill not found.');
        redirect('admin/utility_bills.php');
    }
    if ((float)$row['paid_amount'] > 0 || $row['status'] === 'paid') {
        set_flash('warning', 'This utility bill already has recorded payments and cannot be edited.');
        redirect('admin/utility_bill_view.php?id=' . $editId);
    }

    $lockedUnitLabel = $row['tenant_name'] . ' (Flat ' . $row['unit_number'] . ')';
    $form = [
        'tenant_id'         => (string)$row['tenant_id'],
        'utility_category'  => $row['utility_category'],
        'bill_month'        => (string)$row['bill_month'],
        'bill_year'         => (string)$row['bill_year'],
        'amount'            => (string)$row['total_amount'],
        'issue_date'        => (string)($row['issue_date'] ?? date('Y-m-d', strtotime($row['created_at']))),
        'due_date'          => $row['due_date'],
        'other_description' => (string)($row['other_description'] ?? ''),
        'bill_reference'    => (string)($row['bill_reference'] ?? ''),
    ];
}

$tenantsStmt = $pdo->prepare(
    "SELECT t.id AS tenant_id, t.user_id, t.unit_id, u.name, un.unit_number
     FROM tenants t
     INNER JOIN users u ON u.id = t.user_id
     INNER JOIN units un ON un.id = t.unit_id
     WHERE t.building_id = :bid AND t.status = 'active' AND t.unit_id IS NOT NULL
     ORDER BY un.unit_number ASC"
);
$tenantsStmt->execute([':bid' => $buildingId]);
$eligibleTenants = $tenantsStmt->fetchAll();

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    if (!$isEdit) {
        $form['tenant_id'] = trim((string)($_POST['tenant_id'] ?? ''));
    }
    $form['utility_category']  = trim((string)($_POST['utility_category'] ?? ''));
    $form['bill_month']        = trim((string)($_POST['bill_month'] ?? ''));
    $form['bill_year']         = trim((string)($_POST['bill_year'] ?? ''));
    $form['amount']            = trim((string)($_POST['amount'] ?? ''));
    $form['issue_date']        = trim((string)($_POST['issue_date'] ?? ''));
    $form['due_date']          = trim((string)($_POST['due_date'] ?? ''));
    $form['other_description'] = trim((string)($_POST['other_description'] ?? ''));
    $form['bill_reference']    = trim((string)($_POST['bill_reference'] ?? ''));

    $tid = ctype_digit($form['tenant_id']) ? (int)$form['tenant_id'] : 0;
    $bMonth = ctype_digit($form['bill_month']) ? (int)$form['bill_month'] : 0;
    $bYear = ctype_digit($form['bill_year']) ? (int)$form['bill_year'] : 0;

    if ($tid <= 0) {
        $errors[] = 'Please select an active tenant.';
    }
    if (!in_array($form['utility_category'], $categories, true)) {
        $errors[] = 'Please select a valid utility category.';
    }
    if ($bMonth < 1 || $bMonth > 12 || $bYear < 2000 || $bYear > 2100) {
        $errors[] = 'Valid billing month and year are required.';
    }
    if ($form['amount'] === '' || !is_numeric($form['amount']) || (float)$form['amount'] <= 0) {
        $errors[] = 'Bill amount must be a positive number.';
    }
    if ($form['issue_date'] === '' || strtotime($form['issue_date']) === false) {
        $errors[] = 'Valid issue date is required.';
    }
    if ($form['due_date'] === '' || strtotime($form['due_date']) === false) {
        $errors[] = 'Valid due date is required.';
    }
    if ($form['issue_date'] !== '' && $form['due_date'] !== '' && $form['due_date'] < $form['issue_date']) {
        $errors[] = 'Due date cannot be earlier than issue date.';
    }

    $tenantInfo = null;
    if ($tid > 0) {
        $tChk = $pdo->prepare(
            'SELECT t.id, t.user_id, t.unit_id, un.unit_number
             FROM tenants t
             INNER JOIN units un ON un.id = t.unit_id
             WHERE t.id = :tid AND t.building_id = :bid AND t.unit_id IS NOT NULL
             LIMIT 1'
        );
        $tChk->execute([':tid' => $tid, ':bid' => $buildingId]);
        $tenantInfo = $tChk->fetch();
        if (!$tenantInfo) {
            $errors[] = 'Tenant or assigned flat not found.';
        }
    }

    $refVal = $form['bill_reference'] !== '' ? $form['bill_reference'] : null;

    // Duplicate prevention: block duplicate (tenant, category, month, year) unless a distinct bill_reference is used
    if (empty($errors)) {
        if ($refVal === null) {
            $dup = $pdo->prepare(
                'SELECT id FROM utility_bills
                 WHERE tenant_id = :tid AND utility_category = :cat AND bill_month = :m AND bill_year = :y AND bill_reference IS NULL AND id != :eid
                 LIMIT 1'
            );
            $dup->execute([':tid' => $tid, ':cat' => $form['utility_category'], ':m' => $bMonth, ':y' => $bYear, ':eid' => $editId]);
        } else {
            $dup = $pdo->prepare(
                'SELECT id FROM utility_bills
                 WHERE tenant_id = :tid AND utility_category = :cat AND bill_month = :m AND bill_year = :y AND bill_reference = :ref AND id != :eid
                 LIMIT 1'
            );
            $dup->execute([':tid' => $tid, ':cat' => $form['utility_category'], ':m' => $bMonth, ':y' => $bYear, ':ref' => $refVal, ':eid' => $editId]);
        }
        if ($dup->fetch()) {
            $errors[] = 'A ' . $form['utility_category'] . ' for this tenant and billing period already exists' . ($refVal ? ' with that reference' : '. Provide a distinct bill reference if issuing a separate bill') . '.';
        }
    }

    if (empty($errors) && $tenantInfo) {
        $amtFmt = number_format((float)$form['amount'], 2, '.', '');
        [$gasAmt, $waterAmt, $elecAmt, $otherAmt] = match ($form['utility_category']) {
            'Gas Bill'         => [$amtFmt, '0.00', '0.00', '0.00'],
            'Water Bill'       => ['0.00', $amtFmt, '0.00', '0.00'],
            'Electricity Bill' => ['0.00', '0.00', $amtFmt, '0.00'],
            default            => ['0.00', '0.00', '0.00', $amtFmt],
        };

        if ($isEdit) {
            $upd = $pdo->prepare(
                "UPDATE utility_bills
                 SET bill_month = :m, bill_year = :y, utility_category = :cat, issue_date = :idate,
                     gas_amount = :gas, water_amount = :water, electricity_amount = :elec, other_amount = :other,
                     other_description = :descr, bill_reference = :ref, due_date = :ddate, status = 'unpaid'
                 WHERE id = :id AND building_id = :bid AND paid_amount = 0"
            );
            $upd->execute([
                ':m'     => $bMonth,
                ':y'     => $bYear,
                ':cat'   => $form['utility_category'],
                ':idate' => $form['issue_date'],
                ':gas'   => $gasAmt,
                ':water' => $waterAmt,
                ':elec'  => $elecAmt,
                ':other' => $otherAmt,
                ':descr' => $form['other_description'] !== '' ? $form['other_description'] : null,
                ':ref'   => $refVal,
                ':ddate' => $form['due_date'],
                ':id'    => $editId,
                ':bid'   => $buildingId,
            ]);
            set_flash('success', 'Utility bill updated successfully.');
            redirect('admin/utility_bill_view.php?id=' . $editId);
        } else {
            $ins = $pdo->prepare(
                "INSERT INTO utility_bills
                    (building_id, unit_id, tenant_id, bill_month, bill_year, utility_category, issue_date,
                     gas_amount, water_amount, electricity_amount, other_amount, other_description, bill_reference,
                     paid_amount, due_date, status, created_by)
                 VALUES
                    (:bid, :uid, :tid, :m, :y, :cat, :idate, :gas, :water, :elec, :other, :descr, :ref,
                     0.00, :ddate, 'unpaid', :creator)"
            );
            $ins->execute([
                ':bid'     => $buildingId,
                ':uid'     => (int)$tenantInfo['unit_id'],
                ':tid'     => $tid,
                ':m'       => $bMonth,
                ':y'       => $bYear,
                ':cat'     => $form['utility_category'],
                ':idate'   => $form['issue_date'],
                ':gas'     => $gasAmt,
                ':water'   => $waterAmt,
                ':elec'    => $elecAmt,
                ':other'   => $otherAmt,
                ':descr'   => $form['other_description'] !== '' ? $form['other_description'] : null,
                ':ref'     => $refVal,
                ':ddate'   => $form['due_date'],
                ':creator' => $user['id'],
            ]);
            $newId = (int)$pdo->lastInsertId();

            create_notification(
                $buildingId,
                (int)$tenantInfo['user_id'],
                'new_bill',
                'New ' . $form['utility_category'] . ': ' . format_billing_period($bMonth, $bYear),
                $form['utility_category'] . ' for Flat ' . $tenantInfo['unit_number'] . ' (' . format_money($amtFmt) . ') is due on ' . format_date($form['due_date']) . '.',
                'tenant/bill_view.php?type=utility&id=' . $newId
            );

            set_flash('success', 'Utility bill created successfully.');
            redirect('admin/utility_bill_view.php?id=' . $newId);
        }
    }
}

$pageTitle = $isEdit ? 'Edit Utility Bill #' . $editId : 'Create Utility Bill';
$pageHeading = $isEdit ? 'Edit Utility Bill #' . $editId : 'Create Utility Bill';
$pageSubtitle = 'Issue category-specific utility bills for residents';
$activePage = 'utility_bills';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="mb-3">
    <a href="<?= e(url('admin/utility_bills.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Utility Bills
    </a>
</div>

<div class="card border-0 shadow-sm" style="max-width: 800px;">
    <div class="card-header bg-white border-0 pt-3 pb-2">
        <h2 class="h6 fw-bold mb-0">Utility Bill Details</h2>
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

        <form method="post" action="<?= e(url('admin/utility_bill_form.php' . ($isEdit ? '?id=' . $editId : ''))) ?>" novalidate>
            <?= csrf_field() ?>

            <div class="row g-3">
                <div class="col-md-6">
                    <label for="tenant_id" class="form-label small fw-semibold">Tenant &amp; Flat <span class="text-danger">*</span></label>
                    <?php if ($isEdit): ?>
                        <input type="text" class="form-control" value="<?= e($lockedUnitLabel) ?>" readonly>
                    <?php else: ?>
                        <select id="tenant_id" name="tenant_id" class="form-select" required>
                            <option value="">Select Active Tenant...</option>
                            <?php foreach ($eligibleTenants as $et): ?>
                                <option value="<?= (int)$et['tenant_id'] ?>" <?= (string)$et['tenant_id'] === $form['tenant_id'] ? 'selected' : '' ?>>
                                    <?= e($et['name']) ?> &mdash; Flat <?= e($et['unit_number']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                </div>

                <div class="col-md-6">
                    <label for="utility_category" class="form-label small fw-semibold">Utility Category <span class="text-danger">*</span></label>
                    <select id="utility_category" name="utility_category" class="form-select" required>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= e($cat) ?>" <?= $form['utility_category'] === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-4">
                    <label for="bill_month" class="form-label small fw-semibold">Billing Month</label>
                    <select id="bill_month" name="bill_month" class="form-select" required>
                        <?php for ($m = 1; $m <= 12; $m++): ?>
                            <option value="<?= $m ?>" <?= (int)$form['bill_month'] === $m ? 'selected' : '' ?>><?= e(date('F', mktime(0, 0, 0, $m, 1))) ?></option>
                        <?php endfor; ?>
                    </select>
                </div>

                <div class="col-md-4">
                    <label for="bill_year" class="form-label small fw-semibold">Billing Year</label>
                    <input type="number" id="bill_year" name="bill_year" class="form-control" value="<?= e($form['bill_year']) ?>" min="2000" max="2100" required>
                </div>

                <div class="col-md-4">
                    <label for="amount" class="form-label small fw-semibold">Bill Amount (<?= e(CURRENCY_SYMBOL) ?>) <span class="text-danger">*</span></label>
                    <input type="number" step="0.01" min="0.01" id="amount" name="amount" class="form-control" value="<?= e($form['amount']) ?>" required>
                </div>

                <div class="col-md-4">
                    <label for="issue_date" class="form-label small fw-semibold">Issue Date <span class="text-danger">*</span></label>
                    <input type="date" id="issue_date" name="issue_date" class="form-control" value="<?= e($form['issue_date']) ?>" required>
                </div>

                <div class="col-md-4">
                    <label for="due_date" class="form-label small fw-semibold">Due Date <span class="text-danger">*</span></label>
                    <input type="date" id="due_date" name="due_date" class="form-control" value="<?= e($form['due_date']) ?>" required>
                </div>

                <div class="col-md-4">
                    <label for="bill_reference" class="form-label small fw-semibold">Bill Reference (Optional)</label>
                    <input type="text" id="bill_reference" name="bill_reference" class="form-control" value="<?= e($form['bill_reference']) ?>" placeholder="Meter / Invoice ref">
                </div>

                <div class="col-12">
                    <label for="other_description" class="form-label small fw-semibold">Description / Notes</label>
                    <textarea id="other_description" name="other_description" rows="2" class="form-control" placeholder="Meter readings, provider notes..."><?= e($form['other_description']) ?></textarea>
                </div>
            </div>

            <div class="d-flex gap-2 mt-4">
                <button type="submit" class="btn btn-primary px-4">
                    <i class="bi bi-check-lg me-1"></i><?= $isEdit ? 'Save Changes' : 'Create Utility Bill' ?>
                </button>
                <a href="<?= e(url('admin/utility_bills.php')) ?>" class="btn btn-light border px-4">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
