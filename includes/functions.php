<?php
declare(strict_types=1);

/**
 * Smart Building Management - Shared Utility & UI Helpers
 */

/**
 * HTML-escape output to prevent XSS.
 */
function e(mixed $value): string
{
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Build an application URL using auto-detected BASE_URL.
 */
function url(string $path = ''): string
{
    $clean = ltrim($path, '/');
    if ($clean === '') {
        return BASE_URL === '' ? '/' : BASE_URL . '/';
    }
    return (BASE_URL === '' ? '' : BASE_URL) . '/' . $clean;
}

/**
 * Redirect cleanly and terminate execution.
 */
function redirect(string $path): never
{
    $target = preg_match('#^https?://#i', $path) ? $path : url($path);
    header('Location: ' . $target);
    exit;
}

/**
 * Store a one-time flash message in session.
 */
function set_flash(string $type, string $message): void
{
    if (!isset($_SESSION['_flashes']) || !is_array($_SESSION['_flashes'])) {
        $_SESSION['_flashes'] = [];
    }
    $_SESSION['_flashes'][] = [
        'type'    => $type,
        'message' => $message,
    ];
}

/**
 * Retrieve and clear flash messages.
 */
function get_flashes(): array
{
    $flashes = $_SESSION['_flashes'] ?? [];
    unset($_SESSION['_flashes']);
    return is_array($flashes) ? $flashes : [];
}

/**
 * Format currency amounts consistently.
 */
function format_money(float|int|string|null $amount): string
{
    $num = (float)($amount ?? 0);
    return CURRENCY_SYMBOL . ' ' . number_format($num, 2);
}

/**
 * Format date or datetime string safely.
 */
function format_date(?string $date, string $format = 'd M Y'): string
{
    if ($date === null || trim($date) === '') {
        return '—';
    }
    $ts = strtotime($date);
    return $ts === false ? e($date) : date($format, $ts);
}

/**
 * Render a Bootstrap 5 status pill badge.
 */
function status_badge(string $status): string
{
    $norm = strtolower(trim($status));
    $map = [
        'paid'        => ['success', 'Paid'],
        'approved'    => ['success', 'Approved'],
        'resolved'    => ['success', 'Resolved'],
        'completed'   => ['success', 'Completed'],
        'occupied'    => ['primary', 'Occupied'],
        'active'      => ['success', 'Active'],
        'vacant'      => ['info', 'Vacant'],
        'partial'     => ['warning', 'Partial'],
        'pending'     => ['warning', 'Pending'],
        'assigned'    => ['info', 'Assigned'],
        'in_progress' => ['primary', 'In Progress'],
        'unpaid'      => ['danger', 'Unpaid'],
        'overdue'     => ['danger', 'Overdue'],
        'rejected'    => ['danger', 'Rejected'],
        'cancelled'   => ['secondary', 'Cancelled'],
        'maintenance' => ['warning', 'Maintenance'],
        'inactive'    => ['secondary', 'Inactive'],
        'former'      => ['dark', 'Former'],
        'suspended'   => ['danger', 'Suspended'],
        'urgent'      => ['danger', 'Urgent'],
        'important'   => ['warning', 'Important'],
        'normal'      => ['info', 'Normal'],
        'draft'       => ['secondary', 'Unpublished'],
        'archived'    => ['dark', 'Archived'],
        'high'        => ['warning', 'High'],
        'medium'      => ['info', 'Medium'],
        'low'         => ['secondary', 'Low'],
    ];

    [$color, $label] = $map[$norm] ?? ['secondary', ucwords(str_replace('_', ' ', $norm))];
    return sprintf('<span class="badge rounded-pill text-bg-%s bg-opacity-75 px-3 py-1 fw-medium">%s</span>', e($color), e($label));
}

/**
 * Fetch active building metadata for the current session/building.
 */
function current_building_info(): array
{
    static $cache = [];
    $buildingId = current_building_id();

    if (isset($cache[$buildingId])) {
        return $cache[$buildingId];
    }

    $pdo = get_db();
    $stmt = $pdo->prepare('SELECT * FROM buildings WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $buildingId]);
    $row = $stmt->fetch();

    $cache[$buildingId] = $row ?: [
        'id'              => $buildingId,
        'name'            => APP_NAME . ' Building',
        'code'            => 'BLD-01',
        'address'         => '',
        'city'            => '',
        'currency_symbol' => CURRENCY_SYMBOL,
    ];

    return $cache[$buildingId];
}

/**
 * Fetch latest notifications for a user.
 */
function get_user_notifications(int $userId, int $limit = 6): array
{
    $pdo = get_db();
    $stmt = $pdo->prepare(
        'SELECT id, type, title, message, link_url, is_read, created_at
         FROM notifications
         WHERE user_id = :user_id
         ORDER BY is_read ASC, created_at DESC
         LIMIT :lim'
    );
    $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
    $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $stmt->execute();

    return $stmt->fetchAll();
}

/**
 * Count unread notifications for a user.
 */
function count_unread_notifications(int $userId): int
{
    $pdo = get_db();
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = :user_id AND is_read = 0');
    $stmt->execute([':user_id' => $userId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Create an in-app notification for a specific user.
 */
function create_notification(int $buildingId, int $userId, string $type, string $title, string $message, ?string $linkUrl = null): void
{
    $pdo = get_db();
    $stmt = $pdo->prepare(
        'INSERT INTO notifications (building_id, user_id, type, title, message, link_url)
         VALUES (:bid, :uid, :type, :title, :msg, :link)'
    );
    $stmt->execute([
        ':bid'   => $buildingId,
        ':uid'   => $userId,
        ':type'  => $type,
        ':title' => $title,
        ':msg'   => $message,
        ':link'  => $linkUrl,
    ]);
}

/**
 * Validate and store an uploaded image securely under uploads/<subDir>/.
 * Returns ['ok' => true, 'path' => 'uploads/...'] or ['ok' => false, 'error' => '...'].
 */
function handle_image_upload(array $file, string $subDir): array
{
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'path' => null];
    }

    if ((int)$file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'File upload failed with error code ' . (int)$file['error'] . '.'];
    }

    if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        return ['ok' => false, 'error' => 'Invalid upload source.'];
    }

    if ((int)($file['size'] ?? 0) <= 0 || (int)$file['size'] > UPLOAD_MAX_BYTES) {
        return ['ok' => false, 'error' => 'Uploaded image must be between 1 byte and 5 MB.'];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($file['tmp_name']);
    $allowedMimes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    if (!is_string($mime) || !isset($allowedMimes[$mime])) {
        return ['ok' => false, 'error' => 'Only JPG, PNG, WEBP, and GIF images are allowed.'];
    }

    // Verify image header integrity
    if (@getimagesize($file['tmp_name']) === false) {
        return ['ok' => false, 'error' => 'Uploaded file is not a valid image.'];
    }

    $cleanSubDir = preg_replace('/[^a-zA-Z0-9_-]/', '', $subDir);
    $targetDir = UPLOAD_PATH . DIRECTORY_SEPARATOR . $cleanSubDir;
    if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true)) {
        return ['ok' => false, 'error' => 'Unable to prepare upload directory.'];
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $allowedMimes[$mime];
    $destPath = $targetDir . DIRECTORY_SEPARATOR . $filename;

    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        return ['ok' => false, 'error' => 'Failed to save uploaded image.'];
    }

    return ['ok' => true, 'path' => 'uploads/' . $cleanSubDir . '/' . $filename];
}

