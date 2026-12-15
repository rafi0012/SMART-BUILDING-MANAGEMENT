<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();

$editId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$isEdit = $editId > 0;
$categories = expense_categories();

$form = [
    'title'          => '',
    'category'       => $categories[0],
    'amount'         => '',
    'expense_date'   => date('Y-m-d'),
    'payment_method' => 'cash',
    'vendor_name'    => '',
    'description'    => '',
    'receipt_path'   => '',
];

if ($isEdit) {
    $stmt = $pdo->prepare('SELECT * FROM expenses WHERE id = :id AND building_id = :bid LIMIT 1');
    $stmt->execute([':id' => $editId, ':bid' => $buildingId]);
    $row = $stmt->fetch();
    if (!$row) {
        set_flash('danger', 'Expense record not found.');
        redirect('admin/expenses.php');
    }
    $form = [
        'title'          => $row['title'],
        'category'       => $row['category'],
        'amount'         => (string)$row['amount'],
        'expense_date'   => $row['expense_date'],
        'payment_method' => $row['payment_method'],
        'vendor_name'    => (string)($row['vendor_name'] ?? ''),
        'description'    => (string)($row['description'] ?? ''),
        'receipt_path'   => (string)($row['receipt_path'] ?? ''),
    ];
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $form['title']          = trim((string)($_POST['title'] ?? ''));
    $form['category']       = trim((string)($_POST['category'] ?? ''));
    $form['amount']         = trim((string)($_POST['amount'] ?? ''));
    $form['expense_date']   = trim((string)($_POST['expense_date'] ?? ''));
    $form['payment_method'] = strtolower(trim((string)($_POST['payment_method'] ?? 'cash')));
    $form['vendor_name']    = trim((string)($_POST['vendor_name'] ?? ''));
    $form['description']    = trim((string)($_POST['description'] ?? ''));

    if ($form['title'] === '' || strlen($form['title']) > 180) {
        $errors[] = 'Expense title is required.';
    }
    if (!in_array($form['category'], $categories, true)) {
        $errors[] = 'Please select a valid expense category.';
    }
    if ($form['amount'] === '' || !is_numeric($form['amount']) || (float)$form['amount'] <= 0) {
        $errors[] = 'Expense amount must be a positive number.';
    }
    if ($form['expense_date'] === '' || strtotime($form['expense_date']) === false) {
        $errors[] = 'Valid expense date is required.';
    }
    if (!in_array($form['payment_method'], ['cash', 'bank', 'bkash', 'nagad', 'other'], true)) {
        $errors[] = 'Invalid payment method.';
    }

    $newReceiptPath = $form['receipt_path'] !== '' ? $form['receipt_path'] : null;
    if (empty($errors) && isset($_FILES['receipt']) && $_FILES['receipt']['error'] !== UPLOAD_ERR_NO_FILE) {
        $upload = handle_image_upload($_FILES['receipt'], 'expenses');
        if (!$upload['ok']) {
            $errors[] = $upload['error'];
        } else {
            $newReceiptPath = $upload['path'];
        }
    }

    if (empty($errors)) {
        $amountFormatted = number_format((float)$form['amount'], 2, '.', '');

        if ($isEdit) {
            $upd = $pdo->prepare(
                'UPDATE expenses
                 SET category = :cat, title = :title, amount = :amt, expense_date = :edate,
                     payment_method = :pm, vendor_name = :vendor, description = :descr, receipt_path = :rpath
                 WHERE id = :id AND building_id = :bid'
            );
            $upd->execute([
                ':cat'    => $form['category'],
                ':title'  => $form['title'],
                ':amt'    => $amountFormatted,
                ':edate'  => $form['expense_date'],
                ':pm'     => $form['payment_method'],
                ':vendor' => $form['vendor_name'] !== '' ? $form['vendor_name'] : null,
                ':descr'  => $form['description'] !== '' ? $form['description'] : null,
                ':rpath'  => $newReceiptPath,
                ':id'     => $editId,
                ':bid'    => $buildingId,
            ]);
            set_flash('success', 'Expense updated successfully.');
            redirect('admin/expense_view.php?id=' . $editId);
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO expenses
                    (building_id, category, title, amount, expense_date, payment_method, vendor_name, description, receipt_path, recorded_by)
                 VALUES
                    (:bid, :cat, :title, :amt, :edate, :pm, :vendor, :descr, :rpath, :rec)'
            );
            $ins->execute([
                ':bid'    => $buildingId,
                ':cat'    => $form['category'],
                ':title'  => $form['title'],
                ':amt'    => $amountFormatted,
                ':edate'  => $form['expense_date'],
                ':pm'     => $form['payment_method'],
                ':vendor' => $form['vendor_name'] !== '' ? $form['vendor_name'] : null,
                ':descr'  => $form['description'] !== '' ? $form['description'] : null,
                ':rpath'  => $newReceiptPath,
                ':rec'    => $user['id'],
            ]);
            $newId = (int)$pdo->lastInsertId();
            set_flash('success', 'Expense recorded successfully.');
            redirect('admin/expense_view.php?id=' . $newId);
        }
    }
}

