<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();

// Handle Record Exit POST action
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');
    $visitorId = (int)($_POST['visitor_id'] ?? 0);

    if ($action === 'record_exit' && $visitorId > 0) {
        $upd = $pdo->prepare(
            'UPDATE visitors
             SET exit_time = NOW()
             WHERE id = :id AND building_id = :bid AND exit_time IS NULL'
        );
        $upd->execute([':id' => $visitorId, ':bid' => $buildingId]);
        if ($upd->rowCount() > 0) {
            set_flash('success', 'Visitor exit time recorded.');
        } else {
            set_flash('warning', 'Visitor was already checked out or not found.');
        }
    }
    redirect('admin/visitors.php');
}

// KPIs
$kpiStmt = $pdo->prepare(
    'SELECT
        COUNT(*) AS total_cnt,
        SUM(CASE WHEN exit_time IS NULL THEN 1 ELSE 0 END) AS inside_cnt,
        SUM(CASE WHEN DATE(entry_time) = CURDATE() THEN 1 ELSE 0 END) AS today_cnt,
        SUM(CASE WHEN exit_time IS NOT NULL THEN 1 ELSE 0 END) AS exited_cnt
     FROM visitors
     WHERE building_id = :bid'
);
$kpiStmt->execute([':bid' => $buildingId]);
$kpis = $kpiStmt->fetch() ?: ['total_cnt' => 0, 'inside_cnt' => 0, 'today_cnt' => 0, 'exited_cnt' => 0];

$search = trim((string)($_GET['q'] ?? ''));
$unitFilter = trim((string)($_GET['unit_id'] ?? ''));
$dateFilter = trim((string)($_GET['date'] ?? ''));
$insideOnly = isset($_GET['inside']) && $_GET['inside'] === '1';
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 10;

$where = ['v.building_id = :bid'];
$params = [':bid' => $buildingId];

if ($search !== '') {
    $where[] = '(v.visitor_name LIKE :q1 OR v.visitor_phone LIKE :q2 OR v.purpose LIKE :q3)';
    $like = '%' . $search . '%';
    $params[':q1'] = $like;
    $params[':q2'] = $like;
    $params[':q3'] = $like;
}
if ($unitFilter !== '' && ctype_digit($unitFilter)) {
    $where[] = 'v.unit_id = :unit_id';
    $params[':unit_id'] = (int)$unitFilter;
}
if ($dateFilter !== '' && strtotime($dateFilter) !== false) {
    $where[] = 'DATE(v.entry_time) = :vdate';
    $params[':vdate'] = $dateFilter;
}
if ($insideOnly) {
    $where[] = 'v.exit_time IS NULL';
}

$whereSql = implode(' AND ', $where);

$unitsStmt = $pdo->prepare('SELECT id, unit_number FROM units WHERE building_id = :bid ORDER BY floor_number ASC, unit_number ASC');
$unitsStmt->execute([':bid' => $buildingId]);
$units = $unitsStmt->fetchAll();

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM visitors v WHERE $whereSql");
$countStmt->execute($params);
$totalRows = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$page = min($page, $totalPages);
$offset = ($page - 1) * $perPage;

$listStmt = $pdo->prepare(
    "SELECT v.*, un.unit_number, lu.name AS logger_name
     FROM visitors v
     INNER JOIN units un ON un.id = v.unit_id
     LEFT JOIN users lu ON lu.id = v.logged_by
     WHERE $whereSql
     ORDER BY (v.exit_time IS NULL) DESC, v.entry_time DESC
     LIMIT :lim OFFSET :off"
);
foreach ($params as $k => $v) {
    $listStmt->bindValue($k, $v);
}
$listStmt->bindValue(':lim', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':off', $offset, PDO::PARAM_INT);
$listStmt->execute();
$visitors = $listStmt->fetchAll();

