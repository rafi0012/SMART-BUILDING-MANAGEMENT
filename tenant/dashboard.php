<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('tenant');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$tenantId = (int)($user['tenant_id'] ?? 0);

// Strictly fetch only the authenticated tenant's own profile & assigned flat
$profileStmt = $pdo->prepare(
    "SELECT t.id, t.nid_number, t.permanent_address, t.move_in_date, t.security_deposit, t.status,
            un.unit_number, un.floor_number, un.size_sqft, un.bedrooms, un.bathrooms, un.monthly_rent,
            b.name AS building_name, b.address AS building_address
     FROM tenants t
     INNER JOIN buildings b ON b.id = t.building_id
     LEFT JOIN units un ON un.id = t.unit_id
     WHERE t.id = :tid AND t.user_id = :uid AND t.building_id = :bid
     LIMIT 1"
);
$profileStmt->execute([':tid' => $tenantId, ':uid' => $user['id'], ':bid' => $buildingId]);
$tenant = $profileStmt->fetch();

if (!$tenant) {
    http_response_code(403);
    exit('Tenant profile access denied.');
}

// Tenant's Rent Bills
$rentStmt = $pdo->prepare(
    "SELECT id, bill_month, bill_year, amount, paid_amount, due_date, status
     FROM rent_bills
     WHERE tenant_id = :tid AND building_id = :bid
     ORDER BY bill_year DESC, bill_month DESC
     LIMIT 8"
);
$rentStmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
$rentBills = $rentStmt->fetchAll();

// Tenant's Utility Bills
$utilStmt = $pdo->prepare(
    "SELECT id, bill_month, bill_year, gas_amount, water_amount, electricity_amount, other_amount, total_amount, paid_amount, due_date, status
     FROM utility_bills
     WHERE tenant_id = :tid AND building_id = :bid
     ORDER BY bill_year DESC, bill_month DESC
     LIMIT 8"
);
$utilStmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
$utilityBills = $utilStmt->fetchAll();

// Calculate total unpaid dues for this tenant
$dueRentStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(amount - paid_amount), 0)
     FROM rent_bills
     WHERE tenant_id = :tid AND building_id = :bid AND status IN ('unpaid', 'partial', 'overdue')"
);
$dueRentStmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
$unpaidRentDue = (float)$dueRentStmt->fetchColumn();

$dueUtilStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(total_amount - paid_amount), 0)
     FROM utility_bills
     WHERE tenant_id = :tid AND building_id = :bid AND status IN ('unpaid', 'partial', 'overdue')"
);
$dueUtilStmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
$unpaidUtilDue = (float)$dueUtilStmt->fetchColumn();
$totalOutstanding = $unpaidRentDue + $unpaidUtilDue;

// Tenant's Payment History
$payStmt = $pdo->prepare(
    "SELECT p.id, p.bill_type, p.amount, p.payment_method, p.transaction_id, p.payment_date, p.status,
            r.receipt_number
     FROM payments p
     LEFT JOIN receipts r ON r.payment_id = p.id
     WHERE p.tenant_id = :tid AND p.building_id = :bid
     ORDER BY p.payment_date DESC, p.id DESC
     LIMIT 8"
);
$payStmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
$payments = $payStmt->fetchAll();

$totalPaidStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(amount), 0)
     FROM payments
     WHERE tenant_id = :tid AND building_id = :bid AND status = 'approved'"
);
$totalPaidStmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
$totalApprovedPaid = (float)$totalPaidStmt->fetchColumn();

// Tenant's Complaints
$compStmt = $pdo->prepare(
    "SELECT c.id, c.title, c.category, c.priority, c.status, c.created_at, cu.name AS caretaker_name
     FROM complaints c
     LEFT JOIN users cu ON cu.id = c.assigned_to
     WHERE c.tenant_id = :tid AND c.building_id = :bid
     ORDER BY c.created_at DESC
     LIMIT 6"
);
$compStmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
$myComplaints = $compStmt->fetchAll();

$openComplaintsCount = 0;
foreach ($myComplaints as $c) {
    if (in_array($c['status'], ['pending', 'assigned', 'in_progress'], true)) {
        $openComplaintsCount++;
    }
}

// Tenant's Upcoming Due Dates
$upcomingStmt = $pdo->prepare(
    "(SELECT 'Rent Bill' AS label, bill_month, bill_year, (amount - paid_amount) AS due_amt, due_date, status
      FROM rent_bills
      WHERE tenant_id = :tid1 AND building_id = :bid1 AND status IN ('unpaid', 'partial', 'overdue'))
     UNION ALL
     (SELECT utility_category AS label, bill_month, bill_year, (total_amount - paid_amount) AS due_amt, due_date, status
      FROM utility_bills
      WHERE tenant_id = :tid2 AND building_id = :bid2 AND status IN ('unpaid', 'partial', 'overdue'))
     ORDER BY due_date ASC
     LIMIT 4"
);
$upcomingStmt->execute([':tid1' => $tenantId, ':bid1' => $buildingId, ':tid2' => $tenantId, ':bid2' => $buildingId]);
$upcomingDues = $upcomingStmt->fetchAll();

