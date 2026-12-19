<?php

declare(strict_types=1);

header('Content-Type: application/json');

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_course_hours_helpers.php';

auth_require_roles(['admin', 'management'], true);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed. Use POST.']);
    exit;
}

$weekIdRaw = $_POST['week_id'] ?? '';
$weekId = is_numeric($weekIdRaw) ? (int)$weekIdRaw : 0;

if ($weekId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'week_id is required.']);
    exit;
}

try {
    $pdo = get_pdo();
    $portalId = portal_id();

    // Get week info
    $weekStmt = $pdo->prepare('SELECT week_id, term_id, start_date FROM weeks WHERE portal_id = :pid AND week_id = :id');
    $weekStmt->execute([':pid' => $portalId, ':id' => $weekId]);
    $week = $weekStmt->fetch();
    if (!$week) {
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Week not found.']);
        exit;
    }

    $termId = (int)$week['term_id'];

    // Get doctor availability for this week
    $availStmt = $pdo->prepare('SELECT doctor_id, day_of_week, slot_number FROM doctor_availability WHERE portal_id = :pid AND week_id = :week_id ORDER BY day_of_week, slot_number');
    $availStmt->execute([':pid' => $portalId, ':week_id' => $weekId]);
    $availability = $availStmt->fetchAll();

    // If no availability found, try to get from previous week
    if (empty($availability)) {
        // Find previous week (by start_date)
        $prevWeekStmt = $pdo->prepare('SELECT week_id FROM weeks WHERE portal_id = :pid AND term_id = :term_id AND start_date < :current_start ORDER BY start_date DESC LIMIT 1');
        $prevWeekStmt->execute([':pid' => $portalId, ':term_id' => $termId, ':current_start' => $week['start_date']]);
        $prevWeek = $prevWeekStmt->fetch();
        
        if ($prevWeek) {
            $prevWeekId = (int)$prevWeek['week_id'];
            $availStmt->execute([':pid' => $portalId, ':week_id' => $prevWeekId]);
            $availability = $availStmt->fetchAll();
        }
    }

    // Build availability map: [day][slot] => [doctor_ids]
    $availMap = [];
    foreach ($availability as $row) {
        $day = $row['day_of_week'];
        $slot = (int)$row['slot_number'];
        $doctorId = (int)$row['doctor_id'];
        if (!isset($availMap[$day])) $availMap[$day] = [];
        if (!isset($availMap[$day][$slot])) $availMap[$day][$slot] = [];
        $availMap[$day][$slot][] = $doctorId;
    }
    
    error_log("Week $weekId: Found " . count($availability) . " availability slots, " . count($availMap) . " days with availability");

    // Get all courses in current portal with their hours
    $coursesStmt = $pdo->prepare('SELECT course_id, subject_code, course_name, total_hours, year_level FROM courses WHERE portal_id = :pid');
    $coursesStmt->execute([':pid' => $portalId]);
    $courses = $coursesStmt->fetchAll();

    // Calculate remaining hours for each course (Total - Assigned)
    $courseHours = [];
    foreach ($courses as $course) {
        $courseId = (int)$course['course_id'];
        $totalHours = (float)$course['total_hours'];
        
        // Get assigned hours from doctor_schedules
        $assignedStmt = $pdo->prepare('
            SELECT SUM(1.5) as assigned_hours
            FROM doctor_schedules ds
            JOIN weeks w ON ds.portal_id = :pid_w AND ds.week_id = w.week_id
            WHERE ds.portal_id = :pid_ds AND ds.course_id = :course_id AND w.term_id = :term_id
        ');
        $assignedStmt->execute([':pid_w' => $portalId, ':pid_ds' => $portalId, ':course_id' => $courseId, ':term_id' => $termId]);
        $assignedRow = $assignedStmt->fetch();
        $assignedHours = (float)($assignedRow['assigned_hours'] ?? 0);
        
        $remainingHours = $totalHours - $assignedHours;
        
        $courseHours[$courseId] = [
            'course_id' => $courseId,
            'subject_code' => $course['subject_code'],
            'course_name' => $course['course_name'],
            'year_level' => (int)$course['year_level'],
            'total_hours' => $totalHours,
            'assigned_hours' => $assignedHours,
            'remaining_hours' => $remainingHours
        ];
    }

    // Get course-doctor mappings
    $cdStmt = $pdo->prepare('SELECT course_id, doctor_id FROM course_doctors WHERE portal_id = :pid');
    $cdStmt->execute([':pid' => $portalId]);
    $courseDoctorMap = [];
    while ($row = $cdStmt->fetch()) {
        $cid = (int)$row['course_id'];
        $did = (int)$row['doctor_id'];
        if (!isset($courseDoctorMap[$cid])) $courseDoctorMap[$cid] = [];
        $courseDoctorMap[$cid][] = $did;
    }
    
    error_log("Week $weekId: Found " . count($courseDoctorMap) . " courses with doctor assignments");

    // Get scheduled hours per year so far (from student assignments)
    $yearHoursStmt = $pdo->prepare('
        SELECT s.year_level, SUM(1.5) as scheduled_hours
        FROM doctor_schedules ds
        JOIN weeks w ON ds.portal_id = :pid_w AND ds.week_id = w.week_id
        JOIN student_schedules ss ON ds.portal_id = :pid_ss AND ds.schedule_id = ss.schedule_id
        JOIN students s ON ss.portal_id = :pid_s AND ss.student_id = s.student_id
        WHERE ds.portal_id = :pid_ds AND w.term_id = :term_id
        GROUP BY s.year_level
    ');
    $yearHoursStmt->execute([':pid_w' => $portalId, ':pid_ss' => $portalId, ':pid_s' => $portalId, ':pid_ds' => $portalId, ':term_id' => $termId]);
    $yearHours = [];
    while ($row = $yearHoursStmt->fetch()) {
        $yearHours[(int)$row['year_level']] = (float)$row['scheduled_hours'];
    }
    // Initialize years 1, 2, 3 if not present
    for ($y = 1; $y <= 3; $y++) {
        if (!isset($yearHours[$y])) $yearHours[$y] = 0;
    }

    // Generate schedule
    $schedule = [];
    // Note: doctor_availability table stores day_of_week as uppercase 3-letter codes (MON, TUE, etc.)
    // But doctor_schedules uses title case (Mon, Tue, etc.) - we need to convert
    $days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu'];
    $slots = [1, 2, 3, 4, 5];
    
    $skippedNoAvailability = 0;
    $skippedNoCourse = 0;
    $generated = 0;

    foreach ($days as $day) {
        foreach ($slots as $slot) {
            // Convert to uppercase for availability lookup (doctor_availability uses uppercase)
            $dayUpper = strtoupper($day);
            
            // Check if any doctor is available
            if (!isset($availMap[$dayUpper][$slot]) || empty($availMap[$dayUpper][$slot])) {
                $skippedNoAvailability++;
                continue; // No doctor available, leave empty
            }

            $availableDoctors = $availMap[$dayUpper][$slot];

            // Find courses that can be taught by available doctors
            $candidateCourses = [];
            foreach ($courseHours as $courseId => $courseData) {
                if ($courseData['remaining_hours'] <= 0) continue; // No hours left
                if (!isset($courseDoctorMap[$courseId])) continue; // No doctors assigned

                // Check if any available doctor can teach this course
                $canTeach = false;
                foreach ($availableDoctors as $doctorId) {
                    if (in_array($doctorId, $courseDoctorMap[$courseId])) {
                        $canTeach = true;
                        break;
                    }
                }
                if ($canTeach) {
                    $candidateCourses[] = $courseData;
                }
            }

            if (empty($candidateCourses)) {
                $skippedNoCourse++;
                continue; // No matching course, leave empty
            }

            // Sort by remaining hours (highest first)
            usort($candidateCourses, function($a, $b) {
                return $b['remaining_hours'] <=> $a['remaining_hours'];
            });

            // Get courses with highest remaining hours
            $maxRemaining = $candidateCourses[0]['remaining_hours'];
            $topCourses = array_filter($candidateCourses, function($c) use ($maxRemaining) {
                return $c['remaining_hours'] === $maxRemaining;
            });

            // Pick random if multiple
            $selectedCourse = $topCourses[array_rand($topCourses)];
            $courseId = $selectedCourse['course_id'];

            // Find doctors who can teach this course and are available
            $possibleDoctors = array_intersect($availableDoctors, $courseDoctorMap[$courseId]);
            if (empty($possibleDoctors)) continue;

            // Pick random doctor
            $doctorId = $possibleDoctors[array_rand($possibleDoctors)];

            // Assign to the course's actual year level
            $assignedYear = $selectedCourse['year_level'];
            error_log("Assigning course {$selectedCourse['subject_code']} (year_level={$assignedYear}) to slot $day-$slot");

            // Add to schedule
            $schedule[] = [
                'day' => strtoupper($day), // JS expects uppercase day codes
                'slot' => $slot,
                'course_id' => $courseId,
                'course_code' => $selectedCourse['subject_code'], // Use subject_code but label as course_code for JS compatibility
                'course_name' => $selectedCourse['course_name'],
                'doctor_id' => $doctorId,
                'year' => $assignedYear
            ];

            // Update tracking
            $yearHours[$assignedYear] += 1.5;
            $courseHours[$courseId]['remaining_hours'] -= 1.5;
            $generated++;
        }
    }
    
    error_log("Week $weekId: Generated $generated slots, skipped $skippedNoAvailability (no availability), skipped $skippedNoCourse (no matching course)");

    // Get doctor names for the schedule
    if (!empty($schedule)) {
        $doctorIds = array_unique(array_column($schedule, 'doctor_id'));
        $placeholders = implode(',', array_fill(0, count($doctorIds), '?'));
        $doctorStmt = $pdo->prepare("SELECT doctor_id, full_name FROM doctors WHERE portal_id = ? AND doctor_id IN ($placeholders)");
        $doctorStmt->execute(array_merge([$portalId], array_values($doctorIds)));
        $doctorNames = [];
        while ($row = $doctorStmt->fetch()) {
            $doctorNames[(int)$row['doctor_id']] = $row['full_name'];
        }

        // Add doctor names to schedule
        foreach ($schedule as &$item) {
            $item['doctor_name'] = $doctorNames[$item['doctor_id']] ?? 'Unknown';
        }
    }

    echo json_encode(['success' => true, 'data' => ['schedule' => $schedule]]);

} catch (Throwable $e) {
    error_log("Auto-generate schedule error: " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to generate schedule.']);
}
