<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

if (in_array('--help', $argv ?? [], true) || in_array('-h', $argv ?? [], true)) {
    echo "Usage: php scripts/backup.php [--out=<path>] [--keep-days=7] [--dry-run]\n";
    echo "Creates a full SQL backup inside storage/backups/ using env DB credentials.\n";
    exit(0);
}

$root = dirname(__DIR__);
if (!defined('PLATFORM_ENTRY')) {
    define('PLATFORM_ENTRY', true);
}
require_once $root . '/config/env.php';

$opts = getopt('', ['out::', 'keep-days::', 'dry-run']);
$dryRun = array_key_exists('dry-run', $opts);
$keepDays = isset($opts['keep-days']) ? max(1, (int)$opts['keep-days']) : 7;

$host = dmportal_env('DB_HOST', '127.0.0.1');
$dbName = dmportal_env('DB_NAME', dmportal_env('DM_PORTAL_DB', dmportal_env('DMPORTAL_DB', 'digital_marketing_portal')));
$dbUser = dmportal_env('DB_ADMIN_USER', dmportal_env('DB_USER', 'root'));
$dbPass = dmportal_env('DB_ADMIN_PASS', dmportal_env('DB_PASS', ''));

$backupDir = $root . '/storage/backups';
if (!$dryRun && !is_dir($backupDir)) {
    mkdir($backupDir, 0750, true);
}

$outFile = isset($opts['out']) && trim((string)$opts['out']) !== ''
    ? trim((string)$opts['out'])
    : $backupDir . '/' . $dbName . '_' . gmdate('Ymd_His') . '.sql';

$mysqldump = 'C:\\xampp\\mysql\\bin\\mysqldump.exe';
if (!is_file($mysqldump)) {
    $mysqldump = 'mysqldump';
}

if ($dryRun) {
    echo "[DRY-RUN] Would dump database '{$dbName}' on '{$host}' to '{$outFile}'.\n";
    exit(0);
}

$cmd = [
    $mysqldump,
    '--host=' . $host,
    '--user=' . $dbUser,
    '--single-transaction',
    '--routines',
    '--triggers',
    '--complete-insert',
    '--extended-insert',
    '--add-drop-table',
    '--no-tablespaces',
    $dbName,
];
if ($dbPass !== '') {
    $cmd[] = '--password=' . $dbPass;
}

$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['file', $outFile, 'w'],
    2 => ['pipe', 'w'],
];
$proc = proc_open($cmd, $descriptors, $pipes);
if (!is_resource($proc)) {
    fwrite(STDERR, "Failed to invoke mysqldump.\n");
    exit(1);
}
fclose($pipes[0]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[2]);
$rc = proc_close($proc);

if ($rc !== 0 || !is_file($outFile) || filesize($outFile) === 0) {
    @unlink($outFile);
    fwrite(STDERR, "Backup failed (rc={$rc}): {$stderr}\n");
    exit(1);
}

echo "Backup created: {$outFile} (" . filesize($outFile) . " bytes)\n";

// Prune old backups
$cutoff = time() - ($keepDays * 86400);
foreach (glob($backupDir . '/*.sql') ?: [] as $f) {
    if (is_file($f) && filemtime($f) < $cutoff) {
        @unlink($f);
    }
}
