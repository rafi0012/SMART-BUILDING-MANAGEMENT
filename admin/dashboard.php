<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();
$currentMonth = (int)date('n');
$currentYear = (int)date('Y');
$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-t');

// 1. Unit / Flat statistics
$unitStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total_flats,
        SUM(CASE WHEN status = 'occupied' THEN 1 ELSE 0 END) AS occupied_flats,
        SUM(CASE WHEN status = 'vacant' THEN 1 ELSE 0 END) AS vacant_flats,
        SUM(CASE WHEN status = 'maintenance' THEN 1 ELSE 0 END) AS maintenance_flats
     FROM units
     WHERE building_id = :bid"
);
$unitStmt->execute([':bid' => $buildingId]);
$unitStats = $unitStmt->fetch() ?: ['total_flats' => 0, 'occupied_flats' => 0, 'vacant_flats' => 0, 'maintenance_flats' => 0];
$totalFlats = (int)$unitStats['total_flats'];
$occupiedFlats = (int)$unitStats['occupied_flats'];
$vacantFlats = (int)$unitStats['vacant_flats'];
$occupancyRate = $totalFlats > 0 ? round(($occupiedFlats / $totalFlats) * 100) : 0;

// 2. Active Tenants count
$tenantStmt = $pdo->prepare("SELECT COUNT(*) FROM tenants WHERE building_id = :bid AND status = 'active'");
$tenantStmt->execute([':bid' => $buildingId]);
$totalTenants = (int)$tenantStmt->fetchColumn();

// 3. Current Month Rent Collection & Billed
$rentMonthStmt = $pdo->prepare(
    "SELECT
        COALESCE(SUM(amount), 0) AS billed_total,
        COALESCE(SUM(paid_amount), 0) AS collected_total
     FROM rent_bills
     WHERE building_id = :bid AND bill_month = :m AND bill_year = :y"
);
$rentMonthStmt->execute([':bid' => $buildingId, ':m' => $currentMonth, ':y' => $currentYear]);
$rentMonth = $rentMonthStmt->fetch() ?: ['billed_total' => 0, 'collected_total' => 0];

// 4. Unpaid & Overdue Bills (Rent + Utility)
$unpaidRentStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total_cnt,
        SUM(CASE WHEN status = 'unpaid' AND due_date >= CURDATE() THEN 1 ELSE 0 END) AS unpaid_cnt,
        SUM(CASE WHEN status = 'overdue' OR (status IN ('unpaid', 'partial') AND due_date < CURDATE()) THEN 1 ELSE 0 END) AS overdue_cnt,
        COALESCE(SUM(CASE WHEN status IN ('unpaid', 'partial', 'overdue') THEN (amount - paid_amount) ELSE 0 END), 0) AS due
     FROM rent_bills
     WHERE building_id = :bid"
);
$unpaidRentStmt->execute([':bid' => $buildingId]);
$unpaidRent = $unpaidRentStmt->fetch() ?: ['total_cnt' => 0, 'unpaid_cnt' => 0, 'overdue_cnt' => 0, 'due' => 0];

$unpaidUtilStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total_cnt,
        SUM(CASE WHEN status = 'unpaid' AND due_date >= CURDATE() THEN 1 ELSE 0 END) AS unpaid_cnt,
        SUM(CASE WHEN status = 'overdue' OR (status IN ('unpaid', 'partial') AND due_date < CURDATE()) THEN 1 ELSE 0 END) AS overdue_cnt,
        COALESCE(SUM(CASE WHEN status IN ('unpaid', 'partial', 'overdue') THEN (total_amount - paid_amount) ELSE 0 END), 0) AS due
     FROM utility_bills
     WHERE building_id = :bid"
);
$unpaidUtilStmt->execute([':bid' => $buildingId]);
$unpaidUtil = $unpaidUtilStmt->fetch() ?: ['total_cnt' => 0, 'unpaid_cnt' => 0, 'overdue_cnt' => 0, 'due' => 0];

