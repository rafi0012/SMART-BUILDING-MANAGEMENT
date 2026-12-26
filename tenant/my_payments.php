<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('tenant');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$tenantId = (int)($user['tenant_id'] ?? 0);

if ($tenantId <= 0) {
    http_response_code(403);
    exit('Tenant profile not found.');
}

// KPIs strictly scoped to this tenant
$paidStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(amount), 0) FROM payments WHERE tenant_id = :tid AND building_id = :bid AND status = 'approved'"
);
$paidStmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
$totalPaid = (float)$paidStmt->fetchColumn();

$rentDueStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(CASE WHEN status IN ('unpaid', 'partial', 'overdue') THEN (amount - paid_amount) ELSE 0 END), 0)
     FROM rent_bills WHERE tenant_id = :tid AND building_id = :bid"
);
$rentDueStmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
$rentDue = (float)$rentDueStmt->fetchColumn();

$utilDueStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(CASE WHEN status IN ('unpaid', 'partial', 'overdue') THEN (total_amount - paid_amount) ELSE 0 END), 0)
     FROM utility_bills WHERE tenant_id = :tid AND building_id = :bid"
);
$utilDueStmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
$utilDue = (float)$utilDueStmt->fetchColumn();
$remainingDues = $rentDue + $utilDue;

// Filters
$typeFilter = trim((string)($_GET['bill_type'] ?? ''));
$methodFilter = trim((string)($_GET['payment_method'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));

$where = ['p.tenant_id = :tid', 'p.building_id = :bid'];
$params = [':tid' => $tenantId, ':bid' => $buildingId];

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

$whereSql = implode(' AND ', $where);

$payStmt = $pdo->prepare(
    "SELECT p.*, r.id AS receipt_id, r.receipt_number,
            rb.bill_month AS rent_month, rb.bill_year AS rent_year,
            ub.bill_month AS util_month, ub.bill_year AS util_year, ub.utility_category
     FROM payments p
     LEFT JOIN receipts r ON r.payment_id = p.id
     LEFT JOIN rent_bills rb ON rb.id = p.rent_bill_id
     LEFT JOIN utility_bills ub ON ub.id = p.utility_bill_id
     WHERE $whereSql
     ORDER BY p.payment_date DESC, p.id DESC"
);
$payStmt->execute($params);
$payments = $payStmt->fetchAll();

// Summary of tenant's rent & utility bills (paid, partial, unpaid)
$billsStmt = $pdo->prepare(
    "(SELECT 'rent' AS bill_type, id, 'Monthly Rent' AS category, bill_month, bill_year, amount AS total_amt, paid_amount, due_date, status
      FROM rent_bills WHERE tenant_id = :tid1 AND building_id = :bid1)
     UNION ALL
     (SELECT 'utility' AS bill_type, id, utility_category AS category, bill_month, bill_year, total_amount AS total_amt, paid_amount, due_date, status
      FROM utility_bills WHERE tenant_id = :tid2 AND building_id = :bid2)
     ORDER BY bill_year DESC, bill_month DESC
     LIMIT 12"
);
$billsStmt->execute([':tid1' => $tenantId, ':bid1' => $buildingId, ':tid2' => $tenantId, ':bid2' => $buildingId]);
$recentBills = $billsStmt->fetchAll();

$pageTitle = 'My Payments & Receipts';
$pageHeading = 'My Payments & Digital Receipts';
$pageSubtitle = 'Track your approved payments, remaining dues, and download PDF receipts';
$activePage = 'payments';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<!-- KPI Strip -->
<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Total Paid (Approved)</div>
                <div class="fs-3 fw-bold mt-1 text-success"><?= e(format_money($totalPaid)) ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Remaining Dues</div>
                <div class="fs-3 fw-bold mt-1 <?= $remainingDues > 0 ? 'text-danger' : 'text-success' ?>"><?= e(format_money($remainingDues)) ?></div>
                <small class="text-muted">Rent: <?= e(format_money($rentDue)) ?> &middot; Util: <?= e(format_money($utilDue)) ?></small>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Payment Transactions</div>
                <div class="fs-3 fw-bold mt-1"><?= count($payments) ?></div>
            </div>
        </div>
    </div>
</div>

