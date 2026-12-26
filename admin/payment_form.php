<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();

// Active tenants
$tenantsStmt = $pdo->prepare(
    "SELECT t.id AS tenant_id, t.user_id, u.name, un.unit_number
     FROM tenants t
     INNER JOIN users u ON u.id = t.user_id
     LEFT JOIN units un ON un.id = t.unit_id
     WHERE t.building_id = :bid AND t.status = 'active'
     ORDER BY u.name ASC"
);
$tenantsStmt->execute([':bid' => $buildingId]);
$tenants = $tenantsStmt->fetchAll();

// Open Rent Bills (unpaid, partial, overdue)
$openRentStmt = $pdo->prepare(
    "SELECT rb.id, rb.tenant_id, rb.bill_month, rb.bill_year, rb.amount, rb.paid_amount,
            (rb.amount - rb.paid_amount) AS due_amount, rb.due_date, un.unit_number
     FROM rent_bills rb
     INNER JOIN units un ON un.id = rb.unit_id
     WHERE rb.building_id = :bid AND rb.status IN ('unpaid', 'partial', 'overdue') AND (rb.amount - rb.paid_amount) > 0
     ORDER BY rb.bill_year DESC, rb.bill_month DESC"
);
$openRentStmt->execute([':bid' => $buildingId]);
$openRentBills = $openRentStmt->fetchAll();

// Open Utility Bills (unpaid, partial, overdue)
$openUtilStmt = $pdo->prepare(
    "SELECT ub.id, ub.tenant_id, ub.utility_category, ub.bill_month, ub.bill_year, ub.total_amount, ub.paid_amount,
            (ub.total_amount - ub.paid_amount) AS due_amount, ub.due_date, un.unit_number
     FROM utility_bills ub
     INNER JOIN units un ON un.id = ub.unit_id
     WHERE ub.building_id = :bid AND ub.status IN ('unpaid', 'partial', 'overdue') AND (ub.total_amount - ub.paid_amount) > 0
     ORDER BY ub.bill_year DESC, ub.bill_month DESC"
);
$openUtilStmt->execute([':bid' => $buildingId]);
$openUtilBills = $openUtilStmt->fetchAll();

$billsPayload = [];
foreach ($openRentBills as $rb) {
    $billsPayload[] = [
        'id'        => (int)$rb['id'],
        'tenant_id' => (int)$rb['tenant_id'],
        'bill_type' => 'rent',
        'label'     => 'Rent - ' . format_billing_period((int)$rb['bill_month'], (int)$rb['bill_year']) . ' (Due: ' . format_money($rb['due_amount']) . ')',
        'due'       => round((float)$rb['due_amount'], 2),
    ];
}
foreach ($openUtilBills as $ub) {
    $billsPayload[] = [
        'id'        => (int)$ub['id'],
        'tenant_id' => (int)$ub['tenant_id'],
        'bill_type' => 'utility',
        'label'     => $ub['utility_category'] . ' - ' . format_billing_period((int)$ub['bill_month'], (int)$ub['bill_year']) . ' (Due: ' . format_money($ub['due_amount']) . ')',
        'due'       => round((float)$ub['due_amount'], 2),
    ];
}

