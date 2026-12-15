<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();
$ctId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

if ($ctId <= 0) {
    set_flash('danger', 'Invalid caretaker ID.');
    redirect('admin/caretakers.php');
}

$stmt = $pdo->prepare(
    "SELECT id, name, email, phone, address, specialty, monthly_salary, joining_date, status, last_login_at
     FROM users
     WHERE id = :id AND building_id = :bid AND role = 'caretaker'
     LIMIT 1"
);
$stmt->execute([':id' => $ctId, ':bid' => $buildingId]);
$caretaker = $stmt->fetch();

if (!$caretaker) {
    set_flash('danger', 'Caretaker not found.');
    redirect('admin/caretakers.php');
}

$tempCreds = $_SESSION['_created_caretaker_creds'] ?? null;
unset($_SESSION['_created_caretaker_creds']);

$taskStmt = $pdo->prepare(
    'SELECT m.id, m.title, m.category, m.priority, m.status, m.deadline, m.completed_date, un.unit_number
     FROM maintenance_tasks m
     LEFT JOIN units un ON un.id = m.unit_id
     WHERE m.assigned_to = :cid AND m.building_id = :bid
     ORDER BY m.created_at DESC
     LIMIT 12'
);
$taskStmt->execute([':cid' => $ctId, ':bid' => $buildingId]);
$tasks = $taskStmt->fetchAll();

$compStmt = $pdo->prepare(
    'SELECT c.id, c.title, c.category, c.priority, c.status, c.created_at, un.unit_number
     FROM complaints c
     INNER JOIN units un ON un.id = c.unit_id
     WHERE c.assigned_to = :cid AND c.building_id = :bid
     ORDER BY c.created_at DESC
     LIMIT 12'
);
$compStmt->execute([':cid' => $ctId, ':bid' => $buildingId]);
$complaints = $compStmt->fetchAll();

$pageTitle = $caretaker['name'] . ' - Caretaker Profile';
$pageHeading = $caretaker['name'];
$pageSubtitle = $caretaker['specialty'] ?: 'Building Caretaker';
$activePage = 'caretakers';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <a href="<?= e(url('admin/caretakers.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Caretakers
    </a>
    <a href="<?= e(url('admin/caretaker_form.php?id=' . $ctId)) ?>" class="btn btn-primary btn-sm px-3">
        <i class="bi bi-pencil me-1"></i>Edit Caretaker
    </a>
</div>

<?php if (is_array($tempCreds) && ($tempCreds['email'] ?? '') === $caretaker['email']): ?>
    <div class="alert alert-success border-0 shadow-sm mb-4">
        <div class="fw-bold mb-1"><i class="bi bi-key-fill me-1"></i>Caretaker Portal Credentials</div>
        <div class="small">
            <strong>Portal:</strong> Caretaker Tab &middot;
            <strong>Email:</strong> <code><?= e($tempCreds['email']) ?></code> &middot;
            <strong>Temporary Password:</strong> <code><?= e($tempCreds['password']) ?></code>
        </div>
    </div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0">Staff Profile</h2>
                <?= status_badge($caretaker['status']) ?>
            </div>
            <div class="card-body small">
                <dl class="row mb-0">
                    <dt class="col-5 text-muted">Name</dt>
                    <dd class="col-7 fw-semibold"><?= e($caretaker['name']) ?></dd>

                    <dt class="col-5 text-muted">Email</dt>
                    <dd class="col-7"><?= e($caretaker['email']) ?></dd>

                    <dt class="col-5 text-muted">Phone</dt>
                    <dd class="col-7"><?= e($caretaker['phone']) ?></dd>

                    <dt class="col-5 text-muted">Address</dt>
                    <dd class="col-7"><?= e($caretaker['address'] ?: '—') ?></dd>

                    <dt class="col-5 text-muted">Specialty</dt>
                    <dd class="col-7"><?= e($caretaker['specialty'] ?: 'General') ?></dd>

                    <dt class="col-5 text-muted">Joining Date</dt>
                    <dd class="col-7"><?= e(format_date($caretaker['joining_date'])) ?></dd>

                    <dt class="col-5 text-muted">Monthly Salary</dt>
                    <dd class="col-7 fw-semibold"><?= e(format_money($caretaker['monthly_salary'])) ?></dd>

                    <dt class="col-5 text-muted">Last Login</dt>
                    <dd class="col-7"><?= e(format_date($caretaker['last_login_at'], 'd M Y, h:i A')) ?></dd>
                </dl>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white border-0 pt-3 pb-2">
                <h2 class="h6 fw-bold mb-0">Assigned Maintenance Tasks (<?= count($tasks) ?>)</h2>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Task</th>
                                <th>Location</th>
                                <th>Deadline</th>
                                <th class="pe-3">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($tasks)): ?>
                                <tr><td colspan="4" class="text-center text-muted py-4">No maintenance tasks assigned.</td></tr>
                            <?php else: ?>
                                <?php foreach ($tasks as $t): ?>
                                    <tr>
                                        <td class="ps-3">
                                            <a href="<?= e(url('admin/maintenance_view.php?id=' . (int)$t['id'])) ?>" class="fw-semibold text-decoration-none">
                                                #<?= (int)$t['id'] ?> &middot; <?= e($t['title']) ?>
                                            </a>
                                        </td>
                                        <td><?= $t['unit_number'] ? 'Flat ' . e($t['unit_number']) : 'Common Area' ?></td>
                                        <td><?= e(format_date($t['deadline'])) ?></td>
                                        <td class="pe-3"><?= status_badge($t['status']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white border-0 pt-3 pb-2">
                <h2 class="h6 fw-bold mb-0">Assigned Complaints (<?= count($complaints) ?>)</h2>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Complaint</th>
                                <th>Flat</th>
                                <th>Priority</th>
                                <th class="pe-3">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($complaints)): ?>
                                <tr><td colspan="4" class="text-center text-muted py-4">No complaints assigned.</td></tr>
                            <?php else: ?>
                                <?php foreach ($complaints as $c): ?>
                                    <tr>
                                        <td class="ps-3">
                                            <a href="<?= e(url('admin/complaint_view.php?id=' . (int)$c['id'])) ?>" class="fw-semibold text-decoration-none">
                                                #<?= (int)$c['id'] ?> &middot; <?= e($c['title']) ?>
                                            </a>
                                        </td>
                                        <td>Flat <?= e($c['unit_number']) ?></td>
                                        <td><?= status_badge($c['priority']) ?></td>
                                        <td class="pe-3"><?= status_badge($c['status']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
