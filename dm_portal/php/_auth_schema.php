<?php

declare(strict_types=1);

require_once __DIR__ . '/db_connect.php';

function ensure_auth_schema(PDO $pdo): void
{
    // Schema is managed via database/schema.sql (no runtime DDL).
}

function count_portal_users(PDO $pdo): int
{
    if ($pdo instanceof PortalPDO) {
        $pdo->setGuardPaused(true);
    }
    try {
        $stmt = $pdo->query('SELECT COUNT(*) AS c FROM portal_users');
        $row = $stmt->fetch();
        return (int)($row['c'] ?? 0);
    } finally {
        if ($pdo instanceof PortalPDO) {
            $pdo->setGuardPaused(false);
        }
    }
}
