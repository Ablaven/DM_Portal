<?php

declare(strict_types=1);

/**
 * Helpers for cancellation that removes schedule entries but supports undo.
 */

function dmportal_ensure_slot_cancellations_table(PDO $pdo): void {
    // Schema is managed via database/schema.sql (no runtime DDL).
}

function dmportal_ensure_cancel_restore_table(PDO $pdo): void {
    // Schema is managed via database/schema.sql (no runtime DDL).
}

/**
 * Move scheduled entries from doctor_schedules into cancelled_doctor_schedules, then delete them.
 *
 * @param array{week_id:int, doctor_id:int, day:string, slot?:int, scope:'day'|'slot'} $p
 */
function dmportal_cancel_and_remove_slots(PDO $pdo, array $p): int {
    // IMPORTANT: caller must ensure table exists BEFORE starting a transaction.

    $weekId = (int)$p['week_id'];
    $doctorId = (int)$p['doctor_id'];
    $day = (string)$p['day'];
    $scope = (string)$p['scope'];
    $slot = isset($p['slot']) ? (int)$p['slot'] : null;

    if ($scope === 'slot' && ($slot === null || $slot < 1 || $slot > 5)) {
        throw new InvalidArgumentException('slot is required for slot-scope cancellation');
    }

    $pid = portal_id();
    // Fetch affected schedules
    if ($scope === 'day') {
        $sel = $pdo->prepare(
            'SELECT schedule_id, week_id, doctor_id, day_of_week, slot_number, course_id, room_code, counts_towards_hours '
            .'FROM doctor_schedules '
            .'WHERE portal_id = :portal_id AND week_id = :week_id AND doctor_id = :doctor_id AND day_of_week = :day'
        );
        $sel->execute([':portal_id' => $pid, ':week_id' => $weekId, ':doctor_id' => $doctorId, ':day' => $day]);
    } else {
        $sel = $pdo->prepare(
            'SELECT schedule_id, week_id, doctor_id, day_of_week, slot_number, course_id, room_code, counts_towards_hours '
            .'FROM doctor_schedules '
            .'WHERE portal_id = :portal_id AND week_id = :week_id AND doctor_id = :doctor_id AND day_of_week = :day AND slot_number = :slot'
        );
        $sel->execute([':portal_id' => $pid, ':week_id' => $weekId, ':doctor_id' => $doctorId, ':day' => $day, ':slot' => $slot]);
    }

    $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return 0;

    // Insert into backup (upsert)
    $ins = $pdo->prepare(
        'INSERT INTO cancelled_doctor_schedules '
        .'(portal_id, week_id, doctor_id, day_of_week, slot_number, course_id, room_code, counts_towards_hours, cancelled_scope) '
        .'VALUES (:portal_id, :week_id, :doctor_id, :day, :slot, :course_id, :room_code, :cth, :scope) '
        .'ON DUPLICATE KEY UPDATE '
        .'course_id = VALUES(course_id), room_code = VALUES(room_code), counts_towards_hours = VALUES(counts_towards_hours), cancelled_scope = VALUES(cancelled_scope)'
    );

    foreach ($rows as $r) {
        $ins->execute([
            ':portal_id' => $pid,
            ':week_id' => (int)$r['week_id'],
            ':doctor_id' => (int)$r['doctor_id'],
            ':day' => (string)$r['day_of_week'],
            ':slot' => (int)$r['slot_number'],
            ':course_id' => (int)$r['course_id'],
            ':room_code' => (string)($r['room_code'] ?? ''),
            ':cth' => (int)($r['counts_towards_hours'] ?? 1),
            ':scope' => $scope,
        ]);
    }

    // Delete from live schedules
    if ($scope === 'day') {
        $del = $pdo->prepare('DELETE FROM doctor_schedules WHERE portal_id = :portal_id AND week_id = :week_id AND doctor_id = :doctor_id AND day_of_week = :day');
        $del->execute([':portal_id' => $pid, ':week_id' => $weekId, ':doctor_id' => $doctorId, ':day' => $day]);
        return $del->rowCount();
    }

    $del = $pdo->prepare('DELETE FROM doctor_schedules WHERE portal_id = :portal_id AND week_id = :week_id AND doctor_id = :doctor_id AND day_of_week = :day AND slot_number = :slot');
    $del->execute([':portal_id' => $pid, ':week_id' => $weekId, ':doctor_id' => $doctorId, ':day' => $day, ':slot' => $slot]);
    return $del->rowCount();
}

