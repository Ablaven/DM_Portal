<?php

declare(strict_types=1);

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_term_helpers.php';
require_once __DIR__ . '/email_all_teachers_schedule.php';

header('Content-Type: application/json');

auth_require_roles(['admin', 'management'], true);

$input = json_decode(file_get_contents('php://input') ?: '{}', true);
$weekId = (int)($input['week_id'] ?? 0);

try {
    $pdo = get_pdo();
    $portalId = portal_id();

    // Get active week if not specified
    if ($weekId <= 0) {
        $termId = dmportal_get_term_id_from_request($pdo, $input);
        $stmt = $pdo->prepare("SELECT week_id, label, is_ramadan FROM weeks WHERE portal_id = :pid AND (status='active' OR is_ramadan=1) AND term_id = :term_id ORDER BY week_id DESC LIMIT 1");
        $stmt->execute([':pid' => $portalId, ':term_id' => $termId]);
        $wk = $stmt->fetch();
        if (!$wk) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'No active week found']);
            exit;
        }
        $weekId = (int)$wk['week_id'];
        $isRamadan = (int)($wk['is_ramadan'] ?? 0) === 1;
    } else {
        $wkStmt = $pdo->prepare('SELECT is_ramadan FROM weeks WHERE portal_id = :pid AND week_id = :id');
        $wkStmt->execute([':pid' => $portalId, ':id' => $weekId]);
        $wk = $wkStmt->fetch();
        $isRamadan = ($wk && (int)($wk['is_ramadan'] ?? 0) === 1);
    }

    // Get all doctors with email addresses in current portal
    $doctorsStmt = $pdo->prepare(
        'SELECT doctor_id, full_name, email 
         FROM doctors 
         WHERE portal_id = :pid AND email IS NOT NULL AND TRIM(email) != ""
         ORDER BY full_name ASC'
    );
    $doctorsStmt->execute([':pid' => $portalId]);
    $doctors = $doctorsStmt->fetchAll();

    if (empty($doctors)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'No doctors with email addresses found']);
        exit;
    }

    // Check which doctors have schedules for this week
    $scheduleCheckStmt = $pdo->prepare(
        'SELECT DISTINCT doctor_id 
         FROM doctor_schedules 
         WHERE portal_id = :pid AND week_id = :week_id'
    );
    $scheduleCheckStmt->execute([':pid' => $portalId, ':week_id' => $weekId]);
    $doctorsWithSchedules = array_column($scheduleCheckStmt->fetchAll(), 'doctor_id');
    $doctorsWithSchedulesSet = array_flip($doctorsWithSchedules);

    // Get week info for "no schedule" email
    $wkStmt = $pdo->prepare('SELECT week_id, label, start_date, end_date, term_id FROM weeks WHERE portal_id = :pid AND week_id = :id');
    $wkStmt->execute([':pid' => $portalId, ':id' => $weekId]);
    $weekInfo = $wkStmt->fetch();
    $weekLabel = $weekInfo ? dmportal_week_label_with_range($weekInfo, $weekId) : "Week {$weekId}";
    
    // Get semester for subject line
    $termId = (int)($weekInfo['term_id'] ?? 0);
    $termSemStmt = $pdo->prepare('SELECT semester FROM terms WHERE portal_id = :pid AND term_id = :id LIMIT 1');
    $termSemStmt->execute([':pid' => $portalId, ':id' => $termId]);
    $termSemester = (int)($termSemStmt->fetchColumn() ?: 0);
    $termLabel = $termSemester > 0 ? " (Sem {$termSemester})" : '';

    $sentNoSchedule = 0;
    $errors = [];
    $sentNoScheduleList = [];

    // Only send to teachers WITHOUT schedules
    foreach ($doctors as $doctor) {
        $doctorId = (int)$doctor['doctor_id'];
        $doctorName = (string)$doctor['full_name'];
        $doctorEmail = trim((string)$doctor['email']);
        
        // Skip if doctor HAS a schedule
        if (isset($doctorsWithSchedulesSet[$doctorId])) {
            continue;
        }

        // Send "no schedule" notification email
        try {
            $emailResult = sendNoScheduleEmail($doctorName, $doctorEmail, $weekLabel, $termLabel, $isRamadan);
            if ($emailResult['success']) {
                $sentNoSchedule++;
                $sentNoScheduleList[] = $doctorName;
            } else {
                $errors[] = "{$doctorName}: {$emailResult['error']}";
            }
        } catch (Throwable $e) {
            $errors[] = "{$doctorName}: {$e->getMessage()}";
        }
    }

    $weekType = $isRamadan ? 'Ramadan' : 'Normal';
    $message = "Sent {$sentNoSchedule} no-schedule notification(s) for the active {$weekType} week.";
    
    if (!empty($errors)) {
        $message .= " Errors: " . implode('; ', $errors);
    }

    echo json_encode([
        'success' => true,
        'sent_no_schedule' => $sentNoSchedule,
        'sent_no_schedule_list' => $sentNoScheduleList,
        'errors' => $errors,
        'message' => $message
    ]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to email teachers without schedules.']);
}
