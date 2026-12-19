<?php

declare(strict_types=1);

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_evaluation_schema_helpers.php';
require_once __DIR__ . '/_term_helpers.php';
require_once __DIR__ . '/_xlsx_writer.php';

function bad_request(string $message): void
{
    http_response_code(400);
    header('Content-Type: text/plain');
    echo $message;
    exit;
}

function academic_year_from_date(DateTimeInterface $date): string
{
    $y = (int)$date->format('Y');
    $m = (int)$date->format('n');
    $startYear = ($m >= 9) ? $y : ($y - 1);
    return $startYear . '/' . ($startYear + 1);
}

try {
    auth_require_login(true);
    $courseId = (int)($_GET['course_id'] ?? 0);
    if ($courseId <= 0) {
        bad_request('course_id is required.');
    }

    $pdo = get_pdo();
    $portalId = portal_id();
    dmportal_ensure_evaluation_tables($pdo);

    $course = dmportal_eval_load_course($pdo, $courseId);
    if (!$course) {
        http_response_code(404);
        header('Content-Type: text/plain');
        echo 'Course not found.';
        exit;
    }

    $u = auth_current_user();
    $role = (string)($u['role'] ?? '');
    $doctorId = (int)($u['doctor_id'] ?? 0);

    if ($role === 'teacher' && !dmportal_eval_can_doctor_access_course($pdo, $doctorId, $courseId)) {
        http_response_code(403);
        header('Content-Type: text/plain');
        echo 'Forbidden.';
        exit;
    }

    // Resolve which doctor_id config to use:
    // - Teachers always use their own doctor_id
    // - Admins/management use the doctor_id from GET (set by the "View As" selector),
    //   falling back to 0 (global). If still nothing found, scan for any teacher config.
    if ($role === 'teacher' && $doctorId > 0) {
        $configDoctorId = $doctorId;
    } else {
        $requestedDoctorId = (int)($_GET['doctor_id'] ?? 0);
        if ($requestedDoctorId > 0) {
            $stmt = $pdo->prepare('SELECT 1 FROM course_doctors WHERE portal_id = :pid AND course_id = :course_id AND doctor_id = :doctor_id');
            $stmt->execute([':pid' => $portalId, ':course_id' => $courseId, ':doctor_id' => $requestedDoctorId]);
            $configDoctorId = $stmt->fetch() ? $requestedDoctorId : 0;
        } else {
            $configDoctorId = 0;
        }
    }

    $termId = dmportal_get_term_id_from_request($pdo, $_GET);

    // Try to load config - if not found with the resolved doctor_id, scan all assigned
    // teachers for this course and use the first one that has a config.
    $config = dmportal_eval_fetch_config($pdo, $courseId, $configDoctorId, $termId);
    if ((!$config || empty($config['items'])) && $configDoctorId === 0) {
        // No global config - try each assigned teacher
        $assignedStmt = $pdo->prepare(
            'SELECT doctor_id FROM course_doctors WHERE portal_id = :pid AND course_id = :course_id ORDER BY doctor_id ASC'
        );
        $assignedStmt->execute([':pid' => $portalId, ':course_id' => $courseId]);
        foreach ($assignedStmt->fetchAll() as $row) {
            $tryId = (int)$row['doctor_id'];
            $tryConfig = dmportal_eval_fetch_config($pdo, $courseId, $tryId, $termId);
            if ($tryConfig && !empty($tryConfig['items'])) {
                $config = $tryConfig;
                $configDoctorId = $tryId;
                break;
            }
        }
    }
    $items = $config['items'] ?? [];

    if (!$items) {
        bad_request('No evaluation configuration found for this course.');
    }

    $studentsStmt = $pdo->prepare(
        'SELECT student_id, full_name, student_code
         FROM students
         WHERE portal_id = :pid AND year_level = :year_level
         ORDER BY full_name ASC'
    );
    $studentsStmt->execute([':pid' => $portalId, ':year_level' => (int)$course['year_level']]);
    $students = $studentsStmt->fetchAll();

    $gradesStmt = $pdo->prepare(
        'SELECT grade_id, student_id, attendance_score, final_score
         FROM evaluation_grades
         WHERE portal_id = :pid AND course_id = :course_id AND doctor_id = :doctor_id AND term_id = :term_id'
    );
    $gradesStmt->execute([':pid' => $portalId, ':course_id' => $courseId, ':doctor_id' => $configDoctorId, ':term_id' => $termId]);
    $gradeRows = $gradesStmt->fetchAll();
    $gradeMap = [];
    foreach ($gradeRows as $r) {
        $gradeMap[(string)$r['student_id']] = $r;
    }

    $itemScoresStmt = $pdo->prepare(
        'SELECT gi.grade_id, gi.item_id, gi.score
         FROM evaluation_grade_items gi
         JOIN evaluation_grades g ON g.portal_id = :pid_g AND g.grade_id = gi.grade_id
         WHERE gi.portal_id = :pid_gi AND g.course_id = :course_id AND g.doctor_id = :doctor_id AND g.term_id = :term_id'
    );
    $itemScoresStmt->execute([':pid_g' => $portalId, ':pid_gi' => $portalId, ':course_id' => $courseId, ':doctor_id' => $configDoctorId, ':term_id' => $termId]);
    $itemScoreRows = $itemScoresStmt->fetchAll();
    $scoreMap = [];
    foreach ($itemScoreRows as $r) {
        $gid = (int)$r['grade_id'];
        if (!isset($scoreMap[$gid])) {
            $scoreMap[$gid] = [];
        }
        $scoreMap[$gid][(int)$r['item_id']] = (float)$r['score'];
    }

    $rows = [];
    $colWidths = [];
    $rowHeights = [];
    $styleMap = [];

    $xlsx = new SimpleXlsxWriter();

    $courseName = (string)($course['course_name'] ?? '');

    $doctorName = '';
    if ($doctorId > 0) {
        $doctorStmt = $pdo->prepare('SELECT full_name FROM doctors WHERE portal_id = :pid AND doctor_id = :doctor_id');
        $doctorStmt->execute([':pid' => $portalId, ':doctor_id' => $doctorId]);
        $doctorName = (string)($doctorStmt->fetchColumn() ?: '');
    }

    $itemsOut = [];
    foreach ($items as $item) {
        $itemsOut[] = [
            'item_id' => (int)$item['item_id'],
            'category' => (string)$item['category_key'],
            'label' => (string)$item['item_label'],
            'weight' => (float)$item['weight'],
        ];
    }

    $displayItems = array_values(array_filter(
        $itemsOut,
        static fn(array $item): bool => (string)($item['category'] ?? '') !== 'attendance'
    ));

    $header = ['Student ID', 'Nom', 'Prénom'];
    foreach ($displayItems as $item) {
        $label = trim((string)$item['label']);
        $header[] = $label !== '' ? $label : 'Item';
    }
    $header[] = 'Attendance';
    $header[] = 'Final';

    $totalCols = count($header);
    $yearSem = 'Year ' . (string)$course['year_level'] . ((int)$course['semester'] > 0 ? (' / Sem ' . (string)$course['semester']) : '');
    // semester is already included in $yearSem from the course row; no raw term ID label needed.
    $academicYear = academic_year_from_date(new DateTimeImmutable('now'));
    $faculty = 'Management';
    $department = portal_name();

    $padRow = static function (array $row, int $cols): array {
        return count($row) < $cols ? array_pad($row, $cols, '') : $row;
    };

    $rows[] = $padRow(['Academic Year', $academicYear], $totalCols);
    $styleMap[] = [0 => $xlsx->styleHeaderSmall(), 1 => $xlsx->styleCellSmallBold()];
    $rowHeights[] = 22;

    $rows[] = $padRow(['Faculty', $faculty], $totalCols);
    $styleMap[] = [0 => $xlsx->styleHeaderSmall(), 1 => $xlsx->styleCellSmallBold()];
    $rowHeights[] = 22;

    $rows[] = $padRow(['Department', $department], $totalCols);
    $styleMap[] = [0 => $xlsx->styleHeaderSmall(), 1 => $xlsx->styleCellSmallBold()];
    $rowHeights[] = 22;

    $rows[] = $padRow(['Year/Semester', $yearSem], $totalCols);
    $styleMap[] = [0 => $xlsx->styleHeaderSmall(), 1 => $xlsx->styleCellSmallBold()];
    $rowHeights[] = 22;

    $rows[] = $padRow([], $totalCols);
    $styleMap[] = array_fill(0, $totalCols, $xlsx->styleCellSmallBold());
    $rowHeights[] = 18;

    $prof = $doctorName !== '' ? $doctorName : '__________';
    $rows[] = $padRow(['Professor Name:', $prof], $totalCols);
    $styleMap[] = [0 => $xlsx->styleHeaderSmall(), 1 => $xlsx->styleCellSmallBold()];
    $rowHeights[] = 22;

    $rows[] = $padRow(['Course Name:', $courseName], $totalCols);
    $styleMap[] = [0 => $xlsx->styleHeaderSmall(), 1 => $xlsx->styleCellSmallBold()];
    $rowHeights[] = 22;

    $rows[] = $padRow([], $totalCols);
    $styleMap[] = array_fill(0, $totalCols, $xlsx->styleCellSmallBold());
    $rowHeights[] = 18;

    $freezeTopRows = count($rows) + 1;

    $rows[] = $header;
    $rowHeights[] = 24;
    $styleMap[] = array_fill(0, count($header), $xlsx->styleHeaderSmall());

    $colWidths = array_fill(0, count($header), 12);
    $colWidths[0] = 16;
    $colWidths[1] = 20;
    $colWidths[2] = 30;

    $scoreColCount = count($displayItems);
    $scoreStartIndex = 3;
    for ($i = 0; $i < $scoreColCount; $i++) {
        $labelLen = mb_strlen((string)($displayItems[$i]['label'] ?? ''));
        $colWidths[$scoreStartIndex + $i] = $labelLen >= 14 ? 16 : 12;
    }

    $attendanceIndex = $scoreStartIndex + $scoreColCount;
    $finalIndex = $attendanceIndex + 1;
    $colWidths[$attendanceIndex] = 12;
    $colWidths[$finalIndex] = 10;

    foreach ($students as $s) {
        $sid = (int)$s['student_id'];
        $existing = $gradeMap[(string)$sid] ?? null;
        $gradeId = $existing ? (int)$existing['grade_id'] : 0;
        $scores = $gradeId ? ($scoreMap[$gradeId] ?? []) : [];

        $attendanceMax = dmportal_eval_get_attendance_weight($itemsOut);
        $attendance = dmportal_eval_compute_attendance($pdo, $courseId, $sid, $attendanceMax);
        $attendanceScore = $attendance['score'];
        $finalScore = null;
        if ($itemsOut) {
            $finalScore = dmportal_eval_compute_final($itemsOut, $scores, $attendanceScore);
        }

        // Split full_name into prénom (first word) and nom (rest)
        $fullName = (string)$s['full_name'];
        $nameParts = explode(' ', trim($fullName), 2);
        $prenom = $nameParts[0] ?? '';
        $nom = $nameParts[1] ?? '';

        $row = [
            (string)($s['student_code'] ?? $sid),
            $nom,
            $prenom,
        ];

        foreach ($displayItems as $item) {
            $itemId = (int)$item['item_id'];
            $row[] = isset($scores[$itemId]) ? number_format((float)$scores[$itemId], 2) : '';
        }

        $row[] = number_format($attendanceScore, 2);
        $row[] = $finalScore !== null ? number_format($finalScore, 2) : '';

        $rows[] = $row;
        $rowHeights[] = 20;
        $rowStyle = array_fill(0, count($row), $xlsx->styleCellSmallBold());
        $rowStyle[1] = $xlsx->styleCellSmallBoldLeft();
        $rowStyle[2] = $xlsx->styleCellSmallBoldLeft();
        $styleMap[] = $rowStyle;
    }

    $xlsx->addSheet(
        'Grades',
        $rows,
        [
            'colWidths' => $colWidths,
            'rowHeights' => $rowHeights,
            'styleMap' => $styleMap,
            'freezeTopRows' => $freezeTopRows,
        ]
    );

    $safeCourse = preg_replace('/[^a-zA-Z0-9\-_ ]+/', '', $courseName);
    $fileName = trim((string)$safeCourse) !== '' ? (string)$safeCourse : 'Grades';
    $fileName .= ' - Grades.xlsx';

    $xlsx->download($fileName);
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/plain');
    echo 'Export failed';
}
