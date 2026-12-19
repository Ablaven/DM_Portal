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
    auth_require_roles(['admin'], true);

    $yearLevel = isset($_GET['year_level']) ? (int)$_GET['year_level'] : 0;
    $semester = isset($_GET['semester']) ? (int)$_GET['semester'] : 0;

    if ($yearLevel !== 0 && ($yearLevel < 1 || $yearLevel > 3)) {
        bad_request('year_level must be 1-3 or empty.');
    }
    if ($semester !== 0 && ($semester < 1 || $semester > 2)) {
        bad_request('semester must be 1-2 or empty.');
    }

    $pdo = get_pdo();
    $portalId = portal_id();
    dmportal_ensure_evaluation_tables($pdo);

    $termId = dmportal_get_term_id_from_request($pdo, $_GET);

    $courseWhere = [];
    $params = [':pid' => $portalId];
    if ($yearLevel > 0) { $courseWhere[] = 'year_level = :year_level'; $params[':year_level'] = $yearLevel; }
    if ($semester > 0) { $courseWhere[] = 'semester = :semester'; $params[':semester'] = $semester; }
    $extraSql = $courseWhere ? (' AND ' . implode(' AND ', $courseWhere)) : '';

    $coursesStmt = $pdo->prepare(
        "SELECT course_id, course_name, subject_code, course_type, year_level, semester
         FROM courses
         WHERE portal_id = :pid $extraSql
         ORDER BY year_level ASC, semester ASC, course_name ASC"
    );
    $coursesStmt->execute($params);
    $courses = $coursesStmt->fetchAll();

    if (!$courses) {
        bad_request('No courses found for the selected filters.');
    }

    $rows = [];
    $rowHeights = [];
    $styleMap = [];

    $xlsx = new SimpleXlsxWriter();

    $yearSemLabel = 'All Years/Semesters';
    if ($yearLevel > 0 && $semester > 0) {
        $yearSemLabel = 'Year ' . $yearLevel . ' / Sem ' . $semester;
    } elseif ($yearLevel > 0) {
        $yearSemLabel = 'Year ' . $yearLevel . ' / All Semesters';
    } elseif ($semester > 0) {
        $yearSemLabel = 'All Years / Sem ' . $semester;
    }
    // semester filter is already reflected in $yearSemLabel above; no raw term ID label needed.

    $academicYear = academic_year_from_date(new DateTimeImmutable('now'));
    $faculty = 'Management';
    $department = portal_name();

    $courseIdMap = [];
    foreach ($courses as $course) {
        $courseIdMap[(int)$course['course_id']] = $course;
    }

    $studentsStmt = $pdo->prepare(
        'SELECT student_id, full_name, student_code, year_level
         FROM students WHERE portal_id = :pid'
        . ($yearLevel > 0 ? ' AND year_level = :year_level' : '')
        . ' ORDER BY full_name ASC'
    );
    $studentsParams = [':pid' => $portalId];
    if ($yearLevel > 0) {
        $studentsParams[':year_level'] = $yearLevel;
    }
    $studentsStmt->execute($studentsParams);
    $students = $studentsStmt->fetchAll();

    if (!$students) {
        bad_request('No students found for the selected filters.');
    }

    $headerCodes = ['Student Code', 'Nom', 'Prénom'];
    $headerNames = ['', '', ''];
    foreach ($courses as $course) {
        $type = trim((string)($course['course_type'] ?? ''));
        $code = trim((string)($course['subject_code'] ?? ''));
        $headerCodes[] = trim($type . ' ' . $code);
        $headerNames[] = (string)($course['course_name'] ?? '');
    }
    $totalCols = count($headerCodes);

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

    $rows[] = $padRow(['Year/Semester', $yearSemLabel], $totalCols);
    $styleMap[] = [0 => $xlsx->styleHeaderSmall(), 1 => $xlsx->styleCellSmallBold()];
    $rowHeights[] = 22;

    $rows[] = $padRow([], $totalCols);
    $styleMap[] = array_fill(0, $totalCols, $xlsx->styleCellSmallBold());
    $rowHeights[] = 18;

    $rows[] = $headerCodes;
    $rowHeights[] = 22;
    $styleMap[] = array_fill(0, count($headerCodes), $xlsx->styleHeaderSmall());

    $rows[] = $headerNames;
    $rowHeights[] = 28;
    $styleMap[] = array_fill(0, count($headerNames), $xlsx->styleHeaderSmall());

    $colWidths = array_fill(0, $totalCols, 14);
    $colWidths[0] = 16;
    $colWidths[1] = 20;
    $colWidths[2] = 30;

    foreach ($courses as $index => $course) {
        $nameLen = mb_strlen((string)($course['course_name'] ?? ''));
        $codeLen = mb_strlen((string)($course['subject_code'] ?? ''));
        $maxLen = max($nameLen, $codeLen);
        $colWidths[3 + $index] = $maxLen >= 18 ? 20 : 14;
    }

    $courseIds = array_keys($courseIdMap);
    $gradeMap = [];
    if ($courseIds) {
        $placeholders = implode(',', array_fill(0, count($courseIds), '?'));
        $gradeSql =
            "SELECT course_id, student_id, final_score, updated_at
             FROM evaluation_grades
             WHERE portal_id = ? AND course_id IN ($placeholders)";
        $gradeParams = array_merge([$portalId], $courseIds);
        if ($termId > 0) {
            $gradeSql .= ' AND term_id = ?';
            $gradeParams[] = $termId;
        }
        $gradeSql .= ' ORDER BY updated_at DESC, grade_id DESC';

        $gradesStmt = $pdo->prepare($gradeSql);
        $gradesStmt->execute($gradeParams);
        $gradeRows = $gradesStmt->fetchAll();

        foreach ($gradeRows as $row) {
            $cid = (int)$row['course_id'];
            $sid = (int)$row['student_id'];
            if (!isset($gradeMap[$sid])) {
                $gradeMap[$sid] = [];
            }
            if (!isset($gradeMap[$sid][$cid])) {
                $gradeMap[$sid][$cid] = $row;
            }
        }
    }

    foreach ($students as $student) {
        $sid = (int)$student['student_id'];
        // Split full_name into prénom (first word) and nom (rest)
        $fullName = (string)$student['full_name'];
        $nameParts = explode(' ', trim($fullName), 2);
        $prenom = $nameParts[0] ?? '';
        $nom = $nameParts[1] ?? '';

        $row = [
            (string)($student['student_code'] ?? $sid),
            $nom,
            $prenom,
        ];

        foreach ($courses as $course) {
            $cid = (int)$course['course_id'];
            $grade = $gradeMap[$sid][$cid] ?? null;
            $row[] = $grade && $grade['final_score'] !== null ? number_format((float)$grade['final_score'], 2) : '';
        }

        $rows[] = $row;
        $rowHeights[] = 20;
        $rowStyle = array_fill(0, $totalCols, $xlsx->styleCellSmallBold());
        $rowStyle[1] = $xlsx->styleCellSmallBoldLeft();
        $rowStyle[2] = $xlsx->styleCellSmallBoldLeft();
        $styleMap[] = $rowStyle;
    }

    $xlsx->addSheet(
        'Final Grades',
        $rows,
        [
            'colWidths' => $colWidths,
            'rowHeights' => $rowHeights,
            'styleMap' => $styleMap,
            'freezeTopRows' => 7,
        ]
    );

    $fileName = 'Final Grades - All Subjects.xlsx';
    $xlsx->download($fileName);
} catch (Throwable $e) {
    http_response_code(500);
    header('Content-Type: text/plain');
    echo 'Export failed';
}
