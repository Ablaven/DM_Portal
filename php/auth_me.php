<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

$u = auth_current_user();
if (!$u) {
    platform_json_error(401, 'UNAUTHENTICATED', 'Not authenticated.');
}

echo json_encode([
    'success' => true,
    'data' => [
        'user_id' => $u['user_id'],
        'username' => $u['username'],
        'role' => $u['role'],
        'doctor_id' => $u['doctor_id'],
        'student_id' => $u['student_id'],
        'allowed_pages' => $u['allowed_pages'],
        'is_master' => $u['is_master'],
        'selected_portal_id' => (int)($_SESSION['selected_portal_id'] ?? 0),
        'selected_portal_code' => (string)($_SESSION['selected_portal_code'] ?? ''),
    ],
]);
