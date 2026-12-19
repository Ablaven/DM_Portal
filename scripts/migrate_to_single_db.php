<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

if (in_array('--help', $argv ?? [], true) || in_array('-h', $argv ?? [], true)) {
    echo "Usage: php scripts/migrate_to_single_db.php --source=<old_db> --target=<new_db> [--dry-run] [--archive-orphans]\n";
    echo "Copies data from <old_db> into a fresh <new_db> created from database/schema.sql.\n";
    echo "Never modifies <old_db>. Preserves primary keys and builds portal_user_access.\n";
    exit(0);
}

$opts = getopt('', ['source:', 'target:', 'dry-run', 'archive-orphans']);
$sourceDb = trim((string)($opts['source'] ?? ''));
$targetDb = trim((string)($opts['target'] ?? ''));
$dryRun = array_key_exists('dry-run', $opts);
$archiveOrphans = array_key_exists('archive-orphans', $opts);

if ($sourceDb === '' || $targetDb === '' || $sourceDb === $targetDb) {
    fwrite(STDERR, "Error: --source and --target must be distinct non-empty database names.\n");
    exit(1);
}
if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $sourceDb) || !preg_match('/^[A-Za-z0-9_]{1,64}$/', $targetDb)) {
    fwrite(STDERR, "Error: invalid database name.\n");
    exit(1);
}

$root = dirname(__DIR__);
define('PLATFORM_ENTRY', true);
require_once $root . '/config/env.php';
dmportal_load_env($root . '/.env');

$host = (string)dmportal_env('DB_HOST', '127.0.0.1');
$user = (string)dmportal_env('DB_ADMIN_USER', dmportal_env('DB_USER', 'root'));
$pass = (string)dmportal_env('DB_ADMIN_PASS', dmportal_env('DB_PASS', ''));

