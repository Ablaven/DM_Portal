<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/_portal_provision.php';

header('Content-Type: application/json; charset=utf-8');

auth_require_roles(['admin'], true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    platform_json_error(405, 'METHOD_NOT_ALLOWED', 'Method not allowed. Use POST.');
}

$portalId = (int)($_POST['portal_id'] ?? 0);
$rawName = trim((string)($_POST['portal_name'] ?? ''));
$rawCode = trim((string)($_POST['portal_code'] ?? ''));
$isActive = isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1;

if ($portalId <= 0) {
    platform_json_error(400, 'VALIDATION_FAILED', 'portal_id is required.');
}

try {
    $pdo = get_pdo();
    $res = platform_update_portal($pdo, $portalId, $rawCode, $rawName, $isActive);

    if ((int)($_SESSION['selected_portal_id'] ?? 0) === $portalId) {
        $_SESSION['selected_portal_code'] = $res['portal_code'];
    }

    $u = auth_current_user();
    platform_security_log(
        $pdo,
        'portal_updated',
        $u ? (int)$u['user_id'] : null,
        $portalId,
        is_master(),
        [
            'portal_code' => $res['portal_code'],
            'old_code' => $res['old_code'],
            'portal_name' => $res['portal_name'],
            'is_active' => $res['is_active'],
            'renamed' => $res['renamed'],
        ]
    );

    echo json_encode([
        'success' => true,
        'data' => $res,
    ]);
} catch (DomainException $e) {
    platform_json_error(404, 'NOT_FOUND', $e->getMessage());
} catch (InvalidArgumentException $e) {
    platform_json_error(422, 'VALIDATION_FAILED', $e->getMessage());
} catch (OverflowException $e) {
    platform_json_error(409, 'CONFLICT', $e->getMessage());
} catch (Throwable $e) {
    error_log('update_portal.php error: ' . $e->getMessage());
    platform_json_error(500, 'INTERNAL_ERROR', 'Failed to update portal.');
}
