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
    'title'           => '',
    'content'         => '',
    'target_audience' => 'all',
    'priority'        => 'normal',
    'is_pinned'       => 0,
    'publish_date'    => date('Y-m-d'),
    'expires_at'      => date('Y-m-d', strtotime('+14 days')),
    'status'          => 'active',
];
$oldStatus = 'draft';

if ($isEdit) {
    $stmt = $pdo->prepare('SELECT * FROM notices WHERE id = :id AND building_id = :bid LIMIT 1');
    $stmt->execute([':id' => $editId, ':bid' => $buildingId]);
    $row = $stmt->fetch();
    if (!$row) {
        set_flash('danger', 'Notice not found.');
        redirect('admin/notices.php');
    }
    $oldStatus = $row['status'];
    $form = [
        'title'           => $row['title'],
        'content'         => $row['content'],
        'target_audience' => $row['target_audience'],
        'priority'        => $row['priority'],
        'is_pinned'       => (int)$row['is_pinned'],
        'publish_date'    => (string)($row['publish_date'] ?? date('Y-m-d', strtotime($row['created_at']))),
        'expires_at'      => (string)($row['expires_at'] ?? ''),
        'status'          => $row['status'],
    ];
}

$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $form['title']           = trim((string)($_POST['title'] ?? ''));
    $form['content']         = trim((string)($_POST['content'] ?? ''));
    $form['target_audience'] = strtolower(trim((string)($_POST['target_audience'] ?? 'all')));
    $form['priority']        = strtolower(trim((string)($_POST['priority'] ?? 'normal')));
    $form['is_pinned']       = isset($_POST['is_pinned']) ? 1 : 0;
    $form['publish_date']    = trim((string)($_POST['publish_date'] ?? ''));
    $form['expires_at']      = trim((string)($_POST['expires_at'] ?? ''));
    $form['status']          = strtolower(trim((string)($_POST['status'] ?? 'active')));

    if ($form['title'] === '' || strlen($form['title']) > 180) {
        $errors[] = 'Notice title is required (max 180 characters).';
    }
    if ($form['content'] === '') {
        $errors[] = 'Notice description is required.';
    }
    if (!in_array($form['target_audience'], ['all', 'tenants', 'caretakers'], true)) {
        $errors[] = 'Invalid target audience.';
    }
    if (!in_array($form['priority'], ['normal', 'important', 'urgent'], true)) {
        $errors[] = 'Invalid priority.';
    }
    if (!in_array($form['status'], ['active', 'draft', 'archived'], true)) {
        $errors[] = 'Invalid status.';
    }
    if ($form['publish_date'] !== '' && strtotime($form['publish_date']) === false) {
        $errors[] = 'Invalid publication date.';
    }
    if ($form['expires_at'] !== '' && strtotime($form['expires_at']) === false) {
        $errors[] = 'Invalid expiry date.';
    }
    if ($form['publish_date'] !== '' && $form['expires_at'] !== '' && $form['expires_at'] < $form['publish_date']) {
        $errors[] = 'Expiry date cannot be earlier than publication date.';
    }

    if (empty($errors)) {
        $isUrgent = $form['priority'] === 'urgent' ? 1 : 0;
        $pubDateVal = $form['publish_date'] !== '' ? $form['publish_date'] : date('Y-m-d');
        $expDateVal = $form['expires_at'] !== '' ? $form['expires_at'] : null;

        try {
            $pdo->beginTransaction();

            if ($isEdit) {
                $upd = $pdo->prepare(
                    'UPDATE notices
                     SET title = :title, content = :content, target_audience = :aud,
                         priority = :prio, is_urgent = :urgent, is_pinned = :pinned,
                         publish_date = :pdate, expires_at = :edate, status = :status
                     WHERE id = :id AND building_id = :bid'
                );
                $upd->execute([
                    ':title'   => $form['title'],
                    ':content' => $form['content'],
                    ':aud'     => $form['target_audience'],
                    ':prio'    => $form['priority'],
                    ':urgent'  => $isUrgent,
                    ':pinned'  => $form['is_pinned'],
                    ':pdate'   => $pubDateVal,
                    ':edate'   => $expDateVal,
                    ':status'  => $form['status'],
                    ':id'      => $editId,
                    ':bid'     => $buildingId,
                ]);
                $noticeId = $editId;
            } else {
                $ins = $pdo->prepare(
                    'INSERT INTO notices
                        (building_id, title, content, target_audience, priority, is_urgent, is_pinned, publish_date, published_by, expires_at, status)
                     VALUES
                        (:bid, :title, :content, :aud, :prio, :urgent, :pinned, :pdate, :pub_by, :edate, :status)'
                );
                $ins->execute([
                    ':bid'     => $buildingId,
                    ':title'   => $form['title'],
                    ':content' => $form['content'],
                    ':aud'     => $form['target_audience'],
                    ':prio'    => $form['priority'],
                    ':urgent'  => $isUrgent,
                    ':pinned'  => $form['is_pinned'],
                    ':pdate'   => $pubDateVal,
                    ':pub_by'  => $user['id'],
                    ':edate'   => $expDateVal,
                    ':status'  => $form['status'],
                ]);
                $noticeId = (int)$pdo->lastInsertId();
            }

            // Notify target audience when newly published and currently active/non-expired
            $today = date('Y-m-d');
            $isCurrentlyLive = $form['status'] === 'active'
                && $pubDateVal <= $today
                && ($expDateVal === null || $expDateVal >= $today);
            if ($isCurrentlyLive && (!$isEdit || $oldStatus !== 'active')) {
                $rolesToNotify = match ($form['target_audience']) {
                    'tenants'    => ['tenant'],
                    'caretakers' => ['caretaker'],
                    default      => ['tenant', 'caretaker'],
                };
                $inPlaceholders = implode(',', array_fill(0, count($rolesToNotify), '?'));
                $uStmt = $pdo->prepare(
                    "SELECT id, role FROM users WHERE building_id = ? AND status = 'active' AND role IN ($inPlaceholders)"
                );
                $uStmt->execute(array_merge([$buildingId], $rolesToNotify));
                foreach ($uStmt->fetchAll() as $recipient) {
                    $link = $recipient['role'] === 'tenant' ? 'tenant/notice_view.php?id=' . $noticeId : 'caretaker/dashboard.php';
                    create_notification(
                        $buildingId,
                        (int)$recipient['id'],
                        'notice',
                        ($isUrgent ? '[Urgent Notice] ' : 'New Notice: ') . $form['title'],
                        mb_strimwidth($form['content'], 0, 120, '...'),
                        $link
                    );
                }
            }

            $pdo->commit();
            set_flash('success', 'Notice saved successfully.');
            redirect('admin/notice_view.php?id=' . $noticeId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Notice save error: ' . $e->getMessage());
            $errors[] = 'Failed to save notice.';
        }
    }
}

