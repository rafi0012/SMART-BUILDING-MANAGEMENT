<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$categories = utility_categories();

/**
 * Map category + amount into the 4 component columns so total_amount (STORED) matches.
 */
function utility_component_amounts(string $category, float $amount): array
{
    $fmt = number_format($amount, 2, '.', '');
    return match ($category) {
        'Gas Bill'         => [$fmt, '0.00', '0.00', '0.00'],
        'Water Bill'       => ['0.00', $fmt, '0.00', '0.00'],
        'Electricity Bill' => ['0.00', '0.00', $fmt, '0.00'],
        default            => ['0.00', '0.00', '0.00', $fmt],
    };
}

// Handle Multi-Tenant Bulk Generate Utility Bills POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk_generate') {
    require_csrf();

    $category = trim((string)($_POST['utility_category'] ?? ''));
    $bMonth = (int)($_POST['bill_month'] ?? date('n'));
    $bYear = (int)($_POST['bill_year'] ?? date('Y'));
    $amountRaw = trim((string)($_POST['amount'] ?? '0'));
    $issueDate = trim((string)($_POST['issue_date'] ?? date('Y-m-d')));
    $dueDate = trim((string)($_POST['due_date'] ?? ''));
    $descr = trim((string)($_POST['other_description'] ?? ''));
    $billRef = trim((string)($_POST['bill_reference'] ?? ''));
    $selectedTenantIds = array_values(array_filter(array_map('intval', (array)($_POST['tenant_ids'] ?? [])), static fn($v) => $v > 0));

    if (!in_array($category, $categories, true)) {
        set_flash('danger', 'Invalid utility category.');
        redirect('admin/utility_bills.php');
    }
    if ($bMonth < 1 || $bMonth > 12 || $bYear < 2000 || $bYear > 2100) {
        set_flash('danger', 'Invalid billing month or year.');
        redirect('admin/utility_bills.php');
    }
    if ($amountRaw === '' || !is_numeric($amountRaw) || (float)$amountRaw <= 0) {
        set_flash('danger', 'Bill amount must be a positive number.');
        redirect('admin/utility_bills.php');
    }
    if ($issueDate === '' || strtotime($issueDate) === false || $dueDate === '' || strtotime($dueDate) === false || $dueDate < $issueDate) {
        set_flash('danger', 'Valid issue date and due date (on or after issue date) are required.');
        redirect('admin/utility_bills.php');
    }
    if (empty($selectedTenantIds)) {
        set_flash('warning', 'Please select at least one active tenant.');
        redirect('admin/utility_bills.php');
    }

    try {
        $pdo->beginTransaction();

        $inPlaceholders = implode(',', array_fill(0, count($selectedTenantIds), '?'));
        $tStmt = $pdo->prepare(
            "SELECT t.id AS tenant_id, t.user_id, t.unit_id, un.unit_number
             FROM tenants t
             INNER JOIN units un ON un.id = t.unit_id
             WHERE t.building_id = ? AND t.status = 'active' AND t.unit_id IS NOT NULL AND t.id IN ($inPlaceholders)"
        );
        $tStmt->execute(array_merge([$buildingId], $selectedTenantIds));
        $targets = $tStmt->fetchAll();

        $refVal = $billRef !== '' ? $billRef : null;
        [$gasAmt, $waterAmt, $elecAmt, $otherAmt] = utility_component_amounts($category, (float)$amountRaw);

        $dupNoRef = $pdo->prepare(
            'SELECT id FROM utility_bills
             WHERE tenant_id = :tid AND utility_category = :cat AND bill_month = :m AND bill_year = :y AND bill_reference IS NULL
             LIMIT 1'
        );
        $dupWithRef = $pdo->prepare(
            'SELECT id FROM utility_bills
             WHERE tenant_id = :tid AND utility_category = :cat AND bill_month = :m AND bill_year = :y AND bill_reference = :ref
             LIMIT 1'
        );

        $ins = $pdo->prepare(
            "INSERT INTO utility_bills
                (building_id, unit_id, tenant_id, bill_month, bill_year, utility_category, issue_date,
                 gas_amount, water_amount, electricity_amount, other_amount, other_description, bill_reference,
                 paid_amount, due_date, status, created_by)
             VALUES
                (:bid, :uid, :tid, :m, :y, :cat, :idate, :gas, :water, :elec, :other, :descr, :ref,
                 0.00, :ddate, 'unpaid', :creator)"
        );

        $createdCount = 0;
        $skippedCount = 0;

        foreach ($targets as $row) {
            if ($refVal === null) {
                $dupNoRef->execute([':tid' => (int)$row['tenant_id'], ':cat' => $category, ':m' => $bMonth, ':y' => $bYear]);
                if ($dupNoRef->fetch()) {
                    $skippedCount++;
                    continue;
                }
            } else {
                $dupWithRef->execute([':tid' => (int)$row['tenant_id'], ':cat' => $category, ':m' => $bMonth, ':y' => $bYear, ':ref' => $refVal]);
                if ($dupWithRef->fetch()) {
                    $skippedCount++;
                    continue;
                }
            }

            $ins->execute([
                ':bid'     => $buildingId,
                ':uid'     => (int)$row['unit_id'],
                ':tid'     => (int)$row['tenant_id'],
                ':m'       => $bMonth,
                ':y'       => $bYear,
                ':cat'     => $category,
                ':idate'   => $issueDate,
                ':gas'     => $gasAmt,
                ':water'   => $waterAmt,
                ':elec'    => $elecAmt,
                ':other'   => $otherAmt,
                ':descr'   => $descr !== '' ? $descr : null,
                ':ref'     => $refVal,
                ':ddate'   => $dueDate,
                ':creator' => $user['id'],
            ]);
            $newBillId = (int)$pdo->lastInsertId();

            create_notification(
                $buildingId,
                (int)$row['user_id'],
                'new_bill',
                'New ' . $category . ': ' . format_billing_period($bMonth, $bYear),
                $category . ' for Flat ' . $row['unit_number'] . ' (' . format_money((float)$amountRaw) . ') is due on ' . format_date($dueDate) . '.',
                'tenant/bill_view.php?type=utility&id=' . $newBillId
            );
            $createdCount++;
        }

        $pdo->commit();
        set_flash('success', sprintf('%s generation complete: %d bill(s) created, %d skipped (duplicate).', $category, $createdCount, $skippedCount));
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Bulk utility generation error: ' . $e->getMessage());
        set_flash('danger', 'Failed to generate utility bills.');
    }

    redirect('admin/utility_bills.php?month=' . $bMonth . '&year=' . $bYear);
}

