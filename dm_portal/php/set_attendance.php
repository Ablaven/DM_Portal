<?php

declare(strict_types=1);

header('Content-Type: application/json');

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_attendance_schema_helpers.php';
require_once __DIR__ . '/_attendance_session_helpers.php';
require_once __DIR__ . '/_term_helpers.php';
require_once __DIR__ . '/_activity_log_helpers.php';

auth_require_login(true);

// Save attendance for (schedule_id, student_id).
// - Admin/Management: can save for any schedule.
// - Teacher: can only save for schedules belonging to their doctor_id during the Cairo lecture window.

function bad_request(string $m): void {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $m]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed. Use POST.']);
    exit;
}

try {
    $scheduleId = (int)($_POST['schedule_id'] ?? 0);
    $studentId = (int)($_POST['student_id'] ?? 0);
    $status = strtoupper(trim((string)($_POST['status'] ?? '')));

    if ($scheduleId <= 0) bad_request('schedule_id is required.');
    if ($studentId <= 0) bad_request('student_id is required.');
    if (!in_array($status, ['PRESENT', 'ABSENT'], true)) bad_request('status must be PRESENT or ABSENT.');

    $pdo = get_pdo();
    $portalId = portal_id();

    dmportal_ensure_attendance_records_table($pdo);
    dmportal_ensure_attendance_sessions_table($pdo);

    $stmt = $pdo->prepare('SELECT schedule_id, doctor_id, week_id FROM doctor_schedules WHERE portal_id = :pid AND schedule_id = :sid LIMIT 1');
    $stmt->execute([':pid' => $portalId, ':sid' => $scheduleId]);
    $sched = $stmt->fetch();
    if (!$sched) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Schedule slot not found.']);
        exit;
    }

    $u = auth_current_user();
    $role = (string)($u['role'] ?? '');

    if ($role === 'teacher') {
        $ownId = (int)($u['doctor_id'] ?? 0);
        if ($ownId <= 0 || (int)$sched['doctor_id'] !== $ownId) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Forbidden.']);
            exit;
        }
    }

    $termId = dmportal_get_term_id_for_week($pdo, (int)$sched['week_id']);
    $lectureRange = dmportal_schedule_lecture_range($pdo, $scheduleId);
    $windowState = 'ended';
    if ($lectureRange) {
        $windowState = dmportal_lecture_window_state(
            dmportal_cairo_now(),
            $lectureRange['start'],
            $lectureRange['end'],
            $pdo  // Pass PDO so it can check if timeout is disabled
        );
    }

    if ($role === 'teacher') {
        if ($windowState === 'upcoming') {
            bad_request('This lecture has not started yet. Attendance opens at the scheduled Cairo time.');
        }
        if ($windowState === 'ended') {
            bad_request('The lecture window has ended. Attendance is locked.');
        }
    }

    $chk = $pdo->prepare('SELECT student_id FROM students WHERE portal_id = :pid AND student_id = :id');
    $chk->execute([':pid' => $portalId, ':id' => $studentId]);
    if (!$chk->fetchColumn()) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'student_id not found.']);
        exit;
    }

    $sql = "INSERT INTO attendance_records (portal_id, term_id, schedule_id, student_id, status)
            VALUES (:pid, :term_id, :schedule_id, :student_id, :status)
            ON DUPLICATE KEY UPDATE status = VALUES(status), updated_at = CURRENT_TIMESTAMP";
    $ins = $pdo->prepare($sql);
    $ins->execute([
        ':pid' => $portalId,
        ':term_id' => $termId,
        ':schedule_id' => $scheduleId,
        ':student_id' => $studentId,
        ':status' => $status,
    ]);

    if ($role === 'teacher' && $windowState === 'active') {
        dmportal_record_teacher_attendance_session(
            $pdo,
            $termId,
            $scheduleId,
            (int)$sched['doctor_id'],
            (int)($u['user_id'] ?? 0)
        );
    }
    
    // Log attendance action - BUT ONLY ONCE per session (check if this is the first student being marked)
    // This prevents 20+ logs for the same attendance session
    $logCheck = $pdo->prepare('SELECT COUNT(*) FROM activity_logs WHERE portal_id = :pid AND action_type = :action AND details LIKE :schedule_search AND created_at > DATE_SUB(NOW(), INTERVAL 5 MINUTE)');
    $logCheck->execute([
        ':pid' => $portalId,
        ':action' => 'mark_attendance_session',
        ':schedule_search' => '%"schedule_id":' . $scheduleId . '%',
    ]);
    $alreadyLogged = (int)$logCheck->fetchColumn() > 0;
    
    if (!$alreadyLogged) {
        // Get course and week info for better logging
        $info = $pdo->prepare('
            SELECT c.course_name, c.subject_code, c.year_level, c.semester, c.program,
                   w.label as week_label, s.day_of_week, s.slot_number
            FROM doctor_schedules s
            JOIN courses c ON c.portal_id = :pid_c AND c.course_id = s.course_id
            JOIN weeks w ON w.portal_id = :pid_w AND w.week_id = s.week_id
            WHERE s.portal_id = :pid_s AND s.schedule_id = :sid
        ');
        $info->execute([':pid_c' => $portalId, ':pid_w' => $portalId, ':pid_s' => $portalId, ':sid' => $scheduleId]);
        $courseInfo = $info->fetch();
        
        if ($courseInfo) {
            $dayName = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu'][(int)$courseInfo['day_of_week']] ?? 'Day ' . $courseInfo['day_of_week'];
            $slotLabel = 'Lecture ' . $courseInfo['slot_number'];
            
            dmportal_log_activity($pdo, 'mark_attendance_session', 'crud', [
                'targetType' => 'attendance_session',
                'targetId' => (string)$scheduleId,
                'targetName' => $courseInfo['course_name'] . ' - ' . $dayName . ' ' . $slotLabel,
                'details' => [
                    'schedule_id' => $scheduleId,
                    'course_name' => $courseInfo['course_name'],
                    'subject_code' => $courseInfo['subject_code'],
                    'year_level' => (int)$courseInfo['year_level'],
                    'semester' => (int)$courseInfo['semester'],
                    'program' => $courseInfo['program'],
                    'week' => $courseInfo['week_label'],
                    'day' => $dayName,
                    'slot' => (int)$courseInfo['slot_number'],
                    'term_id' => $termId,
                    'marked_by_role' => $role,
                ],
                'result' => 'success',
            ]);
        }
    }

    echo json_encode(['success' => true, 'data' => ['saved' => true, 'term_id' => $termId]]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to set attendance.']);
}