$totalRentBillsGenerated = (int)$unpaidRent['total_cnt'];
$totalUtilityBillsGenerated = (int)$unpaidUtil['total_cnt'];
$unpaidBillsCount = (int)$unpaidRent['unpaid_cnt'] + (int)$unpaidUtil['unpaid_cnt'];
$overdueBillsCount = (int)$unpaidRent['overdue_cnt'] + (int)$unpaidUtil['overdue_cnt'];
$unpaidBillsTotal = (float)$unpaidRent['due'] + (float)$unpaidUtil['due'];

// 5. Pending / Open Complaints
$compCountStmt = $pdo->prepare(
    "SELECT COUNT(*) FROM complaints
     WHERE building_id = :bid AND status IN ('pending', 'assigned', 'in_progress')"
);
$compCountStmt->execute([':bid' => $buildingId]);
$pendingComplaints = (int)$compCountStmt->fetchColumn();

// 6. Current Month Expenses
$expMonthStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(amount), 0) FROM expenses
     WHERE building_id = :bid AND expense_date BETWEEN :start AND :end"
);
$expMonthStmt->execute([':bid' => $buildingId, ':start' => $monthStart, ':end' => $monthEnd]);
$monthlyExpenses = (float)$expMonthStmt->fetchColumn();

// 7. Monthly Income vs Expense Chart (Last 6 Months)
$sixMonthsStart = date('Y-m-01', strtotime('-5 months'));

$incomeSeriesStmt = $pdo->prepare(
    "SELECT DATE_FORMAT(payment_date, '%Y-%m') AS ym, COALESCE(SUM(amount), 0) AS total
     FROM payments
     WHERE building_id = :bid AND status = 'approved' AND payment_date >= :start_date
     GROUP BY ym"
);
$incomeSeriesStmt->execute([':bid' => $buildingId, ':start_date' => $sixMonthsStart]);
$incomeMap = [];
foreach ($incomeSeriesStmt->fetchAll() as $row) {
    $incomeMap[$row['ym']] = (float)$row['total'];
}

$expenseSeriesStmt = $pdo->prepare(
    "SELECT DATE_FORMAT(expense_date, '%Y-%m') AS ym, COALESCE(SUM(amount), 0) AS total
     FROM expenses
     WHERE building_id = :bid AND expense_date >= :start_date
     GROUP BY ym"
);
$expenseSeriesStmt->execute([':bid' => $buildingId, ':start_date' => $sixMonthsStart]);
$expenseMap = [];
foreach ($expenseSeriesStmt->fetchAll() as $row) {
    $expenseMap[$row['ym']] = (float)$row['total'];
}

$chartLabels = [];
$chartIncome = [];
$chartExpense = [];
for ($i = 5; $i >= 0; $i--) {
    $ts = strtotime("-{$i} months");
    $ym = date('Y-m', $ts);
    $chartLabels[] = date('M Y', $ts);
    $chartIncome[] = $incomeMap[$ym] ?? 0.0;
    $chartExpense[] = $expenseMap[$ym] ?? 0.0;
}

// 8. Payment Collection Metrics & Recent Payment History (Phase 6 Live DB)
$paySummaryStmt = $pdo->prepare(
    "SELECT
        COALESCE(SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END), 0) AS total_collected,
        COALESCE(SUM(CASE WHEN status = 'approved' AND payment_date = :today THEN amount ELSE 0 END), 0) AS today_collected,
        COALESCE(SUM(CASE WHEN status = 'approved' AND payment_date BETWEEN :mstart AND :mend THEN amount ELSE 0 END), 0) AS month_collected
     FROM payments
     WHERE building_id = :bid"
);
$paySummaryStmt->execute([':today' => date('Y-m-d'), ':mstart' => $monthStart, ':mend' => $monthEnd, ':bid' => $buildingId]);
$paySummary = $paySummaryStmt->fetch() ?: ['total_collected' => 0, 'today_collected' => 0, 'month_collected' => 0];

