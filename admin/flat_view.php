<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();
$unitId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

if ($unitId <= 0) {
    set_flash('danger', 'Invalid flat ID.');
    redirect('admin/flats.php');
}

$unitStmt = $pdo->prepare(
    'SELECT un.*, b.name AS building_name, b.code AS building_code
     FROM units un
     INNER JOIN buildings b ON b.id = un.building_id
     WHERE un.id = :id AND un.building_id = :bid
     LIMIT 1'
);
$unitStmt->execute([':id' => $unitId, ':bid' => $buildingId]);
$flat = $unitStmt->fetch();

if (!$flat) {
    set_flash('danger', 'Flat not found.');
    redirect('admin/flats.php');
}

// Active Tenant
$activeStmt = $pdo->prepare(
    "SELECT t.id, t.move_in_date, t.security_deposit, u.name, u.email, u.phone
     FROM tenants t
     INNER JOIN users u ON u.id = t.user_id
     WHERE t.unit_id = :uid AND t.building_id = :bid AND t.status = 'active'
     LIMIT 1"
);
$activeStmt->execute([':uid' => $unitId, ':bid' => $buildingId]);
$activeTenant = $activeStmt->fetch();

// Tenant Occupancy History
$historyStmt = $pdo->prepare(
    "SELECT t.id, t.move_in_date, t.move_out_date, t.status, u.name, u.phone
     FROM tenants t
     INNER JOIN users u ON u.id = t.user_id
     WHERE t.unit_id = :uid AND t.building_id = :bid
     ORDER BY t.move_in_date DESC"
);
$historyStmt->execute([':uid' => $unitId, ':bid' => $buildingId]);
$tenantHistory = $historyStmt->fetchAll();

// Recent Rent Bills for this flat
$billsStmt = $pdo->prepare(
    "SELECT rb.bill_month, rb.bill_year, rb.amount, rb.paid_amount, rb.status, u.name AS tenant_name
     FROM rent_bills rb
     INNER JOIN tenants t ON t.id = rb.tenant_id
     INNER JOIN users u ON u.id = t.user_id
     WHERE rb.unit_id = :uid AND rb.building_id = :bid
     ORDER BY rb.bill_year DESC, rb.bill_month DESC
     LIMIT 6"
);
$billsStmt->execute([':uid' => $unitId, ':bid' => $buildingId]);
$recentBills = $billsStmt->fetchAll();