// Building Notices for Tenants
$noticeStmt = $pdo->prepare(
    "SELECT id, title, content, is_urgent, created_at
     FROM notices
     WHERE building_id = :bid AND status = 'active' AND target_audience IN ('all', 'tenants')
     ORDER BY is_urgent DESC, created_at DESC
     LIMIT 4"
);
$noticeStmt->execute([':bid' => $buildingId]);
$notices = $noticeStmt->fetchAll();

$pageTitle = 'Tenant Dashboard';
$pageHeading = 'My Residence Portal';
$pageSubtitle = ($tenant['unit_number'] ? 'Flat ' . $tenant['unit_number'] : 'Unassigned') . ' · ' . $tenant['building_name'];
$activePage = 'dashboard';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<!-- KPI Row -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="card stat-card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <span class="text-muted small fw-semibold text-uppercase">Assigned Flat</span>
                        <div class="fs-2 fw-bold mt-1"><?= e($tenant['unit_number'] ?: 'N/A') ?></div>
                    </div>
                    <span class="stat-icon bg-primary-subtle text-primary rounded-3">
                        <i class="bi bi-door-open-fill"></i>
                    </span>
                </div>
                <div class="mt-3 small text-muted">
                    Floor <?= (int)($tenant['floor_number'] ?? 0) ?> &middot; <?= (int)($tenant['size_sqft'] ?? 0) ?> sq ft
                </div>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="card stat-card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <span class="text-muted small fw-semibold text-uppercase">Outstanding Dues</span>
                        <div class="fs-4 fw-bold mt-1 <?= $totalOutstanding > 0 ? 'text-danger' : 'text-success' ?>">
                            <?= e(format_money($totalOutstanding)) ?>
                        </div>
                    </div>
                    <span class="stat-icon bg-danger-subtle text-danger rounded-3">
                        <i class="bi bi-receipt"></i>
                    </span>
                </div>
                <div class="mt-3 small text-muted">
                    Rent: <?= e(format_money($unpaidRentDue)) ?> &middot; Util: <?= e(format_money($unpaidUtilDue)) ?>
                </div>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="card stat-card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <span class="text-muted small fw-semibold text-uppercase">Approved Payments</span>
                        <div class="fs-4 fw-bold mt-1 text-success"><?= e(format_money($totalApprovedPaid)) ?></div>
                    </div>
                    <span class="stat-icon bg-success-subtle text-success rounded-3">
                        <i class="bi bi-check2-circle"></i>
                    </span>
                </div>
                <div class="mt-3 small text-muted">
                    Monthly Rent: <strong class="text-dark"><?= e(format_money($tenant['monthly_rent'] ?? 0)) ?></strong>
                </div>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="card stat-card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <span class="text-muted small fw-semibold text-uppercase">Open Complaints</span>
                        <div class="fs-2 fw-bold mt-1"><?= $openComplaintsCount ?></div>
                    </div>
                    <span class="stat-icon bg-warning-subtle text-warning rounded-3">
                        <i class="bi bi-tools"></i>
                    </span>
                </div>
                <div class="mt-3 small text-muted">
                    Move-in: <strong class="text-dark"><?= e(format_date($tenant['move_in_date'])) ?></strong>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Bills & Notices Row -->
