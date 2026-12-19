<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$root = dirname(__DIR__);

if (in_array('--help', $argv ?? [], true) || in_array('-h', $argv ?? [], true)) {
    echo "Usage: php scripts/upgrade_old_sql.php [--input=<old.sql>] [--output=<upgraded.sql>] [--to-db=<db_name>] [--keep-defaults]\n";
    echo "\n";
    echo "Upgrades an old single-portal SQL dump (without portals/portal_id) into a ready-to-import\n";
    echo "multi-portal SQL file (all existing data assigned to portal_id = 1 / Digital Marketing).\n";
    echo "\n";
    echo "Defaults:\n";
    echo "  --input         old without portal id.sql\n";
    echo "  --output        dm_platform_upgraded.sql\n";
    echo "  --to-db         (optional) Also import the upgraded DB directly into this MySQL database name\n";
    echo "  --keep-defaults Keep temporary DEFAULT 1 on portal_id columns (skip 001_remove_defaults.sql)\n";
    exit(0);
}

$opts = getopt('', ['input::', 'output::', 'to-db::', 'keep-defaults']);
$inputArg = isset($opts['input']) ? trim((string)$opts['input']) : 'old without portal id.sql';
$outputArg = isset($opts['output']) ? trim((string)$opts['output']) : 'dm_platform_upgraded.sql';
$toDb = isset($opts['to-db']) ? trim((string)$opts['to-db']) : '';
$keepDefaults = array_key_exists('keep-defaults', $opts);

$resolvePath = static function (string $p) use ($root): string {
    if ($p === '') {
        return '';
    }
    if (preg_match('/^(?:[A-Za-z]:[\\\\\\/]|\\\\|\\/)/', $p)) {
        return $p;
    }
    return $root . DIRECTORY_SEPARATOR . $p;
};

$inputPath = $resolvePath($inputArg);
$outputPath = $resolvePath($outputArg);

if ($inputPath === '' || !is_file($inputPath)) {
    fwrite(STDERR, "Error: input SQL file not found: {$inputPath}\n");
    exit(1);
}
if ($outputPath === '') {
    fwrite(STDERR, "Error: --output path cannot be empty.\n");
    exit(1);
}
if ($toDb !== '' && !preg_match('/^[A-Za-z0-9_]{1,64}$/', $toDb)) {
    fwrite(STDERR, "Error: invalid --to-db database name '{$toDb}'.\n");
    exit(1);
}

if (!defined('PLATFORM_ENTRY')) {
    define('PLATFORM_ENTRY', true);
}
require_once $root . '/config/env.php';
dmportal_load_env($root . '/.env');

$host = (string)dmportal_env('DB_HOST', '127.0.0.1');
$port = (string)dmportal_env('DB_PORT', '3306');
$user = (string)dmportal_env('DB_ADMIN_USER', dmportal_env('DB_USER', 'root'));
$pass = (string)dmportal_env('DB_ADMIN_PASS', dmportal_env('DB_PASS', ''));

$mysqlBin = is_file('C:\\xampp\\mysql\\bin\\mysql.exe') ? 'C:\\xampp\\mysql\\bin\\mysql.exe' : 'mysql';
$mysqldumpBin = is_file('C:\\xampp\\mysql\\bin\\mysqldump.exe') ? 'C:\\xampp\\mysql\\bin\\mysqldump.exe' : 'mysqldump';
$phpBin = is_file('C:\\xampp\\php\\php.exe') ? 'C:\\xampp\\php\\php.exe' : (PHP_BINARY ?: 'php');