$recentPayStmt = $pdo->prepare(
    "SELECT p.id, p.bill_type, p.amount, p.payment_method, p.payment_date, p.status,
            u.name AS tenant_name, un.unit_number, r.id AS receipt_id, r.receipt_number
     FROM payments p
     INNER JOIN tenants t ON t.id = p.tenant_id
     INNER JOIN users u ON u.id = t.user_id
     LEFT JOIN units un ON un.id = t.unit_id
     LEFT JOIN receipts r ON r.payment_id = p.id
     WHERE p.building_id = :bid
     ORDER BY p.payment_date DESC, p.id DESC
     LIMIT 6"
);
$recentPayStmt->execute([':bid' => $buildingId]);
$recentPayments = $recentPayStmt->fetchAll();

// 9. Pending Payment Verifications
$pendingPayStmt = $pdo->prepare(
    "SELECT p.id, p.bill_type, p.amount, p.payment_method, p.transaction_id, p.payment_date, p.status,
            u.name AS tenant_name, un.unit_number
     FROM payments p
     INNER JOIN tenants t ON t.id = p.tenant_id
     INNER JOIN users u ON u.id = t.user_id
     LEFT JOIN units un ON un.id = t.unit_id
     WHERE p.building_id = :bid AND p.status = 'pending'
     ORDER BY p.created_at DESC
     LIMIT 6"
);
$pendingPayStmt->execute([':bid' => $buildingId]);
$pendingPayments = $pendingPayStmt->fetchAll();

// 9. Recent Complaints
$recentCompStmt = $pdo->prepare(
    "SELECT c.id, c.title, c.category, c.priority, c.status, c.created_at,
            un.unit_number, tu.name AS tenant_name, cu.name AS caretaker_name
     FROM complaints c
     INNER JOIN units un ON un.id = c.unit_id
     INNER JOIN tenants t ON t.id = c.tenant_id
     INNER JOIN users tu ON tu.id = t.user_id
     LEFT JOIN users cu ON cu.id = c.assigned_to
     WHERE c.building_id = :bid
     ORDER BY c.created_at DESC
     LIMIT 6"
);
$recentCompStmt->execute([':bid' => $buildingId]);
$recentComplaints = $recentCompStmt->fetchAll();

// 10. Flats Overview
$flatsStmt = $pdo->prepare(
    "SELECT un.id, un.unit_number, un.floor_number, un.size_sqft, un.monthly_rent, un.status,
            u.name AS tenant_name
     FROM units un
     LEFT JOIN tenants t ON t.unit_id = un.id AND t.status = 'active'
     LEFT JOIN users u ON u.id = t.user_id
     WHERE un.building_id = :bid
     ORDER BY un.floor_number ASC, un.unit_number ASC"
);
$flatsStmt->execute([':bid' => $buildingId]);
$flats = $flatsStmt->fetchAll();

// 11. Active Notices
$noticeStmt = $pdo->prepare(
    "SELECT id, title, content, target_audience, is_urgent, created_at
     FROM notices
     WHERE building_id = :bid AND status = 'active'
     ORDER BY is_urgent DESC, created_at DESC
     LIMIT 4"
);
$noticeStmt->execute([':bid' => $buildingId]);
$notices = $noticeStmt->fetchAll();