$pageTitle = $isEdit ? 'Edit Notice' : 'Create Notice';
$pageHeading = $isEdit ? 'Edit Notice' : 'Create Building Notice';
$pageSubtitle = 'Publish announcements to residents and staff';
$activePage = 'notices';

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
require_once __DIR__ . '/../includes/topbar.php';
?>

<div class="mb-3">
    <a href="<?= e(url('admin/notices.php')) ?>" class="btn btn-light border btn-sm">
        <i class="bi bi-arrow-left me-1"></i>Back to Notices
    </a>
</div>

<div class="card border-0 shadow-sm" style="max-width: 820px;">
    <div class="card-header bg-white border-0 pt-3 pb-2">
        <h2 class="h6 fw-bold mb-0">Notice Details</h2>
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

        <form method="post" action="<?= e(url('admin/notice_form.php' . ($isEdit ? '?id=' . $editId : ''))) ?>" novalidate>
            <?= csrf_field() ?>

            <div class="row g-3">
                <div class="col-12">
                    <label for="title" class="form-label small fw-semibold">Notice Title <span class="text-danger">*</span></label>
                    <input type="text" id="title" name="title" class="form-control" value="<?= e($form['title']) ?>" required>
                </div>

                <div class="col-md-4">
                    <label for="priority" class="form-label small fw-semibold">Priority</label>
                    <select id="priority" name="priority" class="form-select">
                        <option value="normal" <?= $form['priority'] === 'normal' ? 'selected' : '' ?>>Normal</option>
                        <option value="important" <?= $form['priority'] === 'important' ? 'selected' : '' ?>>Important</option>
                        <option value="urgent" <?= $form['priority'] === 'urgent' ? 'selected' : '' ?>>Urgent</option>
                    </select>
                </div>

                <div class="col-md-4">
                    <label for="target_audience" class="form-label small fw-semibold">Audience</label>
                    <select id="target_audience" name="target_audience" class="form-select">
                        <option value="all" <?= $form['target_audience'] === 'all' ? 'selected' : '' ?>>All (Tenants &amp; Caretakers)</option>
                        <option value="tenants" <?= $form['target_audience'] === 'tenants' ? 'selected' : '' ?>>Tenants Only</option>
                        <option value="caretakers" <?= $form['target_audience'] === 'caretakers' ? 'selected' : '' ?>>Caretakers Only</option>
                    </select>
                </div>

                <div class="col-md-4">
                    <label for="status" class="form-label small fw-semibold">Publication Status</label>
                    <select id="status" name="status" class="form-select">
                        <option value="active" <?= $form['status'] === 'active' ? 'selected' : '' ?>>Published</option>
                        <option value="draft" <?= $form['status'] === 'draft' ? 'selected' : '' ?>>Unpublished (Draft)</option>
                        <option value="archived" <?= $form['status'] === 'archived' ? 'selected' : '' ?>>Archived</option>
                    </select>
                </div>

                <div class="col-md-4">
                    <label for="publish_date" class="form-label small fw-semibold">Publication Date</label>
                    <input type="date" id="publish_date" name="publish_date" class="form-control" value="<?= e($form['publish_date']) ?>">
                </div>

                <div class="col-md-4">
                    <label for="expires_at" class="form-label small fw-semibold">Expiry Date (Optional)</label>
                    <input type="date" id="expires_at" name="expires_at" class="form-control" value="<?= e($form['expires_at']) ?>">
                </div>

                <div class="col-md-4 d-flex align-items-end">
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="checkbox" id="is_pinned" name="is_pinned" value="1" <?= (int)$form['is_pinned'] === 1 ? 'checked' : '' ?>>
                        <label class="form-check-label small fw-semibold" for="is_pinned">Pin to top of Notice Board</label>
                    </div>
                </div>

                <div class="col-12">
                    <label for="content" class="form-label small fw-semibold">Detailed Description <span class="text-danger">*</span></label>
                    <textarea id="content" name="content" rows="5" class="form-control" required><?= e($form['content']) ?></textarea>
                </div>
            </div>

            <div class="d-flex gap-2 mt-4">
                <button type="submit" class="btn btn-primary px-4">
                    <i class="bi bi-check-lg me-1"></i><?= $isEdit ? 'Save Notice' : 'Create Notice' ?>
                </button>
                <a href="<?= e(url('admin/notices.php')) ?>" class="btn btn-light border px-4">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php
require_once __DIR__ . '/../includes/footer.php';