$pageTitle = 'Visitor Management';
$pageHeading = 'Visitor Management';
$pageSubtitle = 'Track building entry/exit logs, currently inside visitors, and flat visit history';
$activePage = 'visitors';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="row g-3 mb-4">
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Currently Inside</div>
                <div class="fs-3 fw-bold mt-1 text-primary"><?= (int)$kpis['inside_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Today's Entries</div>
                <div class="fs-3 fw-bold mt-1 text-success"><?= (int)$kpis['today_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Checked Out</div>
                <div class="fs-3 fw-bold mt-1 text-secondary"><?= (int)$kpis['exited_cnt'] ?></div>
            </div>
        </div>
    </div>
    <div class="col-6 col-md-3">
        <div class="card border-0 shadow-sm h-100">
            <div class="card-body py-3">
                <div class="text-muted small fw-semibold text-uppercase">Total Visitors</div>
                <div class="fs-3 fw-bold mt-1"><?= (int)$kpis['total_cnt'] ?></div>
            </div>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm mb-4">
    <div class="card-body">
        <form method="get" action="<?= e(url('admin/visitors.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-1" for="q">Search Visitor</label>
                <input type="text" id="q" name="q" class="form-control form-control-sm" value="<?= e($search) ?>" placeholder="Name, phone, purpose...">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="unit_id">Flat</label>
                <select id="unit_id" name="unit_id" class="form-select form-select-sm">
                    <option value="">All Flats</option>
                    <?php foreach ($units as $un): ?>
                        <option value="<?= (int)$un['id'] ?>" <?= $unitFilter === (string)$un['id'] ? 'selected' : '' ?>>
                            Flat <?= e($un['unit_number']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label small fw-semibold mb-1" for="date">Entry Date</label>
                <input type="date" id="date" name="date" class="form-control form-control-sm" value="<?= e($dateFilter) ?>">
            </div>
            <div class="col-md-2">
                <div class="form-check mb-1">
                    <input class="form-check-input" type="checkbox" id="inside" name="inside" value="1" <?= $insideOnly ? 'checked' : '' ?>>
                    <label class="form-check-label small fw-semibold" for="inside">Inside only</label>
                </div>
            </div>
            <div class="col-md-3 d-flex flex-wrap gap-2 justify-content-md-end">
                <button type="submit" class="btn btn-primary btn-sm px-3">Filter</button>
                <a href="<?= e(url('admin/visitors.php')) ?>" class="btn btn-light border btn-sm">Reset</a>
                <a href="<?= e(url('admin/visitor_form.php')) ?>" class="btn btn-success btn-sm px-3">
                    <i class="bi bi-person-plus me-1"></i>Register
                </a>
            </div>
        </form>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Visitor Log (<?= $totalRows ?>)</h2>
        <span class="text-muted small">Page <?= $page ?> of <?= $totalPages ?></span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Visitor</th>
                        <th>Destination</th>
                        <th>Purpose &amp; Notes</th>
                        <th>Entry Time</th>
                        <th>Exit Time</th>
                        <th>Authorized By</th>
                        <th class="text-end pe-3">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($visitors)): ?>
                        <tr><td colspan="7" class="text-center text-muted py-5">No visitor records found.</td></tr>
                    <?php else: ?>
                        <?php foreach ($visitors as $v): ?>
                            <tr>
                                <td class="ps-3">
                                    <div class="fw-bold"><?= e($v['visitor_name']) ?></div>
                                    <small class="text-muted"><?= e($v['visitor_phone']) ?></small>
                                </td>
                                <td class="fw-semibold">Flat <?= e($v['unit_number']) ?></td>
                                <td>
                                    <div><?= e($v['purpose'] ?: '—') ?></div>
                                    <?php if (!empty($v['notes'])): ?>
                                        <small class="text-muted"><?= e($v['notes']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td><?= e(format_date($v['entry_time'], 'd M Y, h:i A')) ?></td>
                                <td>
                                    <?php if (empty($v['exit_time'])): ?>
                                        <span class="badge rounded-pill text-bg-primary">Currently Inside</span>
                                    <?php else: ?>
                                        <?= e(format_date($v['exit_time'], 'd M Y, h:i A')) ?>
                                    <?php endif; ?>
                                </td>
                                <td><?= e($v['authorized_by'] ?: ($v['logger_name'] ?: 'Gate Security')) ?></td>
                                <td class="text-end pe-3">
                                    <div class="d-inline-flex gap-1">
                                        <?php if (empty($v['exit_time'])): ?>
                                            <form method="post" action="<?= e(url('admin/visitors.php')) ?>" class="d-inline">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="visitor_id" value="<?= (int)$v['id'] ?>">
                                                <input type="hidden" name="action" value="record_exit">
                                                <button type="submit" class="btn btn-sm btn-outline-success" title="Record Exit">
                                                    <i class="bi bi-box-arrow-right me-1"></i>Exit
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                        <a href="<?= e(url('admin/visitor_form.php?id=' . (int)$v['id'])) ?>" class="btn btn-sm btn-light border" title="Edit">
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
                        <?php $qs = http_build_query(['q' => $search, 'unit_id' => $unitFilter, 'date' => $dateFilter, 'inside' => $insideOnly ? '1' : '', 'page' => $p]); ?>
                        <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                            <a class="page-link" href="<?= e(url('admin/visitors.php?' . $qs)) ?>"><?= $p ?></a>
                        </li>
                    <?php endfor; ?>
                </ul>
            </nav>
        </div>
    <?php endif; ?>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