$pageTitle = 'Admin Dashboard';
$pageHeading = 'Building Overview';
$pageSubtitle = 'Real-time occupancy, billing, complaints & financial summary for ' . date('F Y');
$activePage = 'dashboard';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<!-- KPI Summary Cards -->
<div class="row g-3 mb-4" id="overview">
    <div class="col-sm-6 col-xl-3">
        <div class="card stat-card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <span class="text-muted small fw-semibold text-uppercase">Total Flats</span>
                        <div class="fs-2 fw-bold mt-1"><?= $totalFlats ?></div>
                    </div>
                    <span class="stat-icon bg-primary-subtle text-primary rounded-3">
                        <i class="bi bi-building"></i>
                    </span>
                </div>
                <div class="mt-3 d-flex align-items-center justify-content-between small">
                    <span class="text-success fw-semibold"><i class="bi bi-check-circle me-1"></i><?= $occupiedFlats ?> Occupied</span>
                    <span class="text-info fw-semibold"><?= $vacantFlats ?> Vacant</span>
                </div>
                <div class="progress mt-2" style="height: 5px;">
                    <div class="progress-bar bg-primary" style="width: <?= $occupancyRate ?>%"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="card stat-card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <span class="text-muted small fw-semibold text-uppercase">Active Tenants</span>
                        <div class="fs-2 fw-bold mt-1"><?= $totalTenants ?></div>
                    </div>
                    <span class="stat-icon bg-success-subtle text-success rounded-3">
                        <i class="bi bi-people-fill"></i>
                    </span>
                </div>
                <div class="mt-3 small text-muted">
                    Occupancy rate: <strong class="text-dark"><?= $occupancyRate ?>%</strong> across building
                </div>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="card stat-card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <span class="text-muted small fw-semibold text-uppercase">Rent Collected (<?= date('M') ?>)</span>
                        <div class="fs-4 fw-bold mt-1 text-success"><?= e(format_money($rentMonth['collected_total'])) ?></div>
                    </div>
                    <span class="stat-icon bg-emerald-subtle text-success rounded-3">
                        <i class="bi bi-cash-stack"></i>
                    </span>
                </div>
                <div class="mt-3 small text-muted">
                    Target billed: <strong class="text-dark"><?= e(format_money($rentMonth['billed_total'])) ?></strong>
                </div>
            </div>
        </div>
    </div>

    <div class="col-sm-6 col-xl-3">
        <div class="card stat-card border-0 shadow-sm h-100">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <span class="text-muted small fw-semibold text-uppercase">Unpaid Bills</span>
                        <div class="fs-4 fw-bold mt-1 text-danger"><?= e(format_money($unpaidBillsTotal)) ?></div>
                    </div>
                    <span class="stat-icon bg-danger-subtle text-danger rounded-3">
                        <i class="bi bi-exclamation-circle"></i>
                    </span>
                </div>
                <div class="mt-3 d-flex justify-content-between small text-muted">
                    <span><strong><?= $unpaidBillsCount ?></strong> unpaid</span>
                    <span class="text-danger"><strong><?= $overdueBillsCount ?></strong> overdue</span>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Billing & Collection Summary Strip (Phase 5 & 6 Live DB) -->
<div class="row g-3 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small">Total Collected</div>
                <div class="h5 fw-bold text-success mb-1"><?= e(format_money($paySummary['total_collected'])) ?></div>
                <a href="<?= e(url('admin/payments.php')) ?>" class="small text-decoration-none">View Payments &rarr;</a>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small">Today's Collection</div>
                <div class="h5 fw-bold text-primary mb-1"><?= e(format_money($paySummary['today_collected'])) ?></div>
                <a href="<?= e(url('admin/payment_form.php')) ?>" class="small text-decoration-none">+ Record Payment</a>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small">Monthly Collection (<?= date('M') ?>)</div>
                <div class="h5 fw-bold text-info mb-1"><?= e(format_money($paySummary['month_collected'])) ?></div>
                <small class="text-muted"><?= $totalRentBillsGenerated ?> rent &middot; <?= $totalUtilityBillsGenerated ?> utility bills</small>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small">Pending Dues</div>
                <div class="h5 fw-bold text-danger mb-1"><?= e(format_money($unpaidBillsTotal)) ?></div>
                <a href="<?= e(url('admin/rent_bills.php')) ?>" class="small text-decoration-none">Manage Bills &rarr;</a>
            </div>
        </div>
    </div>
</div>

<!-- Secondary KPI Strip -->
<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card border-0 shadow-sm">
            <div class="card-body d-flex align-items-center justify-content-between py-3">
                <div>
                    <div class="text-muted small">Pending Complaints</div>
                    <div class="h4 fw-bold mb-0"><?= $pendingComplaints ?></div>
                </div>
                <span class="badge rounded-pill text-bg-warning px-3 py-2">Needs Attention</span>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-0 shadow-sm">
            <div class="card-body d-flex align-items-center justify-content-between py-3">
                <div>
                    <div class="text-muted small">Pending Payment Verifications</div>
                    <div class="h4 fw-bold mb-0"><?= count($pendingPayments) ?></div>
                </div>
                <span class="badge rounded-pill text-bg-info px-3 py-2">Manual Review</span>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-0 shadow-sm">
            <div class="card-body d-flex align-items-center justify-content-between py-3">
                <div>
                    <div class="text-muted small">Expenses (<?= date('M Y') ?>)</div>
                    <div class="h4 fw-bold mb-0"><?= e(format_money($monthlyExpenses)) ?></div>
                </div>
                <span class="badge rounded-pill text-bg-secondary px-3 py-2">Building Ops</span>
            </div>
        </div>
    </div>