$pageTitle = $isEdit ? 'Edit Expense' : 'Add Expense';
$pageHeading = $isEdit ? 'Edit Expense Record' : 'Record Building Expense';
$pageSubtitle = 'Log building operational costs and attach receipt proof';
$activePage = 'expenses';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="mb-3">
    <a href="<?= e(url('admin/expenses.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Expenses
    </a>
</div>

<div class="card border-0 shadow-sm" style="max-width: 800px;">
    <div class="card-header bg-white border-0 pt-3 pb-2">
        <h2 class="h6 fw-bold mb-0">Expense Information</h2>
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

        <form method="post" action="<?= e(url('admin/expense_form.php' . ($isEdit ? '?id=' . $editId : ''))) ?>" enctype="multipart/form-data" novalidate>
            <?= csrf_field() ?>

            <div class="row g-3">
                <div class="col-md-8">
                    <label for="title" class="form-label small fw-semibold">Expense Title <span class="text-danger">*</span></label>
                    <input type="text" id="title" name="title" class="form-control" value="<?= e($form['title']) ?>" required>
                </div>
                <div class="col-md-4">
                    <label for="category" class="form-label small fw-semibold">Category <span class="text-danger">*</span></label>
                    <select id="category" name="category" class="form-select" required>
                        <?php foreach ($categories as $cat): ?>
                            <option value="<?= e($cat) ?>" <?= $form['category'] === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-4">
                    <label for="amount" class="form-label small fw-semibold">Amount (<?= e(CURRENCY_SYMBOL) ?>) <span class="text-danger">*</span></label>
                    <input type="number" step="0.01" min="0.01" id="amount" name="amount" class="form-control" value="<?= e($form['amount']) ?>" required>
                </div>
                <div class="col-md-4">
                    <label for="expense_date" class="form-label small fw-semibold">Expense Date <span class="text-danger">*</span></label>
                    <input type="date" id="expense_date" name="expense_date" class="form-control" value="<?= e($form['expense_date']) ?>" required>
                </div>
                <div class="col-md-4">
                    <label for="payment_method" class="form-label small fw-semibold">Payment Method</label>
                    <select id="payment_method" name="payment_method" class="form-select">
                        <?php foreach (['cash' => 'Cash', 'bank' => 'Bank', 'bkash' => 'bKash', 'nagad' => 'Nagad', 'other' => 'Other'] as $k => $lbl): ?>
                            <option value="<?= e($k) ?>" <?= $form['payment_method'] === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-6">
                    <label for="vendor_name" class="form-label small fw-semibold">Paid To (Vendor / Person)</label>
                    <input type="text" id="vendor_name" name="vendor_name" class="form-control" value="<?= e($form['vendor_name']) ?>">
                </div>
                <div class="col-md-6">
                    <label for="receipt" class="form-label small fw-semibold">Receipt / Proof Image (Optional, max 5 MB)</label>
                    <input type="file" id="receipt" name="receipt" class="form-control" accept="image/jpeg,image/png,image/webp,image/gif">
                </div>

                <div class="col-12">
                    <label for="description" class="form-label small fw-semibold">Description &amp; Notes</label>
                    <textarea id="description" name="description" rows="3" class="form-control"><?= e($form['description']) ?></textarea>
                </div>
            </div>

            <div class="d-flex gap-2 mt-4">
                <button type="submit" class="btn btn-primary px-4">
                    <i class="bi bi-check-lg me-1"></i><?= $isEdit ? 'Save Changes' : 'Record Expense' ?>
                </button>
                <a href="<?= e(url('admin/expenses.php')) ?>" class="btn btn-light border px-4">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
