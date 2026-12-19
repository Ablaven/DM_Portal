<?php

declare(strict_types=1);

header('Content-Type: application/json');

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_evaluation_schema_helpers.php';
require_once __DIR__ . '/_term_helpers.php';

auth_require_login(true);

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
    $courseId = (int)($_POST['course_id'] ?? 0);
    $studentId = (int)($_POST['student_id'] ?? 0);
    if ($courseId <= 0) bad_request('course_id is required.');
    if ($studentId <= 0) bad_request('student_id is required.');

    $scoresRaw = $_POST['scores_json'] ?? '';
    $scoresDecoded = json_decode((string)$scoresRaw, true);
    if (!is_array($scoresDecoded)) bad_request('scores_json must be valid JSON.');

    $pdo = get_pdo();
    $portalId = portal_id();
    dmportal_ensure_evaluation_tables($pdo);

    $course = dmportal_eval_load_course($pdo, $courseId);
    if (!$course) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Course not found.']);
        exit;
    }

    $chkStudent = $pdo->prepare('SELECT student_id FROM students WHERE portal_id = :pid AND student_id = :sid LIMIT 1');
    $chkStudent->execute([':pid' => $portalId, ':sid' => $studentId]);
    if (!$chkStudent->fetch()) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Student not found.']);
        exit;
    }

    $u = auth_current_user();
    $role = (string)($u['role'] ?? '');
    $userDoctorId = (int)($u['doctor_id'] ?? 0);

    if ($role === 'teacher') {
        if (!dmportal_eval_can_doctor_access_course($pdo, $userDoctorId, $courseId)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Forbidden.']);
            exit;
        }
    }

    $termId = dmportal_get_term_id_from_request($pdo, $_POST);

    // Teachers use their own config (doctor_id = their ID)
    // Admin/management use global config (doctor_id = 0)
    $configDoctorId = ($role === 'teacher' && $userDoctorId > 0) ? $userDoctorId : 0;
    
    $config = dmportal_eval_fetch_config($pdo, $courseId, $configDoctorId, $termId);
    if (!$config) {
        bad_request('Evaluation config is required before grading.');
    }

    $items = $config['items'] ?? [];
    if (!$items) bad_request('Evaluation config has no items.');

    $itemMap = [];
    foreach ($items as $item) {
        $itemMap[(int)$item['item_id']] = $item;
    }

    $scores = [];
    foreach ($scoresDecoded as $itemId => $score) {
        $id = (int)$itemId;
        if (!$id || !isset($itemMap[$id])) {
            continue;
        }
        if (!is_numeric($score)) bad_request('Scores must be numeric.');
        $num = (float)$score;
        $max = (float)($itemMap[$id]['weight'] ?? 0);
        if ($num < 0 || $num > $max) {
            bad_request('Scores must be between 0 and the assigned mark.');
        }
        $scores[$id] = round($num, 2);
    }

    $attendanceMax = dmportal_eval_get_attendance_weight($items);
    $attendance = dmportal_eval_compute_attendance($pdo, $courseId, $studentId, $attendanceMax, $termId);
    $attendanceScore = $attendance['score'];
    $finalScore = dmportal_eval_compute_final($items, $scores, $attendanceScore);

    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'INSERT INTO evaluation_grades (portal_id, term_id, course_id, doctor_id, student_id, attendance_score, final_score)'
        . ' VALUES (:pid, :term_id, :course_id, :doctor_id, :student_id, :attendance_score, :final_score)'
        . ' ON DUPLICATE KEY UPDATE attendance_score = VALUES(attendance_score), final_score = VALUES(final_score), updated_at = CURRENT_TIMESTAMP'
    );
    $stmt->execute([
        ':pid' => $portalId,
        ':term_id' => $termId,
        ':course_id' => $courseId,
        ':doctor_id' => $configDoctorId,
        ':student_id' => $studentId,
        ':attendance_score' => $attendanceScore,
        ':final_score' => $finalScore,
    ]);

    $gradeId = (int)$pdo->lastInsertId();
    if ($gradeId === 0) {
        $stmt2 = $pdo->prepare('SELECT grade_id FROM evaluation_grades WHERE portal_id = :pid AND term_id = :term_id AND course_id = :course_id AND doctor_id = :doctor_id AND student_id = :student_id LIMIT 1');
        $stmt2->execute([':pid' => $portalId, ':term_id' => $termId, ':course_id' => $courseId, ':doctor_id' => $configDoctorId, ':student_id' => $studentId]);
        $gradeId = (int)$stmt2->fetchColumn();
    }

    if ($gradeId > 0) {
        $pdo->prepare('DELETE FROM evaluation_grade_items WHERE portal_id = :pid AND grade_id = :grade_id')
            ->execute([':pid' => $portalId, ':grade_id' => $gradeId]);

        $insert = $pdo->prepare(
            'INSERT INTO evaluation_grade_items (portal_id, grade_id, item_id, score) VALUES (:pid, :grade_id, :item_id, :score)'
        );
        foreach ($scores as $itemId => $score) {
            $insert->execute([
                ':pid' => $portalId,
                ':grade_id' => $gradeId,
                ':item_id' => $itemId,
                ':score' => $score,
            ]);
        }
    }

    $pdo->commit();

    echo json_encode(['success' => true, 'data' => ['saved' => true, 'final_score' => $finalScore, 'attendance_score' => $attendanceScore, 'term_id' => $termId]]);
} catch (Throwable $e) {
    if ($pdo && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to save evaluation grade.']);
}
