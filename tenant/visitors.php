<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('tenant');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$tenantId = (int)($user['tenant_id'] ?? 0);

// Strictly look up tenant's own assigned unit_id
$uStmt = $pdo->prepare(
    'SELECT t.unit_id, un.unit_number
     FROM tenants t
     LEFT JOIN units un ON un.id = t.unit_id
     WHERE t.id = :tid AND t.user_id = :uid AND t.building_id = :bid
     LIMIT 1'
);
$uStmt->execute([':tid' => $tenantId, ':uid' => $user['id'], ':bid' => $buildingId]);
$tenantUnit = $uStmt->fetch();

$visitors = [];
if ($tenantUnit && !empty($tenantUnit['unit_id'])) {
    $vStmt = $pdo->prepare(
        'SELECT visitor_name, visitor_phone, purpose, entry_time, exit_time, authorized_by, notes
         FROM visitors
         WHERE building_id = :bid AND unit_id = :uid
         ORDER BY (exit_time IS NULL) DESC, entry_time DESC
         LIMIT 50'
    );
    $vStmt->execute([':bid' => $buildingId, ':uid' => (int)$tenantUnit['unit_id']]);
    $visitors = $vStmt->fetchAll();
}

$pageTitle = 'My Flat Visitors';
$pageHeading = 'My Flat Visitor Log';
$pageSubtitle = $tenantUnit && $tenantUnit['unit_number'] ? 'Visitors recorded for Flat ' . $tenantUnit['unit_number'] : 'No flat assigned';
$activePage = 'visitors';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="card border-0 shadow-sm">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Visitor History (<?= count($visitors) ?>)</h2>
        <span class="badge bg-light text-dark border">Private to Your Flat</span>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 small">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Visitor</th>
                        <th>Purpose</th>
                        <th>Entry Time</th>
                        <th>Exit Time</th>
                        <th class="pe-3">Authorized By</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($visitors)): ?>
                        <tr><td colspan="5" class="text-center text-muted py-5">No visitor entries recorded for your flat.</td></tr>
                    <?php else: ?>
                        <?php foreach ($visitors as $v): ?>
                            <tr>
                                <td class="ps-3">
                                    <div class="fw-semibold"><?= e($v['visitor_name']) ?></div>
                                    <small class="text-muted"><?= e($v['visitor_phone']) ?></small>
                                </td>
                                <td><?= e($v['purpose'] ?: '—') ?></td>
                                <td><?= e(format_date($v['entry_time'], 'd M Y, h:i A')) ?></td>
                                <td>
                                    <?php if (empty($v['exit_time'])): ?>
                                        <span class="badge rounded-pill text-bg-primary">Currently Inside</span>
                                    <?php else: ?>
                                        <?= e(format_date($v['exit_time'], 'd M Y, h:i A')) ?>
                                    <?php endif; ?>
                                </td>
                                <td class="pe-3"><?= e($v['authorized_by'] ?: 'Gate Security') ?></td>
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