</div>

<!-- Chart + Notices Row -->
<div class="row g-4 mb-4">
    <div class="col-lg-8" id="financial-chart">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 pt-3 pb-0 d-flex justify-content-between align-items-center">
                <div>
                    <h2 class="h6 fw-bold mb-0">Monthly Income vs Expenses</h2>
                    <small class="text-muted">Approved rent/utility collections vs recorded building expenses (6 months)</small>
                </div>
            </div>
            <div class="card-body">
                <div style="height: 290px;">
                    <canvas id="incomeExpenseChart"></canvas>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-4" id="building-notices">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0"><i class="bi bi-megaphone text-primary me-2"></i>Notice Board</h2>
                <span class="badge bg-light text-dark border"><?= count($notices) ?> Active</span>
            </div>
            <div class="card-body pt-2">
                <?php if (empty($notices)): ?>
                    <p class="text-muted small mb-0">No active notices published.</p>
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
                                <div class="d-flex justify-content-between text-secondary" style="font-size: 0.72rem;">
                                    <span>Audience: <?= e(ucfirst($notice['target_audience'])) ?></span>
                                    <span><?= e(format_date($notice['created_at'])) ?></span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Pending Payments & Complaints Row -->
<div class="row g-4 mb-4">
    <div class="col-lg-6" id="pending-payments">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0">Payments Awaiting Verification</h2>
                <span class="badge text-bg-warning"><?= count($pendingPayments) ?> Pending</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 small">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Tenant / Flat</th>
                                <th>Method &amp; TxID</th>
                                <th>Amount</th>
                                <th class="pe-3">Date</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($pendingPayments)): ?>
                                <tr><td colspan="4" class="text-center text-muted py-4">All submitted payments are verified.</td></tr>
                            <?php else: ?>
                                <?php foreach ($pendingPayments as $pay): ?>
                                    <tr>
                                        <td class="ps-3">
                                            <div class="fw-semibold"><?= e($pay['tenant_name']) ?></div>
                                            <small class="text-muted">Flat <?= e($pay['unit_number'] ?? '—') ?> &middot; <?= e(ucfirst($pay['bill_type'])) ?></small>
                                        </td>
                                        <td>
                                            <span class="badge bg-light text-dark border text-uppercase"><?= e($pay['payment_method']) ?></span>
                                            <div class="text-muted" style="font-size: 0.75rem;"><?= e($pay['transaction_id'] ?: 'N/A') ?></div>
                                        </td>
                                        <td class="fw-semibold"><?= e(format_money($pay['amount'])) ?></td>
                                        <td class="pe-3"><?= e(format_date($pay['payment_date'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-6" id="recent-complaints">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0">Recent Complaints</h2>
                <span class="badge bg-light text-dark border"><?= count($recentComplaints) ?> Shown</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0 small">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Issue</th>
                                <th>Flat</th>
                                <th>Caretaker</th>
                                <th class="pe-3">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($recentComplaints)): ?>
                                <tr><td colspan="4" class="text-center text-muted py-4">No complaints recorded.</td></tr>
                            <?php else: ?>
                                <?php foreach ($recentComplaints as $comp): ?>
                                    <tr>
                                        <td class="ps-3">
                                            <div class="fw-semibold"><?= e($comp['title']) ?></div>
                                            <small class="text-muted text-capitalize"><?= e($comp['category']) ?> &middot; <?= e($comp['tenant_name']) ?></small>
                                        </td>
                                        <td><?= e($comp['unit_number']) ?></td>
                                        <td><?= e($comp['caretaker_name'] ?: 'Unassigned') ?></td>
                                        <td class="pe-3"><?= status_badge($comp['status']) ?></td>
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

<!-- Recent Payment History (Phase 6 Live DB) -->
<div class="card border-0 shadow-sm mb-4" id="recent-payment-history">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Recent Payment History</h2>
        <a href="<?= e(url('admin/payments.php')) ?>" class="btn btn-sm btn-outline-primary">All Payments</a>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Tenant / Flat</th>
                        <th>Type</th>
                        <th>Method</th>
                        <th>Receipt</th>
                        <th>Date</th>
                        <th>Amount</th>
                        <th class="pe-3">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recentPayments)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-4">No payment records yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentPayments as $rp): ?>
                            <tr>
                                <td class="ps-3">
                                    <div class="fw-semibold"><?= e($rp['tenant_name']) ?></div>
                                    <small class="text-muted">Flat <?= e($rp['unit_number'] ?: '—') ?></small>
                                </td>
                                <td class="text-capitalize"><?= e($rp['bill_type']) ?></td>
                                <td><?= e(payment_method_label($rp['payment_method'])) ?></td>
                                <td>
                                    <?php if (!empty($rp['receipt_id'])): ?>
                                        <a href="<?= e(url('receipts/receipt_view.php?id=' . (int)$rp['receipt_id'])) ?>" class="text-decoration-none fw-semibold">
                                            <?= e($rp['receipt_number']) ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="text-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= e(format_date($rp['payment_date'])) ?></td>
                                <td class="fw-bold"><?= e(format_money($rp['amount'])) ?></td>
                                <td class="pe-3"><?= status_badge($rp['status']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- Flats Overview Table -->
<div class="card border-0 shadow-sm" id="flats-overview">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Flats Occupancy Snapshot</h2>
        <div class="d-flex align-items-center gap-2">
            <span class="text-muted small"><?= $totalFlats ?> total units</span>
            <a href="<?= e(url('admin/flats.php')) ?>" class="btn btn-sm btn-outline-primary">Manage Flats</a>
        </div>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Flat No.</th>
                        <th>Floor</th>
                        <th>Size</th>
                        <th>Monthly Rent</th>
                        <th>Current Tenant</th>
                        <th class="pe-3">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($flats)): ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">No flats configured yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($flats as $flat): ?>
                            <tr>
                                <td class="ps-3 fw-bold"><?= e($flat['unit_number']) ?></td>
                                <td>Floor <?= (int)$flat['floor_number'] ?></td>
                                <td><?= (int)$flat['size_sqft'] ?> sq ft</td>
                                <td class="fw-semibold"><?= e(format_money($flat['monthly_rent'])) ?></td>
                                <td><?= e($flat['tenant_name'] ?: '—') ?></td>
                                <td class="pe-3"><?= status_badge($flat['status']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php
$labelsJson = json_encode($chartLabels, JSON_THROW_ON_ERROR);
$incomeJson = json_encode($chartIncome, JSON_THROW_ON_ERROR);
$expenseJson = json_encode($chartExpense, JSON_THROW_ON_ERROR);

$pageScripts = <<<HTML
<script>
document.addEventListener('DOMContentLoaded', function () {
    const ctx = document.getElementById('incomeExpenseChart');
    if (!ctx || typeof Chart === 'undefined') return;

    new Chart(ctx, {
        type: 'bar',
        data: {
            labels: {$labelsJson},
            datasets: [
                {
                    label: 'Income (Approved)',
                    data: {$incomeJson},
                    backgroundColor: 'rgba(16, 185, 129, 0.85)',
                    borderRadius: 6,
                    maxBarThickness: 32
                },
                {
                    label: 'Expenses',
                    data: {$expenseJson},
                    backgroundColor: 'rgba(99, 102, 241, 0.78)',
                    borderRadius: 6,
                    maxBarThickness: 32
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            plugins: {
                legend: { position: 'top' }
            },
            scales: {
                y: {
                    beginAtZero: true,
                    ticks: {
                        callback: function (val) {
                            return 'BDT ' + Number(val).toLocaleString();
                        }
                    }
                }
            }
        }
    });
});
</script>
HTML;

require_once __DIR__ . '/../includes/footer.php';
