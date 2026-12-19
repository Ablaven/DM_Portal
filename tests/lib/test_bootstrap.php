<?php

declare(strict_types=1);

if (!defined('PLATFORM_ENTRY')) {
    define('PLATFORM_ENTRY', true);
}

$platformRoot = dirname(__DIR__, 2);
require_once $platformRoot . '/config/constants.php';
require_once $platformRoot . '/config/env.php';
dmportal_load_env();

function test_assert(bool $cond, string $message): void
{
    if (!$cond) {
        throw new RuntimeException('ASSERTION FAILED: ' . $message);
    }
}

function test_php_bin(): string
{
    if (is_file('C:\\xampp\\php\\php.exe')) {
        return 'C:\\xampp\\php\\php.exe';
    }
    return PHP_BINARY ?: 'php';
}

function test_mysql_bin(string $tool = 'mysql'): string
{
    $cand = 'C:\\xampp\\mysql\\bin\\' . $tool . '.exe';
    if (is_file($cand)) {
        return $cand;
    }
    return $tool;
}

function test_admin_pdo(?string $dbName = null): PDO
{
    $host = dmportal_env('DB_HOST', '127.0.0.1') ?: '127.0.0.1';
    $port = dmportal_env('DB_PORT', '3306') ?: '3306';
    $user = dmportal_env('DB_USER', 'root') ?: 'root';
    $pass = dmportal_env('DB_PASS', '') ?? '';
    $dsn = "mysql:host={$host};port={$port};" . ($dbName ? "dbname={$dbName};" : '') . 'charset=utf8mb4';
    return new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function test_run_sql_file(string $dbName, string $sqlPath): void
{
    if (!is_file($sqlPath)) {
        throw new RuntimeException('SQL file not found: ' . $sqlPath);
    }
    $host = dmportal_env('DB_HOST', '127.0.0.1') ?: '127.0.0.1';
    $port = dmportal_env('DB_PORT', '3306') ?: '3306';
    $user = dmportal_env('DB_USER', 'root') ?: 'root';
    $pass = dmportal_env('DB_PASS', '') ?? '';

    $mysql = escapeshellarg(test_mysql_bin('mysql'));
    $passArg = $pass !== '' ? (' -p' . escapeshellarg($pass)) : '';
    $cmd = "{$mysql} -h " . escapeshellarg($host)
        . ' -P ' . escapeshellarg($port)
        . ' -u ' . escapeshellarg($user)
        . $passArg
        . ' ' . escapeshellarg($dbName)
        . ' < ' . escapeshellarg($sqlPath) . ' 2>&1';

    $out = [];
    $rc = 0;
    exec($cmd, $out, $rc);
    if ($rc !== 0) {
        throw new RuntimeException("mysql import failed ({$sqlPath}, rc={$rc}): " . implode("\n", $out));
    }
}

function test_clone_database(string $srcDb, string $dstDb): void
{
    $rootPdo = test_admin_pdo();
    if (!preg_match('/^[A-Za-z0-9_]+$/', $dstDb)) {
        throw new InvalidArgumentException('Unsafe db name: ' . $dstDb);
    }
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$dstDb}`");
    $rootPdo->exec("CREATE DATABASE `{$dstDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $host = dmportal_env('DB_HOST', '127.0.0.1') ?: '127.0.0.1';
    $port = dmportal_env('DB_PORT', '3306') ?: '3306';
    $user = dmportal_env('DB_USER', 'root') ?: 'root';
    $pass = dmportal_env('DB_PASS', '') ?? '';

    $tmpDump = PLATFORM_ROOT . '/tests/.tmp/clone_' . $dstDb . '.sql';
    @mkdir(dirname($tmpDump), 0755, true);

    $mysqldump = escapeshellarg(test_mysql_bin('mysqldump'));
    $passArg = $pass !== '' ? (' -p' . escapeshellarg($pass)) : '';
    $dumpCmd = "{$mysqldump} --single-transaction --routines --triggers -h " . escapeshellarg($host)
        . ' -P ' . escapeshellarg($port)
        . ' -u ' . escapeshellarg($user)
        . $passArg
        . ' ' . escapeshellarg($srcDb)
        . ' > ' . escapeshellarg($tmpDump) . ' 2>&1';

    $out = [];
    $rc = 0;
    exec($dumpCmd, $out, $rc);
    if ($rc !== 0) {
        @unlink($tmpDump);
        throw new RuntimeException("mysqldump failed (rc={$rc}): " . implode("\n", $out));
    }

    try {
        test_run_sql_file($dstDb, $tmpDump);
    } finally {
        @unlink($tmpDump);
    }
}

function test_drop_database(string $dbName): void
{
    if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) {
        return;
    }
    $rootPdo = test_admin_pdo();
    $rootPdo->exec("DROP DATABASE IF EXISTS `{$dbName}`");
}

