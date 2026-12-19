<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/_auth.php';

auth_require_roles(['admin', 'management']);

const DAYS = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu'];

try {
    $pdo = get_pdo();
    $portalId = portal_id();

    $yearLevel = isset($_GET['year_level']) && $_GET['year_level'] !== '' ? (int)$_GET['year_level'] : null;
    $studentId = isset($_GET['student_id']) && $_GET['student_id'] !== 'all' && $_GET['student_id'] !== '' ? (int)$_GET['student_id'] : null;
    $courseId = isset($_GET['course_id']) && $_GET['course_id'] !== 'all' && $_GET['course_id'] !== '' ? (int)$_GET['course_id'] : null;
    $termId = isset($_GET['term_id']) && $_GET['term_id'] !== '' ? (int)$_GET['term_id'] : null;
    $weekIdFrom = isset($_GET['week_id_from']) && $_GET['week_id_from'] !== '' ? (int)$_GET['week_id_from'] : null;
    $weekIdTo = isset($_GET['week_id_to']) && $_GET['week_id_to'] !== '' ? (int)$_GET['week_id_to'] : null;

    if ($yearLevel === null) {
        echo json_encode(['success' => false, 'error' => 'year_level is required']);
        exit;
    }

    // Build student list
    $students = [];
    if ($studentId !== null) {
        // Single student
        $stmt = $pdo->prepare('SELECT student_id, full_name, student_code FROM students WHERE portal_id = :pid AND student_id = :id AND year_level = :year LIMIT 1');
        $stmt->execute([':pid' => $portalId, ':id' => $studentId, ':year' => $yearLevel]);
        $student = $stmt->fetch();
        if ($student) {
            $students[] = $student;
        }
    } else {
        // All students in year (limit to reasonable number for display)
        $stmt = $pdo->prepare('SELECT student_id, full_name, student_code FROM students WHERE portal_id = :pid AND year_level = :year ORDER BY full_name ASC LIMIT 50');
        $stmt->execute([':pid' => $portalId, ':year' => $yearLevel]);
        $students = $stmt->fetchAll();
    }

    if (empty($students)) {
        echo json_encode(['success' => false, 'error' => 'No students found']);
        exit;
    }

    // Build WHERE clauses for filtering
    $whereConditions = ['ar.portal_id = :pid_ar', 's.week_id IS NOT NULL'];
    $params = [
        ':pid_ar' => $portalId,
        ':pid_s' => $portalId,
        ':pid_w' => $portalId,
        ':pid_c' => $portalId,
    ];

    if ($termId !== null) {
        $whereConditions[] = 'w.term_id = :term_id';
        $params[':term_id'] = $termId;
    }

    if ($weekIdFrom !== null) {
        $whereConditions[] = 's.week_id >= :week_id_from';
        $params[':week_id_from'] = $weekIdFrom;
    }

    if ($weekIdTo !== null) {
        $whereConditions[] = 's.week_id <= :week_id_to';
        $params[':week_id_to'] = $weekIdTo;
    }

    if ($courseId !== null) {
        $whereConditions[] = 's.course_id = :course_id';
        $params[':course_id'] = $courseId;
    }

    $whereConditions[] = 'c.year_level = :year_level';
    $params[':year_level'] = $yearLevel;

    $whereClause = implode(' AND ', $whereConditions);

    // Collect data for all students
    $result = [];
    
    foreach ($students as $student) {
        $studentIdVal = (int)$student['student_id'];
        $studentName = (string)($student['full_name'] ?? 'Student');
        $studentCode = (string)($student['student_code'] ?? '');

        // Get all attendance records for this student
        $sql = "
            SELECT
                ar.schedule_id,
                ar.status,
                s.week_id,
                s.day_of_week,
                s.slot_number,
                s.course_id,
                w.label AS week_label,
                w.start_date,
                c.course_name,
                c.subject_code
            FROM attendance_records ar
            JOIN doctor_schedules s ON s.portal_id = :pid_s AND s.schedule_id = ar.schedule_id
            JOIN weeks w ON w.portal_id = :pid_w AND w.week_id = s.week_id
            JOIN courses c ON c.portal_id = :pid_c AND c.course_id = s.course_id
            WHERE ar.student_id = :student_id
              AND {$whereClause}
            ORDER BY c.course_name ASC, s.week_id ASC, s.day_of_week ASC, s.slot_number ASC
        ";

        $params[':student_id'] = $studentIdVal;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $records = $stmt->fetchAll();

        // Organize data by course -> week -> day
        $dataBySubject = [];
        $totalRecords = 0;
        $presentCount = 0;
        $absentCount = 0;
        $excusedCount = 0;
        
        foreach ($records as $row) {
            $courseName = (string)$row['course_name'];
            $subjectCode = (string)$row['subject_code'];
            $weekId = (int)$row['week_id'];
            $weekLabel = (string)$row['week_label'];
            $day = (string)$row['day_of_week'];
            $status = strtoupper((string)$row['status']);
            $startDate = (string)$row['start_date'];

            $subjectKey = $courseName . ' (' . $subjectCode . ')';

            if (!isset($dataBySubject[$subjectKey])) {
                $dataBySubject[$subjectKey] = [
                    'course_name' => $courseName,
                    'subject_code' => $subjectCode,
                    'weeks' => [],
                    'totals' => ['present' => 0, 'absent' => 0, 'excused' => 0, 'total' => 0]
                ];
            }
            
            if (!isset($dataBySubject[$subjectKey]['weeks'][$weekId])) {
                $dataBySubject[$subjectKey]['weeks'][$weekId] = [
                    'week_id' => $weekId,
                    'label' => $weekLabel,
                    'start_date' => $startDate,
                    'days' => []
                ];
            }

            if (!isset($dataBySubject[$subjectKey]['weeks'][$weekId]['days'][$day])) {
                $dataBySubject[$subjectKey]['weeks'][$weekId]['days'][$day] = [];
            }

            $dataBySubject[$subjectKey]['weeks'][$weekId]['days'][$day][] = $status;
            
            // Count totals
            $totalRecords++;
            $dataBySubject[$subjectKey]['totals']['total']++;
            
            if ($status === 'PRESENT') {
                $presentCount++;
                $dataBySubject[$subjectKey]['totals']['present']++;
            } elseif ($status === 'ABSENT') {
                $absentCount++;
                $dataBySubject[$subjectKey]['totals']['absent']++;
            } elseif ($status === 'EXCUSED') {
                $excusedCount++;
                $dataBySubject[$subjectKey]['totals']['excused']++;
            }
        }

        $attendanceRate = $totalRecords > 0 ? round(($presentCount / $totalRecords) * 100, 1) : 0;

        $result[] = [
            'student_id' => $studentIdVal,
            'student_name' => $studentName,
            'student_code' => $studentCode,
            'subjects' => $dataBySubject,
            'totals' => [
                'present' => $presentCount,
                'absent' => $absentCount,
                'excused' => $excusedCount,
                'total' => $totalRecords,
                'attendance_rate' => $attendanceRate
            ]
        ];
    }

    echo json_encode([
        'success' => true,
        'data' => $result
    ]);

} catch (Throwable $e) {
    error_log("get_student_tracking_report.php error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Failed to generate report.'
    ]);
}
