<?php

declare(strict_types=1);

if (!defined('PLATFORM_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

/**
 * PortalPDO enforces portal_id presence on statements touching portal-scoped tables
 * during dev/test environments when strict checking is enabled.
 */
class PortalPDO extends PDO
{
    private bool $strictPortalGuard = false;
    private bool $guardPaused = false;

    public function setStrictPortalGuard(bool $enabled): void
    {
        $this->strictPortalGuard = $enabled;
    }

    public function setGuardPaused(bool $paused): void
    {
        $this->guardPaused = $paused;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->assertPortalScope($query);
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->assertPortalScope($query);
        if ($fetchMode === null) {
            return parent::query($query);
        }
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    private function assertPortalScope(string $sql): void
    {
        if (!$this->strictPortalGuard || $this->guardPaused) {
            return;
        }
        // Only enforce inside portal folders (portal_id() > 0)
        if (!function_exists('portal_id') || portal_id() <= 0) {
            return;
        }
        // Ignore information_schema / SHOW / SET / START / COMMIT / ROLLBACK
        if (preg_match('/^\s*(SHOW|SET|START|COMMIT|ROLLBACK|DESCRIBE|EXPLAIN)\b/i', $sql)) {
            return;
        }
        // Check tables referenced after FROM / JOIN / INTO / UPDATE
        if (preg_match_all('/\b(?:FROM|JOIN|INTO|UPDATE)\s+`?([a-zA-Z0-9_]+)`?/i', $sql, $matches)) {
            foreach ($matches[1] as $tbl) {
                $tblLower = strtolower($tbl);
                if (in_array($tblLower, PLATFORM_PORTAL_TABLES, true)) {
                    if (!preg_match('/\bportal_id\b/i', $sql)) {
                        $msg = "PortalPDO guard: SQL touching portal table '{$tblLower}' without portal_id";
                        $env = strtolower((string)dmportal_env('PLATFORM_ENV', 'dev'));
                        if ($env === 'dev' || $env === 'test') {
                            throw new RuntimeException($msg . ': ' . substr(preg_replace('/\s+/', ' ', $sql), 0, 200));
                        }
                        error_log($msg);
                    }
                }
            }
        }
    }
}

function get_pdo(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $host = (string)dmportal_env('DB_HOST', '127.0.0.1');
    $db = (string)dmportal_env(
        'DB_NAME',
        dmportal_env('DM_PORTAL_DB', dmportal_env('DMPORTAL_DB', 'digital_marketing_portal'))
    );
    $user = (string)dmportal_env('DB_USER', 'root');
    $pass = (string)dmportal_env('DB_PASS', '');

    $envMode = strtolower((string)dmportal_env('PLATFORM_ENV', 'dev'));
    if ($envMode !== 'dev' && $envMode !== 'test' && $user === 'root' && $pass === '') {
        throw new RuntimeException('Production mode requires dedicated non-empty DB_USER/DB_PASS.');
    }

    $dsn = "mysql:host={$host};dbname={$db};charset=utf8mb4";
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    $pdo = new PortalPDO($dsn, $user, $pass, $options);
    $strictFlag = strtolower((string)dmportal_env('PORTAL_PDO_STRICT', 'false'));
    $pdo->setStrictPortalGuard($strictFlag === 'true' || $strictFlag === '1');
    return $pdo;
}
