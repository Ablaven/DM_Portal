<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/_auth.php';

auth_require_page_access('schedule_builder.php');
auth_require_roles(['admin', 'management']);

try {
    $week_id = (int)($_POST['week_id'] ?? 0);
    
    if ($week_id <= 0) {
        echo json_encode(['success' => false, 'error' => 'Invalid week ID.']);
        exit;
    }

    $pdo = get_pdo();
    $portalId = portal_id();
    
    // Verify week exists in current portal
    $stmt = $pdo->prepare("SELECT label, status FROM weeks WHERE portal_id = ? AND week_id = ?");
    $stmt->execute([$portalId, $week_id]);
    $week = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$week) {
        echo json_encode(['success' => false, 'error' => 'Week not found.']);
        exit;
    }
    
    // Prevent deleting the active week (optional safety check)
    if ($week['status'] === 'active') {
        echo json_encode(['success' => false, 'error' => 'Cannot delete the active week. Change its status first.']);
        exit;
    }
    
    // Start transaction for atomic deletion
    $pdo->beginTransaction();
    
    try {
        // Delete all related records
        
        // 1. Delete schedules
        $stmt = $pdo->prepare("DELETE FROM doctor_schedules WHERE portal_id = ? AND week_id = ?");
        $stmt->execute([$portalId, $week_id]);
        
        // 2. Delete availability entries
        $stmt = $pdo->prepare("DELETE FROM doctor_availability WHERE portal_id = ? AND week_id = ?");
        $stmt->execute([$portalId, $week_id]);
        
        // 3. Delete day cancellations
        $stmt = $pdo->prepare("DELETE FROM doctor_week_cancellations WHERE portal_id = ? AND week_id = ?");
        $stmt->execute([$portalId, $week_id]);
        
        // 4. Delete slot cancellations
        $stmt = $pdo->prepare("DELETE FROM doctor_slot_cancellations WHERE portal_id = ? AND week_id = ?");
        $stmt->execute([$portalId, $week_id]);
        
        // 5. Finally, delete the week itself
        $stmt = $pdo->prepare("DELETE FROM weeks WHERE portal_id = ? AND week_id = ?");
        $stmt->execute([$portalId, $week_id]);
        
        // Commit transaction
        $pdo->commit();
        
        echo json_encode([
            'success' => true,
            'message' => "Week '{$week['label']}' and all related data deleted successfully."
        ]);
        
    } catch (Exception $e) {
        $pdo->rollBack();
        throw $e;
    }
    
} catch (Throwable $e) {
    error_log("delete_week.php error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to delete week.'
    ]);
}
