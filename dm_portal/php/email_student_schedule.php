<?php

declare(strict_types=1);

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/_auth.php';
require_once __DIR__ . '/_term_helpers.php';
require_once __DIR__ . '/_xlsx_writer.php';
require_once __DIR__ . '/_doctor_year_colors_helpers.php';
require_once __DIR__ . '/_smtp_mailer.php';

header('Content-Type: application/json');

auth_require_roles(['admin', 'management'], true);

$input = json_decode(file_get_contents('php://input') ?: '{}', true);

$program = trim((string)($input['program'] ?? ''));
$yearLevel = (int)($input['year_level'] ?? 0);
$semester = (int)($input['semester'] ?? 0);
$weekId = (int)($input['week_id'] ?? 0);

if ($program === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'program is required.']);
    exit;
}

if ($yearLevel < 1 || $yearLevel > 3) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'year_level must be 1-3.']);
    exit;
}

if ($semester < 1 || $semester > 2) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'semester must be 1 or 2.']);
    exit;
}

try {
    $pdo = get_pdo();
    $portalId = portal_id();

    error_log("=== EMAIL STUDENT SCHEDULE DEBUG START ===");
    error_log("Program: $program, Year: $yearLevel, Semester: $semester, Week: $weekId");

    $emailStmt = $pdo->prepare(
        'SELECT DISTINCT email FROM students WHERE portal_id = :pid AND program = :program AND year_level = :year_level AND email IS NOT NULL AND TRIM(email) <> "" ORDER BY full_name ASC'
    );
    $emailStmt->execute([':pid' => $portalId, ':program' => $program, ':year_level' => $yearLevel]);
    $emails = array_values(array_filter(array_map('trim', array_column($emailStmt->fetchAll(), 'email'))));

    error_log("Found " . count($emails) . " student emails");
    error_log("Emails: " . json_encode($emails));

    if (empty($emails)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'No student emails found for this year level.']);
        exit;
    }

    // Add admin/management as BCC to improve deliverability
    $adminBcc = ['asmaa.sharif@ufe.edu.eg', 'Sherrost@yahoo.com'];
    
    // Use the same approach as email_custom_message.php (which works!)
    // First email as TO, rest as CC
    $recipient = array_shift($emails);
    $cc = !empty($emails) ? array_values(array_unique($emails)) : [];
    
    error_log("Recipient (TO): $recipient");
    error_log("CC count: " . count($cc));
    error_log("CC list: " . json_encode($cc));
    error_log("Admin BCC: " . json_encode($adminBcc));

    dmportal_ensure_doctor_year_colors_table($pdo);

    if ($weekId <= 0) {
        $termId = dmportal_get_term_id_from_request($pdo, $_GET);
        $stmt = $pdo->prepare("SELECT week_id, label, start_date, end_date, is_ramadan FROM weeks WHERE portal_id = :pid AND (status='active' OR is_ramadan=1) AND term_id = :term_id ORDER BY week_id DESC LIMIT 1");
        $stmt->execute([':pid' => $portalId, ':term_id' => $termId]);
        $wk = $stmt->fetch();
        if (!$wk) {
            http_response_code(400);
            echo json_encode(['success' => false, 'error' => 'No active week for this term.']);
            exit;
        }
        $weekId = (int)$wk['week_id'];
        $weekLabel = dmportal_week_label_with_range($wk, $weekId);
        $isRamadanWeek = (int)($wk['is_ramadan'] ?? 0) === 1;
    } else {
        $termId = dmportal_get_term_id_from_request($pdo, $_GET);
        $wkStmt = $pdo->prepare('SELECT week_id, label, start_date, end_date, is_ramadan FROM weeks WHERE portal_id = :pid AND week_id = :id');
        $wkStmt->execute([':pid' => $portalId, ':id' => $weekId]);
        $wk = $wkStmt->fetch();
        $weekLabel = dmportal_week_label_with_range($wk ?: null, $weekId);
        $isRamadanWeek = ($wk && (int)($wk['is_ramadan'] ?? 0) === 1);
    }

    $days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu'];
    $slots = [1, 2, 3, 4, 5];

    $stmt = $pdo->prepare(
        "SELECT s.day_of_week, s.slot_number, s.room_code, COALESCE(s.extra_minutes,0) AS extra_minutes,
                c.course_name, c.course_type, c.subject_code, c.year_level,
                d.full_name AS doctor_name,
                COALESCE(dyc.color_code, d.color_code) AS color_code
         FROM doctor_schedules s
         JOIN courses c ON c.portal_id = :pid_c AND c.course_id = s.course_id
         JOIN doctors d ON d.portal_id = :pid_d AND d.doctor_id = s.doctor_id
         LEFT JOIN doctor_year_colors dyc
           ON dyc.portal_id = :pid_dyc AND dyc.doctor_id = s.doctor_id AND dyc.year_level = c.year_level
         LEFT JOIN doctor_week_cancellations x
           ON x.portal_id = :pid_x AND x.week_id = s.week_id AND x.doctor_id = s.doctor_id AND x.day_of_week = s.day_of_week
         LEFT JOIN doctor_slot_cancellations xs
           ON xs.portal_id = :pid_xs AND xs.week_id = s.week_id AND xs.doctor_id = s.doctor_id AND xs.day_of_week = s.day_of_week AND xs.slot_number = s.slot_number
         WHERE s.portal_id = :pid_s
           AND s.week_id = :week_id
           AND x.cancellation_id IS NULL
           AND xs.slot_cancellation_id IS NULL
           AND s.counts_towards_hours = 1
           AND c.program = :program
           AND c.year_level = :year_level
           AND c.semester = :semester"
    );
    $stmt->execute([
        ':pid_c' => $portalId,
        ':pid_d' => $portalId,
        ':pid_dyc' => $portalId,
        ':pid_x' => $portalId,
        ':pid_xs' => $portalId,
        ':pid_s' => $portalId,
        ':week_id' => $weekId,
        ':program' => $program,
        ':year_level' => $yearLevel,
        ':semester' => $semester,
    ]);
    $rows = $stmt->fetchAll();

    $grid = [];
    foreach ($rows as $r) {
        $day = (string)$r['day_of_week'];
        $slot = (int)$r['slot_number'];
        if (!isset($grid[$day])) $grid[$day] = [];
        if (!isset($grid[$day][$slot])) {
            $grid[$day][$slot] = $r;
        } else {
            $grid[$day][$slot] = [
                'course_name' => 'Multiple',
                'course_type' => 'R',
                'subject_code' => '',
                'doctor_name' => '',
                'color_code' => '#999999',
                'year_level' => $yearLevel,
                'room_code' => null,
                'extra_minutes' => 0,
            ];
        }
    }

    $xlsx = new SimpleXlsxWriter();
    $title = "Student Schedule - {$program} - Year {$yearLevel} - Sem {$semester} - {$weekLabel}";

    $dataRows = [];
    $styleMap = [];

    $dataRows[] = [$title, '', '', '', '', ''];
    $styleMap[] = [0 => $xlsx->styleTitle()];

    $hdr = array_merge(['Time'], $days);
    $dataRows[] = $hdr;
    $styleMap[] = array_fill(0, count($hdr), $xlsx->styleHeader());

    foreach ($slots as $slot) {
        $slotLabel = $isRamadanWeek
            ? match ($slot) {
                1 => '8:30 AM–9:40 AM',
                2 => '9:45 AM–10:55 AM',
                3 => '11:00 AM–12:10 PM',
                4 => '12:10 PM–1:20 PM',
                5 => '1:20 PM–2:30 PM',
                default => 'Time',
            }
            : match ($slot) {
                1 => '8:30 AM–10:00 AM',
                2 => '10:10 AM–11:30 AM',
                3 => '11:40 AM–1:00 PM',
                4 => '1:10 PM–2:40 PM',
                5 => '2:50 PM–4:20 PM',
                default => 'Time',
            };

        $row = [$slotLabel];
        $rowStyles = [0 => $xlsx->styleSlot()];

        foreach ($days as $d) {
            $isStripeRow = ($slot % 2 === 0);
            $text = '';
            $style = $isStripeRow ? $xlsx->styleStripe() : $xlsx->styleCell();

            if (isset($grid[$d][$slot])) {
                $r = $grid[$d][$slot];
                $text = (string)$r['course_name'];

                $courseType = (string)($r['course_type'] ?? '');
                $subjectCode = (string)($r['subject_code'] ?? '');
                $label = trim($courseType . ($subjectCode !== '' ? (' ' . $subjectCode) : ''));
                if ($label !== '') $text .= "\n" . $label;

                $extra = (int)($r['extra_minutes'] ?? 0);
                if ($extra > 0) $text .= "\n+" . $extra . "m";

                $room = (string)($r['room_code'] ?? '');
                if ($room !== '') $text .= "\nRoom: " . $room;

                if (!empty($r['doctor_name'])) {
                    $text .= "\n" . (string)$r['doctor_name'];
                }

                $hex = strtoupper(ltrim((string)($r['color_code'] ?? '#999999'), '#'));
                $style = $xlsx->styleLectureFill(XlsxColor::pastelize($hex, 0.85));
            }

            $row[] = $text;
            $rowStyles[] = $style;
        }

        $dataRows[] = $row;
        $styleMap[] = $rowStyles;
    }

    $xlsx->addSheet(
        'Student Schedule',
        $dataRows,
        [
            'colWidths' => [0 => 28, 1 => 42, 2 => 42, 3 => 42, 4 => 42, 5 => 42],
            'rowHeights' => [0 => 28, 1 => 24],
            'merges' => ['A1:F1'],
            'styleMap' => $styleMap,
        ]
    );

    $fileName = preg_replace('/[^a-zA-Z0-9\-_ ]+/', '', $program) . " Year {$yearLevel} Sem {$semester} - {$weekLabel}.xlsx";
    $xlsxBytes = $xlsx->downloadToString($fileName);

    $weekTypePrefix = $isRamadanWeek ? 'Ramadan ' : '';
    $subject = "{$weekTypePrefix}Student Schedule - Year {$yearLevel} - Sem {$semester} - {$weekLabel}";
    $body = "Dear Students,\n\nPlease find attached the " . ($isRamadanWeek ? 'Ramadan ' : '') . "schedule for {$program} (Year {$yearLevel}, Semester {$semester}) for {$weekLabel}." .
        "\n\nIf you have any questions or require clarification, please contact the Academic Office." .
        "\n\nKind regards,\n" . portal_name() . " Portal";

    error_log("Subject: $subject");
    error_log("Attempting to send email via SMTP...");

    $mailer = new DmportalSmtpMailer();
    
    try {
        $mailer->send(
            $recipient,
            $subject,
            $body,
            [[
            'name' => $fileName,
            'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'data' => $xlsxBytes,
        ]],
        $cc, // Use CC like the working email_custom_message.php does
        $adminBcc // Add admins as BCC
    );
    
        error_log("Email sent successfully via SMTP");
        error_log("=== EMAIL STUDENT SCHEDULE DEBUG END (SUCCESS) ===");
    } catch (Throwable $emailError) {
        error_log("SMTP send failed: " . $emailError->getMessage());
        error_log("=== EMAIL STUDENT SCHEDULE DEBUG END (SMTP ERROR) ===");
        throw $emailError;
    }

    echo json_encode(['success' => true]);
} catch (Throwable $e) {
    error_log("Overall error: " . $e->getMessage());
    error_log("=== EMAIL STUDENT SCHEDULE DEBUG END (GENERAL ERROR) ===");
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to email student schedule.']);
}
