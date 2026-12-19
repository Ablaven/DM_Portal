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
$confirmCode = trim((string)($_POST['confirm_code'] ?? ''));

if ($portalId <= 0) {
    platform_json_error(400, 'VALIDATION_FAILED', 'portal_id is required.');
}

try {
    $pdo = get_pdo();
    $res = platform_delete_portal($pdo, $portalId, $confirmCode);

    if ((int)($_SESSION['selected_portal_id'] ?? 0) === $portalId) {
        unset($_SESSION['selected_portal_id'], $_SESSION['selected_portal_code']);
    }

    $u = auth_current_user();
    platform_security_log(
        $pdo,
        'portal_deleted',
        $u ? (int)$u['user_id'] : null,
        null,
        is_master(),
        [
            'deleted_portal_id' => $portalId,
            'portal_code' => $res['portal_code'],
            'portal_name' => $res['portal_name'],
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
} catch (Throwable $e) {
    error_log('delete_portal.php error: ' . $e->getMessage());
    platform_json_error(500, 'INTERNAL_ERROR', $e->getMessage() ?: 'Failed to delete portal.');
}
