<?php

declare(strict_types=1);

header('Content-Type: application/json');

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_availability_schema_helpers.php';

auth_require_roles(['admin', 'management'], true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed. Use POST.']);
    exit;
}

$sourceWeekIdRaw = $_POST['source_week_id'] ?? '';
$sourceWeekId = is_numeric($sourceWeekIdRaw) ? (int)$sourceWeekIdRaw : 0;

$targetWeekIdRaw = $_POST['target_week_id'] ?? '';
$targetWeekId = is_numeric($targetWeekIdRaw) ? (int)$targetWeekIdRaw : 0;

if ($sourceWeekId <= 0 || $targetWeekId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'source_week_id and target_week_id are required.']);
    exit;
}

try {
    $pdo = get_pdo();
    $portalId = portal_id();
    dmportal_ensure_doctor_availability_table($pdo);

    // Verify both weeks exist in this portal
    $checkStmt = $pdo->prepare('SELECT week_id, term_id, start_date FROM weeks WHERE portal_id = :pid AND week_id IN (:source, :target)');
    $checkStmt->execute([':pid' => $portalId, ':source' => $sourceWeekId, ':target' => $targetWeekId]);
    $weeks = $checkStmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (count($weeks) !== 2) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'One or both weeks not found.']);
        exit;
    }

    $sourceWeek = null;
    $targetWeek = null;
    foreach ($weeks as $w) {
        if ((int)$w['week_id'] === $sourceWeekId) $sourceWeek = $w;
        if ((int)$w['week_id'] === $targetWeekId) $targetWeek = $w;
    }

    // Copy doctor availability
    $availStmt = $pdo->prepare('SELECT doctor_id, day_of_week, slot_number FROM doctor_availability WHERE portal_id = :pid AND week_id = :source_id');
    $availStmt->execute([':pid' => $portalId, ':source_id' => $sourceWeekId]);
    $availabilities = $availStmt->fetchAll(PDO::FETCH_ASSOC);

    // If no availability found in source week, try to find previous week with availability
    if (empty($availabilities)) {
        $prevAvailWeekStmt = $pdo->prepare('
            SELECT DISTINCT da.week_id 
            FROM doctor_availability da
            JOIN weeks w ON da.portal_id = :pid_w AND da.week_id = w.week_id
            WHERE da.portal_id = :pid_da
              AND w.term_id <=> :term_id
              AND w.start_date < :target_start
            ORDER BY w.start_date DESC
            LIMIT 1
        ');
        $prevAvailWeekStmt->execute([
            ':pid_w' => $portalId,
            ':pid_da' => $portalId,
            ':term_id' => $targetWeek['term_id'] ?? null,
            ':target_start' => $targetWeek['start_date'],
        ]);
        $prevAvailWeek = $prevAvailWeekStmt->fetch();
        
        if ($prevAvailWeek) {
            $sourceWeekId = (int)$prevAvailWeek['week_id'];
            $availStmt->execute([':pid' => $portalId, ':source_id' => $sourceWeekId]);
            $availabilities = $availStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    $copiedAvail = 0;
    $insertAvailStmt = $pdo->prepare('
        INSERT INTO doctor_availability (portal_id, week_id, doctor_id, day_of_week, slot_number)
        VALUES (:pid, :week_id, :doctor_id, :day, :slot)
        ON DUPLICATE KEY UPDATE slot_number = slot_number
    ');

    foreach ($availabilities as $avail) {
        $insertAvailStmt->execute([
            ':pid' => $portalId,
            ':week_id' => $targetWeekId,
            ':doctor_id' => $avail['doctor_id'],
            ':day' => $avail['day_of_week'],
            ':slot' => $avail['slot_number']
        ]);
        if ($insertAvailStmt->rowCount() > 0) {
            $copiedAvail++;
        }
    }

    // Copy unavailability periods that overlap with source week date range
    // Get source and target week date ranges
    $sourceStartDate = $sourceWeek['start_date'];
    $sourceEndDate = date('Y-m-d', strtotime($sourceStartDate . ' +6 days'));
    $targetStartDate = $targetWeek['start_date'];
    $targetEndDate = date('Y-m-d', strtotime($targetStartDate . ' +6 days'));

    $unavailStmt = $pdo->prepare('
        SELECT doctor_id, start_datetime, end_datetime, reason
        FROM doctor_unavailability
        WHERE portal_id = :pid
          AND DATE(start_datetime) <= :source_end
          AND DATE(end_datetime) >= :source_start
    ');
    $unavailStmt->execute([
        ':pid' => $portalId,
        ':source_start' => $sourceStartDate,
        ':source_end' => $sourceEndDate
    ]);
    $unavailabilities = $unavailStmt->fetchAll(PDO::FETCH_ASSOC);

    $copiedUnavail = 0;
    $insertUnavailStmt = $pdo->prepare('
        INSERT INTO doctor_unavailability (portal_id, doctor_id, start_datetime, end_datetime, reason)
        VALUES (:pid, :doctor_id, :start_dt, :end_dt, :reason)
    ');

    foreach ($unavailabilities as $unavail) {
        // Adjust dates to target week if needed
        $sourceStartDtObj = new DateTime($sourceWeek['start_date']);
        $targetStartDtObj = new DateTime($targetWeek['start_date']);
        $daysDiff = $sourceStartDtObj->diff($targetStartDtObj)->days;
        
        // Determine if we need to add or subtract days
        $isForward = $targetStartDtObj > $sourceStartDtObj;
        
        $startDt = new DateTime($unavail['start_datetime']);
        $endDt = new DateTime($unavail['end_datetime']);
        
        // Shift by the week difference
        if ($daysDiff > 0) {
            $modifier = $isForward ? "+{$daysDiff} days" : "-{$daysDiff} days";
            $startDt->modify($modifier);
            $endDt->modify($modifier);
        }

        $insertUnavailStmt->execute([
            ':pid' => $portalId,
            ':doctor_id' => $unavail['doctor_id'],
            ':start_dt' => $startDt->format('Y-m-d H:i:s'),
            ':end_dt' => $endDt->format('Y-m-d H:i:s'),
            ':reason' => $unavail['reason']
        ]);
        $copiedUnavail++;
    }

    echo json_encode([
        'success' => true,
        'data' => [
            'copied_availability' => $copiedAvail,
            'copied_unavailability' => $copiedUnavail
        ]
    ]);

} catch (Throwable $e) {
    error_log("Copy week availability error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to copy availability.']);
}
