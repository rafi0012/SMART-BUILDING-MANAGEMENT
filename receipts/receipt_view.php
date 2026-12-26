<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role(['admin', 'tenant']);

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();
$receiptId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

if ($receiptId <= 0) {
    http_response_code(404);
    exit('Receipt not found.');
}

$sql = 'SELECT r.*, p.bill_type, p.payment_method, p.transaction_id, p.payment_date, p.notes,
               p.rent_bill_id, p.utility_bill_id,
               b.name AS building_name, b.address AS building_address, b.city AS building_city, b.contact_phone AS building_phone,
               u.name AS tenant_name, u.phone AS tenant_phone, u.email AS tenant_email,
               un.unit_number,
               rb.bill_month AS rent_month, rb.bill_year AS rent_year,
               ub.bill_month AS util_month, ub.bill_year AS util_year, ub.utility_category
        FROM receipts r
        INNER JOIN payments p ON p.id = r.payment_id
        INNER JOIN buildings b ON b.id = r.building_id
        INNER JOIN tenants t ON t.id = r.tenant_id
        INNER JOIN users u ON u.id = t.user_id
        LEFT JOIN units un ON un.id = t.unit_id
        LEFT JOIN rent_bills rb ON rb.id = p.rent_bill_id
        LEFT JOIN utility_bills ub ON ub.id = p.utility_bill_id
        WHERE r.id = :rid AND r.building_id = :bid';

$params = [':rid' => $receiptId, ':bid' => $buildingId];
if ($user['role'] === 'tenant') {
    $sql .= ' AND r.tenant_id = :tid';
    $params[':tid'] = (int)$user['tenant_id'];
}
$sql .= ' LIMIT 1';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$receipt = $stmt->fetch();

if (!$receipt) {
    http_response_code(403);
    exit('Access denied: Receipt not found or unauthorized.');
}

$billLabel = $receipt['bill_type'] === 'rent' ? 'Monthly Rent Bill' : ($receipt['utility_category'] ?: 'Utility Bill');
$billPeriod = $receipt['bill_type'] === 'rent'
    ? ($receipt['rent_month'] ? format_billing_period((int)$receipt['rent_month'], (int)$receipt['rent_year']) : '—')
    : ($receipt['util_month'] ? format_billing_period((int)$receipt['util_month'], (int)$receipt['util_year']) : '—');

$backUrl = $user['role'] === 'admin'
    ? url('admin/payment_view.php?id=' . (int)$receipt['payment_id'])
    : url('tenant/payment_details.php?id=' . (int)$receipt['payment_id']);

$pageTitle = 'Receipt ' . $receipt['receipt_number'];
$pageHeading = 'Digital Payment Receipt';
$pageSubtitle = $receipt['receipt_number'];
$activePage = 'payments';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4 d-print-none">
    <a href="<?= e($backUrl) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back
    </a>
    <div class="d-flex gap-2">
        <button type="button" onclick="window.print()" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-printer me-1"></i>Print
        </button>
        <a href="<?= e(url('receipts/receipt_pdf.php?id=' . $receiptId)) ?>" class="btn btn-success btn-sm px-3">
            <i class="bi bi-file-earmark-pdf me-1"></i>Download PDF
        </a>
    </div>
</div>

<div class="card border-0 shadow-sm mx-auto" style="max-width: 760px;">
    <div class="card-body p-4 p-md-5">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 pb-4 mb-4 border-bottom">
            <div>
                <h2 class="h4 fw-bold text-primary mb-1"><?= e($receipt['building_name']) ?></h2>
                <div class="text-muted small"><?= e($receipt['building_address']) ?>, <?= e($receipt['building_city']) ?></div>
                <div class="text-muted small"><?= e($receipt['building_phone']) ?></div>
            </div>
            <div class="text-md-end">
                <span class="badge rounded-pill text-bg-success px-3 py-2 mb-2">OFFICIAL RECEIPT</span>
                <div class="fw-bold fs-5"><?= e($receipt['receipt_number']) ?></div>
                <div class="text-muted small">Issued: <?= e(format_date($receipt['issued_at'], 'd M Y, h:i A')) ?></div>
            </div>
        </div>

        <div class="row g-3 mb-4 small">
            <div class="col-md-6">
                <div class="text-uppercase text-muted fw-semibold mb-1" style="font-size: 0.72rem;">Received From</div>
                <div class="fw-bold fs-6"><?= e($receipt['tenant_name']) ?></div>
                <div class="text-muted">Flat <?= e($receipt['unit_number'] ?: '—') ?></div>
                <div class="text-muted"><?= e($receipt['tenant_phone']) ?></div>
            </div>
            <div class="col-md-6 text-md-end">
                <div class="text-uppercase text-muted fw-semibold mb-1" style="font-size: 0.72rem;">Payment Info</div>
                <div><strong>Payment Date:</strong> <?= e(format_date($receipt['payment_date'])) ?></div>
                <div><strong>Method:</strong> <?= e(payment_method_label($receipt['payment_method'])) ?></div>
                <div><strong>Transaction Ref:</strong> <code><?= e($receipt['transaction_id'] ?: 'N/A') ?></code></div>
            </div>
        </div>

        <div class="table-responsive mb-4">
            <table class="table table-bordered align-middle small mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Description</th>
                        <th>Billing Period</th>
                        <th class="text-end">Amount Paid</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td class="fw-semibold"><?= e($billLabel) ?></td>
                        <td><?= e($billPeriod) ?></td>
                        <td class="text-end fw-bold"><?= e(format_money($receipt['amount'])) ?></td>
                    </tr>
                </tbody>
                <tfoot>
                    <tr class="table-success">
                        <th colspan="2" class="text-end">Total Paid</th>
                        <th class="text-end fs-5"><?= e(format_money($receipt['amount'])) ?></th>
                    </tr>
                </tfoot>
            </table>
        </div>

        <?php if (!empty($receipt['notes'])): ?>
            <div class="bg-light p-3 rounded-3 small mb-4">
                <strong>Notes:</strong> <?= e($receipt['notes']) ?>
            </div>
        <?php endif; ?>

        <div class="text-center text-muted small pt-3 border-top">
            This is a computer-generated digital receipt issued by <?= e(APP_NAME) ?>.
        </div>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
