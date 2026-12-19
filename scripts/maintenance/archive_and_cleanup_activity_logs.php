<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$root = dirname(__DIR__, 2);
require_once $root . '/php/db_connect.php';
require_once $root . '/php/_activity_log_helpers.php';
require_once $root . '/php/_xlsx_writer.php';

try {
    $pdo = get_pdo();
    $archiveDir = $root . '/storage/backups';
    if (!is_dir($archiveDir)) {
        mkdir($archiveDir, 0750, true);
    }

    $logs = dmportal_get_activity_logs($pdo, ['limit' => 1000000, 'offset' => 0]);
    if (empty($logs)) {
        echo "No activity logs to archive.\n";
        exit(0);
    }

    $xlsx = new SimpleXlsxWriter();
    $rows = [[
        'Log ID', 'Date/Time', 'Username', 'Role', 'Action Type', 'Category',
        'Target Type', 'Target ID', 'Target Name', 'Details', 'Old Value', 'New Value',
        'IP Address', 'User Agent', 'Page URL', 'Result', 'Error Message',
    ]];
    foreach ($logs as $log) {
        $rows[] = [
            $log['log_id'], $log['created_at'], $log['username'] ?? 'N/A', $log['role'] ?? 'N/A',
            $log['action_type'], $log['action_category'], $log['target_type'] ?? '',
            $log['target_id'] ?? '', $log['target_name'] ?? '', $log['details'] ?? '',
            $log['old_value'] ?? '', $log['new_value'] ?? '', $log['ip_address'] ?? '',
            $log['user_agent'] ?? '', $log['page_url'] ?? '', $log['result'], $log['error_message'] ?? '',
        ];
    }
    $styleMap = [];
    $headerStyle = $xlsx->styleHeader();
    for ($col = 0; $col < 17; $col++) {
        $styleMap[0][$col] = $headerStyle;
    }
    $xlsx->addSheet('Activity Logs', $rows, ['styleMap' => $styleMap]);

    $filename = 'activity_logs_archive_' . date('Ymd_His') . '.xlsx';
    $filepath = $archiveDir . '/' . $filename;
    file_put_contents($filepath, $xlsx->downloadToString($filename));

    echo "Archived " . count($logs) . " activity logs to: {$filepath}\n";
    $deletedCount = dmportal_delete_old_activity_logs($pdo, 3);
    echo "Deleted {$deletedCount} old activity logs (>3 days).\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Archive/cleanup error: ' . $e->getMessage() . "\n");
    exit(1);
}
