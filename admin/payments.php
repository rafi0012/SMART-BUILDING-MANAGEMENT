<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();
$today = date('Y-m-d');
$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-t');

// KPIs: Total Collected, Today's Collection, Monthly Collection, Pending Dues
$payKpiStmt = $pdo->prepare(
    "SELECT
        COALESCE(SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END), 0) AS total_collected,
        COALESCE(SUM(CASE WHEN status = 'approved' AND payment_date = :today THEN amount ELSE 0 END), 0) AS today_collected,
        COALESCE(SUM(CASE WHEN status = 'approved' AND payment_date BETWEEN :mstart AND :mend THEN amount ELSE 0 END), 0) AS month_collected,
        SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) AS pending_cnt
     FROM payments
     WHERE building_id = :bid"
);
$payKpiStmt->execute([':today' => $today, ':mstart' => $monthStart, ':mend' => $monthEnd, ':bid' => $buildingId]);
$payKpi = $payKpiStmt->fetch() ?: ['total_collected' => 0, 'today_collected' => 0, 'month_collected' => 0, 'pending_cnt' => 0];

$rentDueStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(amount - paid_amount), 0) FROM rent_bills WHERE building_id = :bid AND status IN ('unpaid', 'partial', 'overdue')"
);
$rentDueStmt->execute([':bid' => $buildingId]);
$utilDueStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(total_amount - paid_amount), 0) FROM utility_bills WHERE building_id = :bid AND status IN ('unpaid', 'partial', 'overdue')"
);
$utilDueStmt->execute([':bid' => $buildingId]);
$pendingDues = (float)$rentDueStmt->fetchColumn() + (float)$utilDueStmt->fetchColumn();

