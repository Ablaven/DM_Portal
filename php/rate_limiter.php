<?php

declare(strict_types=1);

if (!defined('PLATFORM_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

const RL_MAX_ATTEMPTS_IP = 15;
const RL_MAX_ATTEMPTS_USER = 5;
const RL_WINDOW_SECONDS = 900; // 15 minutes

/**
 * Checks login throttling per username AND per IP using login_attempts table.
 * Falls back to storage file limiter if login_attempts does not exist yet.
 *
 * @return array{limited: bool, retry_after: int}
 */
function rl_check_login(string $username = ''): array
{
    $ip = platform_client_ip();
    try {
        $pdo = get_pdo();
        if ($pdo instanceof PortalPDO) {
            $pdo->setGuardPaused(true);
        }
        $since = gmdate('Y-m-d H:i:s', time() - RL_WINDOW_SECONDS);

        $ipPacked = platform_ip_packed();
        $ipCount = 0;
        if ($ipPacked !== null) {
            $stIp = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = :ip AND succeeded = 0 AND attempted_at >= :since');
            $stIp->execute([':ip' => $ipPacked, ':since' => $since]);
            $ipCount = (int)$stIp->fetchColumn();
        }

        $userCount = 0;
        if ($username !== '') {
            $stU = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE identifier = :u AND succeeded = 0 AND attempted_at >= :since');
            $stU->execute([':u' => strtolower(trim($username)), ':since' => $since]);
            $userCount = (int)$stU->fetchColumn();
        }

        if ($ipCount >= RL_MAX_ATTEMPTS_IP || $userCount >= RL_MAX_ATTEMPTS_USER) {
            return ['limited' => true, 'retry_after' => RL_WINDOW_SECONDS];
        }
        return ['limited' => false, 'retry_after' => 0];
    } catch (Throwable $e) {
        return rl_file_check($ip);
    } finally {
        if (isset($pdo) && $pdo instanceof PortalPDO) {
            $pdo->setGuardPaused(false);
        }
    }
}

function rl_record_attempt(string $username, bool $succeeded): void
{
    $ip = platform_client_ip();
    try {
        $pdo = get_pdo();
        if ($pdo instanceof PortalPDO) {
            $pdo->setGuardPaused(true);
        }
        $stmt = $pdo->prepare('INSERT INTO login_attempts (identifier, ip, succeeded, attempted_at) VALUES (:u, :ip, :ok, :at)');
        $stmt->execute([
            ':u' => $username !== '' ? strtolower(trim($username)) : null,
            ':ip' => platform_ip_packed(),
            ':ok' => $succeeded ? 1 : 0,
            ':at' => gmdate('Y-m-d H:i:s'),
        ]);
    } catch (Throwable $e) {
        if (!$succeeded) {
            rl_file_record_failure($ip);
        } else {
            rl_file_clear($ip);
        }
    } finally {
        if (isset($pdo) && $pdo instanceof PortalPDO) {
            $pdo->setGuardPaused(false);
        }
    }
}

function rl_record_failure(string $username = ''): void
{
    rl_record_attempt($username, false);
}

function rl_clear(string $username = ''): void
{
    rl_record_attempt($username, true);
    rl_file_clear(platform_client_ip());
}

function rl_file_path(string $ip): string
{
    $dir = STORAGE_ROOT . '/logs/rate_limits';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    return $dir . '/' . md5($ip) . '.json';
}

function rl_file_check(string $ip): array
{
    $path = rl_file_path($ip);
    if (!is_file($path)) {
        return ['limited' => false, 'retry_after' => 0];
    }
    $data = json_decode((string)@file_get_contents($path), true);
    if (!is_array($data)) {
        return ['limited' => false, 'retry_after' => 0];
    }
    $cutoff = time() - RL_WINDOW_SECONDS;
    $attempts = array_values(array_filter((array)($data['attempts'] ?? []), fn($t) => (int)$t > $cutoff));
    if (count($attempts) >= RL_MAX_ATTEMPTS_IP) {
        $retry = max(60, ((int)$attempts[0] + RL_WINDOW_SECONDS) - time());
        return ['limited' => true, 'retry_after' => $retry];
    }
    return ['limited' => false, 'retry_after' => 0];
}

function rl_file_record_failure(string $ip): void
{
    $path = rl_file_path($ip);
    $data = is_file($path) ? (json_decode((string)@file_get_contents($path), true) ?: []) : [];
    $cutoff = time() - RL_WINDOW_SECONDS;
    $attempts = array_values(array_filter((array)($data['attempts'] ?? []), fn($t) => (int)$t > $cutoff));
    $attempts[] = time();
    @file_put_contents($path, json_encode(['attempts' => $attempts]), LOCK_EX);
}

function rl_file_clear(string $ip): void
{
    $path = rl_file_path($ip);
    if (is_file($path)) {
        @unlink($path);
    }
}