$runProcessWithFileInput = static function (array $cmd, string $sqlFile): array {
    $spec = [
        0 => ['file', $sqlFile, 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmd, $spec, $pipes, $GLOBALS['root']);
    if (!is_resource($proc)) {
        return [1, '', 'Failed to launch process: ' . implode(' ', $cmd)];
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
    return [$rc, (string)$out, (string)$err];
};

$runProcess = static function (array $cmd): array {
    $spec = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmd, $spec, $pipes, $GLOBALS['root']);
    if (!is_resource($proc)) {
        return [1, '', 'Failed to launch process: ' . implode(' ', $cmd)];
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
    return [$rc, (string)$out, (string)$err];
};

$buildMysqlCmd = static function (string $db = '') use ($mysqlBin, $host, $port, $user, $pass): array {
    $cmd = [$mysqlBin, '--host=' . $host, '--port=' . $port, '--user=' . $user];
    if ($pass !== '') {
        $cmd[] = '--password=' . $pass;
    }
    if ($db !== '') {
        $cmd[] = $db;
    }
    return $cmd;
};

$pdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$suffix = bin2hex(random_bytes(3));
$tmpOldDb = 'dm_upg_old_' . $suffix;
$tmpNewDb = 'dm_upg_new_' . $suffix;

echo "Upgrading old SQL dump...\n";
echo "  Input : {$inputPath}\n";
echo "  Output: {$outputPath}\n";
if ($toDb !== '') {
    echo "  Target DB: {$toDb}\n";
}

try {
    // 1. Load the old SQL dump into an isolated temporary DB
    $pdo->exec("DROP DATABASE IF EXISTS `{$tmpOldDb}`");
    $pdo->exec("DROP DATABASE IF EXISTS `{$tmpNewDb}`");
    $pdo->exec("CREATE DATABASE `{$tmpOldDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    [$rc, $out, $err] = $runProcessWithFileInput($buildMysqlCmd($tmpOldDb), $inputPath);
    if ($rc !== 0) {
        fwrite(STDERR, "Failed importing old SQL dump (rc={$rc}): {$err}\n");
        exit(1);
    }

    // 2. Migrate into the multi-portal schema (creates portals, adds portal_id=1, builds portal_user_access, archives orphans)
    $migScript = $root . '/scripts/migrate_to_single_db.php';
    [$rcMig, $outMig, $errMig] = $runProcess([
        $phpBin,
        $migScript,
        '--source=' . $tmpOldDb,
        '--target=' . $tmpNewDb,
        '--archive-orphans',
    ]);
    echo $outMig;
    if ($rcMig !== 0) {
        fwrite(STDERR, "Migration failed (rc={$rcMig}): {$errMig}\n");
        exit(1);
    }

    // 3. Remove temporary DEFAULT 1 crutches unless --keep-defaults was requested
    if (!$keepDefaults) {
        $removeDefaultsSql = $root . '/database/migrations/001_remove_defaults.sql';
        if (!is_file($removeDefaultsSql)) {
            fwrite(STDERR, "Missing {$removeDefaultsSql}\n");
            exit(1);
        }
        [$rcDef, $outDef, $errDef] = $runProcessWithFileInput($buildMysqlCmd($tmpNewDb), $removeDefaultsSql);
        if ($rcDef !== 0) {
            fwrite(STDERR, "Failed applying 001_remove_defaults.sql (rc={$rcDef}): {$errDef}\n");
            exit(1);
        }
        echo "Applied 001_remove_defaults.sql (portal_id NOT NULL without DEFAULT 1).\n";
    } else {
        echo "Kept DEFAULT 1 on portal_id columns (--keep-defaults).\n";
    }

    // 4. Dump the upgraded database to a single clean self-contained SQL file
    $outDir = dirname($outputPath);
    if (!is_dir($outDir)) {
        mkdir($outDir, 0755, true);
    }
    $dumpCmd = [
        $mysqldumpBin,
        '--host=' . $host,
        '--port=' . $port,
        '--user=' . $user,
        '--single-transaction',
        '--routines',
        '--triggers',
        '--complete-insert',
        '--skip-extended-insert',
        '--add-drop-table',
        '--no-tablespaces',
        $tmpNewDb,
    ];
    if ($pass !== '') {
        $dumpCmd[] = '--password=' . $pass;
    }

    $proc = proc_open($dumpCmd, [0 => ['pipe', 'r'], 1 => ['file', $outputPath, 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    if (!is_resource($proc)) {
        fwrite(STDERR, "Failed to invoke mysqldump.\n");
        exit(1);
    }
    fclose($pipes[0]);
    $dumpErr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $rcDump = proc_close($proc);
    if ($rcDump !== 0 || !is_file($outputPath) || filesize($outputPath) === 0) {
        @unlink($outputPath);
        fwrite(STDERR, "mysqldump failed (rc={$rcDump}): {$dumpErr}\n");
        exit(1);
    }

    // 5. Optionally populate the target database directly on this server
    if ($toDb !== '') {
        $pdo->exec("DROP DATABASE IF EXISTS `{$toDb}`");
        $pdo->exec("CREATE DATABASE `{$toDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        [$rcTo, $outTo, $errTo] = $runProcessWithFileInput($buildMysqlCmd($toDb), $outputPath);
        if ($rcTo !== 0) {
            fwrite(STDERR, "Failed importing upgraded SQL into '{$toDb}' (rc={$rcTo}): {$errTo}\n");
            exit(1);
        }
        echo "Imported upgraded schema & data into live database '{$toDb}'.\n";
    }

    echo "Done! Ready-to-import upgraded SQL: {$outputPath} (" . filesize($outputPath) . " bytes)\n";
} finally {
    try {
        $pdo->exec("DROP DATABASE IF EXISTS `{$tmpOldDb}`");
        $pdo->exec("DROP DATABASE IF EXISTS `{$tmpNewDb}`");
    } catch (Throwable $cleanupErr) {
        fwrite(STDERR, "Warning: failed dropping temp DBs: " . $cleanupErr->getMessage() . "\n");
    }
}
