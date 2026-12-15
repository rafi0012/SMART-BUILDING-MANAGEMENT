<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();

// KPIs: This Month & This Year
$monthStart = date('Y-m-01');
$monthEnd = date('Y-m-t');
$yearStart = date('Y-01-01');
$yearEnd = date('Y-12-31');

$monthStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE building_id = :bid AND expense_date BETWEEN :s AND :e');
$monthStmt->execute([':bid' => $buildingId, ':s' => $monthStart, ':e' => $monthEnd]);
$monthTotal = (float)$monthStmt->fetchColumn();

$yearStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0), COUNT(*) FROM expenses WHERE building_id = :bid AND expense_date BETWEEN :s AND :e');
$yearStmt->execute([':bid' => $buildingId, ':s' => $yearStart, ':e' => $yearEnd]);
$yearRow = $yearStmt->fetch(PDO::FETCH_NUM) ?: [0, 0];
$yearTotal = (float)$yearRow[0];
$yearCount = (int)$yearRow[1];

// Monthly Chart (Last 6 months)
$sixMonthsStart = date('Y-m-01', strtotime('-5 months'));
$seriesStmt = $pdo->prepare(
    "SELECT DATE_FORMAT(expense_date, '%Y-%m') AS ym, COALESCE(SUM(amount), 0) AS total
     FROM expenses
     WHERE building_id = :bid AND expense_date >= :start_date
     GROUP BY ym"
);
$seriesStmt->execute([':bid' => $buildingId, ':start_date' => $sixMonthsStart]);
$seriesMap = [];
foreach ($seriesStmt->fetchAll() as $r) {
    $seriesMap[$r['ym']] = (float)$r['total'];
}
$monthLabels = [];
$monthAmounts = [];
for ($i = 5; $i >= 0; $i--) {
    $ts = strtotime("-{$i} months");
    $monthLabels[] = date('M Y', $ts);
    $monthAmounts[] = $seriesMap[date('Y-m', $ts)] ?? 0.0;
}

// Category Breakdown Chart (Current Year)
$catStmt = $pdo->prepare(
    'SELECT category, COALESCE(SUM(amount), 0) AS total
     FROM expenses
     WHERE building_id = :bid AND expense_date BETWEEN :s AND :e
     GROUP BY category
     ORDER BY total DESC'
);
$catStmt->execute([':bid' => $buildingId, ':s' => $yearStart, ':e' => $yearEnd]);
$catRows = $catStmt->fetchAll();
$catLabels = array_column($catRows, 'category');
$catAmounts = array_map(static fn($v) => (float)$v, array_column($catRows, 'total'));

