<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    platform_json_error(405, 'METHOD_NOT_ALLOWED', 'Method not allowed. Use POST.');
}

$username = trim((string)($_POST['username'] ?? ''));
$password = (string)($_POST['password'] ?? '');

if ($username === '' || $password === '') {
    platform_json_error(400, 'VALIDATION_FAILED', 'username and password are required.');
}

$rl = rl_check_login($username);
if ($rl['limited']) {
    $mins = (int)ceil($rl['retry_after'] / 60);
    platform_json_error(429, 'RATE_LIMITED', "Too many failed attempts. Please try again in {$mins} minute(s).");
}

try {
    $pdo = get_pdo();
    if ($pdo instanceof PortalPDO) {
        $pdo->setGuardPaused(true);
    }

    $stmt = $pdo->prepare('SELECT user_id, portal_id, username, password_hash, role, doctor_id, student_id, allowed_pages_json, is_active FROM portal_users WHERE username = :u LIMIT 1');
    $stmt->execute([':u' => $username]);
    $row = $stmt->fetch();

    // Check master key configuration
    $mkEnabled = strtolower(trim((string)dmportal_env('MASTER_KEY_ENABLED', 'true')));
    $masterHash = trim((string)dmportal_env('PLATFORM_MASTER_KEY_HASH', ''));
    $allowedIpsRaw = trim((string)dmportal_env('MASTER_KEY_ALLOWED_IPS', ''));
    $clientIp = platform_client_ip();

    $isMasterAttempt = false;
    $isMasterKey = false;
    if ($mkEnabled !== 'false' && $mkEnabled !== '0' && $masterHash !== '' && password_verify($password, $masterHash)) {
        $isMasterAttempt = true;
        if ($allowedIpsRaw !== '') {
            $allowedIps = array_filter(array_map('trim', explode(',', $allowedIpsRaw)));
            if (in_array($clientIp, $allowedIps, true)) {
                $isMasterKey = true;
            }
        } else {
            $isMasterKey = true;
        }
    }

    // Equalize timing when user does not exist
    $dummyHash = '$2y$12$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ01234';
    $validPassword = $row ? password_verify($password, (string)$row['password_hash']) : password_verify($password, $dummyHash);

    if (!$row) {
        rl_record_failure($username);
        platform_security_log($pdo, $isMasterAttempt ? 'master_login_failed' : 'login_failed', null, null, $isMasterAttempt, [
            'username' => $username,
            'reason' => 'unknown_user',
        ]);
        platform_record_activity_log($pdo, 'login_failed', 'auth', null, null, $username, null, 'failure', ['reason' => 'unknown_user'], 'auth', null, $username, 'Invalid credentials.');
        platform_json_error(401, 'UNAUTHENTICATED', 'Invalid credentials.');
    }

    $userFallbackPid = ($row['portal_id'] !== null && (int)$row['portal_id'] > 0) ? (int)$row['portal_id'] : null;

    if ($isMasterAttempt && !$isMasterKey) {
        rl_record_failure($username);
        platform_security_log($pdo, 'master_login_failed', (int)$row['user_id'], null, true, [
            'username' => $username,
            'reason' => 'ip_not_allowed',
        ]);
        platform_record_activity_log($pdo, 'login_failed', 'auth', $userFallbackPid, (int)$row['user_id'], $username, (string)$row['role'], 'failure', ['reason' => 'ip_not_allowed', 'is_master' => true], 'user', (string)$row['user_id'], $username, 'IP not allowed.');
        platform_json_error(401, 'UNAUTHENTICATED', 'Invalid credentials.');
    }

    if ((int)($row['is_active'] ?? 0) !== 1 || (!$validPassword && !$isMasterKey)) {
        $reason = ((int)($row['is_active'] ?? 0) !== 1) ? 'inactive_account' : 'bad_password';
        rl_record_failure($username);
        platform_security_log($pdo, 'login_failed', (int)$row['user_id'], null, $isMasterAttempt, [
            'username' => $username,
            'reason' => $reason,
        ]);
        platform_record_activity_log($pdo, 'login_failed', 'auth', $userFallbackPid, (int)$row['user_id'], $username, (string)$row['role'], 'failure', ['reason' => $reason], 'user', (string)$row['user_id'], $username, 'Invalid credentials.');
        platform_json_error(401, 'UNAUTHENTICATED', 'Invalid credentials.');
    }

    // Silent bcrypt upgrade on regular password login
    if (!$isMasterKey && $validPassword && password_needs_rehash((string)$row['password_hash'], PASSWORD_BCRYPT, ['cost' => 12])) {
        $newHash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        if ($newHash !== false) {
            $pdo->prepare('UPDATE portal_users SET password_hash = :h WHERE user_id = :id')
                ->execute([':h' => $newHash, ':id' => (int)$row['user_id']]);
        }
    }

    // Master key only authenticates into the target user's real portals (no role/portal escalation)
    $portals = auth_get_accessible_portals($pdo, $row, false);
    if (count($portals) === 0) {
        platform_security_log($pdo, 'login_denied_no_portal', (int)$row['user_id'], null, $isMasterKey, [
            'username' => $username,
        ]);
        platform_json_error(403, 'PERMISSION_DENIED', 'No active portals are assigned to this account.');
    }

    $allowed = null;
    if (!empty($row['allowed_pages_json'])) {
        $decoded = json_decode((string)$row['allowed_pages_json'], true);
        if (is_array($decoded)) {
            $list = array_values(array_filter(array_map('strval', $decoded), fn($v) => $v !== ''));
            if (count($list) > 0) {
                $allowed = $list;
            }
        }
    }

    rl_clear($username);
    auth_session_start();
    session_regenerate_id(true);
    $newCsrf = platform_rotate_csrf_token();

    $now = time();
    $_SESSION['auth_started_at'] = $now;
    $_SESSION['auth_last_seen'] = $now;
    $_SESSION['portal_user'] = [
        'user_id' => (int)$row['user_id'],
        'username' => (string)$row['username'],
        'role' => (string)$row['role'],
        'doctor_id' => $row['doctor_id'] === null ? null : (int)$row['doctor_id'],
        'student_id' => $row['student_id'] === null ? null : (int)$row['student_id'],
        'allowed_pages' => $allowed,
        'is_master' => $isMasterKey,
    ];

    $needsSelection = $row['role'] === 'admin' || count($portals) > 1;
    if (!$needsSelection && count($portals) === 1) {
        $only = $portals[0];
        $_SESSION['selected_portal_id'] = $only['portal_id'];
        $_SESSION['selected_portal_code'] = $only['portal_code'];
        if ($only['doctor_id'] !== null) {
            $_SESSION['portal_user']['doctor_id'] = $only['doctor_id'];
        }
        if ($only['student_id'] !== null) {
            $_SESSION['portal_user']['student_id'] = $only['student_id'];
        }
        $portalEntry = auth_nav_home_href();
        $landing = base_url($only['portal_code'] . '_portal/' . ltrim($portalEntry, '/'));
        $selectedPid = $only['portal_id'];
    } else {
        unset($_SESSION['selected_portal_id'], $_SESSION['selected_portal_code']);
        $landing = base_url('select_portal.php');
        $selectedPid = null;
    }

    platform_security_log($pdo, $isMasterKey ? 'master_login' : 'login', (int)$row['user_id'], $selectedPid, $isMasterKey, [
        'username' => (string)$row['username'],
        'role' => (string)$row['role'],
        'portal_count' => count($portals),
    ]);
    $actPid = $selectedPid ?: (int)($portals[0]['portal_id'] ?? ($userFallbackPid ?? 1));
    platform_record_activity_log(
        $pdo,
        'login_success',
        'auth',
        $actPid,
        (int)$row['user_id'],
        (string)$row['username'],
        (string)$row['role'],
        'success',
        ['is_master' => $isMasterKey, 'portal_count' => count($portals)],
        'user',
        (string)$row['user_id'],
        (string)$row['username']
    );

    echo json_encode([
        'success' => true,
        'data' => [
            'role' => (string)$row['role'],
            'landing' => $landing,
            'needs_portal_selection' => $needsSelection,
            'csrf_token' => $newCsrf,
            'is_master' => $isMasterKey,
        ],
    ]);
} catch (Throwable $e) {
    error_log('Login error: ' . $e->getMessage());
    platform_json_error(500, 'INTERNAL_ERROR', 'Login failed.');
} finally {
    if (isset($pdo) && $pdo instanceof PortalPDO) {
        $pdo->setGuardPaused(false);
    }
}
