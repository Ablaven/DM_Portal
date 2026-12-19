<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/_system_settings_helpers.php';

// Admin only (supports master key via auth_require_roles)
auth_require_roles(['admin'], true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

try {
    $pdo = get_pdo();
    
    // Get current status
    $currentlyDisabled = dmportal_is_qr_attendance_disabled($pdo);
    
    // Toggle it
    $newDisabled = !$currentlyDisabled;
    dmportal_set_setting($pdo, 'qr_attendance_disabled', $newDisabled ? '1' : '0');
    
    // Get updated status
    $status = dmportal_get_qr_attendance_status($pdo);
    
    echo json_encode([
        'success' => true,
        'disabled' => $status['disabled'],
        'enabled' => $status['enabled'],
        'status' => $status['status'],
        'message' => $status['disabled'] 
            ? 'QR attendance disabled. Students can only use manual attendance selection.' 
            : 'QR attendance enabled. Students can scan QR codes to mark attendance.'
    ]);
    
} catch (Exception $e) {
    error_log("QR Attendance toggle failed: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Failed to toggle QR attendance setting']);
}
