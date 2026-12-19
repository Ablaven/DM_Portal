<?php

declare(strict_types=1);

if (!defined('PLATFORM_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

/**
 * Loads key=value pairs from .env without calling putenv(), which would persist
 * across threads/requests inside multi-threaded Apache mod_php on Windows/XAMPP.
 *
 * @return array<string, string>
 */
function dmportal_load_env(?string $path = null): array
{
    static $cache = [];

    $path = $path ?: dirname(__DIR__) . '/.env';
    $cacheKey = realpath($path) ?: $path;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $vars = [];
    if (!is_file($path)) {
        $cache[$cacheKey] = $vars;
        return $vars;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!$lines) {
        $cache[$cacheKey] = $vars;
        return $vars;
    }

    foreach ($lines as $idx => $line) {
        if ($idx === 0 && str_starts_with($line, "\xEF\xBB\xBF")) {
            $line = substr($line, 3);
        }
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) {
            continue;
        }
        $key = trim($parts[0]);
        $val = trim($parts[1]);
        if ($key === '') {
            continue;
        }
        if (
            strlen($val) >= 2
            && (
                (str_starts_with($val, '"') && str_ends_with($val, '"'))
                || (str_starts_with($val, "'") && str_ends_with($val, "'"))
            )
        ) {
            $val = substr($val, 1, -1);
        }
        $vars[$key] = $val;
    }

    $cache[$cacheKey] = $vars;
    return $vars;
}

function dmportal_env(string $key, ?string $default = null): ?string
{
    $dotenv = dmportal_load_env();

    // Under Apache mod_php (notably ZTS on Windows/XAMPP), .env must override any
    // stale process-level getenv()/putenv() values left behind in httpd memory.
    if (str_starts_with(PHP_SAPI, 'apache') && array_key_exists($key, $dotenv)) {
        return $dotenv[$key];
    }

    $val = getenv($key);
    if ($val !== false) {
        return $val;
    }
    if (array_key_exists($key, $dotenv)) {
        return $dotenv[$key];
    }
    return $default;
}
