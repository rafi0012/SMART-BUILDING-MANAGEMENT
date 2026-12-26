<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$paymentId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

if ($paymentId <= 0) {
    set_flash('danger', 'Invalid payment ID.');
    redirect('admin/payments.php');
}

$stmt = $pdo->prepare(
    'SELECT p.*, u.name AS tenant_name, u.phone AS tenant_phone, t.user_id AS tenant_user_id,
            un.unit_number, vu.name AS verifier_name,
            r.id AS receipt_id, r.receipt_number, r.issued_at AS receipt_issued_at
     FROM payments p
     INNER JOIN tenants t ON t.id = p.tenant_id
     INNER JOIN users u ON u.id = t.user_id
     LEFT JOIN units un ON un.id = t.unit_id
     LEFT JOIN users vu ON vu.id = p.verified_by
     LEFT JOIN receipts r ON r.payment_id = p.id
     WHERE p.id = :id AND p.building_id = :bid
     LIMIT 1'
);
$stmt->execute([':id' => $paymentId, ':bid' => $buildingId]);
$payment = $stmt->fetch();

if (!$payment) {
    set_flash('danger', 'Payment record not found.');
    redirect('admin/payments.php');
}

// Handle Approve / Reject ONLY when payment status is currently 'pending'
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $payment['status'] === 'pending') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'approve') {
        try {
            $pdo->beginTransaction();

            $pLock = $pdo->prepare('SELECT * FROM payments WHERE id = :id AND building_id = :bid LIMIT 1 FOR UPDATE');
            $pLock->execute([':id' => $paymentId, ':bid' => $buildingId]);
            $locked = $pLock->fetch();
            if (!$locked || $locked['status'] !== 'pending') {
                throw new RuntimeException('Payment is no longer pending.');
            }

            $billId = $locked['bill_type'] === 'rent' ? (int)$locked['rent_bill_id'] : (int)$locked['utility_bill_id'];
            if ($locked['bill_type'] === 'rent') {
                $bStmt = $pdo->prepare('SELECT id, amount AS total_amt, paid_amount FROM rent_bills WHERE id = :id AND building_id = :bid LIMIT 1 FOR UPDATE');
            } else {
                $bStmt = $pdo->prepare('SELECT id, total_amount AS total_amt, paid_amount FROM utility_bills WHERE id = :id AND building_id = :bid LIMIT 1 FOR UPDATE');
            }
            $bStmt->execute([':id' => $billId, ':bid' => $buildingId]);
            $bill = $bStmt->fetch();
            if (!$bill) {
                throw new RuntimeException('Linked bill not found.');
            }

            $newPaid = round((float)$bill['paid_amount'] + (float)$locked['amount'], 2);
            $newBillStatus = ($newPaid >= (float)$bill['total_amt'] - 0.009) ? 'paid' : 'partial';

            if ($locked['bill_type'] === 'rent') {
                $pdo->prepare('UPDATE rent_bills SET paid_amount = :paid, status = :st WHERE id = :id')
                    ->execute([':paid' => number_format($newPaid, 2, '.', ''), ':st' => $newBillStatus, ':id' => $billId]);
            } else {
                $pdo->prepare('UPDATE utility_bills SET paid_amount = :paid, status = :st WHERE id = :id')
                    ->execute([':paid' => number_format($newPaid, 2, '.', ''), ':st' => $newBillStatus, ':id' => $billId]);
            }

            $pdo->prepare("UPDATE payments SET status = 'approved', verified_by = :vby, verified_at = NOW() WHERE id = :id")
                ->execute([':vby' => $user['id'], ':id' => $paymentId]);

            $receiptNo = generate_receipt_number($pdo, $paymentId);
            $pdo->prepare('INSERT INTO receipts (building_id, payment_id, tenant_id, receipt_number, amount, issued_at) VALUES (:bid, :pid, :tid, :rno, :amt, NOW())')
                ->execute([
                    ':bid' => $buildingId,
                    ':pid' => $paymentId,
                    ':tid' => (int)$locked['tenant_id'],
                    ':rno' => $receiptNo,
                    ':amt' => $locked['amount'],
                ]);

            create_notification(
                $buildingId,
                (int)$payment['tenant_user_id'],
                'payment_update',
                'Payment Approved (' . $receiptNo . ')',
                'Your payment of ' . format_money($locked['amount']) . ' has been approved.',
                'tenant/payment_details.php?id=' . $paymentId
            );

            $pdo->commit();
            set_flash('success', 'Payment approved and receipt ' . $receiptNo . ' issued.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('danger', $e->getMessage());
        }
        redirect('admin/payment_view.php?id=' . $paymentId);
    } elseif ($action === 'reject') {
        $reason = trim((string)($_POST['rejection_reason'] ?? 'Rejected by building management.'));
        $pdo->prepare("UPDATE payments SET status = 'rejected', verified_by = :vby, verified_at = NOW(), rejection_reason = :reason WHERE id = :id AND building_id = :bid AND status = 'pending'")
            ->execute([':vby' => $user['id'], ':reason' => $reason, ':id' => $paymentId, ':bid' => $buildingId]);

        create_notification(
            $buildingId,
            (int)$payment['tenant_user_id'],
            'payment_update',
            'Payment Rejected',
            'Your payment of ' . format_money($payment['amount']) . ' was rejected: ' . $reason,
            'tenant/payment_details.php?id=' . $paymentId
        );

        set_flash('warning', 'Payment marked as rejected.');
        redirect('admin/payment_view.php?id=' . $paymentId);
    }
}

