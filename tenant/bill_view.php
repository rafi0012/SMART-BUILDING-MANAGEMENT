<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('tenant');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$tenantId = (int)($user['tenant_id'] ?? 0);

$type = strtolower(trim((string)($_GET['type'] ?? 'rent')));
$billId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

if (!in_array($type, ['rent', 'utility'], true) || $billId <= 0) {
    set_flash('danger', 'Invalid bill reference.');
    redirect('tenant/my_bills.php');
}

if ($type === 'rent') {
    $stmt = $pdo->prepare(
        'SELECT rb.*, un.unit_number, un.floor_number
         FROM rent_bills rb
         INNER JOIN units un ON un.id = rb.unit_id
         WHERE rb.id = :id AND rb.tenant_id = :tid AND rb.building_id = :bid
         LIMIT 1'
    );
    $stmt->execute([':id' => $billId, ':tid' => $tenantId, ':bid' => $buildingId]);
    $bill = $stmt->fetch();
} else {
    $stmt = $pdo->prepare(
        'SELECT ub.*, un.unit_number, un.floor_number
         FROM utility_bills ub
         INNER JOIN units un ON un.id = ub.unit_id
         WHERE ub.id = :id AND ub.tenant_id = :tid AND ub.building_id = :bid
         LIMIT 1'
    );
    $stmt->execute([':id' => $billId, ':tid' => $tenantId, ':bid' => $buildingId]);
    $bill = $stmt->fetch();
}

// Strict ownership enforcement: block viewing another tenant's bill
if (!$bill) {
    http_response_code(403);
    exit('Access denied: Bill not found in your account.');
}

$effStatus = effective_bill_status($bill['status'], $bill['due_date']);
$totalAmt = $type === 'rent' ? (float)$bill['amount'] : (float)$bill['total_amount'];
$balance = max(0.0, $totalAmt - (float)$bill['paid_amount']);

$pageTitle = ($type === 'rent' ? 'Rent Bill #' : 'Utility Bill #') . $billId;
$pageHeading = ($type === 'rent' ? 'Rent Bill #' : 'Utility Bill #') . $billId;
$pageSubtitle = format_billing_period((int)$bill['bill_month'], (int)$bill['bill_year']) . ' · Flat ' . $bill['unit_number'];
$activePage = 'bills';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="mb-3">
    <a href="<?= e(url('tenant/my_bills.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to My Bills
    </a>
</div>

<div class="card border-0 shadow-sm" style="max-width: 760px;">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">
            <?= $type === 'rent' ? 'Monthly Rent Invoice' : e($bill['utility_category']) ?>
        </h2>
        <?= status_badge($effStatus) ?>
    </div>
    <div class="card-body">
        <dl class="row small mb-4">
            <dt class="col-4 text-muted">Flat</dt>
            <dd class="col-8">Flat <?= e($bill['unit_number']) ?> (Floor <?= (int)$bill['floor_number'] ?>)</dd>

            <dt class="col-4 text-muted">Billing Period</dt>
            <dd class="col-8 fw-semibold"><?= e(format_billing_period((int)$bill['bill_month'], (int)$bill['bill_year'])) ?></dd>

            <dt class="col-4 text-muted">Issue Date</dt>
            <dd class="col-8"><?= e(format_date($bill['issue_date'] ?: $bill['created_at'])) ?></dd>

            <dt class="col-4 text-muted">Due Date</dt>
            <dd class="col-8 fw-semibold <?= $effStatus === 'overdue' ? 'text-danger' : '' ?>"><?= e(format_date($bill['due_date'])) ?></dd>

            <?php if ($type === 'utility' && !empty($bill['bill_reference'])): ?>
                <dt class="col-4 text-muted">Reference</dt>
                <dd class="col-8"><?= e($bill['bill_reference']) ?></dd>
            <?php endif; ?>
        </dl>

        <table class="table table-sm table-bordered small mb-3">
            <tbody>
                <?php if ($type === 'rent'): ?>
                    <tr>
                        <th>Base Monthly Rent</th>
                        <td class="text-end"><?= e(format_money($bill['base_rent'] > 0 ? $bill['base_rent'] : $bill['amount'])) ?></td>
                    </tr>
                    <tr>
                        <th>Discount</th>
                        <td class="text-end text-success">- <?= e(format_money($bill['discount_amount'])) ?></td>
                    </tr>
                    <tr>
                        <th>Adjustment</th>
                        <td class="text-end"><?= e(format_money($bill['adjustment_amount'])) ?></td>
                    </tr>
                    <tr>
                        <th>Late Fee</th>
                        <td class="text-end text-danger">+ <?= e(format_money($bill['late_fee'])) ?></td>
                    </tr>
                <?php else: ?>
                    <?php if ((float)$bill['gas_amount'] > 0): ?>
                        <tr><th>Gas</th><td class="text-end"><?= e(format_money($bill['gas_amount'])) ?></td></tr>
                    <?php endif; ?>
                    <?php if ((float)$bill['water_amount'] > 0): ?>
                        <tr><th>Water</th><td class="text-end"><?= e(format_money($bill['water_amount'])) ?></td></tr>
                    <?php endif; ?>
                    <?php if ((float)$bill['electricity_amount'] > 0): ?>
                        <tr><th>Electricity</th><td class="text-end"><?= e(format_money($bill['electricity_amount'])) ?></td></tr>
                    <?php endif; ?>
                    <?php if ((float)$bill['other_amount'] > 0): ?>
                        <tr><th>Other Utility</th><td class="text-end"><?= e(format_money($bill['other_amount'])) ?></td></tr>
                    <?php endif; ?>
                <?php endif; ?>
                <tr class="table-light">
                    <th class="fw-bold">Total Bill Amount</th>
                    <td class="text-end fw-bold fs-6"><?= e(format_money($totalAmt)) ?></td>
                </tr>
                <tr>
                    <th>Paid Amount</th>
                    <td class="text-end text-success"><?= e(format_money($bill['paid_amount'])) ?></td>
                </tr>
                <tr class="table-warning">
                    <th class="fw-bold">Outstanding Balance</th>
                    <td class="text-end fw-bold"><?= e(format_money($balance)) ?></td>
                </tr>
            </tbody>
        </table>

        <?php $desc = $type === 'rent' ? ($bill['notes'] ?? '') : ($bill['other_description'] ?? ''); ?>
        <?php if (!empty($desc)): ?>
            <div class="bg-light p-3 rounded-3 small">
                <strong>Description / Notes:</strong> <?= e($desc) ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
