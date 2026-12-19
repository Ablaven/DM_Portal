<?php

declare(strict_types=1);

header('Content-Type: application/json');

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_course_hours_helpers.php';
require_once __DIR__ . '/_attendance_session_helpers.php';
require_once __DIR__ . '/_term_helpers.php';

auth_require_roles(['admin', 'teacher'], true);

$user = auth_current_user();
$role = (string)($user['role'] ?? '');
$doctorScopeId = 0;
if ($role === 'teacher') {
    $doctorScopeId = (int)($user['doctor_id'] ?? 0);
    if ($doctorScopeId <= 0) {
        echo json_encode(['success' => true, 'data' => []]);
        exit;
    }
}

try {
    $pdo = get_pdo();
    $portalId = portal_id();
    $activeTermId = dmportal_get_active_term_id($pdo);

    $touchTable = function (string $table) use ($pdo): bool {
        $allowed = [
            'course_doctors', 'course_doctor_hours', 'doctor_week_cancellations',
            'doctor_slot_cancellations', 'doctor_schedules', 'attendance_sessions',
        ];
        if (!in_array($table, $allowed, true)) {
            throw new InvalidArgumentException('Invalid table name.');
        }
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t');
        $stmt->execute([':t' => $table]);
        return (int)$stmt->fetchColumn() > 0;
    };

    if (!$touchTable('course_doctors')) {
        echo json_encode(['success' => true, 'data' => []]);
        exit;
    }

    $hasCourseDoctorHours = $touchTable('course_doctor_hours');
    $hasWeekCancellations = $touchTable('doctor_week_cancellations');
    $hasSlotCancellations = $touchTable('doctor_slot_cancellations');
    $hasSchedules = $touchTable('doctor_schedules');
    $hasAttendanceSessions = $touchTable('attendance_sessions');

    if ($hasSchedules && !$hasAttendanceSessions) {
        dmportal_ensure_attendance_sessions_table($pdo);
        $hasAttendanceSessions = $touchTable('attendance_sessions');
    }

    $hJoin = $hasCourseDoctorHours ? 'LEFT JOIN course_doctor_hours h ON h.portal_id = :pid_h AND h.course_id = c.course_id AND h.doctor_id = d.doctor_id' : 'LEFT JOIN (SELECT NULL AS course_id, NULL AS doctor_id, NULL AS allocated_hours) h ON 1=0';

    $weekCancelJoin = $hasWeekCancellations
        ? "LEFT JOIN doctor_week_cancellations cw\n            ON cw.portal_id = :pid_cw AND cw.week_id = s.week_id\n           AND cw.doctor_id = s.doctor_id\n           AND cw.day_of_week = s.day_of_week"
        : "LEFT JOIN (SELECT NULL AS cancellation_id, NULL AS week_id, NULL AS doctor_id, NULL AS day_of_week) cw ON 1=0";

    $slotCancelJoin = $hasSlotCancellations
        ? "LEFT JOIN doctor_slot_cancellations cs\n            ON cs.portal_id = :pid_cs AND cs.week_id = s.week_id\n           AND cs.doctor_id = s.doctor_id\n           AND cs.day_of_week = s.day_of_week\n           AND cs.slot_number = s.slot_number"
        : "LEFT JOIN (SELECT NULL AS slot_cancellation_id, NULL AS week_id, NULL AS doctor_id, NULL AS day_of_week, NULL AS slot_number) cs ON 1=0";

    $doneSubquery = ($hasSchedules && $hasAttendanceSessions) ? dmportal_done_hours_subquery_sql($weekCancelJoin, $slotCancelJoin, $activeTermId) : "
          SELECT NULL AS doctor_id, NULL AS course_id, 0 AS done_slots, 0 AS done_extra_minutes
        ";

    $allocJoin = $hasCourseDoctorHours
        ? 'LEFT JOIN (SELECT course_id, COUNT(*) AS alloc_cnt FROM course_doctor_hours WHERE portal_id = :pid_ha GROUP BY course_id) ha ON ha.course_id = c.course_id'
        : 'LEFT JOIN (SELECT NULL AS course_id, 0 AS alloc_cnt) ha ON 1=0';

    $where = ['d.portal_id = :pid_d'];
    if ($doctorScopeId > 0) { $where[] = 'd.doctor_id = :doctor_id'; }
    $courseFilterSql = ' WHERE ' . implode(' AND ', $where);

    $sql = "
        SELECT
          c.year_level,
          c.semester,
          CASE
            WHEN COALESCE(ha.alloc_cnt, 0) > 0 THEN COALESCE(h.allocated_hours, 0)
            ELSE (COALESCE(c.total_hours, 0) / GREATEST(cd.cnt, 1))
          END AS allocated_hours,
          ROUND(COALESCE(s.done_slots, 0) * 1.5 + (COALESCE(s.done_extra_minutes,0) / 60), 2) AS done_hours
        FROM doctors d
        JOIN (
          SELECT doctor_id, COUNT(*) AS cnt
          FROM course_doctors
          WHERE portal_id = :pid_dc
          GROUP BY doctor_id
        ) dc ON dc.doctor_id = d.doctor_id
        JOIN course_doctors x ON x.portal_id = :pid_x AND x.doctor_id = d.doctor_id
        JOIN courses c ON c.portal_id = :pid_c AND c.course_id = x.course_id
        LEFT JOIN (
          SELECT course_id, COUNT(*) AS cnt
          FROM course_doctors
          WHERE portal_id = :pid_cd
          GROUP BY course_id
        ) cd ON cd.course_id = c.course_id
        $hJoin
        $allocJoin
        LEFT JOIN (
          $doneSubquery
        ) s ON s.doctor_id = d.doctor_id AND s.course_id = c.course_id
        $courseFilterSql
        ORDER BY c.year_level ASC, c.semester ASC
    ";

    $stmt = $pdo->prepare($sql);
    $params = [
        ':pid_d'  => $portalId,
        ':pid_dc' => $portalId,
        ':pid_x'  => $portalId,
        ':pid_c'  => $portalId,
        ':pid_cd' => $portalId,
    ];
    if ($hasCourseDoctorHours) {
        $params[':pid_h'] = $portalId;
        $params[':pid_ha'] = $portalId;
    }
    if ($hasSchedules && $hasAttendanceSessions) {
        if ($hasWeekCancellations) {
            $params[':pid_cw'] = $portalId;
        }
        if ($hasSlotCancellations) {
            $params[':pid_cs'] = $portalId;
        }
    }
    if ($doctorScopeId > 0) $params[':doctor_id'] = $doctorScopeId;
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $summary = [];
    foreach ($rows as $row) {
        $year = (int)$row['year_level'];
        $sem = (int)$row['semester'];
        if ($year < 1 || $year > 3 || $sem < 1 || $sem > 2) {
            continue;
        }
        if (!isset($summary[$year])) {
            $summary[$year] = [
                1 => ['allocated' => 0.0, 'done' => 0.0, 'remaining' => 0.0],
                2 => ['allocated' => 0.0, 'done' => 0.0, 'remaining' => 0.0],
            ];
        }

        $allocated = (float)$row['allocated_hours'];
        $done = (float)$row['done_hours'];
        $remaining = max(0.0, round($allocated - $done, 2));

        $summary[$year][$sem]['allocated'] += $allocated;
        $summary[$year][$sem]['done'] += $done;
        $summary[$year][$sem]['remaining'] += $remaining;
    }

    $payload = [];
    for ($year = 1; $year <= 3; $year++) {
        $yearData = $summary[$year] ?? [
            1 => ['allocated' => 0.0, 'done' => 0.0, 'remaining' => 0.0],
            2 => ['allocated' => 0.0, 'done' => 0.0, 'remaining' => 0.0],
        ];
        foreach ([1, 2] as $sem) {
            $yearData[$sem]['allocated'] = round($yearData[$sem]['allocated'], 2);
            $yearData[$sem]['done'] = round($yearData[$sem]['done'], 2);
            $yearData[$sem]['remaining'] = round($yearData[$sem]['remaining'], 2);
        }
        $payload[] = [
            'year_level' => $year,
            'semesters' => [
                1 => $yearData[1],
                2 => $yearData[2],
            ],
        ];
    }

    echo json_encode(['success' => true, 'data' => $payload]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to fetch hours summary.']);
}
