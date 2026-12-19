<?php

declare(strict_types=1);

header('Content-Type: application/json');

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/_auth.php';

auth_require_roles(['admin', 'management']);

try {
    $pdo = get_pdo();
    $portalId = portal_id();
    
    $label = isset($_POST['label']) ? trim((string)$_POST['label']) : '';
    $startDate = isset($_POST['start_date']) ? trim((string)$_POST['start_date']) : '';
    $endDate = isset($_POST['end_date']) ? trim((string)$_POST['end_date']) : '';
    
    if ($label === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Label is required']);
        exit;
    }
    
    if ($startDate === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Start date is required']);
        exit;
    }
    
    if ($endDate === '') {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'End date is required']);
        exit;
    }
    
    // Validate dates
    if (strtotime($startDate) === false) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid start date']);
        exit;
    }
    
    if (strtotime($endDate) === false) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid end date']);
        exit;
    }
    
    if (strtotime($endDate) < strtotime($startDate)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'End date must be after start date']);
        exit;
    }
    
    // Check if label already exists in current portal
    $check = $pdo->prepare('SELECT academic_year_id FROM academic_years WHERE portal_id = :pid AND label = :label');
    $check->execute([':pid' => $portalId, ':label' => $label]);
    if ($check->fetch()) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'An academic year with this label already exists']);
        exit;
    }
    
    // Create new academic year (inactive by default)
    $stmt = $pdo->prepare('INSERT INTO academic_years (portal_id, label, start_date, end_date, status) VALUES (:pid, :label, :start_date, :end_date, :status)');
    $stmt->execute([
        ':pid' => $portalId,
        ':label' => $label,
        ':start_date' => $startDate,
        ':end_date' => $endDate,
        ':status' => 'inactive'
    ]);
    
    $newId = (int)$pdo->lastInsertId();
    
    echo json_encode([
        'success' => true,
        'data' => [
            'academic_year_id' => $newId,
            'label' => $label,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'status' => 'inactive'
        ]
    ]);
    
} catch (Throwable $e) {
    error_log("create_academic_year.php error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to create academic year.'
    ]);
}