<div class="row g-4 mb-4">
    <div class="col-lg-8" id="my-bills">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0">My Rent &amp; Utility Bills</h2>
                <a href="<?= e(url('tenant/my_bills.php')) ?>" class="btn btn-sm btn-outline-primary">View All My Bills</a>
            </div>
            <div class="card-body">
                <?php if (!empty($upcomingDues)): ?>
                    <div class="alert alert-warning bg-warning-subtle border-0 small mb-3">
                        <div class="fw-bold mb-1"><i class="bi bi-calendar-event me-1"></i>Upcoming / Overdue Due Dates</div>
                        <div class="d-flex flex-wrap gap-3">
                            <?php foreach ($upcomingDues as $ud): ?>
                                <span>
                                    <strong><?= e($ud['label']) ?>:</strong>
                                    <?= e(format_money($ud['due_amt'])) ?>
                                    (Due <?= e(format_date($ud['due_date'])) ?>)
                                    <?= status_badge(effective_bill_status($ud['status'], $ud['due_date'])) ?>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
                <h3 class="small fw-bold text-uppercase text-muted mb-2">Monthly Rent Bills</h3>
                <div class="table-responsive mb-4">
                    <table class="table table-hover align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Period</th>
                                <th>Amount</th>
                                <th>Paid</th>
                                <th>Due Date</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($rentBills)): ?>
                                <tr><td colspan="5" class="text-center text-muted py-3">No rent bills issued yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($rentBills as $bill): ?>
                                    <?php $period = date('M Y', mktime(0, 0, 0, (int)$bill['bill_month'], 1, (int)$bill['bill_year'])); ?>
                                    <tr>
                                        <td class="fw-semibold"><?= e($period) ?></td>
                                        <td><?= e(format_money($bill['amount'])) ?></td>
                                        <td><?= e(format_money($bill['paid_amount'])) ?></td>
                                        <td><?= e(format_date($bill['due_date'])) ?></td>
                                        <td><?= status_badge(effective_bill_status($bill['status'], $bill['due_date'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <h3 class="small fw-bold text-uppercase text-muted mb-2">Monthly Utility Bills</h3>
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Period</th>
                                <th>Gas</th>
                                <th>Water</th>
                                <th>Electricity</th>
                                <th>Other</th>
                                <th>Total</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($utilityBills)): ?>
                                <tr><td colspan="7" class="text-center text-muted py-3">No utility bills issued yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($utilityBills as $uBill): ?>
                                    <?php $period = date('M Y', mktime(0, 0, 0, (int)$uBill['bill_month'], 1, (int)$uBill['bill_year'])); ?>
                                    <tr>
                                        <td class="fw-semibold"><?= e($period) ?></td>
                                        <td><?= e(format_money($uBill['gas_amount'])) ?></td>
                                        <td><?= e(format_money($uBill['water_amount'])) ?></td>
                                        <td><?= e(format_money($uBill['electricity_amount'])) ?></td>
                                        <td><?= e(format_money($uBill['other_amount'])) ?></td>
                                        <td class="fw-bold"><?= e(format_money($uBill['total_amount'])) ?></td>
                                        <td><?= status_badge(effective_bill_status($uBill['status'], $uBill['due_date'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-4" id="building-notices">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0"><i class="bi bi-megaphone text-primary me-2"></i>Building Notices</h2>
            </div>
            <div class="card-body pt-2">
                <?php if (empty($notices)): ?>
                    <p class="text-muted small mb-0">No active notices right now.</p>
                <?php else: ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($notices as $notice): ?>
                            <div class="p-3 rounded-3 border <?= (int)$notice['is_urgent'] === 1 ? 'border-danger bg-danger-subtle bg-opacity-25' : 'bg-light' ?>">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                                    <span class="fw-semibold small"><?= e($notice['title']) ?></span>
                                    <?php if ((int)$notice['is_urgent'] === 1): ?>
                                        <span class="badge text-bg-danger">Urgent</span>
                                    <?php endif; ?>
                                </div>
                                <p class="text-muted small mb-1"><?= e($notice['content']) ?></p>
                                <small class="text-secondary" style="font-size: 0.72rem;"><?= e(format_date($notice['created_at'])) ?></small>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Payment History & Complaints Row -->
<div class="row g-4">
    <div class="col-lg-6" id="payment-history">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0">My Payment History</h2>
                <a href="<?= e(url('tenant/my_payments.php')) ?>" class="btn btn-sm btn-outline-primary">Payments &amp; Receipts</a>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Type</th>
                                <th>Method / TxID</th>
                                <th>Amount</th>
                                <th>Date</th>
                                <th class="pe-3">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($payments)): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">No payments recorded yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($payments as $p): ?>
                                    <tr>
                                        <td class="ps-3">
                                            <div class="fw-semibold text-capitalize"><?= e($p['bill_type']) ?></div>
                                            <?php if (!empty($p['receipt_number'])): ?>
                                                <small class="text-muted"><?= e($p['receipt_number']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="text-uppercase fw-medium"><?= e($p['payment_method']) ?></span>
                                            <div class="text-muted" style="font-size: 0.74rem;"><?= e($p['transaction_id'] ?: '—') ?></div>
                                        </td>
                                        <td class="fw-semibold"><?= e(format_money($p['amount'])) ?></td>
                                        <td><?= e(format_date($p['payment_date'])) ?></td>
                                        <td class="pe-3"><?= status_badge($p['status']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-6" id="my-complaints">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 pt-3 pb-2">
                <h2 class="h6 fw-bold mb-0">My Complaints</h2>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Title</th>
                                <th>Assigned Caretaker</th>
                                <th>Priority</th>
                                <th class="pe-3">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($myComplaints)): ?>
                                <tr><td colspan="4" class="text-center text-muted py-4">No complaints submitted yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($myComplaints as $c): ?>
                                    <tr>
                                        <td class="ps-3">
                                            <div class="fw-semibold"><?= e($c['title']) ?></div>
                                            <small class="text-muted text-capitalize"><?= e($c['category']) ?> &middot; <?= e(format_date($c['created_at'])) ?></small>
                                        </td>
                                        <td><?= e($c['caretaker_name'] ?: 'Awaiting assignment') ?></td>
                                        <td><?= status_badge($c['priority']) ?></td>
                                        <td class="pe-3"><?= status_badge($c['status']) ?></td>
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