$pageTitle = 'Payment #' . $paymentId;
$pageHeading = 'Payment #' . $paymentId;
$pageSubtitle = $payment['tenant_name'] . ($payment['unit_number'] ? ' · Flat ' . $payment['unit_number'] : '');
$activePage = 'payments';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <a href="<?= e(url('admin/payments.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Payments
    </a>
    <?php if (!empty($payment['receipt_id'])): ?>
        <div class="d-flex gap-2">
            <a href="<?= e(url('receipts/receipt_view.php?id=' . (int)$payment['receipt_id'])) ?>" class="btn btn-outline-primary btn-sm">
                <i class="bi bi-receipt me-1"></i>View Digital Receipt
            </a>
            <a href="<?= e(url('receipts/receipt_pdf.php?id=' . (int)$payment['receipt_id'])) ?>" class="btn btn-success btn-sm">
                <i class="bi bi-file-earmark-pdf me-1"></i>Download PDF
            </a>
        </div>
    <?php endif; ?>
</div>

<div class="card border-0 shadow-sm" style="max-width: 780px;">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Payment Details</h2>
        <?= status_badge($payment['status']) ?>
    </div>
    <div class="card-body">
        <dl class="row small mb-3">
            <dt class="col-4 text-muted">Tenant</dt>
            <dd class="col-8 fw-semibold"><?= e($payment['tenant_name']) ?> (<?= e($payment['tenant_phone']) ?>)</dd>

            <dt class="col-4 text-muted">Flat</dt>
            <dd class="col-8">Flat <?= e($payment['unit_number'] ?: '—') ?></dd>

            <dt class="col-4 text-muted">Bill Type</dt>
            <dd class="col-8 text-capitalize fw-semibold"><?= e($payment['bill_type']) ?> Bill</dd>

            <dt class="col-4 text-muted">Amount</dt>
            <dd class="col-8 fs-5 fw-bold text-success"><?= e(format_money($payment['amount'])) ?></dd>

            <dt class="col-4 text-muted">Payment Method</dt>
            <dd class="col-8"><?= e(payment_method_label($payment['payment_method'])) ?></dd>

            <dt class="col-4 text-muted">Transaction Ref</dt>
            <dd class="col-8"><code><?= e($payment['transaction_id'] ?: 'N/A') ?></code></dd>

            <dt class="col-4 text-muted">Payment Date</dt>
            <dd class="col-8"><?= e(format_date($payment['payment_date'])) ?></dd>

            <?php if (!empty($payment['receipt_number'])): ?>
                <dt class="col-4 text-muted">Receipt Number</dt>
                <dd class="col-8 fw-bold text-primary"><?= e($payment['receipt_number']) ?></dd>
            <?php endif; ?>

            <dt class="col-4 text-muted">Verified By</dt>
            <dd class="col-8"><?= e($payment['verifier_name'] ?: 'Pending') ?></dd>

            <?php if (!empty($payment['notes'])): ?>
                <dt class="col-4 text-muted">Notes</dt>
                <dd class="col-8"><?= e($payment['notes']) ?></dd>
            <?php endif; ?>

            <?php if (!empty($payment['rejection_reason'])): ?>
                <dt class="col-4 text-muted">Rejection Reason</dt>
                <dd class="col-8 text-danger"><?= e($payment['rejection_reason']) ?></dd>
            <?php endif; ?>
        </dl>

        <?php if ($payment['status'] === 'pending'): ?>
            <hr>
            <div class="d-flex flex-wrap gap-2">
                <form method="post" action="<?= e(url('admin/payment_view.php?id=' . $paymentId)) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="approve">
                    <button type="submit" class="btn btn-success btn-sm px-3">
                        <i class="bi bi-check-lg me-1"></i>Approve &amp; Issue Receipt
                    </button>
                </form>
                <form method="post" action="<?= e(url('admin/payment_view.php?id=' . $paymentId)) ?>" class="d-flex gap-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="reject">
                    <input type="text" name="rejection_reason" class="form-control form-control-sm" placeholder="Reason for rejection..." required>
                    <button type="submit" class="btn btn-outline-danger btn-sm px-3">Reject</button>
                </form>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