function test_free_port(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if (!$sock) {
        return 18923;
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    $parts = explode(':', (string)$name);
    return (int)end($parts);
}

/**
 * @param array<string, string> $envOverrides
 * @return array{proc:resource, url:string, port:int, log:string}
 */
function test_start_server(array $envOverrides = []): array
{
    $port = test_free_port();
    $hostPort = "127.0.0.1:{$port}";
    $logFile = PLATFORM_ROOT . '/tests/.tmp/php_test_' . $port . '.log';
    @mkdir(dirname($logFile), 0755, true);

    $env = [];
    foreach ($_SERVER as $k => $v) {
        if (is_string($k) && (is_string($v) || is_int($v))) {
            $env[$k] = (string)$v;
        }
    }
    foreach ($_ENV as $k => $v) {
        if (is_string($k) && (is_string($v) || is_int($v))) {
            $env[$k] = (string)$v;
        }
    }
    // Load .env values explicitly first, then let overrides replace them
    $envPath = PLATFORM_ROOT . '/.env';
    if (is_file($envPath)) {
        foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$ek, $ev] = explode('=', $line, 2);
            $ek = trim($ek);
            $ev = trim(trim($ev), "\"'");
            if ($ek !== '' && !isset($env[$ek])) {
                $env[$ek] = $ev;
            }
        }
    }
    foreach ($envOverrides as $k => $v) {
        $env[$k] = $v;
    }

    $php = escapeshellarg(test_php_bin());
    $docRoot = escapeshellarg(PLATFORM_ROOT);
    $cmd = "{$php} -S {$hostPort} -t {$docRoot}";

    $spec = [
        0 => ['file', 'nul', 'r'],
        1 => ['file', $logFile, 'w'],
        2 => ['file', $logFile, 'a'],
    ];
    $proc = proc_open($cmd, $spec, $pipes, PLATFORM_ROOT, $env, ['bypass_shell' => true]);
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to spawn php -S test server.');
    }
    $status = proc_get_status($proc);
    $pid = (int)($status['pid'] ?? 0);

    $url = "http://{$hostPort}";
    $deadline = microtime(true) + 8.0;
    $ready = false;
    while (microtime(true) < $deadline) {
        $fp = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
        if (is_resource($fp)) {
            fclose($fp);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        if ($pid > 0 && DIRECTORY_SEPARATOR === '\\') {
            @exec("taskkill /F /T /PID {$pid} >NUL 2>&1");
        }
        @proc_terminate($proc);
        @proc_close($proc);
        throw new RuntimeException("Test server failed to listen on {$hostPort}");
    }

    return [
        'proc' => $proc,
        'pid' => $pid,
        'url' => $url,
        'port' => $port,
        'log' => $logFile,
    ];
}

function test_stop_server(array $srv): void
{
    $pid = (int)($srv['pid'] ?? 0);
    if ($pid > 0 && DIRECTORY_SEPARATOR === '\\') {
        @exec("taskkill /F /T /PID {$pid} >NUL 2>&1");
    }
    if (!empty($srv['proc']) && is_resource($srv['proc'])) {
        @proc_terminate($srv['proc']);
        @proc_close($srv['proc']);
    }
    if (!empty($srv['log']) && is_file($srv['log'])) {
        @unlink($srv['log']);
    }
}

