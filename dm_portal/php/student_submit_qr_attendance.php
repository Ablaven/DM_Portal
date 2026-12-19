<?php

declare(strict_types=1);

header('Content-Type: application/json');

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_attendance_schema_helpers.php';
require_once __DIR__ . '/_term_helpers.php';

// No auth required - students can submit via QR without being logged in
// We validate based on token + student_code

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed. Use POST.']);
    exit;
}

try {
    $token = trim((string)($_POST['token'] ?? ''));
    $studentCode = strtoupper(trim((string)($_POST['student_code'] ?? '')));
    
    if (empty($token)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Token is required.']);
        exit;
    }
    
    if (empty($studentCode)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Student code is required.']);
        exit;
    }
    
    // Validate student code format (MGxxxx)
    if (!preg_match('/^MG\d+$/i', $studentCode)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid student code format. Must be MGxxxx.']);
        exit;
    }
    
    $pdo = get_pdo();
    $portalId = portal_id();
    
    dmportal_ensure_attendance_records_table($pdo);
    
    // Get QR session by token in current portal
    $sessionStmt = $pdo->prepare('
        SELECT session_id, portal_id, schedule_id, expires_at, is_closed
        FROM attendance_qr_sessions
        WHERE portal_id = :pid AND token = :token
        LIMIT 1
    ');
    $sessionStmt->execute([':pid' => $portalId, ':token' => $token]);
    $session = $sessionStmt->fetch();
    
    if (!$session) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Invalid or expired QR code.']);
        exit;
    }
    
    // Check if session is closed
    if ((int)$session['is_closed'] === 1) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'This attendance session has been closed by the teacher.']);
        exit;
    }
    
    // Check if token has expired
    if (strtotime($session['expires_at']) < time()) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'QR code has expired. Please scan the latest code.']);
        exit;
    }
    
    $scheduleId = (int)$session['schedule_id'];
    
    // Get student by code in current portal
    $studentStmt = $pdo->prepare('SELECT student_id, full_name, year_level FROM students WHERE portal_id = :pid AND student_code = :code LIMIT 1');
    $studentStmt->execute([':pid' => $portalId, ':code' => $studentCode]);
    $student = $studentStmt->fetch();
    
    if (!$student) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Student code not found. Please check your ID.']);
        exit;
    }
    
    $studentId = (int)$student['student_id'];
    
    // VALIDATE: Check if student's year matches the course year
    $scheduleStmt = $pdo->prepare('
        SELECT ds.schedule_id, ds.week_id, c.year_level, c.course_name
        FROM doctor_schedules ds
        JOIN courses c ON c.portal_id = :pid_c AND c.course_id = ds.course_id
        WHERE ds.portal_id = :pid_ds AND ds.schedule_id = :sid
        LIMIT 1
    ');
    $scheduleStmt->execute([':pid_c' => $portalId, ':pid_ds' => $portalId, ':sid' => $scheduleId]);
    $scheduleInfo = $scheduleStmt->fetch();
    
    if (!$scheduleInfo) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Schedule not found.']);
        exit;
    }
    
    $studentYear = $student['year_level'] ?? null;
    if ($studentYear && (int)$studentYear !== (int)$scheduleInfo['year_level']) {
        http_response_code(403);
        echo json_encode([
            'success' => false, 
            'error' => 'You cannot mark attendance for a Year ' . $scheduleInfo['year_level'] . ' course. This course is not for your year level.'
        ]);
        exit;
    }
    
    // Check if this student already submitted recently for this schedule
    $dupCheckStmt = $pdo->prepare('
        SELECT COUNT(*) as count
        FROM attendance_records
        WHERE portal_id = :pid
        AND schedule_id = :schedule_id
        AND student_id = :student_id
        AND updated_at > DATE_SUB(NOW(), INTERVAL 5 MINUTE)
    ');
    $dupCheckStmt->execute([
        ':pid' => $portalId,
        ':schedule_id' => $scheduleId,
        ':student_id' => $studentId,
    ]);
    $dupCheck = $dupCheckStmt->fetch();
    
    if ((int)$dupCheck['count'] > 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'You have already submitted attendance for this lecture.']);
        exit;
    }
    
    $termId = dmportal_get_term_id_for_week($pdo, (int)$scheduleInfo['week_id']);
    
    // Mark student as PRESENT
    $sql = "INSERT INTO attendance_records (portal_id, term_id, schedule_id, student_id, status)
            VALUES (:pid, :term_id, :schedule_id, :student_id, 'PRESENT')
            ON DUPLICATE KEY UPDATE status = 'PRESENT', updated_at = CURRENT_TIMESTAMP";
    $ins = $pdo->prepare($sql);
    $ins->execute([
        ':pid' => $portalId,
        ':term_id' => $termId,
        ':schedule_id' => $scheduleId,
        ':student_id' => $studentId,
    ]);
    
    echo json_encode([
        'success' => true,
        'data' => [
            'student_name' => $student['full_name'],
            'student_code' => $studentCode,
            'status' => 'PRESENT',
            'message' => 'Attendance recorded successfully!'
        ]
    ]);
    
} catch (Throwable $e) {
    error_log('Error in student_submit_qr_attendance.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to submit attendance.']);
}
