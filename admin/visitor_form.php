<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_role('admin');

$pdo = get_db();
$user = current_user();
$buildingId = current_building_id();

$editId = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$isEdit = $editId > 0;

$form = [
    'visitor_name'  => '',
    'visitor_phone' => '',
    'unit_id'       => '',
    'purpose'       => '',
    'entry_time'    => date('Y-m-d\TH:i'),
    'exit_time'     => '',
    'authorized_by' => $user['name'],
    'notes'         => '',
];

if ($isEdit) {
    $stmt = $pdo->prepare('SELECT * FROM visitors WHERE id = :id AND building_id = :bid LIMIT 1');
    $stmt->execute([':id' => $editId, ':bid' => $buildingId]);
    $row = $stmt->fetch();
    if (!$row) {
        set_flash('danger', 'Visitor record not found.');
        redirect('admin/visitors.php');
    }
    $form = [
        'visitor_name'  => $row['visitor_name'],
        'visitor_phone' => $row['visitor_phone'],
        'unit_id'       => (string)$row['unit_id'],
        'purpose'       => (string)($row['purpose'] ?? ''),
        'entry_time'    => date('Y-m-d\TH:i', strtotime($row['entry_time'])),
        'exit_time'     => !empty($row['exit_time']) ? date('Y-m-d\TH:i', strtotime($row['exit_time'])) : '',
        'authorized_by' => (string)($row['authorized_by'] ?? ''),
        'notes'         => (string)($row['notes'] ?? ''),
    ];
}

$unitsStmt = $pdo->prepare("SELECT id, unit_number, floor_number FROM units WHERE building_id = :bid AND status != 'inactive' ORDER BY floor_number ASC, unit_number ASC");
$unitsStmt->execute([':bid' => $buildingId]);
$units = $unitsStmt->fetchAll();

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $form['visitor_name']  = trim((string)($_POST['visitor_name'] ?? ''));
    $form['visitor_phone'] = trim((string)($_POST['visitor_phone'] ?? ''));
    $form['unit_id']       = trim((string)($_POST['unit_id'] ?? ''));
    $form['purpose']       = trim((string)($_POST['purpose'] ?? ''));
    $form['entry_time']    = trim((string)($_POST['entry_time'] ?? ''));
    $form['exit_time']     = trim((string)($_POST['exit_time'] ?? ''));
    $form['authorized_by'] = trim((string)($_POST['authorized_by'] ?? ''));
    $form['notes']         = trim((string)($_POST['notes'] ?? ''));

    if ($form['visitor_name'] === '' || strlen($form['visitor_name']) > 120) {
        $errors[] = 'Visitor name is required.';
    }
    if (!preg_match('/^[0-9+\-\s()]{7,20}$/', $form['visitor_phone'])) {
        $errors[] = 'Please enter a valid visitor phone number.';
    }
    if ($form['unit_id'] === '' || !ctype_digit($form['unit_id'])) {
        $errors[] = 'Please select a destination flat.';
    }
    if ($form['entry_time'] === '' || strtotime($form['entry_time']) === false) {
        $errors[] = 'Valid entry date and time is required.';
    }
    if ($form['exit_time'] !== '' && strtotime($form['exit_time']) === false) {
        $errors[] = 'Invalid exit date and time.';
    }
    if ($form['entry_time'] !== '' && $form['exit_time'] !== '' && strtotime($form['exit_time']) < strtotime($form['entry_time'])) {
        $errors[] = 'Exit time cannot be earlier than entry time.';
    }

    $unitIdVal = ctype_digit($form['unit_id']) ? (int)$form['unit_id'] : 0;

    // Verify flat belongs to building
    if (empty($errors)) {
        $uChk = $pdo->prepare('SELECT id FROM units WHERE id = :id AND building_id = :bid LIMIT 1');
        $uChk->execute([':id' => $unitIdVal, ':bid' => $buildingId]);
        if (!$uChk->fetch()) {
            $errors[] = 'Selected destination flat does not belong to this building.';
        }
    }

    // Prevent duplicate active entry for same phone + flat when no exit_time
    if (empty($errors) && $form['exit_time'] === '') {
        $dupStmt = $pdo->prepare(
            'SELECT id FROM visitors
             WHERE building_id = :bid AND unit_id = :uid AND visitor_phone = :phone AND exit_time IS NULL AND id != :eid
             LIMIT 1'
        );
        $dupStmt->execute([
            ':bid'   => $buildingId,
            ':uid'   => $unitIdVal,
            ':phone' => $form['visitor_phone'],
            ':eid'   => $editId,
        ]);
        if ($dupStmt->fetch()) {
            $errors[] = 'This visitor is already checked in (active entry without exit) for the selected flat.';
        }
    }

    if (empty($errors)) {
        $entryFormatted = date('Y-m-d H:i:s', strtotime($form['entry_time']));
        $exitFormatted = $form['exit_time'] !== '' ? date('Y-m-d H:i:s', strtotime($form['exit_time'])) : null;

        if ($isEdit) {
            $upd = $pdo->prepare(
                'UPDATE visitors
                 SET unit_id = :uid, visitor_name = :vname, visitor_phone = :vphone,
                     purpose = :purpose, entry_time = :etime, exit_time = :xtime,
                     authorized_by = :authby, notes = :notes
                 WHERE id = :id AND building_id = :bid'
            );
            $upd->execute([
                ':uid'     => $unitIdVal,
                ':vname'   => $form['visitor_name'],
                ':vphone'  => $form['visitor_phone'],
                ':purpose' => $form['purpose'] !== '' ? $form['purpose'] : null,
                ':etime'   => $entryFormatted,
                ':xtime'   => $exitFormatted,
                ':authby'  => $form['authorized_by'] !== '' ? $form['authorized_by'] : null,
                ':notes'   => $form['notes'] !== '' ? $form['notes'] : null,
                ':id'      => $editId,
                ':bid'     => $buildingId,
            ]);
            set_flash('success', 'Visitor record updated.');
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO visitors (building_id, unit_id, visitor_name, visitor_phone, purpose, entry_time, exit_time, logged_by, authorized_by, notes)
                 VALUES (:bid, :uid, :vname, :vphone, :purpose, :etime, :xtime, :logger, :authby, :notes)'
            );
            $ins->execute([
                ':bid'     => $buildingId,
                ':uid'     => $unitIdVal,
                ':vname'   => $form['visitor_name'],
                ':vphone'  => $form['visitor_phone'],
                ':purpose' => $form['purpose'] !== '' ? $form['purpose'] : null,
                ':etime'   => $entryFormatted,
                ':xtime'   => $exitFormatted,
                ':logger'  => $user['id'],
                ':authby'  => $form['authorized_by'] !== '' ? $form['authorized_by'] : null,
                ':notes'   => $form['notes'] !== '' ? $form['notes'] : null,
            ]);
            set_flash('success', 'Visitor registered successfully.');
        }

        redirect('admin/visitors.php');
    }
}

