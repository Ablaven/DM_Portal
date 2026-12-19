<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

if (in_array('--help', $argv ?? [], true) || in_array('-h', $argv ?? [], true)) {
    echo "Usage: php scripts/new_portal.php --code=<code> --name=\"<name>\" [--from=dm_portal] [--year=2026-2027] [--dry-run]\n";
    echo "Creates a new portal row, academic year, terms, evaluation categories, folder, portal.json, and storage directories.\n";
    exit(0);
}

$root = dirname(__DIR__);
if (!defined('PLATFORM_ENTRY')) {
    define('PLATFORM_ENTRY', true);
}
require_once $root . '/config/constants.php';
require_once $root . '/config/env.php';
dmportal_load_env();
require_once $root . '/php/_portal_provision.php';

$opts = getopt('', ['from::', 'code:', 'name:', 'year::', 'dry-run']);
$fromRel = trim((string)($opts['from'] ?? 'dm_portal'));
$code = platform_normalize_portal_code((string)($opts['code'] ?? ''));
$name = trim((string)($opts['name'] ?? ''));
$yearLabel = trim((string)($opts['year'] ?? '2026-2027'));
$dryRun = array_key_exists('dry-run', $opts);

if ($code === '' || !preg_match('/^[a-z][a-z0-9_]{1,30}$/', $code)) {
    fwrite(STDERR, "Invalid --code. Must match ^[a-z][a-z0-9_]{1,30}$ (e.g., jestiun).\n");
    exit(1);
}
if ($name === '') {
    fwrite(STDERR, "Missing --name.\n");
    exit(1);
}
if ($yearLabel === '' || strlen($yearLabel) > 50) {
    fwrite(STDERR, "Invalid --year label.\n");
    exit(1);
}

$dbName = (string)dmportal_env('DB_NAME', dmportal_env('DMPORTAL_DB', 'dm_platform'));
$host = (string)dmportal_env('DB_HOST', '127.0.0.1');
$user = (string)dmportal_env('DB_ADMIN_USER', dmportal_env('DB_USER', 'root'));
$pass = (string)dmportal_env('DB_ADMIN_PASS', dmportal_env('DB_PASS', ''));

if ($dryRun) {
    echo "[DRY-RUN] Would create portal '{$name}' (code='{$code}', year='{$yearLabel}') from '{$fromRel}' into '{$code}_portal' on database '{$dbName}'.\n";
    exit(0);
}

$pdo = new PDO(
    "mysql:host={$host};dbname={$dbName};charset=utf8mb4",
    $user,
    $pass,
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]
);

try {
    $res = platform_provision_portal($pdo, $code, $name, $yearLabel, $fromRel);
    echo "Created portal #{$res['portal_id']} ({$res['portal_code']}) at {$res['folder']}/ with academic year '{$res['academic_year']}'.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Failed to provision portal: ' . $e->getMessage() . "\n");
    exit(1);
}
