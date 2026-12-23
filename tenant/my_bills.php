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

// Summary KPIs for this tenant
$rentKpiStmt = $pdo->prepare(
    "SELECT
        COALESCE(SUM(CASE WHEN status IN ('unpaid', 'partial', 'overdue') THEN (amount - paid_amount) ELSE 0 END), 0) AS due,
        SUM(CASE WHEN status = 'overdue' OR (status IN ('unpaid', 'partial') AND due_date < CURDATE()) THEN 1 ELSE 0 END) AS overdue_cnt
     FROM rent_bills
     WHERE tenant_id = :tid AND building_id = :bid"
);
$rentKpiStmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
$rentKpi = $rentKpiStmt->fetch() ?: ['due' => 0, 'overdue_cnt' => 0];

$utilKpiStmt = $pdo->prepare(
    "SELECT
        COALESCE(SUM(CASE WHEN status IN ('unpaid', 'partial', 'overdue') THEN (total_amount - paid_amount) ELSE 0 END), 0) AS due,
        SUM(CASE WHEN status = 'overdue' OR (status IN ('unpaid', 'partial') AND due_date < CURDATE()) THEN 1 ELSE 0 END) AS overdue_cnt
     FROM utility_bills
     WHERE tenant_id = :tid AND building_id = :bid"
);
$utilKpiStmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
$utilKpi = $utilKpiStmt->fetch() ?: ['due' => 0, 'overdue_cnt' => 0];

$unpaidRentTotal = (float)$rentKpi['due'];
$unpaidUtilTotal = (float)$utilKpi['due'];
$totalOutstanding = $unpaidRentTotal + $unpaidUtilTotal;
$overdueCount = (int)$rentKpi['overdue_cnt'] + (int)$utilKpi['overdue_cnt'];