$pageTitle = 'Flat ' . $flat['unit_number'];
$pageHeading = 'Flat ' . $flat['unit_number'] . ' Details';
$pageSubtitle = $flat['building_name'] . ' · Floor ' . (int)$flat['floor_number'];
$activePage = 'flats';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <a href="<?= e(url('admin/flats.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Flats
    </a>
    <div class="d-flex gap-2">
        <a href="<?= e(url('admin/flat_form.php?id=' . $unitId)) ?>" class="btn btn-primary btn-sm px-3">
            <i class="bi bi-pencil me-1"></i>Edit Flat
        </a>
        <?php if ($flat['status'] === 'vacant'): ?>
            <a href="<?= e(url('admin/tenant_form.php?unit_id=' . $unitId)) ?>" class="btn btn-success btn-sm px-3">
                <i class="bi bi-person-plus me-1"></i>Assign Tenant
            </a>
        <?php endif; ?>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0">Unit Specifications</h2>
                <?= status_badge($flat['status']) ?>
            </div>
            <div class="card-body">
                <dl class="row small mb-0">
                    <dt class="col-5 text-muted">Flat Number</dt>
                    <dd class="col-7 fw-bold">Flat <?= e($flat['unit_number']) ?></dd>

                    <dt class="col-5 text-muted">Floor</dt>
                    <dd class="col-7">Floor <?= (int)$flat['floor_number'] ?></dd>

                    <dt class="col-5 text-muted">Size</dt>
                    <dd class="col-7"><?= (int)$flat['size_sqft'] ?> sq ft</dd>

                    <dt class="col-5 text-muted">Configuration</dt>
                    <dd class="col-7"><?= (int)$flat['bedrooms'] ?> Bedrooms, <?= (int)$flat['bathrooms'] ?> Bathrooms</dd>

                    <dt class="col-5 text-muted">Monthly Rent</dt>
                    <dd class="col-7 fw-bold text-success"><?= e(format_money($flat['monthly_rent'])) ?></dd>

                    <dt class="col-5 text-muted">Description</dt>
                    <dd class="col-7"><?= e($flat['notes'] ?: '—') ?></dd>
                </dl>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white border-0 pt-3 pb-2">
                <h2 class="h6 fw-bold mb-0">Current Active Tenant</h2>
            </div>
            <div class="card-body">
                <?php if ($activeTenant): ?>
                    <div class="d-flex justify-content-between align-items-start mb-2">
                        <div>
                            <div class="fw-bold"><?= e($activeTenant['name']) ?></div>
                            <div class="text-muted small"><?= e($activeTenant['email']) ?></div>
                            <div class="text-muted small"><?= e($activeTenant['phone']) ?></div>
                        </div>
                        <a href="<?= e(url('admin/tenant_view.php?id=' . (int)$activeTenant['id'])) ?>" class="btn btn-sm btn-outline-primary">
                            View Profile
                        </a>
                    </div>
                    <hr class="my-2">
                    <div class="d-flex justify-content-between small text-muted">
                        <span>Move-in: <strong class="text-dark"><?= e(format_date($activeTenant['move_in_date'])) ?></strong></span>
                        <span>Deposit: <strong class="text-dark"><?= e(format_money($activeTenant['security_deposit'])) ?></strong></span>
                    </div>
                <?php else: ?>
                    <p class="text-muted small mb-2">No active tenant is currently assigned to this flat.</p>
                    <?php if ($flat['status'] === 'vacant'): ?>
                        <a href="<?= e(url('admin/tenant_form.php?unit_id=' . $unitId)) ?>" class="btn btn-sm btn-success">
                            <i class="bi bi-person-plus me-1"></i>Register &amp; Assign Tenant
                        </a>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white border-0 pt-3 pb-2">
                <h2 class="h6 fw-bold mb-0">Occupancy History</h2>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Tenant</th>
                                <th>Move-in</th>
                                <th>Move-out</th>
                                <th class="pe-3">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($tenantHistory)): ?>
                                <tr><td colspan="4" class="text-center text-muted py-4">No tenant history recorded for this flat.</td></tr>
                            <?php else: ?>
                                <?php foreach ($tenantHistory as $th): ?>
                                    <tr>
                                        <td class="ps-3">
                                            <a href="<?= e(url('admin/tenant_view.php?id=' . (int)$th['id'])) ?>" class="fw-semibold text-decoration-none">
                                                <?= e($th['name']) ?>
                                            </a>
                                            <div class="text-muted" style="font-size: 0.74rem;"><?= e($th['phone']) ?></div>
                                        </td>
                                        <td><?= e(format_date($th['move_in_date'])) ?></td>
                                        <td><?= e(format_date($th['move_out_date'])) ?></td>
                                        <td class="pe-3"><?= status_badge($th['status']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white border-0 pt-3 pb-2">
                <h2 class="h6 fw-bold mb-0">Recent Rent Bills</h2>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Period</th>
                                <th>Tenant</th>
                                <th>Billed</th>
                                <th>Paid</th>
                                <th class="pe-3">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($recentBills)): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">No rent bills generated for this flat yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($recentBills as $b): ?>
                                    <?php $period = date('M Y', mktime(0, 0, 0, (int)$b['bill_month'], 1, (int)$b['bill_year'])); ?>
                                    <tr>
                                        <td class="ps-3 fw-semibold"><?= e($period) ?></td>
                                        <td><?= e($b['tenant_name']) ?></td>
                                        <td><?= e(format_money($b['amount'])) ?></td>
                                        <td><?= e(format_money($b['paid_amount'])) ?></td>
                                        <td class="pe-3"><?= status_badge($b['status']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
