<?php

declare(strict_types=1);

/**
 * Activity Logging System
 * 
 * Logs all user actions: logins, page views, CRUD operations, file operations, etc.
 * Provides helper functions for logging and querying activity.
 */

/**
 * Ensure activity_logs table exists
 */
function dmportal_ensure_activity_logs_table(PDO $pdo): void
{
    // Schema is managed via database/schema.sql (no runtime DDL).
}

/**
 * Get client IP address (handles proxies and load balancers)
 */
function dmportal_get_client_ip(): string
{
    $headers = [
        'HTTP_CF_CONNECTING_IP',  // Cloudflare
        'HTTP_X_FORWARDED_FOR',   // Standard proxy header
        'HTTP_X_REAL_IP',         // Nginx proxy
        'REMOTE_ADDR'             // Direct connection
    ];
    
    foreach ($headers as $header) {
        if (!empty($_SERVER[$header])) {
            $ip = $_SERVER[$header];
            // Handle comma-separated IPs (X-Forwarded-For can contain multiple)
            if (strpos($ip, ',') !== false) {
                $ips = explode(',', $ip);
                $ip = trim($ips[0]);
            }
            // Validate IP
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return $ip;
            }
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                return $ip;
            }
        }
    }
    
    return 'unknown';
}

/**
 * Log an activity
 * 
 * @param PDO $pdo Database connection
 * @param string $actionType Specific action (e.g., 'login', 'create_student', 'update_grade')
 * @param string $actionCategory Category (e.g., 'auth', 'crud', 'file', 'view', 'system')
 * @param array $options Additional data:
 *   - targetType: Type of target (e.g., 'student', 'course', 'assignment')
 *   - targetId: ID of target
 *   - targetName: Display name of target
 *   - details: Additional details (string or will be JSON encoded)
 *   - oldValue: Previous value (for updates)
 *   - newValue: New value (for updates)
 *   - result: 'success', 'failure', 'error'
 *   - errorMessage: Error details if result is failure/error
 *   - userId: Override user ID (if not using session)
 *   - username: Override username
 *   - role: Override role
 */