$form = [
    'tenant_id'      => '',
    'bill_type'      => 'rent',
    'bill_id'        => '',
    'amount'         => '',
    'payment_method' => 'cash',
    'transaction_id' => '',
    'payment_date'   => date('Y-m-d'),
    'notes'          => '',
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $form['tenant_id']      = trim((string)($_POST['tenant_id'] ?? ''));
    $form['bill_type']      = strtolower(trim((string)($_POST['bill_type'] ?? 'rent')));
    $form['bill_id']        = trim((string)($_POST['bill_id'] ?? ''));
    $form['amount']         = trim((string)($_POST['amount'] ?? ''));
    $form['payment_method'] = strtolower(trim((string)($_POST['payment_method'] ?? 'cash')));
    $form['transaction_id'] = trim((string)($_POST['transaction_id'] ?? ''));
    $form['payment_date']   = trim((string)($_POST['payment_date'] ?? ''));
    $form['notes']          = trim((string)($_POST['notes'] ?? ''));

    $tid = ctype_digit($form['tenant_id']) ? (int)$form['tenant_id'] : 0;
    $bid = ctype_digit($form['bill_id']) ? (int)$form['bill_id'] : 0;

    if ($tid <= 0) {
        $errors[] = 'Please select a tenant.';
    }
    if (!in_array($form['bill_type'], ['rent', 'utility'], true)) {
        $errors[] = 'Invalid bill type.';
    }
    if ($bid <= 0) {
        $errors[] = 'Please select an unpaid or partially paid bill.';
    }
    if ($form['amount'] === '' || !is_numeric($form['amount']) || (float)$form['amount'] <= 0) {
        $errors[] = 'Payment amount must be greater than zero.';
    }
    if (!array_key_exists($form['payment_method'], payment_methods())) {
        $errors[] = 'Please select a valid payment method.';
    }
    if ($form['payment_date'] === '' || strtotime($form['payment_date']) === false) {
        $errors[] = 'Valid payment date is required.';
    }

    if (empty($errors)) {
        $payAmt = round((float)$form['amount'], 2);
        $txRef = $form['transaction_id'] !== '' ? $form['transaction_id'] : null;

        try {
            $pdo->beginTransaction();

            // Prevent duplicate non-empty transaction reference for same building & method
            if ($txRef !== null) {
                $txDup = $pdo->prepare(
                    'SELECT id FROM payments
                     WHERE building_id = :bid AND payment_method = :pm AND transaction_id = :tx AND status != "rejected"
                     LIMIT 1 FOR UPDATE'
                );
                $txDup->execute([':bid' => $buildingId, ':pm' => $form['payment_method'], ':tx' => $txRef]);
                if ($txDup->fetch()) {
                    throw new RuntimeException('Duplicate transaction reference "' . $txRef . '" for ' . payment_method_label($form['payment_method']) . '.');
                }
            }

            // Lock target bill and verify ownership & remaining balance
            if ($form['bill_type'] === 'rent') {
                $bStmt = $pdo->prepare(
                    'SELECT rb.id, rb.amount AS total_amt, rb.paid_amount, rb.status, rb.bill_month, rb.bill_year, t.user_id
                     FROM rent_bills rb
                     INNER JOIN tenants t ON t.id = rb.tenant_id
                     WHERE rb.id = :id AND rb.tenant_id = :tid AND rb.building_id = :bid
                     LIMIT 1 FOR UPDATE'
                );
            } else {
                $bStmt = $pdo->prepare(
                    'SELECT ub.id, ub.total_amount AS total_amt, ub.paid_amount, ub.status, ub.bill_month, ub.bill_year, ub.utility_category, t.user_id
                     FROM utility_bills ub
                     INNER JOIN tenants t ON t.id = ub.tenant_id
                     WHERE ub.id = :id AND ub.tenant_id = :tid AND ub.building_id = :bid
                     LIMIT 1 FOR UPDATE'
                );
            }
            $bStmt->execute([':id' => $bid, ':tid' => $tid, ':bid' => $buildingId]);
            $bill = $bStmt->fetch();

            if (!$bill) {
                throw new RuntimeException('Selected bill does not belong to this tenant or building.');
            }

            $totalAmt = round((float)$bill['total_amt'], 2);
            $paidSoFar = round((float)$bill['paid_amount'], 2);
            $remainingDue = round($totalAmt - $paidSoFar, 2);

            if ($bill['status'] === 'paid' || $remainingDue <= 0) {
                throw new RuntimeException('This bill is already fully paid.');
            }
            if ($payAmt > $remainingDue + 0.001) {
                throw new RuntimeException('Payment amount (' . format_money($payAmt) . ') exceeds remaining due (' . format_money($remainingDue) . ').');
            }

            $rentBillId = $form['bill_type'] === 'rent' ? $bid : null;
            $utilBillId = $form['bill_type'] === 'utility' ? $bid : null;

            $insPay = $pdo->prepare(
                "INSERT INTO payments
                    (building_id, tenant_id, bill_type, rent_bill_id, utility_bill_id, amount, payment_method, transaction_id, payment_date, notes, status, verified_by, verified_at)
                 VALUES
                    (:bid, :tid, :btype, :rbid, :ubid, :amt, :pm, :tx, :pdate, :notes, 'approved', :vby, NOW())"
            );
            $insPay->execute([
                ':bid'   => $buildingId,
                ':tid'   => $tid,
                ':btype' => $form['bill_type'],
                ':rbid'  => $rentBillId,
                ':ubid'  => $utilBillId,
                ':amt'   => number_format($payAmt, 2, '.', ''),
                ':pm'    => $form['payment_method'],
                ':tx'    => $txRef,
                ':pdate' => $form['payment_date'],
                ':notes' => $form['notes'] !== '' ? $form['notes'] : null,
                ':vby'   => $user['id'],
            ]);
            $paymentId = (int)$pdo->lastInsertId();

            // Update bill paid_amount and status
            $newPaid = round($paidSoFar + $payAmt, 2);
            $newBillStatus = ($newPaid >= $totalAmt - 0.009) ? 'paid' : 'partial';

            if ($form['bill_type'] === 'rent') {
                $updBill = $pdo->prepare('UPDATE rent_bills SET paid_amount = :paid, status = :status WHERE id = :id AND building_id = :bid');
            } else {
                $updBill = $pdo->prepare('UPDATE utility_bills SET paid_amount = :paid, status = :status WHERE id = :id AND building_id = :bid');
            }
            $updBill->execute([
                ':paid'   => number_format($newPaid, 2, '.', ''),
                ':status' => $newBillStatus,
                ':id'     => $bid,
                ':bid'    => $buildingId,
            ]);

            // Generate Digital Receipt
            $receiptNo = generate_receipt_number($pdo, $paymentId);
            $insRec = $pdo->prepare(
                'INSERT INTO receipts (building_id, payment_id, tenant_id, receipt_number, amount, issued_at)
                 VALUES (:bid, :pid, :tid, :rno, :amt, NOW())'
            );
            $insRec->execute([
                ':bid' => $buildingId,
                ':pid' => $paymentId,
                ':tid' => $tid,
                ':rno' => $receiptNo,
                ':amt' => number_format($payAmt, 2, '.', ''),
            ]);

            // Notify tenant
            create_notification(
                $buildingId,
                (int)$bill['user_id'],
                'payment_update',
                'Payment Recorded (' . $receiptNo . ')',
                'Payment of ' . format_money($payAmt) . ' via ' . payment_method_label($form['payment_method']) . ' was recorded.',
                'tenant/payment_details.php?id=' . $paymentId
            );

            $pdo->commit();
            set_flash('success', 'Payment recorded and digital receipt ' . $receiptNo . ' generated.');
            redirect('admin/payment_view.php?id=' . $paymentId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'Failed to record payment.';
        }
    }
}

$pageTitle = 'Record Payment';
$pageHeading = 'Record Payment';
$pageSubtitle = 'Log full or partial rent/utility payments and issue digital receipts';
$activePage = 'payments';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="mb-3">
    <a href="<?= e(url('admin/payments.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Payments
    </a>
</div>

<div class="card border-0 shadow-sm" style="max-width: 820px;">
    <div class="card-header bg-white border-0 pt-3 pb-2">
        <h2 class="h6 fw-bold mb-0">Payment Entry</h2>
    </div>
    <div class="card-body">
        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger small">
                <ul class="mb-0 ps-3">
                    <?php foreach ($errors as $err): ?>
                        <li><?= e($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="post" action="<?= e(url('admin/payment_form.php')) ?>" novalidate>
            <?= csrf_field() ?>

            <div class="row g-3">
                <div class="col-md-6">
                    <label for="tenant_id" class="form-label small fw-semibold">Tenant <span class="text-danger">*</span></label>
                    <select id="tenant_id" name="tenant_id" class="form-select" required>
                        <option value="">Select Tenant...</option>
                        <?php foreach ($tenants as $t): ?>
                            <option value="<?= (int)$t['tenant_id'] ?>" <?= (string)$t['tenant_id'] === $form['tenant_id'] ? 'selected' : '' ?>>
                                <?= e($t['name']) ?> <?= $t['unit_number'] ? '(Flat ' . e($t['unit_number']) . ')' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-6">
                    <label for="bill_type" class="form-label small fw-semibold">Bill Type <span class="text-danger">*</span></label>
                    <select id="bill_type" name="bill_type" class="form-select" required>
                        <option value="rent" <?= $form['bill_type'] === 'rent' ? 'selected' : '' ?>>Monthly Rent Bill</option>
                        <option value="utility" <?= $form['bill_type'] === 'utility' ? 'selected' : '' ?>>Utility Bill</option>
                    </select>
                </div>

                <div class="col-12">
                    <label for="bill_id" class="form-label small fw-semibold">Select Open Bill <span class="text-danger">*</span></label>
                    <select id="bill_id" name="bill_id" class="form-select" required>
                        <option value="">Select Tenant &amp; Bill Type first...</option>
                    </select>
                </div>

                <div class="col-md-4">
                    <label for="amount" class="form-label small fw-semibold">Payment Amount (<?= e(CURRENCY_SYMBOL) ?>) <span class="text-danger">*</span></label>
                    <input type="number" step="0.01" min="0.01" id="amount" name="amount" class="form-control" value="<?= e($form['amount']) ?>" required>
                    <div class="form-text">Supports partial or full payment up to remaining due.</div>
                </div>

                <div class="col-md-4">
                    <label for="payment_method" class="form-label small fw-semibold">Payment Method <span class="text-danger">*</span></label>
                    <select id="payment_method" name="payment_method" class="form-select" required>
                        <?php foreach (payment_methods() as $k => $lbl): ?>
                            <option value="<?= e($k) ?>" <?= $form['payment_method'] === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-4">
                    <label for="payment_date" class="form-label small fw-semibold">Payment Date <span class="text-danger">*</span></label>
                    <input type="date" id="payment_date" name="payment_date" class="form-control" value="<?= e($form['payment_date']) ?>" required>
                </div>

                <div class="col-md-6">
                    <label for="transaction_id" class="form-label small fw-semibold">Transaction Reference (Optional for Cash)</label>
                    <input type="text" id="transaction_id" name="transaction_id" class="form-control" value="<?= e($form['transaction_id']) ?>" placeholder="e.g. BKH-902114, BNK-12345">
                </div>

                <div class="col-md-6">
                    <label for="notes" class="form-label small fw-semibold">Notes (Optional)</label>
                    <input type="text" id="notes" name="notes" class="form-control" value="<?= e($form['notes']) ?>" placeholder="Partial payment / bank ref note...">
                </div>
            </div>

            <div class="d-flex gap-2 mt-4">
                <button type="submit" class="btn btn-primary px-4">
                    <i class="bi bi-check2-circle me-1"></i>Record Payment &amp; Issue Receipt
                </button>
                <a href="<?= e(url('admin/payments.php')) ?>" class="btn btn-light border px-4">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php
$billsJson = json_encode($billsPayload, JSON_THROW_ON_ERROR);
$selectedBillId = $form['bill_id'];

$pageScripts = <<<HTML
<script>
document.addEventListener('DOMContentLoaded', function () {
    const allBills = {$billsJson};
    const tenantEl = document.getElementById('tenant_id');
    const typeEl = document.getElementById('bill_type');
    const billEl = document.getElementById('bill_id');
    const amtEl = document.getElementById('amount');
    const initialBillId = '{$selectedBillId}';

    function refreshBills() {
        const tid = parseInt(tenantEl.value || '0', 10);
        const btype = typeEl.value;
        billEl.innerHTML = '';

        const matches = allBills.filter(b => b.tenant_id === tid && b.bill_type === btype);
        if (matches.length === 0) {
            const opt = document.createElement('option');
            opt.value = '';
            opt.textContent = tid ? 'No unpaid/partial ' + btype + ' bills for this tenant' : 'Select Tenant & Bill Type first...';
            billEl.appendChild(opt);
            return;
        }

        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = 'Select bill...';
        billEl.appendChild(placeholder);

        matches.forEach(b => {
            const opt = document.createElement('option');
            opt.value = String(b.id);
            opt.textContent = b.label;
            opt.dataset.due = String(b.due);
            if (initialBillId && String(b.id) === initialBillId) {
                opt.selected = true;
            }
            billEl.appendChild(opt);
        });
    }

    tenantEl.addEventListener('change', refreshBills);
    typeEl.addEventListener('change', refreshBills);
    billEl.addEventListener('change', function () {
        const sel = this.options[this.selectedIndex];
        if (sel && sel.dataset.due) {
            amtEl.value = parseFloat(sel.dataset.due).toFixed(2);
        }
    });

    refreshBills();
});
</script>
HTML;

require_once __DIR__ . '/../includes/footer.php';