function test_login(TestHttpClient $client, string $username, string $password): array
{
    $r = $client->get('/login.php');
    test_assert($r['status'] === 200, "GET /login.php failed ({$r['status']})");
    test_assert($client->csrfToken !== '', 'CSRF meta token missing on login.php');

    return $client->post('/php/auth_login.php', [
        'username' => $username,
        'password' => $password,
    ]);
}

/**
 * Seeds test users (with explicit portal_user_access) in the target test DB so we never depend on unknown live passwords.
 *
 * @return array<string, mixed>
 */
function test_seed_fixtures(PDO $pdo, string $masterPlain): array
{
    $pass = 'TestPass_2026!';
    $hash = password_hash($pass, PASSWORD_BCRYPT, ['cost' => 10]);

    // Clean any old test_* fixtures (child schedule/eval rows first for FK order)
    $pdo->exec("DELETE FROM doctor_schedules WHERE week_id IN (SELECT week_id FROM weeks WHERE label LIKE 'W_TEST_%') OR doctor_id IN (SELECT doctor_id FROM doctors WHERE full_name LIKE 'TEST_DOC_%')");
    $pdo->exec("DELETE FROM weeks WHERE label LIKE 'W_TEST_%'");
    $pdo->exec("DELETE FROM portal_user_access WHERE user_id IN (SELECT user_id FROM portal_users WHERE username LIKE 'test_%' OR username = 'MG224553')");
    $pdo->exec("DELETE FROM portal_users WHERE username LIKE 'test_%' OR username = 'MG224553'");
    $pdo->exec("DELETE FROM students WHERE full_name LIKE 'TEST_STUDENT_%' OR student_code = 'MG224553'");
    $pdo->exec("DELETE FROM doctors WHERE full_name LIKE 'TEST_DOC_%'");
    $pdo->exec("DELETE FROM courses WHERE course_name LIKE 'TEST_COURSE_%'");
    $pdo->exec("DELETE FROM login_attempts WHERE identifier LIKE 'test_%'");

    // Ensure Portal 2 exists in the throwaway test DB for FK / cross-portal IDOR tests even when deleted live
    $hasPortal2 = (int)$pdo->query("SELECT COUNT(*) FROM portals WHERE portal_id = 2")->fetchColumn();
    if ($hasPortal2 === 0) {
        $pdo->exec("INSERT INTO portals (portal_id, portal_code, portal_name, is_active) VALUES (2, 'jestiun', 'Business Administration (Jestiun)', 1)");
    }
    $hasYear2 = (int)$pdo->query("SELECT COUNT(*) FROM academic_years WHERE portal_id = 2")->fetchColumn();
    if ($hasYear2 === 0) {
        $pdo->exec("INSERT INTO academic_years (portal_id, label, status) VALUES (2, '2026-2027', 'active')");
        $yr2Id = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO terms (portal_id, academic_year_id, label, semester, status) VALUES (2, :y, 'Semester 1', 1, 'active')")->execute([':y' => $yr2Id]);
    }

    // Create doctors in portal 1 & portal 2
    $pdo->prepare("INSERT INTO doctors (portal_id, full_name, email, doctor_type, color_code) VALUES (1, 'TEST_DOC_P1', 'doc1@test.local', 'Egyptian', '#2563EB')")->execute();
    $doc1Id = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO doctors (portal_id, full_name, email, doctor_type, color_code) VALUES (2, 'TEST_DOC_P2', 'doc2@test.local', 'Egyptian', '#059669')")->execute();
    $doc2Id = (int)$pdo->lastInsertId();

    // Create students in portal 1 & portal 2
    $code1 = 'TST1_' . random_int(1000, 9999);
    $code2 = 'TST2_' . random_int(1000, 9999);
    $pdo->prepare("INSERT INTO students (portal_id, full_name, email, student_code, program, year_level, semester) VALUES (1, 'TEST_STUDENT_P1', 'stud1@test.local', :c, 'Digital Marketing', 1, 1)")->execute([':c' => $code1]);
    $stud1Id = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO students (portal_id, full_name, email, student_code, program, year_level, semester) VALUES (2, 'TEST_STUDENT_P2', 'stud2@test.local', :c, 'Business Administration (Jestiun)', 1, 1)")->execute([':c' => $code2]);
    $stud2Id = (int)$pdo->lastInsertId();

    // Create courses in portal 1 & portal 2
    $pdo->prepare("INSERT INTO courses (portal_id, course_name, subject_code, program, year_level, semester, course_type, total_hours, course_hours, doctor_id) VALUES (1, 'TEST_COURSE_P1', 'TC101', 'Digital Marketing', 1, 1, 'R', 30.00, 30.00, :d)")->execute([':d' => $doc1Id]);
    $course1Id = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO courses (portal_id, course_name, subject_code, program, year_level, semester, course_type, total_hours, course_hours, doctor_id) VALUES (2, 'TEST_COURSE_P2', 'TC201', 'Business Administration (Jestiun)', 1, 1, 'R', 30.00, 30.00, :d)")->execute([':d' => $doc2Id]);
    $course2Id = (int)$pdo->lastInsertId();

    // Admin
    $pdo->prepare("INSERT INTO portal_users (portal_id, username, password_hash, role, is_active) VALUES (NULL, 'test_admin', :h, 'admin', 1)")->execute([':h' => $hash]);
    $adminUid = (int)$pdo->lastInsertId();

    // Management (Portal 1 only)
    $pdo->prepare("INSERT INTO portal_users (portal_id, username, password_hash, role, is_active) VALUES (1, 'test_mgmt_p1', :h, 'management', 1)")->execute([':h' => $hash]);
    $mgmtUid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO portal_user_access (user_id, portal_id) VALUES (:u, 1)")->execute([':u' => $mgmtUid]);

    // Teacher (Portal 1 only)
    $pdo->prepare("INSERT INTO portal_users (portal_id, username, password_hash, role, doctor_id, is_active) VALUES (1, 'test_teacher_p1', :h, 'teacher', :d, 1)")->execute([':h' => $hash, ':d' => $doc1Id]);
    $teacherP1Uid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO portal_user_access (user_id, portal_id, doctor_id) VALUES (:u, 1, :d)")->execute([':u' => $teacherP1Uid, ':d' => $doc1Id]);

    // Teacher (Multi-portal: Portal 1 & Portal 2)
    $pdo->prepare("INSERT INTO portal_users (portal_id, username, password_hash, role, doctor_id, is_active) VALUES (1, 'test_teacher_multi', :h, 'teacher', :d, 1)")->execute([':h' => $hash, ':d' => $doc1Id]);
    $teacherMultiUid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO portal_user_access (user_id, portal_id, doctor_id) VALUES (:u, 1, :d1), (:u2, 2, :d2)")->execute([':u' => $teacherMultiUid, ':d1' => $doc1Id, ':u2' => $teacherMultiUid, ':d2' => $doc2Id]);

    // Teacher (Portal 2 only)
    $pdo->prepare("INSERT INTO portal_users (portal_id, username, password_hash, role, doctor_id, is_active) VALUES (2, 'test_teacher_p2', :h, 'teacher', :d, 1)")->execute([':h' => $hash, ':d' => $doc2Id]);
    $teacherP2Uid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO portal_user_access (user_id, portal_id, doctor_id) VALUES (:u, 2, :d)")->execute([':u' => $teacherP2Uid, ':d' => $doc2Id]);

    // Student (Portal 1 only)
    $pdo->prepare("INSERT INTO portal_users (portal_id, username, password_hash, role, student_id, is_active) VALUES (1, 'test_student_p1', :h, 'student', :s, 1)")->execute([':h' => $hash, ':s' => $stud1Id]);
    $studP1Uid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO portal_user_access (user_id, portal_id, student_id) VALUES (:u, 1, :s)")->execute([':u' => $studP1Uid, ':s' => $stud1Id]);

    // Student (Portal 2 only)
    $pdo->prepare("INSERT INTO portal_users (portal_id, username, password_hash, role, student_id, is_active) VALUES (2, 'test_student_p2', :h, 'student', :s, 1)")->execute([':h' => $hash, ':s' => $stud2Id]);
    $studP2Uid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO portal_user_access (user_id, portal_id, student_id) VALUES (:u, 2, :s)")->execute([':u' => $studP2Uid, ':s' => $stud2Id]);

    // Disabled user (only master key can log in as this user)
    $pdo->prepare("INSERT INTO portal_users (portal_id, username, password_hash, role, is_active) VALUES (1, 'test_disabled', :h, 'teacher', 0)")->execute([':h' => $hash]);
    $disabledUid = (int)$pdo->lastInsertId();

    return [
        'password' => $pass,
        'master_key' => $masterPlain,
        'doc1_id' => $doc1Id,
        'doc2_id' => $doc2Id,
        'stud1_id' => $stud1Id,
        'stud2_id' => $stud2Id,
        'course1_id' => $course1Id,
        'course2_id' => $course2Id,
        'admin_uid' => $adminUid,
        'mgmt_uid' => $mgmtUid,
        'teacher_p1_uid' => $teacherP1Uid,
        'teacher_multi_uid' => $teacherMultiUid,
        'teacher_p2_uid' => $teacherP2Uid,
        'student_p1_uid' => $studP1Uid,
        'student_p2_uid' => $studP2Uid,
        'disabled_uid' => $disabledUid,
    ];
}

