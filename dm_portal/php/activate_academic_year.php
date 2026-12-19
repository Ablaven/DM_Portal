<?php

declare(strict_types=1);

header('Content-Type: application/json');

require_once __DIR__ . '/_auth.php';

function bad_request(string $m): void
{
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $m]);
    exit;
}

try {
    auth_require_api_access();
    auth_require_roles(['admin']);

    $yearId = (int)($_POST['academic_year_id'] ?? 0);
    if ($yearId <= 0) {
        bad_request('academic_year_id is required.');
    }

    $pdo = get_pdo();
    $portalId = portal_id();

    $chk = $pdo->prepare('SELECT academic_year_id FROM academic_years WHERE portal_id = :pid AND academic_year_id = :year_id');
    $chk->execute([':pid' => $portalId, ':year_id' => $yearId]);
    if (!$chk->fetch()) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Academic year not found.']);
        exit;
    }
    
    // Start transaction
    $pdo->beginTransaction();
    
    try {
        // Close ALL active academic years in current portal first
        $stmt = $pdo->prepare("UPDATE academic_years SET status='closed' WHERE portal_id = :pid AND status='active'");
        $stmt->execute([':pid' => $portalId]);
        
        // Then activate the requested academic year in current portal
        $stmt = $pdo->prepare("UPDATE academic_years SET status='active' WHERE portal_id = :pid AND academic_year_id = :year_id");
        $stmt->execute([':pid' => $portalId, ':year_id' => $yearId]);
        
        $pdo->commit();
        
        echo json_encode(['success' => true, 'data' => ['academic_year_id' => $yearId]]);
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to activate academic year.']);
}
