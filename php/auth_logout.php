<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    platform_json_error(405, 'METHOD_NOT_ALLOWED', 'Method not allowed. Use POST.');
}

$u = auth_current_user();
if ($u) {
    try {
        $pdo = get_pdo();
        $pid = isset($_SESSION['selected_portal_id']) ? (int)$_SESSION['selected_portal_id'] : null;
        platform_security_log($pdo, 'logout', (int)$u['user_id'], $pid, !empty($u['is_master']));
        platform_record_activity_log($pdo, 'logout', 'auth', $pid, (int)$u['user_id'], (string)$u['username'], (string)$u['role'], 'success', ['is_master' => !empty($u['is_master'])], 'user', (string)$u['user_id'], (string)$u['username']);
    } catch (Throwable $e) {
    }
}

auth_destroy_session();
echo json_encode(['success' => true]);
