<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();
$tenantId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

if ($tenantId <= 0) {
    set_flash('danger', 'Invalid tenant ID.');
    redirect('admin/tenants.php');
}

// Fetch tenant profile joined with user & flat (never select password_hash)
$stmt = $pdo->prepare(
    'SELECT t.id, t.building_id, t.user_id, t.unit_id, t.nid_number, t.present_address, t.permanent_address,
            t.emergency_contact_name, t.emergency_contact_phone, t.move_in_date, t.move_out_date,
            t.security_deposit, t.status, t.created_at, t.updated_at,
            u.name, u.email, u.phone, u.status AS account_status, u.last_login_at,
            un.unit_number, un.floor_number, un.size_sqft, un.monthly_rent
     FROM tenants t
     INNER JOIN users u ON u.id = t.user_id
     LEFT JOIN units un ON un.id = t.unit_id
     WHERE t.id = :tid AND t.building_id = :bid
     LIMIT 1'
);
$stmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
$tenant = $stmt->fetch();

if (!$tenant) {
    set_flash('danger', 'Tenant not found.');
    redirect('admin/tenants.php');
}

// One-time temporary credentials banner if just created or reset
$tempCreds = $_SESSION['_created_tenant_creds'] ?? null;
unset($_SESSION['_created_tenant_creds']);

// Rent Bills
$rentStmt = $pdo->prepare(
    'SELECT bill_month, bill_year, amount, paid_amount, due_date, status
     FROM rent_bills
     WHERE tenant_id = :tid AND building_id = :bid
     ORDER BY bill_year DESC, bill_month DESC
     LIMIT 8'
);
$rentStmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
$rentBills = $rentStmt->fetchAll();

// Payment History
$payStmt = $pdo->prepare(
    'SELECT p.bill_type, p.amount, p.payment_method, p.transaction_id, p.payment_date, p.status, r.receipt_number
     FROM payments p
     LEFT JOIN receipts r ON r.payment_id = p.id
     WHERE p.tenant_id = :tid AND p.building_id = :bid
     ORDER BY p.payment_date DESC, p.id DESC
     LIMIT 10'
);
$payStmt->execute([':tid' => $tenantId, ':bid' => $buildingId]);
$payments = $payStmt->fetchAll();

$pageTitle = $tenant['name'] . ' - Tenant Profile';
$pageHeading = $tenant['name'];
$pageSubtitle = 'Tenant Profile' . ($tenant['unit_number'] ? ' · Flat ' . $tenant['unit_number'] : ' · Unassigned');
$activePage = 'tenants';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <a href="<?= e(url('admin/tenants.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Tenants
    </a>
    <div class="d-flex gap-2">
        <a href="<?= e(url('admin/tenant_form.php?id=' . $tenantId)) ?>" class="btn btn-primary btn-sm px-3">
            <i class="bi bi-pencil me-1"></i>Edit Tenant
        </a>
        <?php if ($tenant['status'] !== 'former'): ?>
            <form method="post" action="<?= e(url('admin/tenants.php')) ?>" class="d-inline" onsubmit="return confirm('Archive <?= e($tenant['name']) ?> as Former? Their login will be disabled and flat freed.');">
                <?= csrf_field() ?>
                <input type="hidden" name="tenant_id" value="<?= $tenantId ?>">
                <input type="hidden" name="action" value="archive">
                <button type="submit" class="btn btn-outline-danger btn-sm">
                    <i class="bi bi-archive me-1"></i>Archive Tenant
                </button>
            </form>
        <?php endif; ?>
    </div>
</div>