<!-- Filter Bar -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <form method="get" action="<?= e(url('tenant/my_payments.php')) ?>" class="row g-2 align-items-end">
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold mb-1" for="bill_type">Bill Type</label>
                <select id="bill_type" name="bill_type" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="rent" <?= $typeFilter === 'rent' ? 'selected' : '' ?>>Rent</option>
                    <option value="utility" <?= $typeFilter === 'utility' ? 'selected' : '' ?>>Utility</option>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold mb-1" for="payment_method">Method</label>
                <select id="payment_method" name="payment_method" class="form-select form-select-sm">
                    <option value="">All Methods</option>
                    <?php foreach (payment_methods() as $k => $lbl): ?>
                        <option value="<?= e($k) ?>" <?= $methodFilter === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold mb-1" for="status">Status</label>
                <select id="status" name="status" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="approved" <?= $statusFilter === 'approved' ? 'selected' : '' ?>>Approved</option>
                    <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Pending</option>
                    <option value="rejected" <?= $statusFilter === 'rejected' ? 'selected' : '' ?>>Rejected</option>
                </select>
            </div>
            <div class="col-6 col-md-3 d-flex gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-primary btn-sm px-3">Filter</button>
                <a href="<?= e(url('tenant/my_payments.php')) ?>" class="btn btn-light border btn-sm">Reset</a>
            </div>
        </form>
    </div>
</div>

<!-- Payment History Table -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-header bg-white border-0 pt-3 pb-2">
        <h2 class="h6 fw-bold mb-0">My Payment History (<?= count($payments) ?>)</h2>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Bill &amp; Period</th>
                        <th>Method &amp; Ref</th>
                        <th>Date</th>
                        <th>Amount</th>
                        <th>Receipt</th>
                        <th>Status</th>
                        <th class="text-end pe-3">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($payments)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-5">No payments recorded yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($payments as $p): ?>
                            <?php
                            $label = $p['bill_type'] === 'rent'
                                ? 'Rent (' . ($p['rent_month'] ? format_billing_period((int)$p['rent_month'], (int)$p['rent_year']) : '—') . ')'
                                : (($p['utility_category'] ?: 'Utility') . ' (' . ($p['util_month'] ? format_billing_period((int)$p['util_month'], (int)$p['util_year']) : '—') . ')');
                            ?>
                            <tr>
                                <td class="ps-3 fw-semibold"><?= e($label) ?></td>
                                <td>
                                    <span class="badge bg-light text-dark border"><?= e(payment_method_label($p['payment_method'])) ?></span>
                                    <div class="text-muted" style="font-size: 0.74rem;"><?= e($p['transaction_id'] ?: '—') ?></div>
                                </td>
                                <td><?= e(format_date($p['payment_date'])) ?></td>
                                <td class="fw-bold"><?= e(format_money($p['amount'])) ?></td>
                                <td>
                                    <?php if (!empty($p['receipt_number'])): ?>
                                        <span class="text-primary fw-semibold"><?= e($p['receipt_number']) ?></span>
                                    <?php else: ?>
                                        <span class="text-muted">—</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= status_badge($p['status']) ?></td>
                                <td class="text-end pe-3">
                                    <div class="d-inline-flex gap-1">
                                        <a href="<?= e(url('tenant/payment_details.php?id=' . (int)$p['id'])) ?>" class="btn btn-sm btn-light border" title="Payment Details">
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
</div>

<!-- Bills Payment Status Summary -->
<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Bill Payment Status Summary</h2>
        <a href="<?= e(url('tenant/my_bills.php')) ?>" class="btn btn-sm btn-outline-primary">Full Bills View</a>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Category</th>
                        <th>Period</th>
                        <th>Total</th>
                        <th>Paid</th>
                        <th>Remaining</th>
                        <th class="pe-3">Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($recentBills)): ?>
                        <tr><td colspan="6" class="text-center text-muted py-4">No bills available.</td></tr>
                    <?php else: ?>
                        <?php foreach ($recentBills as $b): ?>
                            <?php
                            $rem = max(0.0, (float)$b['total_amt'] - (float)$b['paid_amount']);
                            $eff = effective_bill_status($b['status'], $b['due_date']);
                            ?>
                            <tr>
                                <td class="ps-3 fw-semibold"><?= e($b['category']) ?></td>
                                <td><?= e(format_billing_period((int)$b['bill_month'], (int)$b['bill_year'])) ?></td>
                                <td><?= e(format_money($b['total_amt'])) ?></td>
                                <td class="text-success"><?= e(format_money($b['paid_amount'])) ?></td>
                                <td class="fw-bold <?= $rem > 0 ? 'text-danger' : 'text-success' ?>"><?= e(format_money($rem)) ?></td>
                                <td class="pe-3"><?= status_badge($eff) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