$pageTitle = $isEdit ? 'Edit Visitor' : 'Register Visitor';
$pageHeading = $isEdit ? 'Edit Visitor Entry' : 'Register Building Visitor';
$pageSubtitle = 'Log visitor arrival, destination flat, and authorization';
$activePage = 'visitors';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="mb-3">
    <a href="<?= e(url('admin/visitors.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Visitor Log
    </a>
</div>

<div class="card border-0 shadow-sm" style="max-width: 780px;">
    <div class="card-header bg-white border-0 pt-3 pb-2">
        <h2 class="h6 fw-bold mb-0">Visitor Information</h2>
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

        <form method="post" action="<?= e(url('admin/visitor_form.php' . ($isEdit ? '?id=' . $editId : ''))) ?>" novalidate>
            <?= csrf_field() ?>

            <div class="row g-3">
                <div class="col-md-6">
                    <label for="visitor_name" class="form-label small fw-semibold">Visitor Name <span class="text-danger">*</span></label>
                    <input type="text" id="visitor_name" name="visitor_name" class="form-control" value="<?= e($form['visitor_name']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label for="visitor_phone" class="form-label small fw-semibold">Phone Number <span class="text-danger">*</span></label>
                    <input type="text" id="visitor_phone" name="visitor_phone" class="form-control" value="<?= e($form['visitor_phone']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label for="unit_id" class="form-label small fw-semibold">Destination Flat <span class="text-danger">*</span></label>
                    <select id="unit_id" name="unit_id" class="form-select" required>
                        <option value="">Select Flat...</option>
                        <?php foreach ($units as $un): ?>
                            <option value="<?= (int)$un['id'] ?>" <?= (string)$un['id'] === $form['unit_id'] ? 'selected' : '' ?>>
                                Flat <?= e($un['unit_number']) ?> (Floor <?= (int)$un['floor_number'] ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label for="purpose" class="form-label small fw-semibold">Purpose of Visit</label>
                    <input type="text" id="purpose" name="purpose" class="form-control" value="<?= e($form['purpose']) ?>" placeholder="e.g. Family visit, Delivery, Maintenance">
                </div>
                <div class="col-md-6">
                    <label for="entry_time" class="form-label small fw-semibold">Entry Date &amp; Time <span class="text-danger">*</span></label>
                    <input type="datetime-local" id="entry_time" name="entry_time" class="form-control" value="<?= e($form['entry_time']) ?>" required>
                </div>
                <div class="col-md-6">
                    <label for="exit_time" class="form-label small fw-semibold">Exit Date &amp; Time (Leave blank if inside)</label>
                    <input type="datetime-local" id="exit_time" name="exit_time" class="form-control" value="<?= e($form['exit_time']) ?>">
                </div>
                <div class="col-12">
                    <label for="authorized_by" class="form-label small fw-semibold">Authorized By</label>
                    <input type="text" id="authorized_by" name="authorized_by" class="form-control" value="<?= e($form['authorized_by']) ?>" placeholder="Resident or staff who approved entry">
                </div>
                <div class="col-12">
                    <label for="notes" class="form-label small fw-semibold">Notes</label>
                    <textarea id="notes" name="notes" rows="2" class="form-control"><?= e($form['notes']) ?></textarea>
                </div>
            </div>

            <div class="d-flex gap-2 mt-4">
                <button type="submit" class="btn btn-primary px-4">
                    <i class="bi bi-check-lg me-1"></i><?= $isEdit ? 'Save Record' : 'Register Visitor' ?>
                </button>
                <a href="<?= e(url('admin/visitors.php')) ?>" class="btn btn-light border px-4">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