// Filters
$monthFilter = trim((string)($_GET['month'] ?? ''));
$yearFilter = trim((string)($_GET['year'] ?? ''));
$categoryFilter = trim((string)($_GET['category'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));

$buildFilters = static function (string $alias, bool $isUtility) use ($tenantId, $buildingId, $monthFilter, $yearFilter, $categoryFilter, $statusFilter): array {
    $where = ["{$alias}.tenant_id = :tid", "{$alias}.building_id = :bid"];
    $params = [':tid' => $tenantId, ':bid' => $buildingId];

    if ($monthFilter !== '' && ctype_digit($monthFilter) && (int)$monthFilter >= 1 && (int)$monthFilter <= 12) {
        $where[] = "{$alias}.bill_month = :bm";
        $params[':bm'] = (int)$monthFilter;
    }
    if ($yearFilter !== '' && ctype_digit($yearFilter)) {
        $where[] = "{$alias}.bill_year = :by";
        $params[':by'] = (int)$yearFilter;
    }
    if ($isUtility && $categoryFilter !== '' && $categoryFilter !== 'rent') {
        $where[] = "{$alias}.utility_category = :ucat";
        $params[':ucat'] = $categoryFilter;
    }
    if ($statusFilter === 'overdue') {
        $where[] = "({$alias}.status = 'overdue' OR ({$alias}.status IN ('unpaid', 'partial') AND {$alias}.due_date < CURDATE()))";
    } elseif ($statusFilter === 'unpaid') {
        $where[] = "{$alias}.status = 'unpaid' AND {$alias}.due_date >= CURDATE()";
    } elseif (in_array($statusFilter, ['partial', 'paid'], true)) {
        $where[] = "{$alias}.status = :status";
        $params[':status'] = $statusFilter;
    }

    return [implode(' AND ', $where), $params];
};

$rentBills = [];
if ($categoryFilter === '' || $categoryFilter === 'rent') {
    [$rWhere, $rParams] = $buildFilters('rb', false);
    $rStmt = $pdo->prepare(
        "SELECT rb.*, un.unit_number
         FROM rent_bills rb
         INNER JOIN units un ON un.id = rb.unit_id
         WHERE $rWhere
         ORDER BY rb.bill_year DESC, rb.bill_month DESC"
    );
    $rStmt->execute($rParams);
    $rentBills = $rStmt->fetchAll();
}

$utilityBills = [];
if ($categoryFilter !== 'rent') {
    [$uWhere, $uParams] = $buildFilters('ub', true);
    $uStmt = $pdo->prepare(
        "SELECT ub.*, un.unit_number
         FROM utility_bills ub
         INNER JOIN units un ON un.id = ub.unit_id
         WHERE $uWhere
         ORDER BY ub.bill_year DESC, ub.bill_month DESC, ub.id DESC"
    );
    $uStmt->execute($uParams);
    $utilityBills = $uStmt->fetchAll();
}

$pageTitle = 'My Bills';
$pageHeading = 'My Bills';
$pageSubtitle = 'View your monthly rent invoices, utility bills, due dates, and outstanding balances';
$activePage = 'bills';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<!-- KPI Strip -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Total Outstanding</div>
                <div class="fs-4 fw-bold mt-1 <?= $totalOutstanding > 0 ? 'text-danger' : 'text-success' ?>"><?= e(format_money($totalOutstanding)) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Unpaid Rent</div>
                <div class="fs-4 fw-bold mt-1"><?= e(format_money($unpaidRentTotal)) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Unpaid Utilities</div>
                <div class="fs-4 fw-bold mt-1"><?= e(format_money($unpaidUtilTotal)) ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Overdue Bills</div>
                <div class="fs-3 fw-bold mt-1 <?= $overdueCount > 0 ? 'text-danger' : 'text-success' ?>"><?= $overdueCount ?></div>
            </div>
        </div>
    </div>
</div>

<!-- Filters -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <form method="get" action="<?= e(url('tenant/my_bills.php')) ?>" class="row g-2 align-items-end">
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="month">Month</label>
                <select id="month" name="month" class="form-select form-select-sm">
                    <option value="">All Months</option>
                    <?php for ($m = 1; $m <= 12; $m++): ?>
                        <option value="<?= $m ?>" <?= $monthFilter === (string)$m ? 'selected' : '' ?>><?= e(date('F', mktime(0, 0, 0, $m, 1))) ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="year">Year</label>
                <input type="number" id="year" name="year" class="form-control form-control-sm" value="<?= e($yearFilter) ?>" placeholder="YYYY">
            </div>
            <div class="col-6 col-md-3">
                <label class="form-label small fw-semibold mb-1" for="category">Category</label>
                <select id="category" name="category" class="form-select form-select-sm">
                    <option value="">All Categories (Rent &amp; Utilities)</option>
                    <option value="rent" <?= $categoryFilter === 'rent' ? 'selected' : '' ?>>Monthly Rent</option>
                    <?php foreach (utility_categories() as $cat): ?>
                        <option value="<?= e($cat) ?>" <?= $categoryFilter === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="status">Status</label>
                <select id="status" name="status" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="unpaid" <?= $statusFilter === 'unpaid' ? 'selected' : '' ?>>Unpaid</option>
                    <option value="overdue" <?= $statusFilter === 'overdue' ? 'selected' : '' ?>>Overdue</option>
                    <option value="partial" <?= $statusFilter === 'partial' ? 'selected' : '' ?>>Partial</option>
                    <option value="paid" <?= $statusFilter === 'paid' ? 'selected' : '' ?>>Paid</option>
                </select>
            </div>
            <div class="col-md-3 d-flex gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-primary btn-sm px-3">Filter</button>
                <a href="<?= e(url('tenant/my_bills.php')) ?>" class="btn btn-light border btn-sm">Reset</a>
            </div>
        </form>
    </div>
</div>

<?php if ($categoryFilter === '' || $categoryFilter === 'rent'): ?>
    <div class="card border-0 shadow-sm mb-4">
        <div class="card-header bg-white border-0 pt-3 pb-2">
            <h2 class="h6 fw-bold mb-0">Monthly Rent Bills (<?= count($rentBills) ?>)</h2>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3">Period</th>
                            <th>Flat</th>
                            <th>Issue Date</th>
                            <th>Due Date</th>
                            <th>Amount</th>
                            <th>Balance</th>
                            <th>Status</th>
                            <th class="text-end pe-3">Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($rentBills)): ?>
                            <tr><td colspan="8" class="text-center text-muted py-4">No rent bills found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($rentBills as $rb): ?>
                                <?php
                                $effStatus = effective_bill_status($rb['status'], $rb['due_date']);
                                $balance = max(0.0, (float)$rb['amount'] - (float)$rb['paid_amount']);
                                ?>
                                <tr class="<?= $effStatus === 'overdue' ? 'table-danger bg-opacity-10' : '' ?>">
                                    <td class="ps-3 fw-semibold"><?= e(format_billing_period((int)$rb['bill_month'], (int)$rb['bill_year'])) ?></td>
                                    <td>Flat <?= e($rb['unit_number']) ?></td>
                                    <td><?= e(format_date($rb['issue_date'] ?: $rb['created_at'])) ?></td>
                                    <td class="<?= $effStatus === 'overdue' ? 'text-danger fw-bold' : '' ?>"><?= e(format_date($rb['due_date'])) ?></td>
                                    <td class="fw-semibold"><?= e(format_money($rb['amount'])) ?></td>
                                    <td class="fw-bold"><?= e(format_money($balance)) ?></td>
                                    <td><?= status_badge($effStatus) ?></td>
                                    <td class="text-end pe-3">
                                        <a href="<?= e(url('tenant/bill_view.php?type=rent&id=' . (int)$rb['id'])) ?>" class="btn btn-sm btn-light border">
                                            <i class="bi bi-eye me-1"></i>View
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php if ($categoryFilter !== 'rent'): ?>
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white border-0 pt-3 pb-2">
            <h2 class="h6 fw-bold mb-0">Utility Bills (<?= count($utilityBills) ?>)</h2>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3">Period</th>
                            <th>Category</th>
                            <th>Issue Date</th>
                            <th>Due Date</th>
                            <th>Total</th>
                            <th>Balance</th>
                            <th>Status</th>
                            <th class="text-end pe-3">Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($utilityBills)): ?>
                            <tr><td colspan="8" class="text-center text-muted py-4">No utility bills found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($utilityBills as $ub): ?>
                                <?php
                                $effStatus = effective_bill_status($ub['status'], $ub['due_date']);
                                $balance = max(0.0, (float)$ub['total_amount'] - (float)$ub['paid_amount']);
                                ?>
                                <tr class="<?= $effStatus === 'overdue' ? 'table-danger bg-opacity-10' : '' ?>">
                                    <td class="ps-3 fw-semibold"><?= e(format_billing_period((int)$ub['bill_month'], (int)$ub['bill_year'])) ?></td>
                                    <td>
                                        <div class="fw-semibold"><?= e($ub['utility_category']) ?></div>
                                        <?php if (!empty($ub['bill_reference'])): ?>
                                            <small class="text-muted">Ref: <?= e($ub['bill_reference']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e(format_date($ub['issue_date'] ?: $ub['created_at'])) ?></td>
                                    <td class="<?= $effStatus === 'overdue' ? 'text-danger fw-bold' : '' ?>"><?= e(format_date($ub['due_date'])) ?></td>
                                    <td class="fw-semibold"><?= e(format_money($ub['total_amount'])) ?></td>
                                    <td class="fw-bold"><?= e(format_money($balance)) ?></td>
                                    <td><?= status_badge($effStatus) ?></td>
                                    <td class="text-end pe-3">
                                        <a href="<?= e(url('tenant/bill_view.php?type=utility&id=' . (int)$ub['id'])) ?>" class="btn btn-sm btn-light border">
                                            <i class="bi bi-eye me-1"></i>View
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php
require_once __DIR__ . '/../includes/footer.php';