// KPIs
$kpiStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total_cnt,
        SUM(CASE WHEN status = 'unpaid' AND due_date >= CURDATE() THEN 1 ELSE 0 END) AS unpaid_cnt,
        SUM(CASE WHEN status = 'overdue' OR (status IN ('unpaid', 'partial') AND due_date < CURDATE()) THEN 1 ELSE 0 END) AS overdue_cnt,
        COALESCE(SUM(CASE WHEN status IN ('unpaid', 'partial', 'overdue') THEN (total_amount - paid_amount) ELSE 0 END), 0) AS outstanding_amt
     FROM utility_bills
     WHERE building_id = :bid"
);
$kpiStmt->execute([':bid' => $buildingId]);
$kpis = $kpiStmt->fetch() ?: ['total_cnt' => 0, 'unpaid_cnt' => 0, 'overdue_cnt' => 0, 'outstanding_amt' => 0];

// Active tenants for bulk modal
$actTenantsStmt = $pdo->prepare(
    "SELECT t.id AS tenant_id, u.name, un.unit_number
     FROM tenants t
     INNER JOIN users u ON u.id = t.user_id
     INNER JOIN units un ON un.id = t.unit_id
     WHERE t.building_id = :bid AND t.status = 'active' AND t.unit_id IS NOT NULL
     ORDER BY un.unit_number ASC"
);
$actTenantsStmt->execute([':bid' => $buildingId]);
$activeTenants = $actTenantsStmt->fetchAll();

