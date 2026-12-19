<?php

declare(strict_types=1);

header('Content-Type: application/json');

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_course_hours_helpers.php';
require_once __DIR__ . '/_attendance_session_helpers.php';

auth_require_roles(['admin', 'management'], true);

try {
    $pdo = get_pdo();
    dmportal_ensure_attendance_sessions_table($pdo);

    // Scope done hours to the active term so a new academic year starts at 0.
    require_once __DIR__ . '/_term_helpers.php';
    $activeTermId = dmportal_get_active_term_id($pdo);

    $doctorId = isset($_GET['doctor_id']) ? (int)$_GET['doctor_id'] : 0;
    $yearLevel = isset($_GET['year_level']) && $_GET['year_level'] !== '' ? (int)$_GET['year_level'] : null;

    $chkCdh = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'course_doctor_hours'");
    $hasCdh = ((int)$chkCdh->fetchColumn()) > 0;

    $pid = portal_id();
    // Joins for per-course remaining subquery (alias c0) - avoids row multiplication from course_doctors before GROUP BY.
    $hJoinC0 = $hasCdh
        ? 'LEFT JOIN course_doctor_hours h ON h.course_id = c0.course_id AND h.doctor_id = :doctor_id_h AND h.portal_id = c0.portal_id'
        : 'LEFT JOIN (SELECT NULL AS course_id, NULL AS doctor_id, NULL AS allocated_hours) h ON 1=0';

    $allocJoinC0 = $hasCdh
        ? 'LEFT JOIN (SELECT course_id, COUNT(*) AS alloc_cnt FROM course_doctor_hours WHERE portal_id = :pid_ha GROUP BY course_id) ha ON ha.course_id = c0.course_id'
        : 'LEFT JOIN (SELECT NULL AS course_id, 0 AS alloc_cnt) ha ON 1=0';

    if ($doctorId <= 0) {
        $yearFilter = 'WHERE c.portal_id = :portal_id';
        $params = [':portal_id' => $pid, ':pid_agg' => $pid];
        if ($yearLevel !== null) {
            $yearFilter .= ' AND c.year_level = :year_level';
            $params[':year_level'] = $yearLevel;
        }
        
        $allSql = 'SELECT c.course_id, c.course_name, c.program, c.year_level, c.semester,
                    c.course_type, c.subject_code, c.total_hours,
                    c.coefficient,
                    c.default_room_code,
                    c.doctor_id,
                    d.full_name AS doctor_name,
                    agg.doctor_ids,
                    agg.doctor_names,
                    ROUND(COALESCE(xall_assigned.scheduled_base_hours,0) + COALESCE(xall_assigned.scheduled_extra_hours,0), 2) AS assigned_hours,
                    GREATEST(0, ROUND(c.total_hours - (COALESCE(xall.scheduled_base_hours,0) + COALESCE(xall.scheduled_extra_hours,0)), 2)) AS remaining_hours
             FROM courses c
             LEFT JOIN doctors d ON d.doctor_id = c.doctor_id AND d.portal_id = c.portal_id
             LEFT JOIN (
               SELECT cd.course_id,
                      GROUP_CONCAT(DISTINCT cd.doctor_id ORDER BY cd.doctor_id SEPARATOR \',\') AS doctor_ids,
                      GROUP_CONCAT(DISTINCT d2.full_name ORDER BY d2.full_name SEPARATOR \', \') AS doctor_names
               FROM course_doctors cd
               LEFT JOIN doctors d2 ON d2.doctor_id = cd.doctor_id AND d2.portal_id = cd.portal_id
               WHERE cd.portal_id = :pid_agg
               GROUP BY cd.course_id
             ) agg ON agg.course_id = c.course_id
             ' . dmportal_schedule_hours_join_xall_assigned('c', 'xall_assigned', $activeTermId) . '
             ' . dmportal_schedule_hours_join_xall('c', 'xall', $activeTermId) . '
             ' . $yearFilter . '
             ORDER BY c.program ASC, c.year_level ASC, c.course_name ASC';
        $stmt = $pdo->prepare($allSql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
    } else {
        $yearFilter = 'AND c.portal_id = :portal_id';
        if ($yearLevel !== null) {
            $yearFilter .= ' AND c.year_level = :year_level';
        }
        
        $remSub = '
            SELECT c0.course_id,
                   CASE
                     WHEN asg.doctor_id IS NOT NULL THEN
                       ROUND(COALESCE(xdoc_assigned.scheduled_base_hours, 0) + COALESCE(xdoc_assigned.scheduled_extra_hours, 0), 2)
                     ELSE
                       ROUND(COALESCE(xall_r_assigned.scheduled_base_hours,0) + COALESCE(xall_r_assigned.scheduled_extra_hours,0), 2)
                   END AS assigned_hours,
                   CASE
                     WHEN asg.doctor_id IS NOT NULL THEN
                       GREATEST(0, ROUND(
                         (
                           CASE
                             WHEN COALESCE(ha.alloc_cnt, 0) > 0 THEN COALESCE(h.allocated_hours, 0)
                             ELSE (COALESCE(c0.total_hours, 0) / GREATEST(cd_cnt.cnt, 1))
                           END
                         ) - (
                           COALESCE(xdoc_assigned.scheduled_base_hours, 0) + COALESCE(xdoc_assigned.scheduled_extra_hours, 0)
                         ),
                       2))
                     ELSE
                       GREATEST(0, ROUND(c0.total_hours - (COALESCE(xall_r_assigned.scheduled_base_hours,0) + COALESCE(xall_r_assigned.scheduled_extra_hours,0)), 2))
                   END AS remaining_hours
            FROM courses c0
            LEFT JOIN course_doctors asg ON asg.course_id = c0.course_id AND asg.doctor_id = :doctor_id_asg AND asg.portal_id = c0.portal_id
            LEFT JOIN (
              SELECT course_id, COUNT(*) AS cnt FROM course_doctors WHERE portal_id = :pid_cdcnt GROUP BY course_id
            ) cd_cnt ON cd_cnt.course_id = c0.course_id
            ' . $hJoinC0 . '
            ' . $allocJoinC0 . '
            ' . dmportal_schedule_hours_join_xall_assigned('c0', 'xall_r_assigned', $activeTermId) . '
            ' . dmportal_schedule_hours_join_xdoc_assigned('c0', ':doctor_id_xdoc_assigned', 'xdoc_assigned', $activeTermId) . '
            WHERE c0.portal_id = :pid_c0
        ';

        $stmt = $pdo->prepare(
            'SELECT c.course_id, c.course_name, c.program, c.year_level, c.semester,
                    c.course_type, c.subject_code, c.total_hours,
                    c.coefficient,
                    c.default_room_code,
                    c.doctor_id,
                    d.full_name AS doctor_name,
                    agg.doctor_ids,
                    agg.doctor_names,
                    rem.assigned_hours,
                    rem.remaining_hours
             FROM courses c
             LEFT JOIN doctors d ON d.doctor_id = c.doctor_id AND d.portal_id = c.portal_id
             LEFT JOIN (
               SELECT cd.course_id,
                      GROUP_CONCAT(DISTINCT cd.doctor_id ORDER BY cd.doctor_id SEPARATOR \',\') AS doctor_ids,
                      GROUP_CONCAT(DISTINCT d2.full_name ORDER BY d2.full_name SEPARATOR \', \') AS doctor_names
               FROM course_doctors cd
               LEFT JOIN doctors d2 ON d2.doctor_id = cd.doctor_id AND d2.portal_id = cd.portal_id
               WHERE cd.portal_id = :pid_agg
               GROUP BY cd.course_id
             ) agg ON agg.course_id = c.course_id
             LEFT JOIN (
               ' . $remSub . '
             ) rem ON rem.course_id = c.course_id
             WHERE 1=1 ' . $yearFilter . '
             ORDER BY c.program ASC, c.year_level ASC, c.course_name ASC'
        );
        $bind = [
            ':portal_id' => $pid,
            ':pid_agg' => $pid,
            ':pid_c0' => $pid,
            ':pid_cdcnt' => $pid,
            ':doctor_id_asg' => $doctorId,
            ':doctor_id_xdoc_assigned' => $doctorId,
        ];
        if ($hasCdh) {
            $bind[':doctor_id_h'] = $doctorId;
            $bind[':pid_ha'] = $pid;
        }
        if ($yearLevel !== null) {
            $bind[':year_level'] = $yearLevel;
        }
        $stmt->execute($bind);
        $rows = $stmt->fetchAll();
    }

    // Enrich courses with per-doctor hours breakdown if course_doctor_hours table exists
    if ($hasCdh) {
        $courseIds = array_column($rows, 'course_id');
        if (!empty($courseIds)) {
            $placeholders = implode(',', array_fill(0, count($courseIds), '?'));
            $allocStmt = $pdo->prepare(
                "SELECT cdh.course_id, cdh.doctor_id, cdh.allocated_hours, d.full_name
                 FROM course_doctor_hours cdh
                 LEFT JOIN doctors d ON d.doctor_id = cdh.doctor_id AND d.portal_id = cdh.portal_id
                 WHERE cdh.portal_id = ? AND cdh.course_id IN ($placeholders)
                 ORDER BY cdh.course_id, d.full_name"
            );
            $allocStmt->execute(array_merge([$pid], $courseIds));
            $allocations = $allocStmt->fetchAll();
            
            // Group by course_id
            $allocationsByCourse = [];
            foreach ($allocations as $alloc) {
                $cid = $alloc['course_id'];
                if (!isset($allocationsByCourse[$cid])) {
                    $allocationsByCourse[$cid] = [];
                }
                $allocationsByCourse[$cid][] = [
                    'doctor_id' => $alloc['doctor_id'],
                    'doctor_name' => $alloc['full_name'],
                    'allocated_hours' => $alloc['allocated_hours']
                ];
            }
            
            // Add to rows
            foreach ($rows as &$row) {
                $row['doctor_hours_split'] = $allocationsByCourse[$row['course_id']] ?? [];
            }
            unset($row);
        }
    }

    echo json_encode([
        'success' => true,
        'data' => $rows,
    ]);
} catch (Throwable $e) {
    $msg = 'Failed to fetch courses.';
    if ($e instanceof PDOException && (int)($e->errorInfo[1] ?? 0) === 1054) {
        $msg = 'DB schema is missing default_room_code on courses. Please import the updated Digital_Marketing_Portal.sql.';
    }
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $msg,
    ]);
}