<?php if (is_array($tempCreds) && ($tempCreds['email'] ?? '') === $tenant['email']): ?>
    <div class="alert alert-success border-0 shadow-sm mb-4">
        <div class="fw-bold mb-1">
            <i class="bi bi-key-fill me-1"></i>
            <?= ($tempCreds['action'] ?? '') === 'reset' ? 'Password Reset Successful' : 'Tenant Portal Credentials Generated' ?>
        </div>
        <div class="small">
            Share these one-time login credentials securely with the tenant (not displayed again after refresh):<br>
            <strong>Portal:</strong> Tenant Tab &middot;
            <strong>Email:</strong> <code><?= e($tempCreds['email']) ?></code> &middot;
            <strong>Temporary Password:</strong> <code><?= e($tempCreds['password']) ?></code>
        </div>
    </div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
                <h2 class="h6 fw-bold mb-0">Resident &amp; Account Details</h2>
                <?= status_badge($tenant['status']) ?>
            </div>
            <div class="card-body">
                <dl class="row small mb-0">
                    <dt class="col-5 text-muted">Full Name</dt>
                    <dd class="col-7 fw-semibold"><?= e($tenant['name']) ?></dd>

                    <dt class="col-5 text-muted">Email (Login)</dt>
                    <dd class="col-7"><?= e($tenant['email']) ?></dd>

                    <dt class="col-5 text-muted">Phone</dt>
                    <dd class="col-7"><?= e($tenant['phone']) ?></dd>

                    <dt class="col-5 text-muted">NID Number</dt>
                    <dd class="col-7"><?= e($tenant['nid_number']) ?></dd>

                    <dt class="col-5 text-muted">Present Address</dt>
                    <dd class="col-7"><?= e($tenant['present_address'] ?: '—') ?></dd>

                    <dt class="col-5 text-muted">Permanent Address</dt>
                    <dd class="col-7"><?= e($tenant['permanent_address']) ?></dd>

                    <dt class="col-5 text-muted">Emergency Contact</dt>
                    <dd class="col-7">
                        <?= e($tenant['emergency_contact_name'] ?: '—') ?>
                        <?php if (!empty($tenant['emergency_contact_phone'])): ?>
                            <div class="text-muted"><?= e($tenant['emergency_contact_phone']) ?></div>
                        <?php endif; ?>
                    </dd>

                    <dt class="col-5 text-muted">Portal Account</dt>
                    <dd class="col-7"><?= status_badge($tenant['account_status']) ?></dd>

                    <dt class="col-5 text-muted">Last Login</dt>
                    <dd class="col-7"><?= e(format_date($tenant['last_login_at'], 'd M Y, h:i A')) ?></dd>
                </dl>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white border-0 pt-3 pb-2">
                <h2 class="h6 fw-bold mb-0">Assigned Flat &amp; Lease</h2>
            </div>
            <div class="card-body">
                <?php if (!empty($tenant['unit_id'])): ?>
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <div>
                            <div class="fw-bold fs-5">Flat <?= e($tenant['unit_number']) ?></div>
                            <small class="text-muted">Floor <?= (int)$tenant['floor_number'] ?> &middot; <?= (int)$tenant['size_sqft'] ?> sq ft</small>
                        </div>
                        <a href="<?= e(url('admin/flat_view.php?id=' . (int)$tenant['unit_id'])) ?>" class="btn btn-sm btn-outline-primary">View Flat</a>
                    </div>
                    <hr class="my-2">
                <?php else: ?>
                    <p class="text-muted small mb-2">No flat currently assigned.</p>
                <?php endif; ?>
                <dl class="row small mb-0">
                    <dt class="col-5 text-muted">Monthly Rent</dt>
                    <dd class="col-7 fw-bold text-success"><?= e($tenant['monthly_rent'] !== null ? format_money($tenant['monthly_rent']) : '—') ?></dd>

                    <dt class="col-5 text-muted">Move-in Date</dt>
                    <dd class="col-7"><?= e(format_date($tenant['move_in_date'])) ?></dd>

                    <dt class="col-5 text-muted">Move-out Date</dt>
                    <dd class="col-7"><?= e(format_date($tenant['move_out_date'])) ?></dd>

                    <dt class="col-5 text-muted">Security Deposit</dt>
                    <dd class="col-7"><?= e(format_money($tenant['security_deposit'])) ?></dd>
                </dl>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card border-0 shadow-sm mb-4">
            <div class="card-header bg-white border-0 pt-3 pb-2">
                <h2 class="h6 fw-bold mb-0">Rent Bill History</h2>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Period</th>
                                <th>Billed</th>
                                <th>Paid</th>
                                <th>Due Date</th>
                                <th class="pe-3">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($rentBills)): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">No rent bills recorded for this tenant.</td></tr>
                            <?php else: ?>
                                <?php foreach ($rentBills as $rb): ?>
                                    <?php $period = date('M Y', mktime(0, 0, 0, (int)$rb['bill_month'], 1, (int)$rb['bill_year'])); ?>
                                    <tr>
                                        <td class="ps-3 fw-semibold"><?= e($period) ?></td>
                                        <td><?= e(format_money($rb['amount'])) ?></td>
                                        <td><?= e(format_money($rb['paid_amount'])) ?></td>
                                        <td><?= e(format_date($rb['due_date'])) ?></td>
                                        <td class="pe-3"><?= status_badge($rb['status']) ?></td>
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
                <h2 class="h6 fw-bold mb-0">Payment History</h2>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle small mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Type</th>
                                <th>Method / TxID</th>
                                <th>Amount</th>
                                <th>Date</th>
                                <th class="pe-3">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($payments)): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">No payments submitted yet.</td></tr>
                            <?php else: ?>
                                <?php foreach ($payments as $p): ?>
                                    <tr>
                                        <td class="ps-3">
                                            <div class="fw-semibold text-capitalize"><?= e($p['bill_type']) ?></div>
                                            <?php if (!empty($p['receipt_number'])): ?>
                                                <small class="text-muted"><?= e($p['receipt_number']) ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="text-uppercase fw-medium"><?= e($p['payment_method']) ?></span>
                                            <div class="text-muted" style="font-size: 0.74rem;"><?= e($p['transaction_id'] ?: '—') ?></div>
                                        </td>
                                        <td class="fw-semibold"><?= e(format_money($p['amount'])) ?></td>
                                        <td><?= e(format_date($p['payment_date'])) ?></td>
                                        <td class="pe-3"><?= status_badge($p['status']) ?></td>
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
