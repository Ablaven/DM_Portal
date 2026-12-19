<?php

declare(strict_types=1);

function dmportal_schema_column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :col');
    $stmt->execute([':table' => $table, ':col' => $column]);
    return (int)$stmt->fetchColumn() > 0;
}

function dmportal_ensure_schema_version(PDO $pdo): void
{
    // Schema is managed via database/schema.sql and numbered migrations (no runtime DDL).
}
