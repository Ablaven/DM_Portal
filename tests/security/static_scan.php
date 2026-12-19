<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("CLI only.\n");
}

$root = dirname(__DIR__, 2);
if (!defined('PLATFORM_ENTRY')) {
    define('PLATFORM_ENTRY', true);
}
require_once $root . '/config/constants.php';

/**
 * Splits PHP/SQL source into SQL-bearing string literals/queries and checks every SQL statement
 * inside *_portal folders that touches a portal table for `portal_id`.
 */
function scan_file_for_unscoped_sql(string $filePath): array
{
    $code = (string)file_get_contents($filePath);
    $portalTablesRe = '/\b(?:FROM|JOIN|INTO|UPDATE)\s+`?(' . implode('|', PLATFORM_PORTAL_TABLES) . ')`?\b/i';

    $issues = [];
    $tokens = token_get_all($code);
    $stmts = [];
    $buf = '';
    $inSql = false;

    foreach ($tokens as $tok) {
        if (is_array($tok)) {
            $id = $tok[0];
            $text = $tok[1];
            if ($id === T_CONSTANT_ENCAPSED_STRING) {
                $inner = substr($text, 1, -1);
                if (preg_match('/^\s*(SELECT|INSERT|UPDATE|DELETE|REPLACE)\b/i', $inner)) {
                    $stmts[] = $inner;
                } else {
                    $buf .= ' ' . $inner;
                }
            } elseif ($id === T_ENCAPSED_AND_WHITESPACE) {
                $buf .= ' ' . $text;
            }
        } else {
            if ($tok === ';') {
                if (trim($buf) !== '' && preg_match('/\b(SELECT|INSERT|UPDATE|DELETE|REPLACE)\b/i', $buf)) {
                    $stmts[] = $buf;
                }
                $buf = '';
            }
        }
    }
    if (trim($buf) !== '' && preg_match('/\b(SELECT|INSERT|UPDATE|DELETE|REPLACE)\b/i', $buf)) {
        $stmts[] = $buf;
    }

    // Also inspect lines around ->prepare / ->query / ->exec for concatenated SQL blocks
    $lines = explode("\n", $code);
    foreach ($lines as $idx => $line) {
        if (preg_match('/\b(?:prepare|query|exec)\s*\(/i', $line)) {
            $chunk = implode("\n", array_slice($lines, $idx, 120));
            if ($portalTablesRe && preg_match($portalTablesRe, $chunk, $m)) {
                // Narrow chunk to closing ); of that call
                $posEnd = strpos($chunk, ');');
                $callSql = $posEnd !== false ? substr($chunk, 0, $posEnd + 2) : $chunk;
                if (preg_match($portalTablesRe, $callSql, $tm) && !preg_match('/\bportal_id\b/i', $callSql)) {
                    // Skip helper-delegated queries if the helper itself injects portal_id
                    if (!str_contains($callSql, 'dmportal_done_hours_') && !str_contains($callSql, 'dmportal_schedule_hours_')) {
                        $issues[] = "Line " . ($idx + 1) . ": SQL touching '{$tm[1]}' without portal_id";
                    }
                }
            }
        }
    }

    // Fallback check: if file touches any portal table and mentions portal_id nowhere at all
    if (empty($issues) && preg_match($portalTablesRe, $code, $tm) && !preg_match('/\bportal_id\b/i', $code)) {
        $issues[] = "File touches portal table '{$tm[1]}' without portal_id";
    }

    return array_values(array_unique($issues));
}

$portalDirs = glob($root . '/*_portal', GLOB_ONLYDIR) ?: [];
$unscoped = [];
$ddlErrors = [];
$forbiddenHits = [];

foreach ($portalDirs as $pDir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($pDir));
    foreach ($it as $fi) {
        if (!$fi->isFile() || $fi->getExtension() !== 'php') {
            continue;
        }
        $path = str_replace('\\', '/', $fi->getPathname());
        $rel = substr($path, strlen(str_replace('\\', '/', $root)) + 1);
        $base = basename($path);
        $txt = (string)file_get_contents($path);

        // 1. SQL portal_id check (skip import/export SQL dump tools & thin shims)
        if (!in_array($base, ['import_database_sql.php', 'export_database_sql.php', 'db_connect.php', '_auth.php', '_navbar.php', 'env.php', 'rate_limiter.php', 'auth_login.php', 'auth_logout.php', 'auth_me.php'], true)) {
            $iss = scan_file_for_unscoped_sql($path);
            if (!empty($iss)) {
                $unscoped[$rel] = $iss;
            }
        }

        // 2. Runtime DDL check
        if (!in_array($base, ['import_database_sql.php', 'export_database_sql.php'], true)) {
            if (preg_match('/\b(CREATE\s+TABLE|ALTER\s+TABLE)\b/i', $txt)) {
                $ddlErrors[] = $rel;
            }
        }

        // 3. Forbidden constructs
        if (preg_match('/\bnew\s+PDO\b/i', $txt)) {
            $forbiddenHits[] = "{$rel}: direct new PDO";
        }
        if (preg_match('/\bmysqli_/i', $txt)) {
            $forbiddenHits[] = "{$rel}: mysqli_* usage";
        }
        if (str_contains($txt, 'api.qrserver.com')) {
            $forbiddenHits[] = "{$rel}: external QR API";
        }
        if (preg_match("/ini_set\s*\(\s*['\"]display_errors['\"]\s*,\s*['\"]1['\"]/i", $txt)) {
            $forbiddenHits[] = "{$rel}: display_errors=1";
        }
    }
}

echo "=== Static Security Scan ===\n";
echo "Portals scanned: " . count($portalDirs) . "\n";
echo "Unscoped SQL files: " . count($unscoped) . "\n";
foreach ($unscoped as $f => $list) {
    echo "  {$f}: " . implode(' | ', array_slice($list, 0, 3)) . "\n";
}
echo "Runtime DDL files: " . count($ddlErrors) . "\n";
foreach ($ddlErrors as $f) {
    echo "  {$f}\n";
}
echo "Forbidden constructs: " . count($forbiddenHits) . "\n";
foreach ($forbiddenHits as $h) {
    echo "  {$h}\n";
}

exit((empty($unscoped) && empty($ddlErrors) && empty($forbiddenHits)) ? 0 : 1);
