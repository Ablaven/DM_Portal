<?php

declare(strict_types=1);

require_once __DIR__ . '/_slot_time_helpers.php';

function dmportal_ensure_attendance_sessions_table(PDO $pdo): void
{
    // Schema is managed via database/schema.sql (no runtime DDL).
}

/**
 * Grandfather hours for schedules that already have attendance saved before the
 * lecture-window rule existed. New lectures still require a teacher session during
 * the Cairo window (admin-only saves do not create a session row).
 */
function dmportal_repair_attendance_session_hours_counted(PDO $pdo): void
{
    $pid = portal_id();
    $stmt = $pdo->prepare(
        'UPDATE attendance_sessions ash
         INNER JOIN (
           SELECT DISTINCT term_id, schedule_id, portal_id
           FROM attendance_records
           WHERE portal_id = :pid1
         ) ar ON ar.term_id = ash.term_id AND ar.schedule_id = ash.schedule_id AND ar.portal_id = ash.portal_id
         SET ash.hours_counted = 1
         WHERE ash.portal_id = :pid2 AND ash.hours_counted = 0'
    );
    $stmt->execute([':pid1' => $pid, ':pid2' => $pid]);
}

function dmportal_backfill_attendance_sessions(PDO $pdo): void
{
    $pid = portal_id();
    $marker = $pdo->prepare("SELECT 1 FROM attendance_sessions WHERE portal_id = :pid LIMIT 1");
    $marker->execute([':pid' => $pid]);
    if ($marker->fetchColumn()) {
        return;
    }

    $stmt = $pdo->prepare(
        'SELECT ar.term_id, ar.schedule_id, MIN(ar.created_at) AS first_saved
         FROM attendance_records ar
         WHERE ar.portal_id = :pid
         GROUP BY ar.term_id, ar.schedule_id'
    );
    $stmt->execute([':pid' => $pid]);

    $rows = $stmt->fetchAll();
    if (!$rows) {
        return;
    }

    $schedStmt = $pdo->prepare(
        'SELECT s.schedule_id, s.doctor_id
         FROM doctor_schedules s
         WHERE s.schedule_id = :sid AND s.portal_id = :pid
         LIMIT 1'
    );

    $insert = $pdo->prepare(
        'INSERT INTO attendance_sessions (portal_id, term_id, schedule_id, doctor_id, opened_at, opened_by_user_id, hours_counted)
         VALUES (:portal_id, :term_id, :schedule_id, :doctor_id, :opened_at, 0, :hours_counted)'
    );

    foreach ($rows as $row) {
        $scheduleId = (int)$row['schedule_id'];
        $termId = (int)$row['term_id'];
        $firstSaved = (string)$row['first_saved'];

        $schedStmt->execute([':sid' => $scheduleId, ':pid' => $pid]);
        $sched = $schedStmt->fetch();
        if (!$sched) {
            continue;
        }

        $insert->execute([
            ':portal_id' => $pid,
            ':term_id' => $termId,
            ':schedule_id' => $scheduleId,
            ':doctor_id' => (int)$sched['doctor_id'],
            ':opened_at' => $firstSaved !== '' ? $firstSaved : date('Y-m-d H:i:s'),
            ':hours_counted' => 1,
        ]);
    }
}

/**
 * @return array{term_id:int,schedule_id:int,doctor_id:int,opened_at:string,opened_by_user_id:int,hours_counted:int}|null
 */
function dmportal_get_attendance_session(PDO $pdo, int $termId, int $scheduleId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT term_id, schedule_id, doctor_id, opened_at, opened_by_user_id, hours_counted
         FROM attendance_sessions
         WHERE portal_id = :portal_id AND term_id = :term_id AND schedule_id = :schedule_id
         LIMIT 1'
    );
    $stmt->execute([':portal_id' => portal_id(), ':term_id' => $termId, ':schedule_id' => $scheduleId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    return [
        'term_id' => (int)$row['term_id'],
        'schedule_id' => (int)$row['schedule_id'],
        'doctor_id' => (int)$row['doctor_id'],
        'opened_at' => (string)$row['opened_at'],
        'opened_by_user_id' => (int)$row['opened_by_user_id'],
        'hours_counted' => (int)$row['hours_counted'],
    ];
}

function dmportal_record_teacher_attendance_session(
    PDO $pdo,
    int $termId,
    int $scheduleId,
    int $doctorId,
    int $userId
): void {
    $now = dmportal_cairo_now()->format('Y-m-d H:i:s');
    $sql = 'INSERT INTO attendance_sessions (portal_id, term_id, schedule_id, doctor_id, opened_at, opened_by_user_id, hours_counted)
            VALUES (:portal_id, :term_id, :schedule_id, :doctor_id, :opened_at, :user_id, 1)
            ON DUPLICATE KEY UPDATE
              opened_at = IF(hours_counted = 0, VALUES(opened_at), opened_at),
              opened_by_user_id = IF(hours_counted = 0, VALUES(opened_by_user_id), opened_by_user_id),
              hours_counted = 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':portal_id' => portal_id(),
        ':term_id' => $termId,
        ':schedule_id' => $scheduleId,
        ':doctor_id' => $doctorId,
        ':opened_at' => $now,
        ':user_id' => $userId,
    ]);
}

/**
 * @return array{
 *   lecture_window_state:string,
 *   attendance_locked:bool,
 *   can_take_attendance:bool,
 *   can_open_attendance:bool,
 *   hours_counted:bool,
 *   attendance_taken:bool
 * }
 */
function dmportal_attendance_access_flags(
    string $role,
    string $lectureWindowState,
    ?array $session
): array {
    $isTeacher = $role === 'teacher';
    $sessionExists = $session !== null;
    $hoursCounted = $sessionExists && (int)($session['hours_counted'] ?? 0) === 1;

    $attendanceLocked = false;
    $canTakeAttendance = false;
    $canOpenAttendance = true;

    if ($isTeacher) {
        $attendanceLocked = $lectureWindowState === 'ended';
        $canTakeAttendance = $lectureWindowState === 'active';
        $canOpenAttendance = $lectureWindowState === 'active';
    }

    return [
        'lecture_window_state' => $lectureWindowState,
        'attendance_locked' => $attendanceLocked,
        'can_take_attendance' => $canTakeAttendance,
        'can_open_attendance' => $canOpenAttendance,
        'hours_counted' => $hoursCounted,
        'attendance_taken' => $sessionExists,
    ];
}

/**
 * @return array<string,mixed>
 */
function dmportal_attendance_meta_for_schedule(PDO $pdo, int $scheduleId, string $role): array
{
    $range = dmportal_schedule_lecture_range($pdo, $scheduleId);
    $nowCairo = dmportal_cairo_now();
    $windowState = 'ended';
    if ($range) {
        $windowState = dmportal_lecture_window_state($nowCairo, $range['start'], $range['end'], $pdo);
    }

    $termId = 0;
    $termStmt = $pdo->prepare(
        'SELECT w.term_id
         FROM doctor_schedules s
         JOIN weeks w ON w.week_id = s.week_id AND w.portal_id = s.portal_id
         WHERE s.schedule_id = :sid AND s.portal_id = :pid
         LIMIT 1'
    );
    $termStmt->execute([':sid' => $scheduleId, ':pid' => portal_id()]);
    $termRow = $termStmt->fetch();
    if ($termRow) {
        $termId = (int)$termRow['term_id'];
    }

    $session = $termId > 0 ? dmportal_get_attendance_session($pdo, $termId, $scheduleId) : null;

    return dmportal_attendance_access_flags($role, $windowState, $session);
}