/**
 * Standard Phase 3 complaint categories.
 */
function complaint_categories(): array
{
    return [
        'Water Problem',
        'Gas Problem',
        'Electricity Problem',
        'Bathroom Problem',
        'Door / Window Problem',
        'Roof Problem',
        'Lift Problem',
        'Cleaning Problem',
        'Security Problem',
        'Other',
    ];
}

/**
 * Standard Phase 3 maintenance categories.
 */
function maintenance_categories(): array
{
    return [
        'Lift Maintenance',
        'Generator Maintenance',
        'Water Pump',
        'CCTV',
        'Electrical Repair',
        'Plumbing',
        'Cleaning',
        'Painting',
        'Other',
    ];
}

/**
 * Standard Phase 4 building expense categories.
 */
function expense_categories(): array
{
    return [
        'Caretaker Salary',
        'Cleaning',
        'Electricity (Common Area)',
        'Water Pump',
        'Lift Servicing',
        'Generator Maintenance',
        'Repairs',
        'Security',
        'Other',
    ];
}

/**
 * Standard Phase 5 utility bill categories.
 */
function utility_categories(): array
{
    return [
        'Gas Bill',
        'Water Bill',
        'Electricity Bill',
        'Internet Bill',
        'Other Utility Bill',
    ];
}

/**
 * Determine effective bill status (auto-detects overdue from due_date & unpaid status).
 */
function effective_bill_status(string $status, ?string $dueDate): string
{
    if (in_array($status, ['unpaid', 'partial'], true) && !empty($dueDate) && $dueDate < date('Y-m-d')) {
        return 'overdue';
    }
    return $status;
}

/**
 * Format billing month/year label safely.
 */
function format_billing_period(int $month, int $year): string
{
    $ts = mktime(0, 0, 0, max(1, min(12, $month)), 1, $year);
    return $ts === false ? ($month . '/' . $year) : date('F Y', $ts);
}

/**
 * Standard Phase 6 payment methods.
 */
function payment_methods(): array
{
    return [
        'cash'   => 'Cash',
        'bank'   => 'Bank Transfer',
        'bkash'  => 'bKash',
        'nagad'  => 'Nagad',
        'rocket' => 'Rocket',
        'other'  => 'Other',
    ];
}

/**
 * Human-readable payment method label.
 */
function payment_method_label(string $method): string
{
    $map = payment_methods();
    return $map[strtolower(trim($method))] ?? ucfirst($method);
}

/**
 * Generate a unique digital receipt number for a payment.
 */
function generate_receipt_number(PDO $pdo, int $paymentId): string
{
    $year = date('Y');
    $base = sprintf('RCP-%s-%04d', $year, $paymentId);
    $chk = $pdo->prepare('SELECT id FROM receipts WHERE receipt_number = :num LIMIT 1');
    $chk->execute([':num' => $base]);
    if (!$chk->fetch()) {
        return $base;
    }
    return sprintf('RCP-%s-%04d-%s', $year, $paymentId, strtoupper(bin2hex(random_bytes(2))));
}