function dmportal_log_activity(PDO $pdo, string $actionType, string $actionCategory, array $options = []): void
{
    try {
        // Ensure table exists
        dmportal_ensure_activity_logs_table($pdo);
        
        // Get current user info from session
        $userId = null;
        $username = null;
        $role = null;
        
        // Allow overrides FIRST (before checking session)
        if (isset($options['userId'])) {
            $userId = (int)$options['userId'];
        } elseif (isset($_SESSION['portal_user']['user_id'])) {
            $userId = (int)$_SESSION['portal_user']['user_id'];
        }
        
        if (isset($options['username'])) {
            $username = (string)$options['username'];
        } elseif (isset($_SESSION['portal_user']['username'])) {
            $username = (string)$_SESSION['portal_user']['username'];
        }
        
        if (isset($options['role'])) {
            $role = (string)$options['role'];
        } elseif (isset($_SESSION['portal_user']['role'])) {
            $role = (string)$_SESSION['portal_user']['role'];
        }

        if ($role !== null && strtolower($role) === 'admin') {
            return;
        }
        
        // Get request details
        $ipAddress = dmportal_get_client_ip();
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
        $pageUrl = $_SERVER['REQUEST_URI'] ?? '';
        
        // Process details - make it MORE detailed
        $details = $options['details'] ?? [];
        
        // Add automatic context if not provided
        if (!isset($details['request_method'])) {
            $details['request_method'] = $_SERVER['REQUEST_METHOD'] ?? 'UNKNOWN';
        }
        
        if (!isset($details['request_time'])) {
            $details['request_time'] = date('Y-m-d H:i:s');
        }
        
        if (!isset($details['referer']) && !empty($_SERVER['HTTP_REFERER'])) {
            $details['referer'] = $_SERVER['HTTP_REFERER'];
        }

        // Scrub sensitive fields
        foreach (['password', 'password_hash', 'confirm_password', 'master_key', 'token', 'csrf_token', 'session_id'] as $sens) {
            unset($details[$sens]);
        }

        // Add query parameters for GET requests
        if ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($_GET)) {
            $sanitizedGet = $_GET;
            // Remove sensitive data
            unset($sanitizedGet['password'], $sanitizedGet['token'], $sanitizedGet['key'], $sanitizedGet['csrf_token']);
            if (!empty($sanitizedGet)) {
                $details['query_params'] = $sanitizedGet;
            }
        }

        // Add POST data for POST requests (sanitized)
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST)) {
            $sanitizedPost = $_POST;
            // Remove sensitive data
            unset($sanitizedPost['password'], $sanitizedPost['password_hash'], $sanitizedPost['confirm_password'], $sanitizedPost['master_key'], $sanitizedPost['token'], $sanitizedPost['csrf_token'], $sanitizedPost['key']);
            if (!empty($sanitizedPost)) {
                $details['post_data'] = $sanitizedPost;
            }
        }
        
        if (is_array($details)) {
            $details = json_encode($details, JSON_UNESCAPED_UNICODE);
        }
        
        $oldValue = $options['oldValue'] ?? null;
        if (is_array($oldValue)) {
            $oldValue = json_encode($oldValue, JSON_UNESCAPED_UNICODE);
        }
        
        $newValue = $options['newValue'] ?? null;
        if (is_array($newValue)) {
            $newValue = json_encode($newValue, JSON_UNESCAPED_UNICODE);
        }
        
        $result = $options['result'] ?? 'success';
        $errorMessage = $options['errorMessage'] ?? null;
        $responseTimeMs = $options['responseTimeMs'] ?? null; // Response time in milliseconds
        
        $targetType = $options['targetType'] ?? null;
        $targetId = $options['targetId'] ?? null;
        $targetName = $options['targetName'] ?? null;
        
        $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;

        // Insert log
        $sql = 'INSERT INTO activity_logs (
            portal_id, user_id, username, role,
            action_type, action_category,
            target_type, target_id, target_name,
            details, old_value, new_value,
            ip_address, user_agent, page_url,
            result, error_message, response_time_ms
        ) VALUES (
            :portal_id, :user_id, :username, :role,
            :action_type, :action_category,
            :target_type, :target_id, :target_name,
            :details, :old_value, :new_value,
            :ip_address, :user_agent, :page_url,
            :result, :error_message, :response_time_ms
        )';
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':portal_id' => $pid,
            ':user_id' => $userId,
            ':username' => $username,
            ':role' => $role,
            ':action_type' => $actionType,
            ':action_category' => $actionCategory,
            ':target_type' => $targetType,
            ':target_id' => $targetId ? (string)$targetId : null,
            ':target_name' => $targetName,
            ':details' => $details,
            ':old_value' => $oldValue,
            ':new_value' => $newValue,
            ':ip_address' => $ipAddress,
            ':user_agent' => $userAgent,
            ':page_url' => $pageUrl,
            ':result' => $result,
            ':error_message' => $errorMessage,
            ':response_time_ms' => $responseTimeMs,
        ]);
        
    } catch (Throwable $e) {
        // Don't let logging failures break the application
        error_log('Activity log error: ' . $e->getMessage());
    }
}

/**
 * Get activity logs with filters
 * 
 * @param PDO $pdo
 * @param array $filters:
 *   - dateFrom: Start date (Y-m-d)
 *   - dateTo: End date (Y-m-d)
 *   - userId: Filter by user ID
 *   - username: Filter by username (partial match)
 *   - role: Filter by role
 *   - actionType: Filter by action type
 *   - actionCategory: Filter by category
 *   - result: Filter by result
 *   - search: Free text search in details/target_name
 *   - limit: Limit results (default 1000)
 *   - offset: Offset for pagination
 * @return array
 */
function dmportal_extract_first_names(string $fullName, int $limit = 3): string
{
    $clean = trim($fullName);
    if ($clean === '') {
        return '';
    }
    $clean = (string)preg_replace('/^(?:dr|prof|mr|mrs|ms|eng)\.?\s+/iu', '', $clean);
    $clean = trim($clean);
    if ($clean === '') {
        return '';
    }
    $parts = preg_split('/\s+/u', $clean, -1, PREG_SPLIT_NO_EMPTY);
    if (!$parts) {
        return '';
    }
    return implode(' ', array_slice($parts, 0, max(1, $limit)));
}

function dmportal_is_code_username(string $username, string $studentCode = ''): bool
{
    $u = trim($username);
    if ($u === '') {
        return false;
    }
    if ($studentCode !== '' && strcasecmp($u, trim($studentCode)) === 0) {
        return true;
    }
    return (bool)preg_match('/^(?=.*\d)[A-Za-z0-9_.-]{2,}$/', $u);
}

/**
 * Shared portal-scoped FROM/JOIN/WHERE builder for activity_logs queries.
 *
 * @return array{from:string,whereSql:string,params:array<string,mixed>}
 */
