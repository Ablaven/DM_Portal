<?php

declare(strict_types=1);

if (!defined('PLATFORM_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function platform_request_id(): string
{
    static $id = null;
    if ($id === null) {
        try {
            $id = 'req_' . bin2hex(random_bytes(8));
        } catch (Throwable $e) {
            $id = 'req_' . uniqid();
        }
    }
    return $id;
}

function platform_json_error(int $status, string $code, string $message, array $extra = []): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    $payload = array_merge([
        'success' => false,
        'status' => 'error',
        'code' => $code,
        'error' => $message,
        'message' => $message,
        'requestId' => platform_request_id(),
    ], $extra);
    echo json_encode($payload);
    exit;
}

function platform_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    return false;
}

function platform_csp_nonce(): string
{
    static $nonce = null;
    if ($nonce === null) {
        $nonce = base64_encode(random_bytes(16));
    }
    return $nonce;
}

function platform_send_security_headers(bool $authenticated = false): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $cam = in_array($script, ['student_qr_attendance.php'], true) ? 'camera=(self)' : 'camera=()';
    header("Permissions-Policy: {$cam}, microphone=(), geolocation=()");
    if ($authenticated) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
    if (platform_is_https()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
    $nonce = platform_csp_nonce();
    $csp = "default-src 'self'; script-src 'self' 'nonce-{$nonce}'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'";
    $cspMode = strtolower((string)dmportal_env('PLATFORM_CSP_MODE', 'enforce'));
    if ($cspMode === 'enforce') {
        header('Content-Security-Policy: ' . $csp);
    } else {
        header('Content-Security-Policy-Report-Only: ' . $csp);
    }
}

function platform_csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return '';
    }
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function platform_rotate_csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return '';
    }
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}

function platform_client_ip(): string
{
    $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '127.0.0.1';
}

function platform_ip_packed(): ?string
{
    $packed = @inet_pton(platform_client_ip());
    return $packed === false ? null : $packed;
}

function platform_is_origin_allowed(): bool
{
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    $referer = trim((string)($_SERVER['HTTP_REFERER'] ?? ''));
    $secFetchSite = strtolower(trim((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));

    if ($secFetchSite !== '' && !in_array($secFetchSite, ['same-origin', 'same-site', 'none'], true)) {
        return false;
    }

    $allowedRaw = (string)dmportal_env('PLATFORM_ALLOWED_ORIGINS', '');
    $allowed = array_filter(array_map(fn($v) => strtolower(trim($v)), explode(',', $allowedRaw)));

    $checkUrl = function (string $url) use ($host, $allowed): bool {
        if ($url === '') {
            return true;
        }
        $p = parse_url($url);
        if (!is_array($p) || empty($p['host'])) {
            return false;
        }
        $uHost = strtolower((string)$p['host'] . (isset($p['port']) ? ':' . $p['port'] : ''));
        if ($host !== '' && ($uHost === $host || strtolower((string)$p['host']) === explode(':', $host)[0])) {
            return true;
        }
        $schemeOrigin = strtolower(($p['scheme'] ?? 'http') . '://' . $uHost);
        return in_array($schemeOrigin, $allowed, true) || in_array(strtolower(($p['scheme'] ?? 'http') . '://' . $p['host']), $allowed, true);
    };

    if ($origin !== '' && !$checkUrl($origin)) {
        return false;
    }
    if ($origin === '' && $referer !== '' && !$checkUrl($referer)) {
        return false;
    }
    return true;
}

/**
 * Central CSRF enforcement for state-changing requests.
 */
function platform_enforce_csrf(): void
{
    if (PHP_SAPI === 'cli') {
        return;
    }
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
        return;
    }

    // Check Origin / Referer / Sec-Fetch-Site
    if (!platform_is_origin_allowed()) {
        platform_json_error(403, 'CSRF_FAILED', 'Forbidden: invalid request origin.');
    }

    // Public unauthenticated QR submission uses QR token + student_code instead of login session,
    // unless a session is active (when active, CSRF still applies or we allow anonymous student QR submit).
    $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($script === 'student_submit_qr_attendance.php' && empty($_SESSION['portal_user'])) {
        return;
    }

    // Require CSRF token in X-CSRF-Token header or POST csrf_token field
    $expected = platform_csrf_token();
    $headerTok = trim((string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    $postTok = trim((string)($_POST['csrf_token'] ?? ''));
    $provided = $headerTok !== '' ? $headerTok : $postTok;
    if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
        platform_json_error(403, 'CSRF_FAILED', 'CSRF token missing or invalid.');
    }
}

function platform_security_log(PDO $pdo, string $event, ?int $userId = null, ?int $portalId = null, bool $isMaster = false, array $details = []): void
{
    try {
        if ($pdo instanceof PortalPDO) {
            $pdo->setGuardPaused(true);
        }
        // Scrub any sensitive keys defensively
        foreach (['password', 'password_hash', 'master_key', 'token', 'csrf_token', 'session_id'] as $sens) {
            unset($details[$sens]);
        }
        $stmt = $pdo->prepare(
            'INSERT INTO security_log (event, user_id, portal_id, ip, user_agent, is_master, details) '
            . 'VALUES (:ev, :uid, :pid, :ip, :ua, :im, :det)'
        );
        $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $stmt->execute([
            ':ev' => substr($event, 0, 60),
            ':uid' => $userId,
            ':pid' => $portalId,
            ':ip' => platform_ip_packed(),
            ':ua' => $ua !== '' ? $ua : null,
            ':im' => $isMaster ? 1 : 0,
            ':det' => $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
        ]);
    } catch (Throwable $e) {
        error_log('security_log write failed: ' . $e->getMessage());
    } finally {
        if ($pdo instanceof PortalPDO) {
            $pdo->setGuardPaused(false);
        }
    }
}

/**
 * Records a user activity event into portal-scoped `activity_logs` for Admin Panel monitoring.
 * Never logs passwords, tokens, master keys, or session IDs.
 */
function platform_record_activity_log(
    PDO $pdo,
    string $actionType,
    string $actionCategory,
    ?int $portalId = null,
    ?int $userId = null,
    ?string $username = null,
    ?string $role = null,
    string $result = 'success',
    array $details = [],
    ?string $targetType = null,
    ?string $targetId = null,
    ?string $targetName = null,
    ?string $errorMessage = null
): void {
    try {
        if ($pdo instanceof PortalPDO) {
            $pdo->setGuardPaused(true);
        }

        $pid = ($portalId !== null && $portalId > 0) ? $portalId : 0;
        if ($pid <= 0 && function_exists('portal_id') && portal_id() > 0) {
            $pid = portal_id();
        }
        if ($pid <= 0) {
            $pid = (int)($pdo->query('SELECT portal_id FROM portals ORDER BY portal_id ASC LIMIT 1')->fetchColumn() ?: 1);
        }

        $validRoles = ['admin', 'management', 'teacher', 'student'];
        $safeRole = ($role !== null && in_array($role, $validRoles, true)) ? $role : null;
        if ($safeRole === 'admin') {
            return;
        }
        $safeResult = in_array($result, ['success', 'failure', 'error'], true) ? $result : 'success';

        foreach (['password', 'password_hash', 'confirm_password', 'master_key', 'token', 'csrf_token', 'session_id'] as $sens) {
            unset($details[$sens]);
        }

        $ip = function_exists('platform_client_ip') ? platform_client_ip() : ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? 'unknown');
        $pageUrl = substr((string)($_SERVER['REQUEST_URI'] ?? ''), 0, 500);

        $stmt = $pdo->prepare(
            'INSERT INTO activity_logs ('
            . 'portal_id, user_id, username, role, action_type, action_category, '
            . 'target_type, target_id, target_name, details, ip_address, user_agent, page_url, result, error_message'
            . ') VALUES ('
            . ':pid, :uid, :uname, :role, :atype, :acat, '
            . ':ttype, :tid, :tname, :det, :ip, :ua, :purl, :res, :err'
            . ')'
        );
        $stmt->execute([
            ':pid' => $pid,
            ':uid' => $userId,
            ':uname' => $username !== null && $username !== '' ? substr($username, 0, 100) : null,
            ':role' => $safeRole,
            ':atype' => substr($actionType, 0, 50),
            ':acat' => substr($actionCategory, 0, 50),
            ':ttype' => $targetType !== null ? substr($targetType, 0, 50) : null,
            ':tid' => $targetId !== null ? substr($targetId, 0, 100) : null,
            ':tname' => $targetName !== null ? substr($targetName, 0, 255) : null,
            ':det' => $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
            ':ip' => substr((string)$ip, 0, 45),
            ':ua' => $ua,
            ':purl' => $pageUrl,
            ':res' => $safeResult,
            ':err' => $errorMessage,
        ]);
    } catch (Throwable $e) {
        error_log('activity_logs write failed: ' . $e->getMessage());
    } finally {
        if ($pdo instanceof PortalPDO) {
            $pdo->setGuardPaused(false);
        }
    }
}