/**
 * Restore schedule entries from cancelled_doctor_schedules back into doctor_schedules.
 *
 * @param array{week_id:int, doctor_id:int, day:string, slot?:int, scope:'day'|'slot'} $p
 */
function dmportal_restore_cancelled_slots(PDO $pdo, array $p): int {
    // IMPORTANT: caller must ensure table exists BEFORE starting a transaction.

    $pid = portal_id();
    $weekId = (int)$p['week_id'];
    $doctorId = (int)$p['doctor_id'];
    $day = (string)$p['day'];
    $scope = (string)$p['scope'];
    $slot = isset($p['slot']) ? (int)$p['slot'] : null;

    if ($scope === 'slot' && ($slot === null || $slot < 1 || $slot > 5)) {
        throw new InvalidArgumentException('slot is required for slot-scope restore');
    }

    // Get rows to restore
    if ($scope === 'day') {
        $sel = $pdo->prepare(
            'SELECT week_id, doctor_id, day_of_week, slot_number, course_id, room_code, counts_towards_hours '
            .'FROM cancelled_doctor_schedules '
            .'WHERE portal_id = :portal_id AND week_id = :week_id AND doctor_id = :doctor_id AND day_of_week = :day'
        );
        $sel->execute([':portal_id' => $pid, ':week_id' => $weekId, ':doctor_id' => $doctorId, ':day' => $day]);
    } else {
        $sel = $pdo->prepare(
            'SELECT week_id, doctor_id, day_of_week, slot_number, course_id, room_code, counts_towards_hours '
            .'FROM cancelled_doctor_schedules '
            .'WHERE portal_id = :portal_id AND week_id = :week_id AND doctor_id = :doctor_id AND day_of_week = :day AND slot_number = :slot'
        );
        $sel->execute([':portal_id' => $pid, ':week_id' => $weekId, ':doctor_id' => $doctorId, ':day' => $day, ':slot' => $slot]);
    }

    $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return 0;

    // Restore only into empty slots; if slot already exists, keep it (shouldn't happen due to cancellation blocking).
    $ins = $pdo->prepare(
        'INSERT IGNORE INTO doctor_schedules (portal_id, week_id, doctor_id, course_id, day_of_week, slot_number, room_code, counts_towards_hours) '
        .'VALUES (:portal_id, :week_id, :doctor_id, :course_id, :day, :slot, :room_code, :cth)'
    );

    $restored = 0;
    foreach ($rows as $r) {
        $ins->execute([
            ':portal_id' => $pid,
            ':week_id' => (int)$r['week_id'],
            ':doctor_id' => (int)$r['doctor_id'],
            ':course_id' => (int)$r['course_id'],
            ':day' => (string)$r['day_of_week'],
            ':slot' => (int)$r['slot_number'],
            ':room_code' => (string)$r['room_code'],
            ':cth' => (int)($r['counts_towards_hours'] ?? 1),
        ]);
        $restored += $ins->rowCount();
    }

    // Remove from backup
    if ($scope === 'day') {
        $del = $pdo->prepare('DELETE FROM cancelled_doctor_schedules WHERE portal_id = :portal_id AND week_id = :week_id AND doctor_id = :doctor_id AND day_of_week = :day');
        $del->execute([':portal_id' => $pid, ':week_id' => $weekId, ':doctor_id' => $doctorId, ':day' => $day]);
    } else {
        $del = $pdo->prepare('DELETE FROM cancelled_doctor_schedules WHERE portal_id = :portal_id AND week_id = :week_id AND doctor_id = :doctor_id AND day_of_week = :day AND slot_number = :slot');
        $del->execute([':portal_id' => $pid, ':week_id' => $weekId, ':doctor_id' => $doctorId, ':day' => $day, ':slot' => $slot]);
    }

    return $restored;
}