function dmportal_build_activity_logs_query(array $filters = []): array
{
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;
    $from = 'FROM activity_logs al'
        . ' LEFT JOIN portal_users pu ON pu.user_id = al.user_id'
        . ' LEFT JOIN portal_user_access pua ON pua.user_id = al.user_id AND pua.portal_id = :pid_pua'
        . ' LEFT JOIN students s_id ON s_id.portal_id = :pid_sid AND s_id.student_id = COALESCE(pua.student_id, pu.student_id)'
        . ' LEFT JOIN students s_code ON s_code.portal_id = :pid_sc AND s_code.student_code = al.username'
        . ' LEFT JOIN doctors d_id ON d_id.portal_id = :pid_did AND d_id.doctor_id = COALESCE(pua.doctor_id, pu.doctor_id)';

    $where = ['al.portal_id = :portal_id', "(al.role != 'admin' OR al.role IS NULL)"];
    $params = [
        ':portal_id' => $pid,
        ':pid_pua' => $pid,
        ':pid_sid' => $pid,
        ':pid_sc' => $pid,
        ':pid_did' => $pid,
    ];

    if (!empty($filters['dateFrom'])) {
        $where[] = 'al.created_at >= :date_from';
        $params[':date_from'] = $filters['dateFrom'] . ' 00:00:00';
    }
    if (!empty($filters['dateTo'])) {
        $where[] = 'al.created_at <= :date_to';
        $params[':date_to'] = $filters['dateTo'] . ' 23:59:59';
    }
    if (!empty($filters['userId'])) {
        $where[] = 'al.user_id = :user_id';
        $params[':user_id'] = (int)$filters['userId'];
    }
    if (!empty($filters['username'])) {
        $like = '%' . $filters['username'] . '%';
        $where[] = '(al.username LIKE :username_a OR s_id.full_name LIKE :username_b OR s_code.full_name LIKE :username_c OR d_id.full_name LIKE :username_d)';
        $params[':username_a'] = $like;
        $params[':username_b'] = $like;
        $params[':username_c'] = $like;
        $params[':username_d'] = $like;
    }
    if (!empty($filters['role'])) {
        $where[] = 'al.role = :role';
        $params[':role'] = $filters['role'];
    }
    if (!empty($filters['actionType'])) {
        $where[] = 'al.action_type = :action_type';
        $params[':action_type'] = $filters['actionType'];
    }
    if (!empty($filters['actionCategory'])) {
        $where[] = 'al.action_category = :action_category';
        $params[':action_category'] = $filters['actionCategory'];
    }
    if (!empty($filters['result'])) {
        $where[] = 'al.result = :result';
        $params[':result'] = $filters['result'];
    }
    if (!empty($filters['search'])) {
        $sLike = '%' . $filters['search'] . '%';
        $where[] = '(al.target_name LIKE :search_a OR al.details LIKE :search_b OR al.action_type LIKE :search_c OR al.username LIKE :search_d OR s_id.full_name LIKE :search_e OR s_code.full_name LIKE :search_f OR d_id.full_name LIKE :search_g)';
        $params[':search_a'] = $sLike;
        $params[':search_b'] = $sLike;
        $params[':search_c'] = $sLike;
        $params[':search_d'] = $sLike;
        $params[':search_e'] = $sLike;
        $params[':search_f'] = $sLike;
        $params[':search_g'] = $sLike;
    }

    return [
        'from' => $from,
        'whereSql' => 'WHERE ' . implode(' AND ', $where),
        'params' => $params,
    ];
}

