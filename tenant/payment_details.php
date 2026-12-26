<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('tenant');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$tenantId = (int)($user['tenant_id'] ?? 0);
$paymentId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

if ($paymentId <= 0) {
    set_flash('danger', 'Invalid payment ID.');
    redirect('tenant/my_payments.php');
}

// Strict ownership check: tenant can only view their own payment records
$stmt = $pdo->prepare(
    'SELECT p.*, un.unit_number, r.id AS receipt_id, r.receipt_number, r.issued_at AS receipt_issued_at
     FROM payments p
     INNER JOIN tenants t ON t.id = p.tenant_id
     LEFT JOIN units un ON un.id = t.unit_id
     LEFT JOIN receipts r ON r.payment_id = p.id
     WHERE p.id = :id AND p.tenant_id = :tid AND p.building_id = :bid
     LIMIT 1'
);
$stmt->execute([':id' => $paymentId, ':tid' => $tenantId, ':bid' => $buildingId]);
$payment = $stmt->fetch();

if (!$payment) {
    http_response_code(403);
    exit('Access denied: Payment record not found in your account.');
}

$pageTitle = 'Payment #' . $paymentId;
$pageHeading = 'Payment #' . $paymentId;
$pageSubtitle = ucfirst($payment['bill_type']) . ' Bill Payment';
$activePage = 'payments';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <a href="<?= e(url('tenant/my_payments.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to My Payments
    </a>
    <?php if (!empty($payment['receipt_id'])): ?>
        <div class="d-flex gap-2">
            <a href="<?= e(url('receipts/receipt_view.php?id=' . (int)$payment['receipt_id'])) ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-receipt me-1"></i>View Digital Receipt
            </a>
            <a href="<?= e(url('receipts/receipt_pdf.php?id=' . (int)$payment['receipt_id'])) ?>" class="btn btn-success btn-sm">
                <i class="bi bi-file-earmark-pdf me-1"></i>Download PDF Receipt
            </a>
        </div>
    <?php endif; ?>
</div>

<div class="card border-0 shadow-sm" style="max-width: 720px;">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Payment Summary</h2>
        <?= status_badge($payment['status']) ?>
    </div>
    <div class="card-body">
        <dl class="row small mb-0">
            <dt class="col-4 text-muted">Flat</dt>
            <dd class="col-8">Flat <?= e($payment['unit_number'] ?: '—') ?></dd>

            <dt class="col-4 text-muted">Bill Type</dt>
            <dd class="col-8 text-capitalize fw-semibold"><?= e($payment['bill_type']) ?> Bill</dd>

            <dt class="col-4 text-muted">Amount Paid</dt>
            <dd class="col-8 fs-5 fw-bold text-success"><?= e(format_money($payment['amount'])) ?></dd>

            <dt class="col-4 text-muted">Payment Method</dt>
            <dd class="col-8"><?= e(payment_method_label($payment['payment_method'])) ?></dd>

            <dt class="col-4 text-muted">Transaction Ref</dt>
            <dd class="col-8"><code><?= e($payment['transaction_id'] ?: 'N/A') ?></code></dd>

            <dt class="col-4 text-muted">Payment Date</dt>
            <dd class="col-8"><?= e(format_date($payment['payment_date'])) ?></dd>

            <?php if (!empty($payment['receipt_number'])): ?>
                <dt class="col-4 text-muted">Digital Receipt</dt>
                <dd class="col-8 fw-bold text-primary"><?= e($payment['receipt_number']) ?></dd>
            <?php endif; ?>

            <?php if (!empty($payment['notes'])): ?>
                <dt class="col-4 text-muted">Notes</dt>
                <dd class="col-8"><?= e($payment['notes']) ?></dd>
            <?php endif; ?>

            <?php if (!empty($payment['rejection_reason'])): ?>
                <dt class="col-4 text-muted">Rejection Reason</dt>
                <dd class="col-8 text-danger"><?= e($payment['rejection_reason']) ?></dd>
            <?php endif; ?>
        </dl>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