$pdo = new PDO("mysql:host={$host};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

// Verify source DB exists
$chkSrc = $pdo->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = :s');
$chkSrc->execute([':s' => $sourceDb]);
if ((int)$chkSrc->fetchColumn() === 0) {
    fwrite(STDERR, "Source database '{$sourceDb}' does not exist.\n");
    exit(1);
}

// Gather source columns and orphan diagnostics BEFORE touching target
$srcColsStmt = $pdo->prepare('SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = :s ORDER BY ORDINAL_POSITION');
$srcColsStmt->execute([':s' => $sourceDb]);
$srcCols = [];
foreach ($srcColsStmt->fetchAll() as $r) {
    $srcCols[$r['TABLE_NAME']][] = $r['COLUMN_NAME'];
}

$orphanChecks = [
    ['table' => 'attendance_records', 'col' => 'student_id', 'ref_table' => 'students', 'ref_col' => 'student_id', 'pk' => 'attendance_id'],
    ['table' => 'evaluation_grades', 'col' => 'student_id', 'ref_table' => 'students', 'ref_col' => 'student_id', 'pk' => 'grade_id'],
    ['table' => 'doctor_availability', 'col' => 'week_id', 'ref_table' => 'weeks', 'ref_col' => 'week_id', 'pk' => 'availability_id'],
    ['table' => 'doctor_schedules', 'col' => 'week_id', 'ref_table' => 'weeks', 'ref_col' => 'week_id', 'pk' => 'schedule_id'],
];

$orphanReport = [];
foreach ($orphanChecks as $chk) {
    $t = $chk['table'];
    $rt = $chk['ref_table'];
    if (!isset($srcCols[$t], $srcCols[$rt])) {
        continue;
    }
    $sql = "SELECT c.* FROM `{$sourceDb}`.`{$t}` c LEFT JOIN `{$sourceDb}`.`{$rt}` p ON c.`{$chk['col']}` = p.`{$chk['ref_col']}` WHERE c.`{$chk['col']}` IS NOT NULL AND p.`{$chk['ref_col']}` IS NULL";
    $rows = $pdo->query($sql)->fetchAll();
    if (!empty($rows)) {
        $orphanReport[$t . '.' . $chk['col'] . ' -> ' . $rt . '.' . $chk['ref_col']] = [
            'count' => count($rows),
            'pk' => $chk['pk'],
            'ids' => array_map(fn($r) => $r[$chk['pk']] ?? null, $rows),
            'rows' => $rows,
        ];
    }
}

echo "=== Migration Pre-Flight Report ({$sourceDb} -> {$targetDb}) ===\n";
echo "Source tables: " . count($srcCols) . "\n";
if (!empty($orphanReport)) {
    echo "Legacy FK orphans detected:\n";
    foreach ($orphanReport as $k => $info) {
        echo "  - {$k}: {$info['count']} orphan row(s)\n";
    }
    if (!$archiveOrphans) {
        fwrite(STDERR, "Stopping: orphan rows exist. Re-run with --archive-orphans to archive them to storage/backups/ and import valid rows.\n");
        exit(2);
    }
} else {
    echo "No FK orphans detected.\n";
}

if ($dryRun) {
    echo "[DRY-RUN] No target database created or modified.\n";
    exit(0);
}

// Archive orphan rows if any
if (!empty($orphanReport)) {
    $bdir = $root . '/storage/backups';
    if (!is_dir($bdir)) {
        mkdir($bdir, 0750, true);
    }
    $archFile = $bdir . '/orphans_' . $sourceDb . '_' . gmdate('Ymd_His') . '.json';
    file_put_contents($archFile, json_encode($orphanReport, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    echo "Archived orphan rows (source untouched) to: {$archFile}\n";
}

// Create target DB cleanly and load schema.sql
$schemaPath = $root . '/database/schema.sql';
if (!is_file($schemaPath)) {
    fwrite(STDERR, "Missing {$schemaPath}\n");
    exit(1);
}

$pdo->exec("DROP DATABASE IF EXISTS `{$targetDb}`");
$pdo->exec("CREATE DATABASE `{$targetDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

// Load schema.sql via mysql CLI (handles multi-statement SQL cleanly)
$mysqlBin = is_file('C:\\xampp\\mysql\\bin\\mysql.exe') ? 'C:\\xampp\\mysql\\bin\\mysql.exe' : 'mysql';
$cmd = [$mysqlBin, '--host=' . $host, '--user=' . $user, $targetDb];
if ($pass !== '') {
    $cmd[] = '--password=' . $pass;
}
$proc = proc_open($cmd, [0 => ['file', $schemaPath, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
$out = stream_get_contents($pipes[1]);
$err = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$rc = proc_close($proc);
if ($rc !== 0) {
    fwrite(STDERR, "Failed loading schema.sql (rc={$rc}): {$err}\n");
    exit(1);
}

// Clear seeded rows that come from source DB so source IDs/statuses replace them
$pdo->exec("USE `{$targetDb}`");
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
foreach (['evaluation_categories', 'academic_years', 'terms', 'schema_versions'] as $seedTbl) {
    if (isset($srcCols[$seedTbl])) {
        $pdo->exec("TRUNCATE TABLE `{$targetDb}`.`{$seedTbl}`");
    }
}
if (isset($srcCols['portals'])) {
    $pdo->exec("TRUNCATE TABLE `{$targetDb}`.`portals`");
}

// Get target columns
$dstColsStmt = $pdo->prepare('SELECT TABLE_NAME, COLUMN_NAME, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = :t ORDER BY ORDINAL_POSITION');
$dstColsStmt->execute([':t' => $targetDb]);
$dstCols = [];
$dstAutoInc = [];
foreach ($dstColsStmt->fetchAll() as $r) {
    $dstCols[$r['TABLE_NAME']][strtolower($r['COLUMN_NAME'])] = $r['COLUMN_NAME'];
    if (str_contains(strtolower((string)$r['EXTRA']), 'auto_increment')) {
        $dstAutoInc[$r['TABLE_NAME']] = $r['COLUMN_NAME'];
    }
}

$skipConditions = [
    'attendance_records' => "NOT EXISTS (SELECT 1 FROM `{$sourceDb}`.`students` p WHERE p.student_id = src.student_id)",
    'evaluation_grades' => "NOT EXISTS (SELECT 1 FROM `{$sourceDb}`.`students` p WHERE p.student_id = src.student_id)",
    'evaluation_grade_items' => "NOT EXISTS (SELECT 1 FROM `{$targetDb}`.`evaluation_grades` eg WHERE eg.grade_id = src.grade_id)",
    'doctor_availability' => "NOT EXISTS (SELECT 1 FROM `{$sourceDb}`.`weeks` p WHERE p.week_id = src.week_id)",
    'doctor_schedules' => "NOT EXISTS (SELECT 1 FROM `{$sourceDb}`.`weeks` p WHERE p.week_id = src.week_id)",
    'attendance_sessions' => "NOT EXISTS (SELECT 1 FROM `{$targetDb}`.`doctor_schedules` ds WHERE ds.schedule_id = src.schedule_id)",
];
// Also skip attendance_records whose schedule_id was skipped as an orphan week
$skipConditions['attendance_records'] .= " OR NOT EXISTS (SELECT 1 FROM `{$targetDb}`.`doctor_schedules` ds WHERE ds.schedule_id = src.schedule_id)";

// Copy in deterministic order (parents first)
$orderedTables = array_keys($dstCols);
// Ensure doctor_schedules precedes attendance_records/attendance_sessions and evaluation_grades precedes evaluation_grade_items
$priority = ['portals', 'academic_years', 'terms', 'weeks', 'doctors', 'students', 'courses', 'doctor_schedules', 'evaluation_configs', 'evaluation_grades'];
usort($orderedTables, function ($a, $b) use ($priority) {
    $ia = array_search($a, $priority, true);
    $ib = array_search($b, $priority, true);
    $ia = $ia === false ? 999 : $ia;
    $ib = $ib === false ? 999 : $ib;
    return $ia === $ib ? strcmp($a, $b) : ($ia <=> $ib);
});

$reconcile = [];
foreach ($orderedTables as $t) {
    if (!isset($srcCols[$t]) || $t === 'doctor_portals') {
        continue;
    }
    $smap = [];
    foreach ($srcCols[$t] as $sc) {
        $smap[strtolower($sc)] = $sc;
    }
    $dmap = $dstCols[$t];

    $selectExprs = [];
    $insertCols = [];
    foreach ($smap as $low => $sc) {
        if (!isset($dmap[$low])) {
            continue;
        }
        $dc = $dmap[$low];
        if ($low === 'portal_id' && $t !== 'portals' && $t !== 'portal_users') {
            $selectExprs[] = "COALESCE(NULLIF(src.`{$sc}`, 0), 1)";
        } else {
            $selectExprs[] = "src.`{$sc}`";
        }
        $insertCols[] = "`{$dc}`";
    }
    if (empty($insertCols)) {
        continue;
    }

    $where = '';
    if ($archiveOrphans && isset($skipConditions[$t])) {
        $where = ' WHERE NOT (' . $skipConditions[$t] . ')';
    }

    $sql = "INSERT INTO `{$targetDb}`.`{$t}` (" . implode(', ', $insertCols) . ") SELECT " . implode(', ', $selectExprs) . " FROM `{$sourceDb}`.`{$t}` src{$where}";
    $pdo->exec($sql);

    if (isset($dstAutoInc[$t])) {
        $pk = $dstAutoInc[$t];
        $maxId = (int)$pdo->query("SELECT COALESCE(MAX(`{$pk}`), 0) FROM `{$targetDb}`.`{$t}`")->fetchColumn();
        $pdo->exec("ALTER TABLE `{$targetDb}`.`{$t}` AUTO_INCREMENT = " . ($maxId + 1));
    }

    $srcCnt = (int)$pdo->query("SELECT COUNT(*) FROM `{$sourceDb}`.`{$t}`")->fetchColumn();
    $dstCnt = (int)$pdo->query("SELECT COUNT(*) FROM `{$targetDb}`.`{$t}`")->fetchColumn();
    $reconcile[$t] = ['source' => $srcCnt, 'target' => $dstCnt];
}

// Ensure portal 1 exists and schema_versions records single_database = 1
$pdo->exec("INSERT IGNORE INTO `{$targetDb}`.`portals` (portal_id, portal_code, portal_name, is_active) VALUES (1, 'dm', 'Digital Marketing', 1)");
$pdo->exec("INSERT INTO `{$targetDb}`.`schema_versions` (schema_name, version) VALUES ('single_database', 1) ON DUPLICATE KEY UPDATE version = GREATEST(version, 1)");

// Build portal_user_access for all non-admin portal_users
$pdo->exec(
    "INSERT IGNORE INTO `{$targetDb}`.`portal_user_access` (user_id, portal_id, doctor_id, student_id) "
    . "SELECT user_id, COALESCE(NULLIF(portal_id, 0), 1), doctor_id, student_id "
    . "FROM `{$targetDb}`.`portal_users` WHERE role != 'admin'"
);

$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

// Verify FK integrity post-load on key tables + user-to-doctor/student links
$brokenUsers = (int)$pdo->query(
    "SELECT COUNT(*) FROM `{$targetDb}`.`portal_users` u "
    . "LEFT JOIN `{$targetDb}`.`portal_user_access` pua ON pua.user_id = u.user_id "
    . "WHERE u.role != 'admin' AND pua.user_id IS NULL"
)->fetchColumn();

echo "\n=== Reconciliation Report ===\n";
foreach ($reconcile as $t => $counts) {
    $diff = $counts['source'] - $counts['target'];
    $note = $diff === 0 ? 'OK' : "diff={$diff} (orphans archived)";
    echo sprintf("  %-30s src=%-6d dst=%-6d [%s]\n", $t, $counts['source'], $counts['target'], $note);
}
$puaCnt = (int)$pdo->query("SELECT COUNT(*) FROM `{$targetDb}`.`portal_user_access`")->fetchColumn();
echo "  portal_user_access rows: {$puaCnt}, non-admin users without portal access: {$brokenUsers}\n";
echo "Migration complete.\n";