function test_select_portal(TestHttpClient $client, int $portalId): array
{
    $page = $client->get('/select_portal.php');
    test_assert($page['status'] === 200, "GET /select_portal.php failed ({$page['status']})");
    return $client->post('/select_portal.php', ['portal_id' => (string)$portalId]);
}

/**
 * Resolves shared --url / --db / --master-key or spins up an isolated cloned test DB + server for standalone runs.
 *
 * @param callable(string, string, PDO, array<string,mixed>): void $fn
 */
function test_with_server_context(callable $fn): void
{
    $opts = getopt('', ['url::', 'db::', 'master-key::']);
    $url = isset($opts['url']) ? trim((string)$opts['url']) : '';
    $db = isset($opts['db']) ? trim((string)$opts['db']) : '';
    $masterKey = isset($opts['master-key']) ? trim((string)$opts['master-key']) : '';

    $ownDb = false;
    $srv = null;

    if ($db === '') {
        $db = 'dm_platform_test_' . random_int(1000, 9999);
        test_clone_database(dmportal_env('DB_NAME', 'dm_platform') ?: 'dm_platform', $db);
        $ownDb = true;
    }

    $pdo = test_admin_pdo($db);
    if ($masterKey === '') {
        $masterKey = 'TestMasterKey_' . bin2hex(random_bytes(12)) . '_Ab9';
    }
    $masterHash = password_hash($masterKey, PASSWORD_BCRYPT, ['cost' => 10]);

    $fixtures = test_seed_fixtures($pdo, $masterKey);

    try {
        if ($url === '') {
            $srv = test_start_server([
                'DB_NAME' => $db,
                'DMPORTAL_DB' => $db,
                'PLATFORM_MASTER_KEY_HASH' => $masterHash,
                'MASTER_KEY_ENABLED' => 'true',
                'MASTER_KEY_ALLOWED_IPS' => '',
                'PLATFORM_CSP_MODE' => 'enforce',
                'PORTAL_PDO_STRICT' => 'true',
            ]);
            $url = $srv['url'];
        }
        $fn($url, $db, $pdo, $fixtures);
    } finally {
        if ($srv !== null) {
            test_stop_server($srv);
        }
        if ($ownDb) {
            test_drop_database($db);
        }
    }
}

