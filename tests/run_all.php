<?php

declare(strict_types=1);

require_once __DIR__ . '/lib/http_client.php';
require_once __DIR__ . '/lib/test_bootstrap.php';

$root = dirname(__DIR__);
$php = escapeshellarg(test_php_bin());
$tStart = microtime(true);
$failures = [];

echo "=== PLATFORM TEST SUITE ===\n";

// 1. PHP syntax lint across all workspace PHP files
echo "[1/5] Running php -l across root, portals, scripts, config, and tests...\n";
$lintDirs = ['php', 'config', 'scripts', 'dm_portal', 'jestiun_portal', 'tests'];
$lintFiles = [];
foreach (['index.php', 'login.php', 'logout.php', 'select_portal.php'] as $topPhp) {
    if (is_file($root . '/' . $topPhp)) {
        $lintFiles[] = $root . '/' . $topPhp;
    }
}
foreach ($lintDirs as $d) {
    $fullDir = $root . '/' . $d;
    if (!is_dir($fullDir)) {
        continue;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fullDir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
            $lintFiles[] = $file->getPathname();
        }
    }
}
$lintErrors = 0;
foreach ($lintFiles as $lf) {
    $out = [];
    $rc = 0;
    exec("{$php} -l " . escapeshellarg($lf) . ' 2>&1', $out, $rc);
    if ($rc !== 0) {
        $lintErrors++;
        fwrite(STDERR, "LINT ERROR ({$lf}): " . implode("\n", $out) . "\n");
    }
}
if ($lintErrors > 0) {
    $failures[] = "php -l found {$lintErrors} syntax error(s)";
} else {
    echo '  PASS php -l (' . count($lintFiles) . " files, 0 errors).\n";
}

// 2. Static security scan across root and all *_portal directories
echo "[2/5] Running tests/security/static_scan.php...\n";
$scanRc = 0;
passthru("{$php} " . escapeshellarg($root . '/tests/security/static_scan.php'), $scanRc);
if ($scanRc !== 0) {
    $failures[] = 'static_scan.php failed';
}

// 3. Schema, migrations, add_portal, PortalPDO strict, backup & restore test
echo "[3/5] Running tests/security/schema_and_migration_test.php...\n";
$schRc = 0;
passthru("{$php} " . escapeshellarg($root . '/tests/security/schema_and_migration_test.php'), $schRc);
if ($schRc !== 0) {
    $failures[] = 'schema_and_migration_test.php failed';
}

// 4. Shared throwaway test DB + php -S server for live dynamic security & portal isolation suites
echo "[4/5] Cloning live platform DB into throwaway test DB for dynamic suites...\n";
$testDb = 'dm_platform_test_' . random_int(1000, 9999);
$srcDb = dmportal_env('DB_NAME', 'dm_platform') ?: 'dm_platform';
$srv = null;

try {
    test_clone_database($srcDb, $testDb);
    $masterKey = 'TestMasterKey_' . bin2hex(random_bytes(12)) . '_Ab9';
    $masterHash = password_hash($masterKey, PASSWORD_BCRYPT, ['cost' => 10]);

    $srv = test_start_server([
        'DB_NAME' => $testDb,
        'DMPORTAL_DB' => $testDb,
        'PLATFORM_MASTER_KEY_HASH' => $masterHash,
        'MASTER_KEY_ENABLED' => 'true',
        'MASTER_KEY_ALLOWED_IPS' => '',
        'PLATFORM_CSP_MODE' => 'enforce',
        'PORTAL_PDO_STRICT' => 'true',
    ]);

    $urlArg = '--url=' . escapeshellarg($srv['url']);
    $dbArg = '--db=' . escapeshellarg($testDb);
    $mkArg = '--master-key=' . escapeshellarg($masterKey);

    foreach ([
        'auth_master_csrf_test.php',
        'portal_isolation_test.php',
        'input_upload_sqli_test.php',
    ] as $suite) {
        $rc = 0;
        passthru("{$php} " . escapeshellarg($root . '/tests/security/' . $suite) . " {$urlArg} {$dbArg} {$mkArg}", $rc);
        if ($rc !== 0) {
            $failures[] = "{$suite} failed";
        }
    }
} catch (Throwable $e) {
    $failures[] = 'Dynamic suite harness error: ' . $e->getMessage();
} finally {
    if ($srv !== null) {
        test_stop_server($srv);
    }
    test_drop_database($testDb);
}

$elapsed = round(microtime(true) - $tStart, 2);
echo "\n=== SUMMARY ({$elapsed}s) ===\n";
if ($failures) {
    foreach ($failures as $f) {
        fwrite(STDERR, "FAIL: {$f}\n");
    }
    exit(1);
}

echo "ALL TEST SUITES PASSED (0 failures).\n";
exit(0);
