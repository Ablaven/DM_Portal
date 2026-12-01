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
    dmportal_ensure_doctor_availability_table($pdo);

    // Verify both weeks exist
    $checkStmt = $pdo->prepare('SELECT week_id, start_date FROM weeks WHERE week_id IN (:source, :target)');
    $checkStmt->execute([':source' => $sourceWeekId, ':target' => $targetWeekId]);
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
    $availStmt = $pdo->prepare('SELECT doctor_id, day_of_week, slot_number FROM doctor_availability WHERE week_id = :source_id');
    $availStmt->execute([':source_id' => $sourceWeekId]);
    $availabilities = $availStmt->fetchAll(PDO::FETCH_ASSOC);

    // If no availability found in source week, try to find previous week with availability
    if (empty($availabilities)) {
        $prevAvailWeekStmt = $pdo->prepare('
            SELECT DISTINCT da.week_id 
            FROM doctor_availability da
            JOIN weeks w ON da.week_id = w.week_id
            WHERE w.term_id = (SELECT term_id FROM weeks WHERE week_id = :target_id)
            AND w.start_date < (SELECT start_date FROM weeks WHERE week_id = :target_id)
            ORDER BY w.start_date DESC
            LIMIT 1
        ');
        $prevAvailWeekStmt->execute([':target_id' => $targetWeekId]);
        $prevAvailWeek = $prevAvailWeekStmt->fetch();
        
        if ($prevAvailWeek) {
            $sourceWeekId = (int)$prevAvailWeek['week_id'];
            $availStmt->execute([':source_id' => $sourceWeekId]);
            $availabilities = $availStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    $copiedAvail = 0;
    $insertAvailStmt = $pdo->prepare('
        INSERT INTO doctor_availability (week_id, doctor_id, day_of_week, slot_number)
        VALUES (:week_id, :doctor_id, :day, :slot)
        ON DUPLICATE KEY UPDATE slot_number = slot_number
    ');

    foreach ($availabilities as $avail) {
        $insertAvailStmt->execute([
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
        FROM unavailability
        WHERE (
            (DATE(start_datetime) <= :source_end AND DATE(end_datetime) >= :source_start)
        )
    ');
    $unavailStmt->execute([
        ':source_start' => $sourceStartDate,
        ':source_end' => $sourceEndDate
    ]);
    $unavailabilities = $unavailStmt->fetchAll(PDO::FETCH_ASSOC);

    $copiedUnavail = 0;
    $insertUnavailStmt = $pdo->prepare('
        INSERT INTO unavailability (doctor_id, start_datetime, end_datetime, reason)
        VALUES (:doctor_id, :start_dt, :end_dt, :reason)
    ');

    foreach ($unavailabilities as $unavail) {
        // Adjust dates to target week if needed
        $sourceStartDate = new DateTime($sourceWeek['start_date']);
        $targetStartDate = new DateTime($targetWeek['start_date']);
        $daysDiff = $sourceStartDate->diff($targetStartDate)->days;
        
        // Determine if we need to add or subtract days
        $isForward = $targetStartDate > $sourceStartDate;
        
        $startDt = new DateTime($unavail['start_datetime']);
        $endDt = new DateTime($unavail['end_datetime']);
        
        // Shift by the week difference
        if ($daysDiff > 0) {
            $modifier = $isForward ? "+{$daysDiff} days" : "-{$daysDiff} days";
            $startDt->modify($modifier);
            $endDt->modify($modifier);
        }

        $insertUnavailStmt->execute([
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
    error_log("Stack trace: " . $e->getTraceAsString());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to copy availability.', 'debug' => $e->getMessage()]);
}
