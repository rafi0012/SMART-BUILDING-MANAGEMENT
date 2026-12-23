<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();

// Handle Bulk Generate Monthly Rent Bills POST
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk_generate') {
    require_csrf();

    $bMonth = (int)($_POST['bill_month'] ?? date('n'));
    $bYear = (int)($_POST['bill_year'] ?? date('Y'));
    $issueDate = trim((string)($_POST['issue_date'] ?? date('Y-m-d')));
    $dueDate = trim((string)($_POST['due_date'] ?? ''));
    $notes = trim((string)($_POST['notes'] ?? ''));

    if ($bMonth < 1 || $bMonth > 12 || $bYear < 2000 || $bYear > 2100) {
        set_flash('danger', 'Invalid billing month or year.');
        redirect('admin/rent_bills.php');
    }
    if ($issueDate === '' || strtotime($issueDate) === false || $dueDate === '' || strtotime($dueDate) === false) {
        set_flash('danger', 'Valid issue date and due date are required.');
        redirect('admin/rent_bills.php');
    }
    if ($dueDate < $issueDate) {
        set_flash('danger', 'Due date cannot be earlier than issue date.');
        redirect('admin/rent_bills.php');
    }

    try {
        $pdo->beginTransaction();

        $eligibleStmt = $pdo->prepare(
            "SELECT t.id AS tenant_id, t.user_id, t.unit_id, un.unit_number, un.monthly_rent
             FROM tenants t
             INNER JOIN units un ON un.id = t.unit_id
             WHERE t.building_id = :bid AND t.status = 'active' AND t.unit_id IS NOT NULL"
        );
        $eligibleStmt->execute([':bid' => $buildingId]);
        $eligible = $eligibleStmt->fetchAll();

        $dupStmt = $pdo->prepare(
            'SELECT id FROM rent_bills WHERE tenant_id = :tid AND bill_month = :m AND bill_year = :y LIMIT 1'
        );
        $insStmt = $pdo->prepare(
            "INSERT INTO rent_bills
                (building_id, unit_id, tenant_id, bill_month, bill_year, issue_date,
                 base_rent, discount_amount, adjustment_amount, late_fee, amount, paid_amount, due_date, status, notes, created_by)
             VALUES
                (:bid, :uid, :tid, :m, :y, :idate, :base, 0.00, 0.00, 0.00, :amt, 0.00, :ddate, 'unpaid', :notes, :creator)"
        );

        $createdCount = 0;
        $skippedCount = 0;

        foreach ($eligible as $row) {
            $dupStmt->execute([':tid' => (int)$row['tenant_id'], ':m' => $bMonth, ':y' => $bYear]);
            if ($dupStmt->fetch()) {
                $skippedCount++;
                continue;
            }

            $rentAmt = number_format((float)$row['monthly_rent'], 2, '.', '');
            $insStmt->execute([
                ':bid'     => $buildingId,
                ':uid'     => (int)$row['unit_id'],
                ':tid'     => (int)$row['tenant_id'],
                ':m'       => $bMonth,
                ':y'       => $bYear,
                ':idate'   => $issueDate,
                ':base'    => $rentAmt,
                ':amt'     => $rentAmt,
                ':ddate'   => $dueDate,
                ':notes'   => $notes !== '' ? $notes : null,
                ':creator' => $user['id'],
            ]);
            $newBillId = (int)$pdo->lastInsertId();

            create_notification(
                $buildingId,
                (int)$row['user_id'],
                'new_bill',
                'New Rent Bill: ' . format_billing_period($bMonth, $bYear),
                'Rent bill for Flat ' . $row['unit_number'] . ' (' . format_money($rentAmt) . ') is due on ' . format_date($dueDate) . '.',
                'tenant/bill_view.php?type=rent&id=' . $newBillId
            );
            $createdCount++;
        }

        $pdo->commit();
        set_flash(
            'success',
            sprintf(
                'Bulk generation complete for %s: %d bill(s) created, %d skipped (already billed).',
                format_billing_period($bMonth, $bYear),
                $createdCount,
                $skippedCount
            )
        );
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Bulk rent generation error: ' . $e->getMessage());
        set_flash('danger', 'Failed to generate bulk rent bills.');
    }

    redirect('admin/rent_bills.php?month=' . $bMonth . '&year=' . $bYear);
}