// Filters
$search = trim((string)($_GET['q'] ?? ''));
$typeFilter = trim((string)($_GET['bill_type'] ?? ''));
$methodFilter = trim((string)($_GET['payment_method'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$fromDate = trim((string)($_GET['from_date'] ?? ''));
$toDate = trim((string)($_GET['to_date'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 12;

$where = ['p.building_id = :bid'];
$params = [':bid' => $buildingId];

if ($search !== '') {
    $where[] = '(u.name LIKE :q1 OR un.unit_number LIKE :q2 OR p.transaction_id LIKE :q3 OR r.receipt_number LIKE :q4)';
    $like = '%' . $search . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
    $params[':q4'] = $like;
}
if (in_array($typeFilter, ['rent', 'utility'], true)) {
    $where[] = 'p.bill_type = :btype';
    $params[':btype'] = $typeFilter;
}
if (array_key_exists($methodFilter, payment_methods())) {
    $where[] = 'p.payment_method = :pm';
    $params[':pm'] = $methodFilter;
}
if (in_array($statusFilter, ['pending', 'approved', 'rejected'], true)) {
    $where[] = 'p.status = :status';
    $params[':status'] = $statusFilter;
}
if ($fromDate !== '' && strtotime($fromDate) !== false) {
    $where[] = 'p.payment_date >= :fdate';
    $params[':fdate'] = $fromDate;
}
if ($toDate !== '' && strtotime($toDate) !== false) {
    $where[] = 'p.payment_date <= :tdate';
    $params[':tdate'] = $toDate;
}

$whereSql = implode(' AND ', $where);

$countStmt = $pdo->prepare(
    "SELECT COUNT(*)
     FROM payments p
     INNER JOIN tenants t ON t.id = p.tenant_id
     INNER JOIN users u ON u.id = t.user_id
     LEFT JOIN units un ON un.id = t.unit_id
     LEFT JOIN receipts r ON r.payment_id = p.id
     WHERE $whereSql"
);
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listStmt = $pdo->prepare(
    "SELECT p.*, u.name AS tenant_name, un.unit_number,
            r.id AS receipt_id, r.receipt_number,
            rb.bill_month AS rent_month, rb.bill_year AS rent_year,
            ub.bill_month AS util_month, ub.bill_year AS util_year, ub.utility_category
     FROM payments p
     INNER JOIN tenants t ON t.id = p.tenant_id
     INNER JOIN users u ON u.id = t.user_id
     LEFT JOIN units un ON un.id = t.unit_id
     LEFT JOIN receipts r ON r.payment_id = p.id
     LEFT JOIN rent_bills rb ON rb.id = p.rent_bill_id
     LEFT JOIN utility_bills ub ON ub.id = p.utility_bill_id
     WHERE $whereSql
     ORDER BY FIELD(p.status, 'pending', 'approved', 'rejected'), p.payment_date DESC, p.id DESC
     LIMIT :lim OFFSET :off"
);
foreach ($params as $k => $v) {
    $listStmt->bindValue($k, $v);
}
$listStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':off', $offset, PDO::PARAM_INT);
$listStmt->execute();
$payments = $listStmt->fetchAll();

$pageTitle = 'Payment Management';
$pageHeading = 'Payment Management';
$pageSubtitle = 'Record rent and utility payments, verify submissions, and issue digital receipts';
$activePage = 'payments';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<!-- KPI Strip -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Total Collected</div>
                <div class="fs-4 fw-bold mt-1 text-success"><?= e(format_money($payKpi['total_collected'])) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Today's Collection</div>
                <div class="fs-4 fw-bold mt-1 text-primary"><?= e(format_money($payKpi['today_collected'])) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Monthly (<?= date('M') ?>)</div>
                <div class="fs-4 fw-bold mt-1 text-info"><?= e(format_money($payKpi['month_collected'])) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Pending Dues</div>
                <div class="fs-4 fw-bold mt-1 text-danger"><?= e(format_money($pendingDues)) ?></div>
                <?php if ((int)$payKpi['pending_cnt'] > 0): ?>
                    <small class="text-warning fw-semibold"><?= (int)$payKpi['pending_cnt'] ?> awaiting approval</small>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Filters & Record Payment -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <form method="get" action="<?= e(url('admin/payments.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-1" for="q">Search</label>
                <input type="text" id="q" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Tenant, flat, TxID, receipt...">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="bill_type">Bill Type</label>
                <select id="bill_type" name="bill_type" class="form-select form-select-sm">
                    <option value="">All Types</option>
                    <option value="rent" <?= $typeFilter === 'rent' ? 'selected' : '' ?>>Rent</option>
                    <option value="utility" <?= $typeFilter === 'utility' ? 'selected' : '' ?>>Utility</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="payment_method">Method</label>
                <select id="payment_method" name="payment_method" class="form-select form-select-sm">
                    <option value="">All Methods</option>
                    <?php foreach (payment_methods() as $k => $lbl): ?>
                        <option value="<?= e($k) ?>" <?= $methodFilter === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="status">Status</label>
                <select id="status" name="status" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="approved" <?= $statusFilter === 'approved' ? 'selected' : '' ?>>Approved</option>
                    <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
                    <option value="rejected" <?= $statusFilter === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                </select>
            </div>
            <div class="col-6 col-md-3 d-flex flex-wrap gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-primary btn-sm px-3">Filter</button>
                <a href="<?= e(url('admin/payments.php')) ?>" class="btn btn-light border btn-sm">Reset</a>
                <a href="<?= e(url('admin/payment_form.php')) ?>" class="btn btn-success btn-sm px-3">
                    <i class="bi bi-plus-lg me-1"></i>Record Payment
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Payments Table -->
<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Payment History (<?= $totalRows ?>)</h2>
        <span class="text-muted small">Page <?= $page ?> of <?= $totalPages ?></span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Tenant / Flat</th>
                        <th>Bill</th>
                        <th>Method &amp; Reference</th>
                        <th>Date</th>
                        <th>Amount</th>
                        <th>Status</th>
                        <th class="text-end pe-3">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($payments)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-5">No payment records found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($payments as $p): ?>
                            <?php
                            $billLabel = $p['bill_type'] === 'rent'
                                ? 'Rent (' . ($p['rent_month'] ? format_billing_period((int)$p['rent_month'], (int)$p['rent_year']) : '—') . ')'
                                : (($p['utility_category'] ?: 'Utility') . ' (' . ($p['util_month'] ? format_billing_period((int)$p['util_month'], (int)$p['util_year']) : '—') . ')');
                            ?>
                            <tr>
                                <td class="ps-3">
                                    <div class="fw-bold"><?= e($p['tenant_name']) ?></div>
                                    <small class="text-muted">Flat <?= e($p['unit_number'] ?: '—') ?></small>
                                </td>
                                <td>
                                    <div><?= e($billLabel) ?></div>
                                    <?php if (!empty($p['receipt_number'])): ?>
                                        <small class="text-primary fw-semibold"><?= e($p['receipt_number']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge bg-light text-dark border"><?= e(payment_method_label($p['payment_method'])) ?></span>
                                    <div class="text-muted" style="font-size: 0.74rem;"><?= e($p['transaction_id'] ?: '—') ?></div>
                                </td>
                                <td><?= e(format_date($p['payment_date'])) ?></td>
                                <td class="fw-bold"><?= e(format_money($p['amount'])) ?></td>
                                <td><?= status_badge($p['status']) ?></td>
                                <td class="text-end pe-3">
                                    <div class="d-inline-flex gap-1">
                                        <a href="<?= e(url('admin/payment_view.php?id=' . (int)$p['id'])) ?>" class="btn btn-sm btn-light border" title="View Payment">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        <?php if (!empty($p['receipt_id'])): ?>
                                            <a href="<?= e(url('receipts/receipt_view.php?id=' . (int)$p['receipt_id'])) ?>" class="btn btn-sm btn-outline-primary" title="View Receipt">
                                                <i class="bi bi-receipt"></i>
                                            </a>
                                            <a href="<?= e(url('receipts/receipt_pdf.php?id=' . (int)$p['receipt_id'])) ?>" class="btn btn-sm btn-outline-success" title="Download PDF">
                                                <i class="bi bi-file-earmark-pdf"></i>
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php if ($totalPages > 1): ?>
        <div class="card-footer bg-white border-0 py-3">
            <nav>
                <ul class="pagination pagination-sm justify-content-end mb-0">
                    <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                        <?php $qs = http_build_query(['q' => $search, 'bill_type' => $typeFilter, 'payment_method' => $methodFilter, 'status' => $statusFilter, 'from_date' => $fromDate, 'to_date' => $toDate, 'page' => $p]); ?>
                        <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                            <a class="page-link" href="<?= e(url('admin/payments.php?' . $qs)) ?>"><?= $p ?></a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
