<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$buildingId = current_building_id();
$expenseId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;

if ($expenseId <= 0) {
    set_flash('danger', 'Invalid expense ID.');
    redirect('admin/expenses.php');
}

$stmt = $pdo->prepare(
    'SELECT e.*, u.name AS recorder_name
     FROM expenses e
     LEFT JOIN users u ON u.id = e.recorded_by
     WHERE e.id = :id AND e.building_id = :bid
     LIMIT 1'
);
$stmt->execute([':id' => $expenseId, ':bid' => $buildingId]);
$expense = $stmt->fetch();

if (!$expense) {
    set_flash('danger', 'Expense record not found.');
    redirect('admin/expenses.php');
}

$pageTitle = $expense['title'];
$pageHeading = 'Expense #' . $expenseId . ': ' . $expense['title'];
$pageSubtitle = $expense['category'] . ' · ' . format_date($expense['expense_date']);
$activePage = 'expenses';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <a href="<?= e(url('admin/expenses.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Expenses
    </a>
    <a href="<?= e(url('admin/expense_form.php?id=' . $expenseId)) ?>" class="btn btn-primary btn-sm px-3">
        <i class="bi bi-pencil me-1"></i>Edit Expense
    </a>
</div>

<div class="card border-0 shadow-sm" style="max-width: 780px;">
    <div class="card-header bg-white border-0 pt-3 pb-2 d-flex justify-content-between align-items-center">
        <h2 class="h6 fw-bold mb-0">Expense Details</h2>
        <span class="fs-5 fw-bold text-danger"><?= e(format_money($expense['amount'])) ?></span>
    </div>
    <div class="card-body">
        <dl class="row small mb-3">
            <dt class="col-4 text-muted">Category</dt>
            <dd class="col-8 fw-semibold"><?= e($expense['category']) ?></dd>

            <dt class="col-4 text-muted">Expense Date</dt>
            <dd class="col-8"><?= e(format_date($expense['expense_date'])) ?></dd>

            <dt class="col-4 text-muted">Payment Method</dt>
            <dd class="col-8 text-uppercase fw-semibold"><?= e($expense['payment_method']) ?></dd>

            <dt class="col-4 text-muted">Paid To</dt>
            <dd class="col-8"><?= e($expense['vendor_name'] ?: '—') ?></dd>

            <dt class="col-4 text-muted">Recorded By</dt>
            <dd class="col-8"><?= e($expense['recorder_name'] ?: 'Admin') ?></dd>
        </dl>

        <?php if (!empty($expense['description'])): ?>
            <div class="mb-3">
                <div class="text-muted small mb-1">Description / Notes</div>
                <p class="bg-light p-3 rounded-3 small mb-0" style="white-space: pre-line;"><?= e($expense['description']) ?></p>
            </div>
        <?php endif; ?>

        <?php if (!empty($expense['receipt_path'])): ?>
            <div>
                <div class="text-muted small mb-2">Receipt Image</div>
                <a href="<?= e(url($expense['receipt_path'])) ?>" target="_blank" rel="noopener">
                    <img src="<?= e(url($expense['receipt_path'])) ?>" alt="Expense receipt" class="img-fluid rounded-3 border" style="max-height: 360px;">
                </a>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
