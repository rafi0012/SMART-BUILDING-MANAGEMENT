<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();

$editId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$isEdit = $editId > 0;

$form = [
    'tenant_id'         => '',
    'bill_month'        => date('n'),
    'bill_year'         => date('Y'),
    'issue_date'        => date('Y-m-d'),
    'due_date'          => date('Y-m-10'),
    'base_rent'         => '0.00',
    'discount_amount'   => '0.00',
    'adjustment_amount' => '0.00',
    'late_fee'          => '0.00',
    'notes'             => '',
];
$lockedUnitLabel = '';

if ($isEdit) {
    $stmt = $pdo->prepare(
        'SELECT rb.*, u.name AS tenant_name, un.unit_number
         FROM rent_bills rb
         INNER JOIN tenants t ON t.id = rb.tenant_id
         INNER JOIN users u ON u.id = t.user_id
         INNER JOIN units un ON un.id = rb.unit_id
         WHERE rb.id = :id AND rb.building_id = :bid
         LIMIT 1'
    );
    $stmt->execute([':id' => $editId, ':bid' => $buildingId]);
    $row = $stmt->fetch();

    if (!$row) {
        set_flash('danger', 'Rent bill not found.');
        redirect('admin/rent_bills.php');
    }
    if ((float)$row['paid_amount'] > 0 || $row['status'] === 'paid') {
        set_flash('warning', 'This rent bill already has recorded payments and cannot be edited.');
        redirect('admin/rent_bill_view.php?id=' . $editId);
    }

    $lockedUnitLabel = $row['tenant_name'] . ' (Flat ' . $row['unit_number'] . ')';
    $form = [
        'tenant_id'         => (string)$row['tenant_id'],
        'bill_month'        => (string)$row['bill_month'],
        'bill_year'         => (string)$row['bill_year'],
        'issue_date'        => (string)($row['issue_date'] ?? date('Y-m-d', strtotime($row['created_at']))),
        'due_date'          => $row['due_date'],
        'base_rent'         => (string)($row['base_rent'] > 0 ? $row['base_rent'] : $row['amount']),
        'discount_amount'   => (string)$row['discount_amount'],
        'adjustment_amount' => (string)$row['adjustment_amount'],
        'late_fee'          => (string)$row['late_fee'],
        'notes'             => (string)($row['notes'] ?? ''),
    ];
}

// Active tenants with assigned flats
$tenantsStmt = $pdo->prepare(
    "SELECT t.id AS tenant_id, t.user_id, t.unit_id, u.name, un.unit_number, un.monthly_rent
     FROM tenants t
     INNER JOIN users u ON u.id = t.user_id
     INNER JOIN units un ON un.id = t.unit_id
     WHERE t.building_id = :bid AND t.status = 'active' AND t.unit_id IS NOT NULL
     ORDER BY un.unit_number ASC"
);
$tenantsStmt->execute([':bid' => $buildingId]);
$eligibleTenants = $tenantsStmt->fetchAll();

