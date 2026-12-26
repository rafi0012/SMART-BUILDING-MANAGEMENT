<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();
$currentQs = !empty($_GET) ? '?' . http_build_query($_GET) : '';

// Handle Safe Deactivate / Reactivate POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $action = (string)($_POST['action'] ?? '');
    $unitId = (int)($_POST['unit_id'] ?? 0);

    if ($unitId > 0 && in_array($action, ['deactivate', 'activate', 'maintenance'], true)) {
        $unitStmt = $pdo->prepare('SELECT id, unit_number, status FROM units WHERE id = :id AND building_id = :bid LIMIT 1');
        $unitStmt->execute([':id' => $unitId, ':bid' => $buildingId]);
        $unit = $unitStmt->fetch();

        if (!$unit) {
            set_flash('danger', 'Flat not found.');
            redirect('admin/flats.php' . $currentQs);
        }

        // Check for active tenant occupying this flat
        $activeTenantStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM tenants WHERE unit_id = :uid AND building_id = :bid AND status = 'active'"
        );
        $activeTenantStmt->execute([':uid' => $unitId, ':bid' => $buildingId]);
        $hasActiveTenant = (int)$activeTenantStmt->fetchColumn() > 0;

        if ($action === 'deactivate') {
            if ($hasActiveTenant) {
                set_flash('danger', 'Cannot deactivate Flat ' . $unit['unit_number'] . ' while an active tenant is assigned. Reassign or deactivate the tenant first.');
            } else {
                $upd = $pdo->prepare("UPDATE units SET status = 'inactive' WHERE id = :id AND building_id = :bid");
                $upd->execute([':id' => $unitId, ':bid' => $buildingId]);
                set_flash('success', 'Flat ' . $unit['unit_number'] . ' has been safely deactivated.');
            }
        } elseif ($action === 'activate') {
            $newStatus = $hasActiveTenant ? 'occupied' : 'vacant';
            $upd = $pdo->prepare('UPDATE units SET status = :status WHERE id = :id AND building_id = :bid');
            $upd->execute([':status' => $newStatus, ':id' => $unitId, ':bid' => $buildingId]);
            set_flash('success', 'Flat ' . $unit['unit_number'] . ' is now marked as ' . ucfirst($newStatus) . '.');
        } elseif ($action === 'maintenance') {
            if ($hasActiveTenant) {
                set_flash('warning', 'Flat ' . $unit['unit_number'] . ' currently has an active tenant. Move out or reassign the tenant before setting maintenance mode.');
            } else {
                $upd = $pdo->prepare("UPDATE units SET status = 'maintenance' WHERE id = :id AND building_id = :bid");
                $upd->execute([':id' => $unitId, ':bid' => $buildingId]);
                set_flash('success', 'Flat ' . $unit['unit_number'] . ' moved to Maintenance status.');
            }
        }
    }

    redirect('admin/flats.php' . $currentQs);
}

// Summary KPI counts
$kpiStmt = $pdo->prepare(
    "SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN status = 'occupied' THEN 1 ELSE 0 END) AS occupied,
        SUM(CASE WHEN status = 'vacant' THEN 1 ELSE 0 END) AS vacant,
        SUM(CASE WHEN status = 'maintenance' THEN 1 ELSE 0 END) AS maintenance,
        SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END) AS inactive
     FROM units
     WHERE building_id = :bid"
);
$kpiStmt->execute([':bid' => $buildingId]);
$kpis = $kpiStmt->fetch() ?: ['total' => 0, 'occupied' => 0, 'vacant' => 0, 'maintenance' => 0, 'inactive' => 0];

