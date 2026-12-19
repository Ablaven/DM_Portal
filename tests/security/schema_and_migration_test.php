<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/test_bootstrap.php';

$tempDb = 'dm_schema_test_' . random_int(1000, 9999);
$restoreDb = 'dm_restore_test_' . random_int(1000, 9999);
$rootPdo = test_admin_pdo();
$tempBackup = null;

try {
    echo "[schema_and_migration_test] Creating temp database {$tempDb}...\n";
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$tempDb}`");
    $rootPdo->exec("CREATE DATABASE `{$tempDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    // 1. Load database/schema.sql twice (must be idempotent)
    $schemaPath = PLATFORM_ROOT . '/database/schema.sql';
    test_run_sql_file($tempDb, $schemaPath);
    test_run_sql_file($tempDb, $schemaPath);
    echo "  PASS schema.sql loaded cleanly twice.\n";

    $pdo = test_admin_pdo($tempDb);

    // 2. Verify every portal data table has portal_id NOT NULL
    $globalTables = ['portals', 'portal_users', 'portal_user_access', 'admins', 'doctor_portals', 'security_log', 'login_attempts', 'schema_versions'];
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $tbl) {
        if (in_array($tbl, $globalTables, true)) {
            continue;
        }
        $st = $pdo->prepare("SHOW COLUMNS FROM `{$tbl}` LIKE 'portal_id'");
        $st->execute();
        $col = $st->fetch();
        test_assert($col !== false, "Portal table {$tbl} is missing portal_id column");
        test_assert(strtoupper((string)$col['Null']) === 'NO', "Portal table {$tbl}.portal_id must be NOT NULL");
    }
    echo "  PASS all portal data tables have portal_id NOT NULL (" . count($tables) . " total tables).\n";

    // 3. Test add_portal.sql succeeds once cleanly (adds jestiun portal)
    $addPortalPath = PLATFORM_ROOT . '/database/add_portal.sql';
    test_run_sql_file($tempDb, $addPortalPath);
    $cntPortals = (int)$pdo->query('SELECT COUNT(*) FROM portals')->fetchColumn();
    test_assert($cntPortals === 2, "Expected 2 portals after add_portal.sql, got {$cntPortals}");

    // Running add_portal.sql a second time must fail loudly (duplicate portal_code)
    $secondFailed = false;
    try {
        test_run_sql_file($tempDb, $addPortalPath);
    } catch (Throwable $e) {
        $secondFailed = true;
    }
    test_assert($secondFailed, 'Running add_portal.sql twice should fail on duplicate portal_code.');
    echo "  PASS add_portal.sql succeeded once and failed loudly on duplicate.\n";

    // 4. Test 001_remove_defaults.sql twice, verify insert without portal_id fails loudly, test rollback, re-apply
    $remPath = PLATFORM_ROOT . '/database/migrations/001_remove_defaults.sql';
    $rbPath = PLATFORM_ROOT . '/database/migrations/001_rollback_defaults.sql';
    test_run_sql_file($tempDb, $remPath);
    test_run_sql_file($tempDb, $remPath);

    $insertFailed = false;
    try {
        $pdo->exec("INSERT INTO students (full_name, email, student_code) VALUES ('NoPortal', 'np@test.local', 'NP001')");
    } catch (PDOException $e) {
        $insertFailed = true;
    }
    test_assert($insertFailed, 'Inserting student without portal_id should fail after 001_remove_defaults.sql.');

    test_run_sql_file($tempDb, $rbPath);
    $pdo->exec("INSERT INTO students (full_name, email, student_code) VALUES ('WithDefault', 'wd@test.local', 'WD001')");
    $pdo->exec("DELETE FROM students WHERE student_code = 'WD001'");
    test_run_sql_file($tempDb, $remPath);
    echo "  PASS 001_remove_defaults.sql and 001_rollback_defaults.sql verified.\n";

    // 5. Test PortalPDO strict guard in PHP when PORTAL_PDO_STRICT=true
    $phpBin = escapeshellarg(test_php_bin());
    $probeFile = PLATFORM_ROOT . '/tests/.tmp/strict_probe_' . random_int(1000, 9999) . '.php';
    @mkdir(dirname($probeFile), 0755, true);
    file_put_contents($probeFile, "<?php\ndefine('PLATFORM_ENTRY', true);\ndefine('PORTAL_ROOT', " . var_export(PLATFORM_ROOT . '/dm_portal', true) . ");\nrequire " . var_export(PLATFORM_ROOT . '/php/bootstrap.php', true) . ";\n\$p = get_pdo();\ntry {\n    \$p->prepare('SELECT student_id FROM students LIMIT 1');\n    echo 'ALLOWED';\n} catch (Throwable \$e) {\n    echo 'BLOCKED:' . \$e->getMessage();\n}\n");
    $out = [];
    $rc = 0;
    try {
        exec("set DB_NAME={$tempDb}&& set DMPORTAL_DB={$tempDb}&& set PORTAL_PDO_STRICT=true&& {$phpBin} " . escapeshellarg($probeFile) . ' 2>&1', $out, $rc);
    } finally {
        @unlink($probeFile);
    }
    $probeStr = implode("\n", $out);
    test_assert(str_contains($probeStr, 'BLOCKED:'), 'PortalPDO strict mode should block query missing portal_id, got: ' . $probeStr);
    echo "  PASS PortalPDO strict mode blocks unscoped queries.\n";

    // 6. Test scripts/backup.php --dry-run and real backup + restore verification
    $dryOut = [];
    $dryRc = 0;
    exec($phpBin . ' ' . escapeshellarg(PLATFORM_ROOT . '/scripts/backup.php') . ' --dry-run 2>&1', $dryOut, $dryRc);
    test_assert($dryRc === 0, 'scripts/backup.php --dry-run failed');

    $bakOut = [];
    $bakRc = 0;
    exec("set DB_NAME={$tempDb}&& set DMPORTAL_DB={$tempDb}&& {$phpBin} " . escapeshellarg(PLATFORM_ROOT . '/scripts/backup.php') . ' 2>&1', $bakOut, $bakRc);
    test_assert($bakRc === 0, 'scripts/backup.php failed: ' . implode("\n", $bakOut));
    $bakJoined = implode("\n", $bakOut);
    test_assert((bool)preg_match('#Backup created:\s*([^\r\n]+\.sql)#', $bakJoined, $bm), 'Backup filename not found in output: ' . $bakJoined);
    $tempBackup = trim($bm[1]);
    if (!is_file($tempBackup)) {
        $cand = PLATFORM_ROOT . '/' . ltrim($tempBackup, '/\\');
        if (is_file($cand)) {
            $tempBackup = $cand;
        }
    }
    test_assert(is_file($tempBackup) && filesize($tempBackup) > 1024, 'Backup SQL missing or empty: ' . $tempBackup);

    $rootPdo->exec("DROP DATABASE IF EXISTS `{$restoreDb}`");
    $rootPdo->exec("CREATE DATABASE `{$restoreDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    test_run_sql_file($restoreDb, $tempBackup);
    $restoredPortals = (int)test_admin_pdo($restoreDb)->query('SELECT COUNT(*) FROM portals')->fetchColumn();
    test_assert($restoredPortals === 2, "Restored DB should have 2 portals, got {$restoredPortals}");
    echo "  PASS backup & restore verified.\n";

    echo "[schema_and_migration_test] ALL PASSED.\n";
} finally {
    test_drop_database($tempDb);
    test_drop_database($restoreDb);
    if ($tempBackup && is_file($tempBackup)) {
        @unlink($tempBackup);
    }
}
exit(0);
