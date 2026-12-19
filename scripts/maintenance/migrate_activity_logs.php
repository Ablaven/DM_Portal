<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$root = dirname(__DIR__, 2);
require_once $root . '/php/db_connect.php';
require_once $root . '/php/_activity_log_helpers.php';

try {
    $pdo = get_pdo();
    dmportal_ensure_activity_logs_table($pdo);
    echo "Activity logs schema check complete.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
