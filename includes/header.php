<?php
declare(strict_types=1);

/**
 * Smart Building Management - Shared HTML Header
 * Expects $pageTitle (string) and optional $bodyClass (string).
 */
$pageTitle = $pageTitle ?? APP_NAME;
$bodyClass = $bodyClass ?? 'app-body';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?> | <?= e(APP_NAME) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="<?= e(url('assets/css/style.css')) ?>" rel="stylesheet">
</head>
<body class="<?= e($bodyClass) ?>" data-base-url="<?= e(BASE_URL) ?>" data-csrf-token="<?= e(csrf_token()) ?>">
<?php if (is_logged_in()): ?>
<div class="app-shell">
<?php endif; ?>