function dmportal_get_activity_logs(PDO $pdo, array $filters = []): array
{
    dmportal_ensure_activity_logs_table($pdo);

    $q = dmportal_build_activity_logs_query($filters);
    $limit = isset($filters['limit']) ? (int)$filters['limit'] : 1000;
    $offset = isset($filters['offset']) ? (int)$filters['offset'] : 0;

    $sql = "SELECT al.*, COALESCE(s_id.full_name, s_code.full_name, d_id.full_name) AS resolved_full_name, COALESCE(s_id.student_code, s_code.student_code) AS resolved_student_code {$q['from']} {$q['whereSql']} ORDER BY al.created_at DESC, al.log_id DESC LIMIT :limit OFFSET :offset";

    $stmt = $pdo->prepare($sql);
    foreach ($q['params'] as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    $rows = $stmt->fetchAll();
    foreach ($rows as &$row) {
        $rawUsername = (string)($row['username'] ?? '');
        $resolvedFull = trim((string)($row['resolved_full_name'] ?? ''));
        $resolvedCode = trim((string)($row['resolved_student_code'] ?? ''));
        unset($row['resolved_full_name'], $row['resolved_student_code']);

        if ($rawUsername !== '' && $resolvedFull !== '' && dmportal_is_code_username($rawUsername, $resolvedCode)) {
            $displayName = dmportal_extract_first_names($resolvedFull, 3);
            if ($displayName !== '') {
                $row['raw_username'] = $rawUsername;
                $row['username'] = $displayName;
                if (isset($row['target_name']) && (string)$row['target_name'] === $rawUsername && in_array((string)($row['target_type'] ?? ''), ['user', 'auth'], true)) {
                    $row['target_name'] = $displayName;
                }
            }
        }
    }
    unset($row);

    return $rows;
}

/**
 * Get count of activity logs with filters
 */
function dmportal_get_activity_logs_count(PDO $pdo, array $filters = []): int
{
    dmportal_ensure_activity_logs_table($pdo);

    $q = dmportal_build_activity_logs_query($filters);
    $sql = "SELECT COUNT(*) {$q['from']} {$q['whereSql']}";

    $stmt = $pdo->prepare($sql);
    foreach ($q['params'] as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();

    return (int)$stmt->fetchColumn();
}

/**
 * Delete activity logs older than N days
 * 
 * @param PDO $pdo
 * @param int $days Number of days to keep
 * @return int Number of deleted rows
 */
function dmportal_delete_old_activity_logs(PDO $pdo, int $days = 3): int
{
    dmportal_ensure_activity_logs_table($pdo);
    
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;
    $sql = 'DELETE FROM activity_logs WHERE portal_id = :portal_id AND created_at < DATE_SUB(NOW(), INTERVAL :days DAY)';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':portal_id' => $pid, ':days' => $days]);
    
    return $stmt->rowCount();
}

/**
 * Get unique action types from logs (for filter dropdown)
 */
function dmportal_get_activity_action_types(PDO $pdo): array
{
    dmportal_ensure_activity_logs_table($pdo);
    
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;
    $stmt = $pdo->prepare("SELECT DISTINCT action_type FROM activity_logs WHERE portal_id = :portal_id AND (role != 'admin' OR role IS NULL) ORDER BY action_type");
    $stmt->execute([':portal_id' => $pid]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Get unique action categories from logs (for filter dropdown)
 */
function dmportal_get_activity_action_categories(PDO $pdo): array
{
    dmportal_ensure_activity_logs_table($pdo);
    
    $pid = (function_exists('portal_id') && portal_id() > 0) ? portal_id() : 1;
    $stmt = $pdo->prepare("SELECT DISTINCT action_category FROM activity_logs WHERE portal_id = :portal_id AND (role != 'admin' OR role IS NULL) ORDER BY action_category");
    $stmt->execute([':portal_id' => $pid]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}


/**
 * Quick helper to log CRUD operations (create, update, delete)
 * Use this in API endpoints for easy one-line logging
 * 
 * @param PDO $pdo
 * @param string $operation 'create', 'update', or 'delete'
 * @param string $entityType 'student', 'course', 'assignment', etc.
 * @param mixed $entityId ID of the entity
 * @param string $entityName Display name
 * @param array $extraDetails Additional details to log
 */
function dmportal_log_crud(PDO $pdo, string $operation, string $entityType, $entityId, string $entityName, array $extraDetails = []): void
{
    $actionType = $operation . '_' . $entityType;
    
    dmportal_log_activity($pdo, $actionType, 'crud', [
        'targetType' => $entityType,
        'targetId' => (string)$entityId,
        'targetName' => $entityName,
        'details' => $extraDetails,
        'result' => 'success',
    ]);
}

/**
 * Quick helper to log file operations (upload, download, delete)
 * 
 * @param PDO $pdo
 * @param string $operation 'upload', 'download', or 'delete'
 * @param string $fileType 'lecture', 'assignment', etc.
 * @param string $filename Name of the file
 * @param array $extraDetails Additional details
 */
function dmportal_log_file(PDO $pdo, string $operation, string $fileType, string $filename, array $extraDetails = []): void
{
    $actionType = $operation . '_' . $fileType;
    
    dmportal_log_activity($pdo, $actionType, 'file', [
        'targetType' => $fileType,
        'targetName' => $filename,
        'details' => $extraDetails,
        'result' => 'success',
    ]);
}