// Search & Filter parameters
$search = trim((string)($_GET['q'] ?? ''));
$statusFilter = trim((string)($_GET['status'] ?? ''));
$floorFilter = trim((string)($_GET['floor'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;

$where = ['un.building_id = :bid'];
$params = [':bid' => $buildingId];

if ($search !== '') {
    $where[] = '(un.unit_number LIKE :q1 OR un.notes LIKE :q2 OR u.name LIKE :q3)';
    $like = '%' . $search . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
}

if (in_array($statusFilter, ['vacant', 'occupied', 'maintenance', 'inactive'], true)) {
    $where[] = 'un.status = :status';
    $params[':status'] = $statusFilter;
}

if ($floorFilter !== '' && ctype_digit($floorFilter)) {
    $where[] = 'un.floor_number = :floor';
    $params[':floor'] = (int)$floorFilter;
}

$whereSql = implode(' AND ', $where);

// Available floors for filter dropdown
$floorStmt = $pdo->prepare('SELECT DISTINCT floor_number FROM units WHERE building_id = :bid ORDER BY floor_number ASC');
$floorStmt->execute([':bid' => $buildingId]);
$floors = $floorStmt->fetchAll(PDO::FETCH_COLUMN);

// Total matching rows for pagination
$countSql = "SELECT COUNT(DISTINCT un.id)
             FROM units un
             LEFT JOIN tenants t ON t.unit_id = un.id AND t.status = 'active'
             LEFT JOIN users u ON u.id = t.user_id
             WHERE $whereSql";
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listSql = "SELECT un.id, un.unit_number, un.floor_number, un.size_sqft, un.bedrooms, un.bathrooms,
                   un.monthly_rent, un.status, un.notes,
                   t.id AS tenant_id, u.name AS tenant_name, u.phone AS tenant_phone
            FROM units un
            LEFT JOIN tenants t ON t.unit_id = un.id AND t.status = 'active'
            LEFT JOIN users u ON u.id = t.user_id
            WHERE $whereSql
            ORDER BY un.floor_number ASC, un.unit_number ASC
            LIMIT :lim OFFSET :off";
$listStmt = $pdo->prepare($listSql);
foreach ($params as $k => $v) {
    $listStmt->bindValue($k, $v);
}
$listStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':off', $offset, PDO::PARAM_INT);
$listStmt->execute();
$flats = $listStmt->fetchAll();

$pageTitle = 'Flat Management';
$pageHeading = 'Flat Management';
$pageSubtitle = 'Manage apartments, monthly rent rates, occupancy status, and resident assignments';
$activePage = 'flats';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<!-- KPI Strip -->
<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Total Flats</div>
                <div class="fs-3 fw-bold mt-1"><?= (int)$kpis['total'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Occupied</div>
                <div class="fs-3 fw-bold mt-1 text-primary"><?= (int)$kpis['occupied'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Vacant</div>
                <div class="fs-3 fw-bold mt-1 text-info"><?= (int)$kpis['vacant'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Maintenance / Inactive</div>
                <div class="fs-3 fw-bold mt-1 text-secondary"><?= (int)$kpis['maintenance'] + (int)$kpis['inactive'] ?></div>
            </div>
        </div>
    </div>
</div>

<!-- Search, Filters & Add Button -->
<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <form method="get" action="<?= e(url('admin/flats.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-4">
                <label class="form-label small fw-semibold mb-1" for="flatSearch">Search Flats</label>
                <div class="input-group input-group-sm">
                    <span class="input-group-text bg-light"><i class="bi bi-search"></i></span>
                    <input type="text" id="flatSearch" name="q" class="form-control" value="<?= e($search) ?>" placeholder="Flat no., tenant name, description...">
                </div>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="statusFilter">Status</label>
                <select id="statusFilter" name="status" class="form-select form-select-sm">
                    <option value="">All Statuses</option>
                    <option value="occupied" <?= $statusFilter === 'occupied' ? 'selected' : '' ?>>Occupied</option>
                    <option value="vacant" <?= $statusFilter === 'vacant' ? 'selected' : '' ?>>Vacant</option>
                    <option value="maintenance" <?= $statusFilter === 'maintenance' ? 'selected' : '' ?>>Maintenance</option>
                    <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="floorFilter">Floor</label>
                <select id="floorFilter" name="floor" class="form-select form-select-sm">
                    <option value="">All Floors</option>
                    <?php foreach ($floors as $fl): ?>
                        <option value="<?= (int)$fl ?>" <?= $floorFilter === (string)$fl ? 'selected' : '' ?>>Floor <?= (int)$fl ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4 d-flex flex-wrap gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-primary btn-sm px-3"><i class="bi bi-funnel me-1"></i>Filter</button>
                <a href="<?= e(url('admin/flats.php')) ?>" class="btn btn-light border btn-sm">Reset</a>
                <a href="<?= e(url('admin/flat_form.php')) ?>" class="btn btn-success btn-sm px-3">
                    <i class="bi bi-plus-lg me-1"></i>Add Flat
                </a>
            </div>
        </form>
    </div>
</div>

<!-- Flats Table -->
<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">All Flats (<?= $totalRows ?>)</h2>
        <span class="text-muted small">Page <?= $page ?> of <?= $totalPages ?></span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Flat No.</th>
                        <th>Floor &amp; Size</th>
                        <th>Rooms</th>
                        <th>Monthly Rent</th>
                        <th>Current Tenant</th>
                        <th>Status</th>
                        <th class="text-end pe-3">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($flats)): ?>
                        <tr>
                            <td colspan="7" class="text-center text-muted py-5">No flats match your search criteria.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($flats as $flat): ?>
                            <tr>
                                <td class="ps-3">
                                    <a href="<?= e(url('admin/flat_view.php?id=' . (int)$flat['id'])) ?>" class="fw-bold text-decoration-none">
                                        Flat <?= e($flat['unit_number']) ?>
                                    </a>
                                    <?php if (!empty($flat['notes'])): ?>
                                        <div class="text-muted text-truncate" style="max-width: 200px; font-size: 0.75rem;"><?= e($flat['notes']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div>Floor <?= (int)$flat['floor_number'] ?></div>
                                    <small class="text-muted"><?= (int)$flat['size_sqft'] ?> sq ft</small>
                                </td>
                                <td><?= (int)$flat['bedrooms'] ?> Bed &middot; <?= (int)$flat['bathrooms'] ?> Bath</td>
                                <td class="fw-semibold"><?= e(format_money($flat['monthly_rent'])) ?></td>
                                <td>
                                    <?php if (!empty($flat['tenant_id'])): ?>
                                        <a href="<?= e(url('admin/tenant_view.php?id=' . (int)$flat['tenant_id'])) ?>" class="fw-semibold text-decoration-none">
                                            <?= e($flat['tenant_name']) ?>
                                        </a>
                                        <div class="text-muted" style="font-size: 0.75rem;"><?= e($flat['tenant_phone']) ?></div>
                                    <?php else: ?>
                                        <span class="text-muted">— Unoccupied —</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= status_badge($flat['status']) ?></td>
                                <td class="text-end pe-3">
                                    <div class="d-inline-flex gap-1">
                                        <a href="<?= e(url('admin/flat_view.php?id=' . (int)$flat['id'])) ?>" class="btn btn-sm btn-light border" title="View Details">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        <a href="<?= e(url('admin/flat_form.php?id=' . (int)$flat['id'])) ?>" class="btn btn-sm btn-light border" title="Edit Flat">
                                            <i class="bi bi-pencil"></i>
                                        </a>
                                        <?php if ($flat['status'] !== 'inactive'): ?>
                                            <form method="post" action="<?= e(url('admin/flats.php' . $currentQs)) ?>" class="d-inline" onsubmit="return confirm('Deactivate Flat <?= e($flat['unit_number']) ?>? Existing records will be preserved.');">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="unit_id" value="<?= (int)$flat['id'] ?>">
                                                <input type="hidden" name="action" value="deactivate">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="Safe Deactivate" <?= !empty($flat['tenant_id']) ? 'disabled' : '' ?>>
                                                    <i class="bi bi-archive"></i>
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <form method="post" action="<?= e(url('admin/flats.php' . $currentQs)) ?>" class="d-inline">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="unit_id" value="<?= (int)$flat['id'] ?>">
                                                <input type="hidden" name="action" value="activate">
                                                <button type="submit" class="btn btn-sm btn-outline-success" title="Reactivate Flat">
                                                    <i class="bi bi-arrow-counterclockwise"></i>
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
            <nav aria-label="Flats pagination">
                <ul class="pagination pagination-sm justify-content-end mb-0">
                    <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                        <?php
                        $qs = http_build_query(array_filter([
                            'q'      => $search,
                            'status' => $statusFilter,
                            'floor'  => $floorFilter,
                            'page'   => $p,
                        ], static fn($v) => $v !== '' && $v !== null));
                        ?>
                        <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                            <a class="page-link" href="<?= e(url('admin/flats.php?' . $qs)) ?>"><?= $p ?></a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
