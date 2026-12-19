<?php

declare(strict_types=1);

require_once __DIR__ . '/php/bootstrap.php';

$u = auth_current_user();
if (!$u) {
    header('Location: ' . base_url('login.php'), true, 302);
    exit;
}

$selectedCode = (string)($_SESSION['selected_portal_code'] ?? '');
$selectedPid = (int)($_SESSION['selected_portal_id'] ?? 0);

if ($selectedPid > 0 && $selectedCode !== '' && is_dir(__DIR__ . '/' . $selectedCode . '_portal')) {
    $home = auth_nav_home_href();
    header('Location: ' . base_url($selectedCode . '_portal/' . ltrim($home, '/')), true, 302);
    exit;
}

header('Location: ' . base_url('select_portal.php'), true, 302);
exit;
