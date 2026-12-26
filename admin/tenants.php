<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();
$currentQs = !empty($_GET) ? '?' . http_build_query($_GET) : '';

// Handle Safe Deactivate / Archive POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $action = (string)($_POST['action'] ?? '');
    $tenantId = (int)($_POST['tenant_id'] ?? 0);

    if ($tenantId > 0 && in_array($action, ['deactivate', 'archive'], true)) {
        $targetStatus = $action === 'archive' ? 'former' : 'inactive';

        try {
            $pdo->beginTransaction();

            $tStmt = $pdo->prepare(
                'SELECT t.id, t.user_id, t.unit_id, t.move_out_date, u.name
                 FROM tenants t
                 INNER JOIN users u ON u.id = t.user_id
                 WHERE t.id = :tid AND t.building_id = :bid
                 LIMIT 1 FOR UPDATE'
            );
            $tStmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
            $tenant = $tStmt->fetch();

            if (!$tenant) {
                $pdo->rollBack();
                set_flash('danger', 'Tenant not found.');
                redirect('admin/tenants.php' . $currentQs);
            }

            $moveOutDate = $tenant['move_out_date'];
            if ($targetStatus === 'former' && empty($moveOutDate)) {
                $moveOutDate = date('Y-m-d');
            }

            // Update tenant status (and detach active flat occupancy)
            $updTenant = $pdo->prepare(
                'UPDATE tenants
                 SET status = :status, move_out_date = :move_out
                 WHERE id = :tid AND building_id = :bid'
            );
            $updTenant->execute([
                ':status'   => $targetStatus,
                ':move_out' => $moveOutDate,
                ':tid'      => $tenantId,
                ':bid'      => $buildingId,
            ]);

            // Disable login access on user account safely
            $updUser = $pdo->prepare("UPDATE users SET status = 'inactive' WHERE id = :uid");
            $updUser->execute([':uid' => (int)$tenant['user_id']]);

            // Free the flat if no other active tenant occupies it
            if (!empty($tenant['unit_id'])) {
                $unitId = (int)$tenant['unit_id'];
                $otherActive = $pdo->prepare(
                    "SELECT COUNT(*) FROM tenants WHERE unit_id = :unit_id AND building_id = :bid AND status = 'active'"
                );
                $otherActive->execute([':unit_id' => $unitId, ':bid' => $buildingId]);
                if ((int)$otherActive->fetchColumn() === 0) {
                    $freeUnit = $pdo->prepare(
                        "UPDATE units SET status = 'vacant' WHERE id = :unit_id AND building_id = :bid AND status = 'occupied'"
                    );
                    $freeUnit->execute([':unit_id' => $unitId, ':bid' => $buildingId]);
                }
            }

            $pdo->commit();
            $label = $targetStatus === 'former' ? 'archived as Former' : 'marked Inactive';
            set_flash('success', 'Tenant ' . $tenant['name'] . ' has been safely ' . $label . ' and their login disabled.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Tenant deactivate error: ' . $e->getMessage());
            set_flash('danger', 'Could not update tenant status. Please try again.');
        }
    }

    redirect('admin/tenants.php' . $currentQs);
}

// Summary KPIs
$kpiStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_cnt,
        SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END) AS inactive_cnt,
        SUM(CASE WHEN status = 'former' THEN 1 ELSE 0 END) AS former_cnt
     FROM tenants
     WHERE building_id = :bid"
);
$kpiStmt->execute([':bid' => $buildingId]);
$kpis = $kpiStmt->fetch() ?: ['total' => 0, 'active_cnt' => 0, 'inactive_cnt' => 0, 'former_cnt' => 0];