$rentMap = [];
foreach ($eligibleTenants as $et) {
    $rentMap[(string)$et['tenant_id']] = (float)$et['monthly_rent'];
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    if (!$isEdit) {
        $form['tenant_id'] = trim((string)($_POST['tenant_id'] ?? ''));
    }
    $form['bill_month']        = trim((string)($_POST['bill_month'] ?? ''));
    $form['bill_year']         = trim((string)($_POST['bill_year'] ?? ''));
    $form['issue_date']        = trim((string)($_POST['issue_date'] ?? ''));
    $form['due_date']          = trim((string)($_POST['due_date'] ?? ''));
    $form['discount_amount']   = trim((string)($_POST['discount_amount'] ?? '0'));
    $form['adjustment_amount'] = trim((string)($_POST['adjustment_amount'] ?? '0'));
    $form['late_fee']          = trim((string)($_POST['late_fee'] ?? '0'));
    $form['notes']             = trim((string)($_POST['notes'] ?? ''));

    $tid = ctype_digit($form['tenant_id']) ? (int)$form['tenant_id'] : 0;
    $bMonth = ctype_digit($form['bill_month']) ? (int)$form['bill_month'] : 0;
    $bYear = ctype_digit($form['bill_year']) ? (int)$form['bill_year'] : 0;

    if ($tid <= 0) {
        $errors[] = 'Please select an active tenant with an assigned flat.';
    }
    if ($bMonth < 1 || $bMonth > 12 || $bYear < 2000 || $bYear > 2100) {
        $errors[] = 'Please enter a valid billing month and year.';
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
    if (!is_numeric($form['discount_amount']) || (float)$form['discount_amount'] < 0) {
        $errors[] = 'Discount must be a non-negative amount.';
    }
    if (!is_numeric($form['adjustment_amount'])) {
        $errors[] = 'Adjustment must be a valid number.';
    }
    if (!is_numeric($form['late_fee']) || (float)$form['late_fee'] < 0) {
        $errors[] = 'Late fee must be a non-negative amount.';
    }

    // Retrieve authoritative flat rent from DB
    $tenantInfo = null;
    if ($tid > 0) {
        $tChk = $pdo->prepare(
            'SELECT t.id, t.user_id, t.unit_id, un.unit_number, un.monthly_rent
             FROM tenants t
             INNER JOIN units un ON un.id = t.unit_id
             WHERE t.id = :tid AND t.building_id = :bid AND t.unit_id IS NOT NULL
             LIMIT 1'
        );
        $tChk->execute([':tid' => $tid, ':bid' => $buildingId]);
        $tenantInfo = $tChk->fetch();
        if (!$tenantInfo) {
            $errors[] = 'Tenant or assigned flat not found in this building.';
        }
    }

    // Duplicate check for (tenant_id, bill_month, bill_year)
    if (empty($errors)) {
        $dupStmt = $pdo->prepare(
            'SELECT id FROM rent_bills WHERE tenant_id = :tid AND bill_month = :m AND bill_year = :y AND id != :eid LIMIT 1'
        );
        $dupStmt->execute([':tid' => $tid, ':m' => $bMonth, ':y' => $bYear, ':eid' => $editId]);
        if ($dupStmt->fetch()) {
            $errors[] = 'A rent bill for this tenant and billing period (' . format_billing_period($bMonth, $bYear) . ') already exists.';
        }
    }

    if (empty($errors) && $tenantInfo) {
        $baseRent = $isEdit ? (float)$form['base_rent'] : (float)$tenantInfo['monthly_rent'];
        $discount = (float)$form['discount_amount'];
        $adjustment = (float)$form['adjustment_amount'];
        $lateFee = (float)$form['late_fee'];
        $finalAmount = max(0.0, round($baseRent - $discount + $adjustment + $lateFee, 2));

        if ($isEdit) {
            $upd = $pdo->prepare(
                "UPDATE rent_bills
                 SET bill_month = :m, bill_year = :y, issue_date = :idate,
                     base_rent = :base, discount_amount = :disc, adjustment_amount = :adj,
                     late_fee = :late, amount = :amt, due_date = :ddate, notes = :notes, status = 'unpaid'
                 WHERE id = :id AND building_id = :bid AND paid_amount = 0"
            );
            $upd->execute([
                ':m'     => $bMonth,
                ':y'     => $bYear,
                ':idate' => $form['issue_date'],
                ':base'  => number_format($baseRent, 2, '.', ''),
                ':disc'  => number_format($discount, 2, '.', ''),
                ':adj'   => number_format($adjustment, 2, '.', ''),
                ':late'  => number_format($lateFee, 2, '.', ''),
                ':amt'   => number_format($finalAmount, 2, '.', ''),
                ':ddate' => $form['due_date'],
                ':notes' => $form['notes'] !== '' ? $form['notes'] : null,
                ':id'    => $editId,
                ':bid'   => $buildingId,
            ]);
            set_flash('success', 'Rent bill updated successfully.');
            redirect('admin/rent_bill_view.php?id=' . $editId);
        } else {
            $ins = $pdo->prepare(
                "INSERT INTO rent_bills
                    (building_id, unit_id, tenant_id, bill_month, bill_year, issue_date,
                     base_rent, discount_amount, adjustment_amount, late_fee, amount, paid_amount, due_date, status, notes, created_by)
                 VALUES
                    (:bid, :uid, :tid, :m, :y, :idate, :base, :disc, :adj, :late, :amt, 0.00, :ddate, 'unpaid', :notes, :creator)"
            );
            $ins->execute([
                ':bid'     => $buildingId,
                ':uid'     => (int)$tenantInfo['unit_id'],
                ':tid'     => $tid,
                ':m'       => $bMonth,
                ':y'       => $bYear,
                ':idate'   => $form['issue_date'],
                ':base'    => number_format($baseRent, 2, '.', ''),
                ':disc'    => number_format($discount, 2, '.', ''),
                ':adj'     => number_format($adjustment, 2, '.', ''),
                ':late'    => number_format($lateFee, 2, '.', ''),
                ':amt'     => number_format($finalAmount, 2, '.', ''),
                ':ddate'   => $form['due_date'],
                ':notes'   => $form['notes'] !== '' ? $form['notes'] : null,
                ':creator' => $user['id'],
            ]);
            $newId = (int)$pdo->lastInsertId();

            create_notification(
                $buildingId,
                (int)$tenantInfo['user_id'],
                'new_bill',
                'New Rent Bill: ' . format_billing_period($bMonth, $bYear),
                'Rent bill for Flat ' . $tenantInfo['unit_number'] . ' (' . format_money($finalAmount) . ') is due on ' . format_date($form['due_date']) . '.',
                'tenant/bill_view.php?type=rent&id=' . $newId
            );

            set_flash('success', 'Rent bill generated successfully.');
            redirect('admin/rent_bill_view.php?id=' . $newId);
        }
    }
}

$pageTitle = $isEdit ? 'Edit Rent Bill #' . $editId : 'Generate Rent Bill';
$pageHeading = $isEdit ? 'Edit Rent Bill #' . $editId : 'Generate Monthly Rent Bill';
$pageSubtitle = 'Flat monthly rent is retrieved automatically from the assigned unit';
$activePage = 'rent_bills';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="mb-3">
    <a href="<?= e(url('admin/rent_bills.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Rent Bills
    </a>
</div>

<div class="card border-0 shadow-sm" style="max-width: 820px;">
    <div class="card-header bg-white border-0 pt-3 pb-2">
        <h2 class="h6 fw-bold mb-0">Rent Invoice Calculation</h2>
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

        <form method="post" action="<?= e(url('admin/rent_bill_form.php' . ($isEdit ? '?id=' . $editId : ''))) ?>" novalidate>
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
                                    <?= e($et['name']) ?> &mdash; Flat <?= e($et['unit_number']) ?> (<?= e(format_money($et['monthly_rent'])) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                </div>

                <div class="col-md-3">
                    <label for="bill_month" class="form-label small fw-semibold">Billing Month</label>
                    <select id="bill_month" name="bill_month" class="form-select" required>
                        <?php for ($m = 1; $m <= 12; $m++): ?>
                            <option value="<?= $m ?>" <?= (int)$form['bill_month'] === $m ? 'selected' : '' ?>><?= e(date('F', mktime(0, 0, 0, $m, 1))) ?></option>
                        <?php endfor; ?>
                    </select>
                </div>

                <div class="col-md-3">
                    <label for="bill_year" class="form-label small fw-semibold">Billing Year</label>
                    <input type="number" id="bill_year" name="bill_year" class="form-control" value="<?= e($form['bill_year']) ?>" min="2000" max="2100" required>
                </div>

                <div class="col-md-6">
                    <label for="issue_date" class="form-label small fw-semibold">Issue Date <span class="text-danger">*</span></label>
                    <input type="date" id="issue_date" name="issue_date" class="form-control" value="<?= e($form['issue_date']) ?>" required>
                </div>

                <div class="col-md-6">
                    <label for="due_date" class="form-label small fw-semibold">Due Date <span class="text-danger">*</span></label>
                    <input type="date" id="due_date" name="due_date" class="form-control" value="<?= e($form['due_date']) ?>" required>
                </div>

                <div class="col-md-3">
                    <label for="base_rent_preview" class="form-label small fw-semibold">Flat Base Rent</label>
                    <input type="text" id="base_rent_preview" class="form-control bg-light fw-semibold" value="<?= e(number_format((float)$form['base_rent'], 2, '.', '')) ?>" readonly>
                </div>

                <div class="col-md-3">
                    <label for="discount_amount" class="form-label small fw-semibold">Discount (-)</label>
                    <input type="number" step="0.01" min="0" id="discount_amount" name="discount_amount" class="form-control calc-input" value="<?= e($form['discount_amount']) ?>">
                </div>

                <div class="col-md-3">
                    <label for="adjustment_amount" class="form-label small fw-semibold">Adjustment (+/-)</label>
                    <input type="number" step="0.01" id="adjustment_amount" name="adjustment_amount" class="form-control calc-input" value="<?= e($form['adjustment_amount']) ?>">
                </div>

                <div class="col-md-3">
                    <label for="late_fee" class="form-label small fw-semibold">Late Fee (+)</label>
                    <input type="number" step="0.01" min="0" id="late_fee" name="late_fee" class="form-control calc-input" value="<?= e($form['late_fee']) ?>">
                </div>

                <div class="col-12">
                    <div class="p-3 rounded-3 bg-light border d-flex justify-content-between align-items-center">
                        <span class="fw-semibold small text-uppercase text-muted">Calculated Final Bill Amount</span>
                        <span class="fs-4 fw-bold text-primary" id="finalAmountPreview"><?= e(format_money(max(0, (float)$form['base_rent'] - (float)$form['discount_amount'] + (float)$form['adjustment_amount'] + (float)$form['late_fee']))) ?></span>
                    </div>
                </div>

                <div class="col-12">
                    <label for="notes" class="form-label small fw-semibold">Notes (Optional)</label>
                    <textarea id="notes" name="notes" rows="2" class="form-control" placeholder="Adjustment reason or billing note..."><?= e($form['notes']) ?></textarea>
                </div>
            </div>

            <div class="d-flex gap-2 mt-4">
                <button type="submit" class="btn btn-primary px-4">
                    <i class="bi bi-check-lg me-1"></i><?= $isEdit ? 'Save Changes' : 'Generate Rent Bill' ?>
                </button>
                <a href="<?= e(url('admin/rent_bills.php')) ?>" class="btn btn-light border px-4">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php
$rentMapJson = json_encode($rentMap, JSON_THROW_ON_ERROR);
$pageScripts = <<<HTML
<script>
document.addEventListener('DOMContentLoaded', function () {
    const rentMap = {$rentMapJson};
    const tenantSelect = document.getElementById('tenant_id');
    const baseInput = document.getElementById('base_rent_preview');
    const discInput = document.getElementById('discount_amount');
    const adjInput = document.getElementById('adjustment_amount');
    const lateInput = document.getElementById('late_fee');
    const finalPreview = document.getElementById('finalAmountPreview');

    function recalc() {
        const base = parseFloat(baseInput.value) || 0;
        const disc = parseFloat(discInput.value) || 0;
        const adj  = parseFloat(adjInput.value) || 0;
        const late = parseFloat(lateInput.value) || 0;
        const total = Math.max(0, base - disc + adj + late);
        finalPreview.textContent = 'BDT ' + total.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    if (tenantSelect) {
        tenantSelect.addEventListener('change', function () {
            const r = rentMap[this.value] || 0;
            baseInput.value = r.toFixed(2);
            recalc();
        });
        if (tenantSelect.value && rentMap[tenantSelect.value] !== undefined) {
            baseInput.value = rentMap[tenantSelect.value].toFixed(2);
            recalc();
        }
    }

    document.querySelectorAll('.calc-input').forEach(el => el.addEventListener('input', recalc));
});
</script>
HTML;

require_once __DIR__ . '/../includes/footer.php';