function platform_csv_safe_cell(mixed $value): string
{
    $str = (string)$value;
    if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $str;
    }
    return $str;
}

function platform_clean_email_header(string $value): string
{
    return trim(str_replace(["\r", "\n", "\0"], '', $value));
}

function platform_validate_upload(array $file, array $allowedExts, array $allowedMimes, int $maxBytes): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Upload failed with error code ' . (int)($file['error'] ?? -1));
    }
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('Invalid uploaded file.');
    }
    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        throw new InvalidArgumentException('File size exceeds allowed limit.');
    }
    $orig = basename((string)($file['name'] ?? ''));
    if ($orig === '' || str_contains($orig, "\0")) {
        throw new InvalidArgumentException('Invalid filename.');
    }
    // Reject double extensions like shell.php.png
    $parts = explode('.', $orig);
    if (count($parts) > 2) {
        foreach (array_slice($parts, 1, -1) as $mid) {
            if (in_array(strtolower($mid), ['php', 'phtml', 'phar', 'exe', 'bat', 'cmd', 'sh', 'js', 'html', 'htm'], true)) {
                throw new InvalidArgumentException('Suspicious double extension rejected.');
            }
        }
    }
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExts, true)) {
        throw new InvalidArgumentException('Unsupported file extension.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = (string)$finfo->file($tmp);
    if (!in_array($mime, $allowedMimes, true)) {
        throw new InvalidArgumentException('MIME type mismatch: ' . $mime);
    }

    // Reject files containing PHP tags in head
    $head = file_get_contents($tmp, false, null, 0, 512) ?: '';
    if (preg_match('/<\?(php|=)/i', $head)) {
        throw new InvalidArgumentException('Executable content rejected.');
    }

    $stored = bin2hex(random_bytes(16)) . '.' . $ext;
    return [
        'original_filename' => $orig,
        'stored_filename' => $stored,
        'file_type' => $ext,
        'file_size_bytes' => $size,
        'tmp_path' => $tmp,
    ];
}