// Search & Filter parameters
$search = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$unitFilter = trim((string)($_GET['unit_id'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;

$where = ['t.building_id = :bid'];
$params = [':bid' => $buildingId];

if ($search !== '') {
    $where[] = '(u.name LIKE :q1 OR u.email LIKE :q2 OR u.phone LIKE :q3 OR t.nid_number LIKE :q4 OR un.unit_number LIKE :q5)';
    $like = '%' . $search . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
    $params[':q4'] = $like;
    $params[':q5'] = $like;
}

if (in_array($statusFilter, ['active', 'inactive', 'former'], true)) {
    $where[] = 't.status = :status';
    $params[':status'] = $statusFilter;
}

if ($unitFilter !== '' && ctype_digit($unitFilter)) {
    $where[] = 't.unit_id = :unit_id';
    $params[':unit_id'] = (int)$unitFilter;
}

$whereSql = implode(' AND ', $where);

// Units for filter dropdown
$unitsStmt = $pdo->prepare('SELECT id, unit_number FROM units WHERE building_id = :bid ORDER BY floor_number ASC, unit_number ASC');
$unitsStmt->execute([':bid' => $buildingId]);
$allUnits = $unitsStmt->fetchAll();

// Count matching rows
$countSql = "SELECT COUNT(*)
             FROM tenants t
             INNER JOIN users u ON u.id = t.user_id
             LEFT JOIN units un ON un.id = t.unit_id
             WHERE $whereSql";
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listSql = "SELECT t.id, t.nid_number, t.move_in_date, t.move_out_date, t.status,
                   u.name, u.email, u.phone, u.status AS account_status,
                   un.id AS unit_id, un.unit_number, un.monthly_rent
            FROM tenants t
            INNER JOIN users u ON u.id = t.user_id
            LEFT JOIN units un ON un.id = t.unit_id
            WHERE $whereSql
            ORDER BY FIELD(t.status, 'active', 'inactive', 'former'), u.name ASC
            LIMIT :lim OFFSET :off";
$listStmt = $pdo->prepare($listSql);
foreach ($params as $k => $v) {
    $listStmt->bindValue($k, $v);
}
$listStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':off', $offset, PDO::PARAM_INT);
$listStmt->execute();
$tenants = $listStmt->fetchAll();

$pageTitle = 'Tenant Management';
$pageHeading = 'Tenant Management';
$pageSubtitle = 'Manage resident profiles, flat assignments, and tenant portal login accounts';
$activePage = 'tenants';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<!-- KPI Strip -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Total Tenants</div>
                <div class="fs-3 fw-bold mt-1"><?= (int)$kpis['total'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Active</div>
                <div class="fs-3 fw-bold mt-1 text-success"><?= (int)$kpis['active_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Inactive</div>
                <div class="fs-3 fw-bold mt-1 text-secondary"><?= (int)$kpis['inactive_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Former</div>
                <div class="fs-3 fw-bold mt-1 text-dark"><?= (int)$kpis['former_cnt'] ?></div>
            </div>
        </div>
    </div>
</div>

<!-- Search, Filters & Add Button -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <form method="get" action="<?= e(url('admin/tenants.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label small fw-semibold mb-1" for="tenantSearch">Search Tenants</label>
                <div class="input-group input-group-sm">
                    <span class="input-group-text bg-light"><i class="bi bi-search"></i></span>
                    <input type="text" id="tenantSearch" name="q" class="form-control" value="<?= e($search) ?>" placeholder="Name, email, phone, NID, flat...">
                </div>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="statusFilter">Status</label>
                <select id="statusFilter" name="status" class="form-select form-select-sm">
                    <option value="">All Statuses</option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                    <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    <option value="former" <?= $statusFilter === 'former' ? 'selected' : '' ?>>Former</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="unitFilter">Flat</label>
                <select id="unitFilter" name="unit_id" class="form-select form-select-sm">
                    <option value="">All Flats</option>
                    <?php foreach ($allUnits as $u): ?>
                        <option value="<?= (int)$u['id'] ?>" <?= $unitFilter === (string)$u['id'] ? 'selected' : '' ?>>
                            Flat <?= e($u['unit_number']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4 d-flex flex-wrap gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-primary btn-sm px-3"><i class="bi bi-funnel me-1"></i>Filter</button>
                <a href="<?= e(url('admin/tenants.php')) ?>" class="btn btn-light border btn-sm">Reset</a>
                <a href="<?= e(url('admin/tenant_form.php')) ?>" class="btn btn-success btn-sm px-3">
                    <i class="bi bi-person-plus-fill me-1"></i>Add Tenant
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Tenants Table -->
<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">All Tenants (<?= $totalRows ?>)</h2>
        <span class="text-muted small">Page <?= $page ?> of <?= $totalPages ?></span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Tenant</th>
                        <th>Phone &amp; NID</th>
                        <th>Assigned Flat</th>
                        <th>Move-in</th>
                        <th>Status</th>
                        <th class="text-end pe-3">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($tenants)): ?>
                        <tr>
                            <td colspan="6" class="text-center text-muted py-5">No tenants match your search criteria.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($tenants as $t): ?>
                            <tr>
                                <td class="ps-3">
                                    <a href="<?= e(url('admin/tenant_view.php?id=' . (int)$t['id'])) ?>" class="fw-bold text-decoration-none">
                                        <?= e($t['name']) ?>
                                    </a>
                                    <div class="text-muted" style="font-size: 0.76rem;"><?= e($t['email']) ?></div>
                                </td>
                                <td>
                                    <div><?= e($t['phone']) ?></div>
                                    <small class="text-muted">NID: <?= e($t['nid_number']) ?></small>
                                </td>
                                <td>
                                    <?php if (!empty($t['unit_id'])): ?>
                                        <a href="<?= e(url('admin/flat_view.php?id=' . (int)$t['unit_id'])) ?>" class="fw-semibold text-decoration-none">
                                            Flat <?= e($t['unit_number']) ?>
                                        </a>
                                        <div class="text-muted" style="font-size: 0.75rem;"><?= e(format_money($t['monthly_rent'])) ?>/mo</div>
                                    <?php else: ?>
                                        <span class="text-muted">Unassigned</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div><?= e(format_date($t['move_in_date'])) ?></div>
                                    <?php if (!empty($t['move_out_date'])): ?>
                                        <small class="text-muted">Out: <?= e(format_date($t['move_out_date'])) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><?= status_badge($t['status']) ?></td>
                                <td class="text-end pe-3">
                                    <div class="d-inline-flex gap-1">
                                        <a href="<?= e(url('admin/tenant_view.php?id=' . (int)$t['id'])) ?>" class="btn btn-sm btn-light border" title="View Tenant">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        <a href="<?= e(url('admin/tenant_form.php?id=' . (int)$t['id'])) ?>" class="btn btn-sm btn-light border" title="Edit Tenant">
                                            <i class="bi bi-pencil"></i>
                                        </a>
                                        <?php if ($t['status'] === 'active'): ?>
                                            <form method="post" action="<?= e(url('admin/tenants.php' . $currentQs)) ?>" class="d-inline" onsubmit="return confirm('Deactivate <?= e($t['name']) ?>? Their login will be disabled and their flat marked vacant.');">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="tenant_id" value="<?= (int)$t['id'] ?>">
                                                <input type="hidden" name="action" value="deactivate">
                                                <button type="submit" class="btn btn-sm btn-outline-warning text-dark" title="Deactivate Tenant">
                                                    <i class="bi bi-pause-circle"></i>
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if ($t['status'] !== 'former'): ?>
                                            <form method="post" action="<?= e(url('admin/tenants.php' . $currentQs)) ?>" class="d-inline" onsubmit="return confirm('Archive <?= e($t['name']) ?> as a Former tenant? Financial history will be preserved.');">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="tenant_id" value="<?= (int)$t['id'] ?>">
                                                <input type="hidden" name="action" value="archive">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Archive as Former">
                                                    <i class="bi bi-archive"></i>
                                                </button>
                                            </form>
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
            <nav aria-label="Tenants pagination">
                <ul class="pagination pagination-sm justify-content-end mb-0">
                    <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                        <?php
                        $qs = http_build_query(array_filter([
                            'q'       => $search,
                            'status'  => $statusFilter,
                            'unit_id' => $unitFilter,
                            'page'    => $p,
                        ], static fn($v) => $v !== '' && $v !== null));
                        ?>
                        <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                            <a class="page-link" href="<?= e(url('admin/tenants.php?' . $qs)) ?>"><?= $p ?></a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
