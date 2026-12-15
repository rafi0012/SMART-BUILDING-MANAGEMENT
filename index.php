<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

if (is_logged_in()) {
    $user = current_user();
    redirect(dashboard_path_for_role($user['role']));
}

redirect('login.php');