// Search & Filters
$search = trim((string)($_GET['q'] ?? ''));
$categoryFilter = trim((string)($_GET['category'] ?? ''));
$fromDate = trim((string)($_GET['from_date'] ?? ''));
$toDate = trim((string)($_GET['to_date'] ?? ''));
$minAmount = trim((string)($_GET['min_amount'] ?? ''));
$maxAmount = trim((string)($_GET['max_amount'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;

$where = ['e.building_id = :bid'];
$params = [':bid' => $buildingId];

if ($search !== '') {
    $where[] = '(e.title LIKE :q1 OR e.vendor_name LIKE :q2 OR e.description LIKE :q3)';
    $like = '%' . $search . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
}
if ($categoryFilter !== '') {
    $where[] = 'e.category = :cat';
    $params[':cat'] = $categoryFilter;
}
if ($fromDate !== '' && strtotime($fromDate) !== false) {
    $where[] = 'e.expense_date >= :fdate';
    $params[':fdate'] = $fromDate;
}
if ($toDate !== '' && strtotime($toDate) !== false) {
    $where[] = 'e.expense_date <= :tdate';
    $params[':tdate'] = $toDate;
}
if ($minAmount !== '' && is_numeric($minAmount)) {
    $where[] = 'e.amount >= :mina';
    $params[':mina'] = (float)$minAmount;
}
if ($maxAmount !== '' && is_numeric($maxAmount)) {
    $where[] = 'e.amount <= :maxa';
    $params[':maxa'] = (float)$maxAmount;
}

$whereSql = implode(' AND ', $where);

$countStmt = $pdo->prepare("SELECT COUNT(*), COALESCE(SUM(e.amount), 0) FROM expenses e WHERE $whereSql");
$countStmt->execute($params);
$cntRow = $countStmt->fetch(PDO::FETCH_NUM) ?: [0, 0];
$totalRows = (int)$cntRow[0];
$filteredTotal = (float)$cntRow[1];

$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listStmt = $pdo->prepare(
    "SELECT e.*, u.name AS recorder_name
     FROM expenses e
     LEFT JOIN users u ON u.id = e.recorded_by
     WHERE $whereSql
     ORDER BY e.expense_date DESC, e.id DESC
     LIMIT :lim OFFSET :off"
);
foreach ($params as $k => $v) {
    $listStmt->bindValue($k, $v);
}
$listStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':off', $offset, PDO::PARAM_INT);
$listStmt->execute();
$expenses = $listStmt->fetchAll();

$pageTitle = 'Expense Management';
$pageHeading = 'Expense Management';
$pageSubtitle = 'Track building operational costs, receipts, and monthly category breakdowns';
$activePage = 'expenses';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<!-- KPI Strip -->
<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">This Month (<?= date('M Y') ?>)</div>
                <div class="fs-3 fw-bold mt-1 text-primary"><?= e(format_money($monthTotal)) ?></div>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Year-to-Date (<?= date('Y') ?>)</div>
                <div class="fs-3 fw-bold mt-1 text-danger"><?= e(format_money($yearTotal)) ?></div>
                <small class="text-muted"><?= $yearCount ?> recorded entries</small>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Filtered Total</div>
                <div class="fs-3 fw-bold mt-1"><?= e(format_money($filteredTotal)) ?></div>
                <small class="text-muted"><?= $totalRows ?> matching records</small>
            </div>
        </div>
    </div>
</div>

<!-- Charts Row -->
<div class="row g-4 mb-4">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 pt-3 pb-0">
                <h2 class="h6 fw-bold mb-0">Monthly Expense Summary (6 Months)</h2>
            </div>
            <div class="card-body">
                <div style="height: 240px;">
                    <canvas id="monthlyExpenseChart"></canvas>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-header bg-white border-0 pt-3 pb-0">
                <h2 class="h6 fw-bold mb-0">Category Breakdown (<?= date('Y') ?>)</h2>
            </div>
            <div class="card-body">
                <?php if (empty($catLabels)): ?>
                    <p class="text-muted small mb-0">No expenses recorded for <?= date('Y') ?> yet.</p>
                <?php else: ?>
                    <div style="height: 240px;">
                        <canvas id="categoryExpenseChart"></canvas>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Filters -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <form method="get" action="<?= e(url('admin/expenses.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-1" for="q">Search</label>
                <input type="text" id="q" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Title, paid to, notes...">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="category">Category</label>
                <select id="category" name="category" class="form-select form-select-sm">
                    <option value="">All Categories</option>
                    <?php foreach (expense_categories() as $cat): ?>
                        <option value="<?= e($cat) ?>" <?= $categoryFilter === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="from_date">From Date</label>
                <input type="date" id="from_date" name="from_date" class="form-control form-control-sm" value="<?= e($fromDate) ?>">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="to_date">To Date</label>
                <input type="date" id="to_date" name="to_date" class="form-control form-control-sm" value="<?= e($toDate) ?>">
            </div>
            <div class="col-6 col-md-3 d-flex flex-wrap gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-primary btn-sm px-3">Filter</button>
                <a href="<?= e(url('admin/expenses.php')) ?>" class="btn btn-light border btn-sm">Reset</a>
                <a href="<?= e(url('admin/expense_form.php')) ?>" class="btn btn-success btn-sm px-3">
                    <i class="bi bi-plus-lg me-1"></i>Add Expense
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Expenses Table -->
<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Expense History (<?= $totalRows ?>)</h2>
        <span class="text-muted small">Page <?= $page ?> of <?= $totalPages ?></span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Expense Title</th>
                        <th>Category</th>
                        <th>Paid To</th>
                        <th>Method</th>
                        <th>Date</th>
                        <th>Amount</th>
                        <th class="text-end pe-3">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($expenses)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-5">No expense records match your filters.</td></tr>
                    <?php else: ?>
                        <?php foreach ($expenses as $ex): ?>
                            <tr>
                                <td class="ps-3">
                                    <a href="<?= e(url('admin/expense_view.php?id=' . (int)$ex['id'])) ?>" class="fw-bold text-decoration-none">
                                        <?= e($ex['title']) ?>
                                    </a>
                                    <?php if (!empty($ex['receipt_path'])): ?>
                                        <span class="badge bg-light text-dark border ms-1"><i class="bi bi-paperclip"></i> Receipt</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($ex['category']) ?></td>
                                <td><?= e($ex['vendor_name'] ?: '—') ?></td>
                                <td><span class="badge bg-light text-dark border text-uppercase"><?= e($ex['payment_method']) ?></span></td>
                                <td><?= e(format_date($ex['expense_date'])) ?></td>
                                <td class="fw-bold text-danger"><?= e(format_money($ex['amount'])) ?></td>
                                <td class="text-end pe-3">
                                    <div class="d-inline-flex gap-1">
                                        <a href="<?= e(url('admin/expense_view.php?id=' . (int)$ex['id'])) ?>" class="btn btn-sm btn-light border" title="View">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        <a href="<?= e(url('admin/expense_form.php?id=' . (int)$ex['id'])) ?>" class="btn btn-sm btn-light border" title="Edit">
                                            <i class="bi bi-pencil"></i>
                                        </a>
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
                        <?php $qs = http_build_query(['q' => $search, 'category' => $categoryFilter, 'from_date' => $fromDate, 'to_date' => $toDate, 'min_amount' => $minAmount, 'max_amount' => $maxAmount, 'page' => $p]); ?>
                        <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                            <a class="page-link" href="<?= e(url('admin/expenses.php?' . $qs)) ?>"><?= $p ?></a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<?php
$mLabelsJson = json_encode($monthLabels, JSON_THROW_ON_ERROR);
$mAmountsJson = json_encode($monthAmounts, JSON_THROW_ON_ERROR);
$cLabelsJson = json_encode($catLabels, JSON_THROW_ON_ERROR);
$cAmountsJson = json_encode($catAmounts, JSON_THROW_ON_ERROR);

$pageScripts = <<<HTML
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (typeof Chart === 'undefined') return;

    const mCtx = document.getElementById('monthlyExpenseChart');
    if (mCtx) {
        new Chart(mCtx, {
            type: 'bar',
            data: {
                labels: {$mLabelsJson},
                datasets: [{
                    label: 'Monthly Expenses (BDT)',
                    data: {$mAmountsJson},
                    backgroundColor: 'rgba(99, 102, 241, 0.82)',
                    borderRadius: 6,
                    maxBarThickness: 36
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: { y: { beginAtZero: true } }
            }
        });
    }

    const cCtx = document.getElementById('categoryExpenseChart');
    if (cCtx) {
        new Chart(cCtx, {
            type: 'doughnut',
            data: {
                labels: {$cLabelsJson},
                datasets: [{
                    data: {$cAmountsJson},
                    backgroundColor: ['#4f46e5', '#10b981', '#f59e0b', '#ef4444', '#06b6d4', '#8b5cf6', '#64748b', '#ec4899', '#14b8a6']
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { position: 'right' } }
            }
        });
    }
});
</script>
HTML;

require_once __DIR__ . '/../includes/footer.php';