// KPIs
$kpiStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total_cnt,
        SUM(CASE WHEN status = 'unpaid' AND due_date >= CURDATE() THEN 1 ELSE 0 END) AS unpaid_cnt,
        SUM(CASE WHEN status = 'overdue' OR (status IN ('unpaid', 'partial') AND due_date < CURDATE()) THEN 1 ELSE 0 END) AS overdue_cnt,
        COALESCE(SUM(CASE WHEN status IN ('unpaid', 'partial', 'overdue') THEN (amount - paid_amount) ELSE 0 END), 0) AS outstanding_amt
     FROM rent_bills
     WHERE building_id = :bid"
);
$kpiStmt->execute([':bid' => $buildingId]);
$kpis = $kpiStmt->fetch() ?: ['total_cnt' => 0, 'unpaid_cnt' => 0, 'overdue_cnt' => 0, 'outstanding_amt' => 0];

// Filters
$search = trim((string)($_GET['q'] ?? ''));
$monthFilter = trim((string)($_GET['month'] ?? ''));
$yearFilter = trim((string)($_GET['year'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;

$where = ['rb.building_id = :bid'];
$params = [':bid' => $buildingId];

if ($search !== '') {
    $where[] = '(u.name LIKE :q1 OR un.unit_number LIKE :q2 OR rb.notes LIKE :q3)';
    $like = '%' . $search . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
}
if ($monthFilter !== '' && ctype_digit($monthFilter) && (int)$monthFilter >= 1 && (int)$monthFilter <= 12) {
    $where[] = 'rb.bill_month = :bm';
    $params[':bm'] = (int)$monthFilter;
}
if ($yearFilter !== '' && ctype_digit($yearFilter)) {
    $where[] = 'rb.bill_year = :by';
    $params[':by'] = (int)$yearFilter;
}
if ($statusFilter === 'overdue') {
    $where[] = "(rb.status = 'overdue' OR (rb.status IN ('unpaid', 'partial') AND rb.due_date < CURDATE()))";
} elseif ($statusFilter === 'unpaid') {
    $where[] = "rb.status = 'unpaid' AND rb.due_date >= CURDATE()";
} elseif (in_array($statusFilter, ['partial', 'paid'], true)) {
    $where[] = 'rb.status = :status';
    $params[':status'] = $statusFilter;
}

$whereSql = implode(' AND ', $where);

$countStmt = $pdo->prepare(
    "SELECT COUNT(*)
     FROM rent_bills rb
     INNER JOIN tenants t ON t.id = rb.tenant_id
     INNER JOIN users u ON u.id = t.user_id
     INNER JOIN units un ON un.id = rb.unit_id
     WHERE $whereSql"
);
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listStmt = $pdo->prepare(
    "SELECT rb.*, u.name AS tenant_name, un.unit_number
     FROM rent_bills rb
     INNER JOIN tenants t ON t.id = rb.tenant_id
     INNER JOIN users u ON u.id = t.user_id
     INNER JOIN units un ON un.id = rb.unit_id
     WHERE $whereSql
     ORDER BY rb.bill_year DESC, rb.bill_month DESC, un.unit_number ASC
     LIMIT :lim OFFSET :off"
);
foreach ($params as $k => $v) {
    $listStmt->bindValue($k, $v);
}
$listStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':off', $offset, PDO::PARAM_INT);
$listStmt->execute();
$bills = $listStmt->fetchAll();

$pageTitle = 'Monthly Rent Management';
$pageHeading = 'Monthly Rent Bills';
$pageSubtitle = 'Generate monthly rent invoices, adjust fees, and track unpaid or overdue balances';
$activePage = 'rent_bills';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<!-- KPI Strip -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Total Rent Bills</div>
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
        <form method="get" action="<?= e(url('admin/rent_bills.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-1" for="q">Search</label>
                <input type="text" id="q" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Tenant name, flat, notes...">
            </div>
            <div class="col-4 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="month">Month</label>
                <select id="month" name="month" class="form-select form-select-sm">
                    <option value="">All Months</option>
                    <?php for ($m = 1; $m <= 12; $m++): ?>
                        <option value="<?= $m ?>" <?= $monthFilter === (string)$m ? 'selected' : '' ?>><?= e(date('F', mktime(0, 0, 0, $m, 1))) ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="col-4 col-md-1">
                <label class="form-label small fw-semibold mb-1" for="year">Year</label>
                <input type="number" id="year" name="year" class="form-control form-control-sm" value="<?= e($yearFilter) ?>" placeholder="YYYY">
            </div>
            <div class="col-4 col-md-2">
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
                <a href="<?= e(url('admin/rent_bills.php')) ?>" class="btn btn-light border btn-sm">Reset</a>
                <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#bulkRentModal">
                    <i class="bi bi-layers me-1"></i>Bulk Generate
                </button>
                <a href="<?= e(url('admin/rent_bill_form.php')) ?>" class="btn btn-success btn-sm px-3">
                    <i class="bi bi-plus-lg me-1"></i>New Bill
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Rent Bills Table -->
<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Rent Bills (<?= $totalRows ?>)</h2>
        <span class="text-muted small">Page <?= $page ?> of <?= $totalPages ?></span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Tenant / Flat</th>
                        <th>Period</th>
                        <th>Base Rent</th>
                        <th>Final Amount</th>
                        <th>Due Date</th>
                        <th>Status</th>
                        <th class="text-end pe-3">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($bills)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-5">No rent bills found.</td></tr>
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
                                <td class="fw-semibold"><?= e(format_billing_period((int)$b['bill_month'], (int)$b['bill_year'])) ?></td>
                                <td><?= e(format_money($b['base_rent'] > 0 ? $b['base_rent'] : $b['amount'])) ?></td>
                                <td class="fw-bold"><?= e(format_money($b['amount'])) ?></td>
                                <td><?= e(format_date($b['due_date'])) ?></td>
                                <td><?= status_badge($effStatus) ?></td>
                                <td class="text-end pe-3">
                                    <div class="d-inline-flex gap-1">
                                        <a href="<?= e(url('admin/rent_bill_view.php?id=' . (int)$b['id'])) ?>" class="btn btn-sm btn-light border" title="View Details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        <?php if ($canEdit): ?>
                                            <a href="<?= e(url('admin/rent_bill_form.php?id=' . (int)$b['id'])) ?>" class="btn btn-sm btn-light border" title="Edit Bill">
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
                        <?php $qs = http_build_query(['q' => $search, 'month' => $monthFilter, 'year' => $yearFilter, 'status' => $statusFilter, 'page' => $p]); ?>
                        <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                            <a class="page-link" href="<?= e(url('admin/rent_bills.php?' . $qs)) ?>"><?= $p ?></a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<!-- Bulk Generate Modal -->
<div class="modal fade" id="bulkRentModal" tabindex="-1" aria-labelledby="bulkRentModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <form method="post" action="<?= e(url('admin/rent_bills.php')) ?>" class="modal-content" onsubmit="return confirm('Generate monthly rent bills for all eligible active tenants? Existing bills for the same period will be skipped.');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="bulk_generate">
            <div class="modal-header">
                <h2 class="modal-title h6 fw-bold" id="bulkRentModalLabel">Bulk Generate Monthly Rent Bills</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted">Automatically retrieves each active tenant's assigned flat monthly rent and creates unpaid bills (duplicates are safely skipped).</p>
                <div class="row g-3">
                    <div class="col-6">
                        <label for="bulk_month" class="form-label small fw-semibold">Billing Month</label>
                        <select id="bulk_month" name="bill_month" class="form-select" required>
                            <?php for ($m = 1; $m <= 12; $m++): ?>
                                <option value="<?= $m ?>" <?= (int)date('n') === $m ? 'selected' : '' ?>><?= e(date('F', mktime(0, 0, 0, $m, 1))) ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="col-6">
                        <label for="bulk_year" class="form-label small fw-semibold">Billing Year</label>
                        <input type="number" id="bulk_year" name="bill_year" class="form-control" value="<?= date('Y') ?>" min="2000" max="2100" required>
                    </div>
                    <div class="col-6">
                        <label for="bulk_issue" class="form-label small fw-semibold">Issue Date</label>
                        <input type="date" id="bulk_issue" name="issue_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="col-6">
                        <label for="bulk_due" class="form-label small fw-semibold">Due Date</label>
                        <input type="date" id="bulk_due" name="due_date" class="form-control" value="<?= date('Y-m-10') ?>" required>
                    </div>
                    <div class="col-12">
                        <label for="bulk_notes" class="form-label small fw-semibold">Notes (Optional)</label>
                        <input type="text" id="bulk_notes" name="notes" class="form-control" placeholder="e.g. Monthly residential rent invoice">
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light border btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary btn-sm px-3">Generate All Bills</button>
            </div>
        </form>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
