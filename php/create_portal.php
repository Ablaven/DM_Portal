<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/_portal_provision.php';

header('Content-Type: application/json; charset=utf-8');

auth_require_roles(['admin'], true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    platform_json_error(405, 'METHOD_NOT_ALLOWED', 'Method not allowed. Use POST.');
}

$rawName = trim((string)($_POST['portal_name'] ?? ''));
$rawCode = trim((string)($_POST['portal_code'] ?? ''));
$yearLabel = trim((string)($_POST['academic_year'] ?? '2026-2027'));
if ($yearLabel === '') {
    $yearLabel = '2026-2027';
}

if ($rawCode === '' && $rawName !== '') {
    $rawCode = $rawName;
}

try {
    $pdo = get_pdo();
    $res = platform_provision_portal($pdo, $rawCode, $rawName, $yearLabel, 'dm_portal');

    $u = auth_current_user();
    platform_security_log(
        $pdo,
        'portal_created',
        $u ? (int)$u['user_id'] : null,
        (int)$res['portal_id'],
        is_master(),
        [
            'portal_code' => $res['portal_code'],
            'portal_name' => $res['portal_name'],
            'folder' => $res['folder'],
        ]
    );

    echo json_encode([
        'success' => true,
        'data' => $res,
    ]);
} catch (InvalidArgumentException $e) {
    platform_json_error(422, 'VALIDATION_FAILED', $e->getMessage());
} catch (OverflowException $e) {
    platform_json_error(409, 'CONFLICT', $e->getMessage());
} catch (Throwable $e) {
    error_log('create_portal.php error: ' . $e->getMessage());
    platform_json_error(500, 'INTERNAL_ERROR', 'Failed to create portal.');
}
