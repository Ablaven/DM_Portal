<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

if (in_array('--help', $argv ?? [], true) || in_array('-h', $argv ?? [], true)) {
    echo "Usage: php scripts/create_admin.php --username=<user> --password=<pass> [--email=<email>] [--name=<full_name>] [--dry-run]\n";
    echo "Creates a global admin user in portal_users (and admins directory). Password must be >= 10 chars.\n";
    exit(0);
}

$opts = getopt('', ['username:', 'password:', 'email::', 'name::', 'dry-run']);
$username = trim((string)($opts['username'] ?? ''));
$password = (string)($opts['password'] ?? '');
$email = trim((string)($opts['email'] ?? 'admin@example.com'));
$fullName = trim((string)($opts['name'] ?? 'Admin'));
$dryRun = array_key_exists('dry-run', $opts);

if ($username === '' || $password === '') {
    fwrite(STDERR, "Error: --username and --password are required.\n");
    exit(1);
}
if (strlen($password) < 10) {
    fwrite(STDERR, "Error: password must be at least 10 characters.\n");
    exit(1);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Error: invalid email address.\n");
    exit(1);
}

$root = dirname(__DIR__);
$bootstrap = $root . '/php/db_connect.php';
require_once $bootstrap;

if ($dryRun) {
    echo "[DRY-RUN] Would create global admin '{$username}' ({$fullName} <{$email}>).\n";
    exit(0);
}

$pdo = get_pdo();
$hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);

$pdo->beginTransaction();
try {
    $chk = $pdo->prepare('SELECT user_id FROM portal_users WHERE username = :u LIMIT 1');
    $chk->execute([':u' => $username]);
    if ($chk->fetch()) {
        throw new RuntimeException("Username '{$username}' already exists.");
    }

    $admChk = $pdo->prepare('SELECT admin_id FROM admins WHERE email = :e LIMIT 1');
    $admChk->execute([':e' => $email]);
    if (!$admChk->fetch()) {
        $pdo->prepare('INSERT INTO admins (full_name, email, role) VALUES (:n, :e, :r)')
            ->execute([':n' => $fullName, ':e' => $email, ':r' => 'admin']);
    }

    $stmt = $pdo->prepare("INSERT INTO portal_users (portal_id, username, password_hash, role, is_active) VALUES (NULL, :u, :h, 'admin', 1)");
    $stmt->execute([':u' => $username, ':h' => $hash]);

    $pdo->commit();
    echo "Created global admin user '{$username}' (user_id=" . $pdo->lastInsertId() . ").\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Failed: " . $e->getMessage() . "\n");
    exit(1);
}
