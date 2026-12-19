<?php

declare(strict_types=1);

require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/db_connect.php';

auth_require_login();
$u = auth_current_user();
$role = (string)($u['role'] ?? '');
if ($role !== 'admin') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Forbidden: global admin access required.';
    exit;
}

$pdo = get_pdo();
if ($pdo instanceof PortalPDO) {
    $pdo->setGuardPaused(true);
}

set_time_limit(0);

function dmportal_sql_escape_value(PDO $pdo, $value): string
{
    if ($value === null) {
        return 'NULL';
    }
    if (is_bool($value)) {
        return $value ? '1' : '0';
    }
    if (is_int($value) || is_float($value)) {
        return (string)$value;
    }
    return $pdo->quote((string)$value);
}

function dmportal_output(string $line): void
{
    echo $line;
}

try {
    // Query metadata before emitting download headers so errors don't corrupt an attachment stream
    $databaseName = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $databaseName = $databaseName !== '' ? $databaseName : 'database';
    $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);

    $safeDbFile = preg_replace('/[^A-Za-z0-9_-]+/', '_', $databaseName) ?: 'dm_platform';
    $timestamp = gmdate('Ymd_His');
    $filename = "{$safeDbFile}_full_{$timestamp}.sql";

    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');

    dmportal_output("-- " . portal_name() . " Portal SQL Export\n");
    dmportal_output("-- Database: {$databaseName}\n");
    dmportal_output("-- Generated: " . gmdate('Y-m-d H:i:s') . " UTC\n\n");
    dmportal_output("SET NAMES utf8mb4;\n");
    dmportal_output("SET FOREIGN_KEY_CHECKS=0;\n\n");

    foreach ($tables as $tableRow) {
        $table = (string)($tableRow[0] ?? '');
        if ($table === '') {
            continue;
        }
        $safeTable = str_replace('`', '``', $table);

        dmportal_output("-- ----------------------------------------\n");
        dmportal_output("-- Table structure for `{$safeTable}`\n");
        dmportal_output("-- ----------------------------------------\n\n");
        dmportal_output("DROP TABLE IF EXISTS `{$safeTable}`;\n");

        $createStmt = $pdo->query("SHOW CREATE TABLE `{$safeTable}`")->fetch(PDO::FETCH_ASSOC);
        $createSql = $createStmt['Create Table'] ?? '';
        if ($createSql !== '') {
            dmportal_output($createSql . ";\n\n");
        }

        $dataStmt = $pdo->query("SELECT * FROM `{$safeTable}`");
        $firstRow = $dataStmt->fetch(PDO::FETCH_ASSOC);
        if (!$firstRow) {
            dmportal_output("\n");
            continue;
        }

        $columns = array_keys($firstRow);
        $columnSql = implode(', ', array_map(fn($col) => '`' . str_replace('`', '``', (string)$col) . '`', $columns));

        dmportal_output("-- Dumping data for `{$safeTable}`\n");

        $batch = [];
        $flushBatch = function () use (&$batch, $safeTable, $columnSql): void {
            if (!$batch) {
                return;
            }
            dmportal_output("INSERT INTO `{$safeTable}` ({$columnSql}) VALUES\n");
            dmportal_output(implode(",\n", $batch));
            dmportal_output(";\n\n");
            $batch = [];
        };

        $rowToValues = function (array $row) use ($pdo): string {
            $values = [];
            foreach ($row as $value) {
                $values[] = dmportal_sql_escape_value($pdo, $value);
            }
            return '(' . implode(', ', $values) . ')';
        };

        $batch[] = $rowToValues($firstRow);
        while ($row = $dataStmt->fetch(PDO::FETCH_ASSOC)) {
            $batch[] = $rowToValues($row);
            if (count($batch) >= 200) {
                $flushBatch();
            }
        }
        $flushBatch();
    }

    dmportal_output("SET FOREIGN_KEY_CHECKS=1;\n");
} finally {
    if ($pdo instanceof PortalPDO) {
        $pdo->setGuardPaused(false);
    }
}
