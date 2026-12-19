<?php

declare(strict_types=1);

if (!defined('PLATFORM_ENTRY')) {
    define('PLATFORM_ENTRY', true);
}

require_once __DIR__ . '/../config/constants.php';
require_once __DIR__ . '/../config/env.php';

dmportal_load_env();

// Error logging & display suppression
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
$logDir = STORAGE_ROOT . '/logs';
if (is_dir($logDir) || @mkdir($logDir, 0750, true)) {
    ini_set('error_log', $logDir . '/php_errors.log');
}

function base_url(string $path = ''): string
{
    static $prefix = null;
    if ($prefix === null) {
        $envBase = trim((string)dmportal_env('PLATFORM_BASE_URL', ''));
        $scriptFile = str_replace('\\', '/', (string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
        $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $platRoot = str_replace('\\', '/', PLATFORM_ROOT);
        if ($scriptFile !== '' && $scriptName !== '' && str_starts_with(strtolower($scriptFile), strtolower($platRoot))) {
            $rel = substr($scriptFile, strlen($platRoot));
            if ($rel !== '' && str_ends_with($scriptName, $rel)) {
                $prefix = rtrim(substr($scriptName, 0, strlen($scriptName) - strlen($rel)), '/');
            } else {
                $prefix = '';
            }
        } elseif ($envBase !== '') {
            $prefix = rtrim($envBase, '/');
        } else {
            $prefix = '';
        }
    }
    $clean = ltrim($path, '/');
    if ($clean === '') {
        return $prefix === '' ? '/' : $prefix . '/';
    }
    return ($prefix === '' ? '' : $prefix) . '/' . $clean;
}

/**
 * @return array{portal_id:int,code:string,name:string,entry:string}|null
 */
function portal_config(): ?array
{
    static $cached = false;
    static $cfg = null;
    if ($cached) {
        return $cfg;
    }
    $cached = true;
    if (!defined('PORTAL_ROOT')) {
        return null;
    }
    $jsonFile = PORTAL_ROOT . '/portal.json';
    if (!is_file($jsonFile)) {
        throw new RuntimeException('Missing portal.json in ' . PORTAL_ROOT);
    }
    $decoded = json_decode((string)file_get_contents($jsonFile), true);
    if (!is_array($decoded) || empty($decoded['portal_id']) || empty($decoded['code'])) {
        throw new RuntimeException('Invalid portal.json in ' . PORTAL_ROOT);
    }
    $cfg = [
        'portal_id' => (int)$decoded['portal_id'],
        'code' => (string)$decoded['code'],
        'name' => (string)($decoded['name'] ?? $decoded['code']),
        'entry' => (string)($decoded['entry'] ?? 'index.php'),
    ];
    return $cfg;
}

function portal_id(): int
{
    $cfg = portal_config();
    return $cfg ? $cfg['portal_id'] : 0;
}

function portal_code(): string
{
    $cfg = portal_config();
    return $cfg ? $cfg['code'] : '';
}

function portal_name(): string
{
    $cfg = portal_config();
    return $cfg ? $cfg['name'] : 'University Platform';
}

function portal_url(string $path = ''): string
{
    $code = portal_code();
    if ($code === '') {
        return base_url($path);
    }
    $clean = ltrim($path, '/');
    return base_url($code . '_portal/' . $clean);
}

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/_security.php';
require_once __DIR__ . '/rate_limiter.php';
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_navbar.php';

// Initialize session, headers, CSRF, and portal verification for HTTP requests
if (PHP_SAPI !== 'cli') {
    auth_session_start();
    $loggedIn = !empty($_SESSION['portal_user']);
    platform_send_security_headers($loggedIn);

    // Ensure CSRF token exists in session before rendering any page
    platform_csrf_token();

    // Enforce CSRF on all non-GET HTTP requests
    platform_enforce_csrf();

    // If executing inside a portal folder, verify the session's selected portal matches portal_id()
    // (except public student_qr_attendance.php / student_submit_qr_attendance.php when anonymous,
    // which are validated by QR token)
    if (portal_id() > 0) {
        $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
        if ($script !== 'student_submit_qr_attendance.php') {
            $isJson = str_contains(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '')), '/php/');
            auth_require_portal_match($isJson);
        }
    }
}