// Filters
$search = trim((string)($_GET['q'] ?? ''));
$categoryFilter = trim((string)($_GET['category'] ?? ''));
$monthFilter = trim((string)($_GET['month'] ?? ''));
$yearFilter = trim((string)($_GET['year'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;

$where = ['ub.building_id = :bid'];
$params = [':bid' => $buildingId];

if ($search !== '') {
    $where[] = '(u.name LIKE :q1 OR un.unit_number LIKE :q2 OR ub.bill_reference LIKE :q3 OR ub.other_description LIKE :q4)';
    $like = '%' . $search . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
    $params[':q4'] = $like;
}
if ($categoryFilter !== '') {
    $where[] = 'ub.utility_category = :cat';
    $params[':cat'] = $categoryFilter;
}
if ($monthFilter !== '' && ctype_digit($monthFilter) && (int)$monthFilter >= 1 && (int)$monthFilter <= 12) {
    $where[] = 'ub.bill_month = :bm';
    $params[':bm'] = (int)$monthFilter;
}
if ($yearFilter !== '' && ctype_digit($yearFilter)) {
    $where[] = 'ub.bill_year = :by';
    $params[':by'] = (int)$yearFilter;
}
if ($statusFilter === 'overdue') {
    $where[] = "(ub.status = 'overdue' OR (ub.status IN ('unpaid', 'partial') AND ub.due_date < CURDATE()))";
} elseif ($statusFilter === 'unpaid') {
    $where[] = "ub.status = 'unpaid' AND ub.due_date >= CURDATE()";
} elseif (in_array($statusFilter, ['partial', 'paid'], true)) {
    $where[] = 'ub.status = :status';
    $params[':status'] = $statusFilter;
}

$whereSql = implode(' AND ', $where);

$countStmt = $pdo->prepare(
    "SELECT COUNT(*)
     FROM utility_bills ub
     INNER JOIN tenants t ON t.id = ub.tenant_id
     INNER JOIN users u ON u.id = t.user_id
     INNER JOIN units un ON un.id = ub.unit_id
     WHERE $whereSql"
);
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listStmt = $pdo->prepare(
    "SELECT ub.*, u.name AS tenant_name, un.unit_number
     FROM utility_bills ub
     INNER JOIN tenants t ON t.id = ub.tenant_id
     INNER JOIN users u ON u.id = t.user_id
     INNER JOIN units un ON un.id = ub.unit_id
     WHERE $whereSql
     ORDER BY ub.bill_year DESC, ub.bill_month DESC, un.unit_number ASC, ub.id DESC
     LIMIT :lim OFFSET :off"
);
foreach ($params as $k => $v) {
    $listStmt->bindValue($k, $v);
}
$listStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':off', $offset, PDO::PARAM_INT);
$listStmt->execute();
$bills = $listStmt->fetchAll();

$pageTitle = 'Utility Bill Management';
$pageHeading = 'Utility Bill Management';
$pageSubtitle = 'Manage Gas, Water, Electricity, Internet, and Other monthly utility invoices';
$activePage = 'utility_bills';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<!-- KPI Strip -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Total Utility Bills</div>
                <div class="fs-3 fw-bold mt-1"><?= (int)$kpis['total_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Unpaid (Current)</div>
                <div class="fs-3 fw-bold mt-1 text-warning"><?= (int)$kpis['unpaid_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Overdue</div>
                <div class="fs-3 fw-bold mt-1 text-danger"><?= (int)$kpis['overdue_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Total Outstanding</div>
                <div class="fs-4 fw-bold mt-1 text-danger"><?= e(format_money($kpis['outstanding_amt'])) ?></div>
            </div>
        </div>
    </div>
</div>

<!-- Filters & Actions -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <form method="get" action="<?= e(url('admin/utility_bills.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-2">
                <label class="form-label small fw-semibold mb-1" for="q">Search</label>
                <input type="text" id="q" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Tenant, flat, ref...">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="category">Category</label>
                <select id="category" name="category" class="form-select form-select-sm">
                    <option value="">All Categories</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= e($cat) ?>" <?= $categoryFilter === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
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
                <label class="form-label small fw-semibold mb-1" for="status">Status</label>
                <select id="status" name="status" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="unpaid" <?= $statusFilter === 'unpaid' ? 'selected' : '' ?>>Unpaid</option>
                    <option value="overdue" <?= $statusFilter === 'overdue' ? 'selected' : '' ?>>Overdue</option>
                    <option value="partial" <?= $statusFilter === 'partial' ? 'selected' : '' ?>>Partial</option>
                    <option value="paid" <?= $statusFilter === 'paid' ? 'selected' : '' ?>>Paid</option>
                </select>
            </div>
            <div class="col-md-4 d-flex flex-wrap gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-primary btn-sm px-3">Filter</button>
                <a href="<?= e(url('admin/utility_bills.php')) ?>" class="btn btn-light border btn-sm">Reset</a>
                <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#bulkUtilityModal">
                    <i class="bi bi-layers me-1"></i>Multi-Tenant
                </button>
                <a href="<?= e(url('admin/utility_bill_form.php')) ?>" class="btn btn-success btn-sm px-3">
                    <i class="bi bi-plus-lg me-1"></i>New Bill
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Utility Bills Table -->
<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Utility Bills (<?= $totalRows ?>)</h2>
        <span class="text-muted small">Page <?= $page ?> of <?= $totalPages ?></span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Tenant / Flat</th>
                        <th>Category &amp; Ref</th>
                        <th>Period</th>
                        <th>Amount</th>
                        <th>Due Date</th>
                        <th>Status</th>
                        <th class="text-end pe-3">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($bills)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-5">No utility bills found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($bills as $b): ?>
                            <?php
                            $effStatus = effective_bill_status($b['status'], $b['due_date']);
                            $canEdit = ((float)$b['paid_amount'] <= 0 && $b['status'] !== 'paid');
                            ?>
                            <tr>
                                <td class="ps-3">
                                    <div class="fw-bold"><?= e($b['tenant_name']) ?></div>
                                    <small class="text-muted">Flat <?= e($b['unit_number']) ?></small>
                                </td>
                                <td>
                                    <div class="fw-semibold"><?= e($b['utility_category']) ?></div>
                                    <?php if (!empty($b['bill_reference'])): ?>
                                        <small class="text-muted">Ref: <?= e($b['bill_reference']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><?= e(format_billing_period((int)$b['bill_month'], (int)$b['bill_year'])) ?></td>
                                <td class="fw-bold"><?= e(format_money($b['total_amount'])) ?></td>
                                <td><?= e(format_date($b['due_date'])) ?></td>
                                <td><?= status_badge($effStatus) ?></td>
                                <td class="text-end pe-3">
                                    <div class="d-inline-flex gap-1">
                                        <a href="<?= e(url('admin/utility_bill_view.php?id=' . (int)$b['id'])) ?>" class="btn btn-sm btn-light border" title="View Details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        <?php if ($canEdit): ?>
                                            <a href="<?= e(url('admin/utility_bill_form.php?id=' . (int)$b['id'])) ?>" class="btn btn-sm btn-light border" title="Edit Bill">
                                                <i class="bi bi-pencil"></i>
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
                        <?php $qs = http_build_query(['q' => $search, 'category' => $categoryFilter, 'month' => $monthFilter, 'year' => $yearFilter, 'status' => $statusFilter, 'page' => $p]); ?>
                        <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                            <a class="page-link" href="<?= e(url('admin/utility_bills.php?' . $qs)) ?>"><?= $p ?></a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<!-- Multi-Tenant Bulk Utility Modal -->
<div class="modal fade" id="bulkUtilityModal" tabindex="-1" aria-labelledby="bulkUtilityModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <form method="post" action="<?= e(url('admin/utility_bills.php')) ?>" class="modal-content" onsubmit="return confirm('Generate utility bills for the selected tenants?');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="bulk_generate">
            <div class="modal-header">
                <h2 class="modal-title h6 fw-bold" id="bulkUtilityModalLabel">Generate Utility Bills for Multiple Tenants</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label for="bu_cat" class="form-label small fw-semibold">Utility Category</label>
                        <select id="bu_cat" name="utility_category" class="form-select" required>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= e($cat) ?>"><?= e($cat) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="bu_month" class="form-label small fw-semibold">Billing Month</label>
                        <select id="bu_month" name="bill_month" class="form-select" required>
                            <?php for ($m = 1; $m <= 12; $m++): ?>
                                <option value="<?= $m ?>" <?= (int)date('n') === $m ? 'selected' : '' ?>><?= e(date('F', mktime(0, 0, 0, $m, 1))) ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label for="bu_year" class="form-label small fw-semibold">Billing Year</label>
                        <input type="number" id="bu_year" name="bill_year" class="form-control" value="<?= date('Y') ?>" min="2000" max="2100" required>
                    </div>
                    <div class="col-md-4">
                        <label for="bu_amount" class="form-label small fw-semibold">Amount per Tenant (<?= e(CURRENCY_SYMBOL) ?>)</label>
                        <input type="number" step="0.01" min="0.01" id="bu_amount" name="amount" class="form-control" required>
                    </div>
                    <div class="col-md-4">
                        <label for="bu_issue" class="form-label small fw-semibold">Issue Date</label>
                        <input type="date" id="bu_issue" name="issue_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="col-md-4">
                        <label for="bu_due" class="form-label small fw-semibold">Due Date</label>
                        <input type="date" id="bu_due" name="due_date" class="form-control" value="<?= date('Y-m-15') ?>" required>
                    </div>
                    <div class="col-md-6">
                        <label for="bu_ref" class="form-label small fw-semibold">Optional Reference (Batch/Meter)</label>
                        <input type="text" id="bu_ref" name="bill_reference" class="form-control" placeholder="Leave blank for standard monthly bill">
                    </div>
                    <div class="col-md-6">
                        <label for="bu_desc" class="form-label small fw-semibold">Description (Optional)</label>
                        <input type="text" id="bu_desc" name="other_description" class="form-control" placeholder="e.g. Shared building water charge">
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold">Select Active Tenants</label>
                        <div class="border rounded-3 p-2 bg-light" style="max-height: 180px; overflow-y: auto;">
                            <?php foreach ($activeTenants as $at): ?>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="tenant_ids[]" value="<?= (int)$at['tenant_id'] ?>" id="bu_t_<?= (int)$at['tenant_id'] ?>" checked>
                                    <label class="form-check-label small" for="bu_t_<?= (int)$at['tenant_id'] ?>">
                                        <?= e($at['name']) ?> (Flat <?= e($at['unit_number']) ?>)
                                    </label>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light border btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary btn-sm px-3">Generate Selected Bills</button>
            </div>
        </form>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
