<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/http_client.php';
require_once dirname(__DIR__) . '/lib/test_bootstrap.php';

test_with_server_context(function (string $baseUrl, string $dbName, PDO $pdo, array $fx): void {
    echo "[input_upload_sqli_test] Running against {$baseUrl} (db={$dbName})...\n";

    $adm = new TestHttpClient($baseUrl);
    test_assert(test_login($adm, 'test_admin', $fx['password'])['status'] === 200, 'Admin login failed');
    test_assert(test_select_portal($adm, 1)['status'] === 302, 'Admin select portal 1 failed');
    test_assert($adm->get('/dm_portal/admin_panel.php')['status'] === 200, 'Admin open dm_portal failed');

    // 1. Open redirect check on login.php?next=...
    $anon = new TestHttpClient($baseUrl);
    foreach (['https://evil.com', '//evil.com/steal', '/../../etc/passwd', "index.php\r\nLocation: http://evil.com"] as $badNext) {
        $lr = $anon->get('/login.php?next=' . rawurlencode($badNext));
        test_assert($lr['status'] === 200, "GET /login.php failed for bad next={$badNext}");
        test_assert(!str_contains($lr['body'], 'evil.com'), "Open redirect value reflected unsanitized: {$badNext}");
    }
    echo "  PASS open redirect protection on login.php?next=.\n";

    // 2. Email header injection rejection/stripping in email_custom_message.php
    $hdrInj = $adm->post('/dm_portal/php/email_custom_message.php', json_encode([
        'category' => 'teacher',
        'target' => 'single',
        'recipient_id' => $fx['doc1_id'],
        'subject' => "Hello\r\nBcc: attacker@evil.com",
        'body' => 'Test body',
    ]), ['Content-Type' => 'application/json']);
    test_assert($hdrInj['status'] < 500, "email_custom_message returned 500: {$hdrInj['body']}");
    // Direct helper test on platform_clean_email_header (used by _smtp_mailer & email endpoints)
    require_once PLATFORM_ROOT . '/php/_security.php';
    $cleaned = platform_clean_email_header("Hi\r\nBcc: evil@attacker.com\0");
    test_assert(!str_contains($cleaned, "\r") && !str_contains($cleaned, "\n") && !str_contains($cleaned, "\0"), 'Email header cleaner allowed CR/LF/NUL');
    echo "  PASS email header injection stripped.\n";

    // 3. SQLi probes across key endpoints (never 500, never SQL error text)
    $sqliPayloads = ["' OR '1'='1", '"; DROP TABLE students;--', "' UNION SELECT 1,2,3--", '1; SELECT SLEEP(2)--'];
    $getTargets = [
        '/dm_portal/php/get_students.php?search=',
        '/dm_portal/php/get_courses.php?year_level=',
        '/dm_portal/php/get_doctors.php?search=',
        '/dm_portal/php/get_schedule.php?week_id=',
    ];
    if (is_dir(PLATFORM_ROOT . '/jestiun_portal')) {
        $getTargets[] = '/jestiun_portal/php/get_students.php?search=';
    }
    foreach ($getTargets as $ep) {
        foreach ($sqliPayloads as $payload) {
            $r = $adm->get($ep . rawurlencode($payload));
            test_assert($r['status'] < 500, "SQLi probe triggered HTTP {$r['status']} on {$ep}");
            test_assert(
                stripos($r['body'], 'SQLSTATE') === false && stripos($r['body'], 'syntax error') === false,
                "SQL error text leaked on {$ep}: {$r['body']}"
            );
        }
    }
    echo "  PASS SQLi probes across read endpoints (no 500, no SQL error leak).\n";

    // 4. XSS storage & HTML/JSON escaping check
    $xssName = '<script>alert(1)</script><img src=x onerror=alert(2)>';
    $xssCode = 'XSS_' . random_int(1000, 9999);
    $addXss = $adm->post('/dm_portal/php/add_student.php', [
        'full_name' => $xssName,
        'email' => strtolower($xssCode) . '@test.local',
        'student_code' => $xssCode,
        'year_level' => '1',
    ]);
    test_assert($addXss['status'] === 200, 'Adding student with angle brackets failed cleanly');
    $listXss = $adm->get('/dm_portal/php/get_students.php');
    test_assert(str_contains($listXss['headers']['content-type'] ?? '', 'application/json'), 'JSON Content-Type missing');
    // Verify PHP h() escapes properly everywhere
    test_assert(h($xssName) === '&lt;script&gt;alert(1)&lt;/script&gt;&lt;img src=x onerror=alert(2)&gt;', 'h() escaping mismatch');
    echo "  PASS XSS encoding and JSON Content-Type checks.\n";

    // 5. Spreadsheet formula neutralization end-to-end check inside generated XLSX XML
    require_once PLATFORM_ROOT . '/dm_portal/php/_xlsx_writer.php';
    $xlsxWriter = new SimpleXlsxWriter();
    $formulas = ['=CMD|calc', '+1+1', '-2+3', '@SUM(1,1)'];
    $xlsxWriter->addSheet('SecurityTest', [$formulas]);
    $zipBytes = $xlsxWriter->downloadToString('formula_test.xlsx');
    $tmpZip = PLATFORM_ROOT . '/tests/.tmp/formula_test_' . random_int(1000, 9999) . '.xlsx';
    file_put_contents($tmpZip, $zipBytes);
    try {
        $za = new ZipArchive();
        test_assert($za->open($tmpZip) === true, 'Failed to open generated XLSX zip');
        $sheetXml = (string)$za->getFromName('xl/worksheets/sheet1.xml');
        $za->close();
        foreach ($formulas as $formula) {
            $expected = htmlspecialchars("'" . $formula, ENT_QUOTES | ENT_XML1, 'UTF-8');
            test_assert(str_contains($sheetXml, $expected), "Formula cell {$formula} was not neutralized in sheet1.xml");
        }
    } finally {
        @unlink($tmpZip);
    }
    echo "  PASS spreadsheet formula injection neutralization.\n";

    // 6. File upload hardening (reject PHP renamed PNG, double extension shell.php.png, SVG/HTML disguised as PDF)
    $uploadTests = [
        ['evil.php.png', 'image/png', "\x89PNG\r\n\x1a\nfake"],
        ['shell.png', 'image/png', "<?php echo 'pwn'; ?>"],
        ['bad.pdf', 'text/html', '<html><script>alert(1)</script></html>'],
    ];
    foreach ($uploadTests as [$fname, $mime, $bytes]) {
        $uResp = $adm->uploadFile('/dm_portal/php/upload_lecture_material.php', 'file', $fname, $mime, $bytes, [
            'course_id' => (string)$fx['course1_id'],
            'doctor_id' => (string)$fx['doc1_id'],
        ]);
        test_assert(in_array($uResp['status'], [400, 422], true), "Malicious upload {$fname} should be rejected (400/422), got {$uResp['status']}: {$uResp['body']}");
    }
    echo "  PASS malicious upload rejection (PHP payload, double extension, MIME mismatch).\n";

    // 7. Behaviour-change verification:
    // (a) Unknown term_id -> 422
    $badTerm = $adm->get('/dm_portal/php/get_weeks.php?term_id=999999');
    test_assert($badTerm['status'] === 422, "Unknown term_id expected 422, got {$badTerm['status']}: {$badTerm['body']}");

    // (b) Course with evaluation grades -> delete returns 409 CONFLICT
    // Create a temp course + evaluation config + grade in Portal 1
    $pdo->prepare("INSERT INTO courses (portal_id, course_name, subject_code, program, year_level, semester, course_type, total_hours, course_hours, doctor_id) VALUES (1, 'TEST_COURSE_GRADED', 'TCG1', 'Digital Marketing', 1, 1, 'R', 20.00, 20.00, :d)")->execute([':d' => $fx['doc1_id']]);
    $gradedCid = (int)$pdo->lastInsertId();
    $term1Id = (int)$pdo->query('SELECT term_id FROM terms WHERE portal_id = 1 LIMIT 1')->fetchColumn();
    $catKey = (string)$pdo->query('SELECT category_key FROM evaluation_categories WHERE portal_id = 1 LIMIT 1')->fetchColumn();
    $pdo->prepare('INSERT INTO evaluation_configs (portal_id, term_id, course_id, doctor_id) VALUES (1, :t, :c, :d)')->execute([':t' => $term1Id, ':c' => $gradedCid, ':d' => $fx['doc1_id']]);
    $cfgId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO evaluation_config_items (portal_id, config_id, category_key, item_label, weight) VALUES (1, :cfg, :ck, 'Quiz 1', 100.00)")->execute([':cfg' => $cfgId, ':ck' => $catKey]);
    $pdo->prepare('INSERT INTO evaluation_grades (portal_id, term_id, course_id, doctor_id, student_id, attendance_score, final_score) VALUES (1, :t, :c, :d, :s, 10.00, 18.50)')->execute([
        ':t' => $term1Id, ':c' => $gradedCid, ':d' => $fx['doc1_id'], ':s' => $fx['stud1_id'],
    ]);

    $delGradedCourse = $adm->post('/dm_portal/php/delete_course.php', ['course_id' => (string)$gradedCid]);
    test_assert($delGradedCourse['status'] === 409, "Deleting course with evaluation grades expected 409, got {$delGradedCourse['status']}: {$delGradedCourse['body']}");

    // (c) Deleting student cascades their evaluation_grades (use a fresh student so $fx['stud1_id'] stays intact)
    $casCode = 'CAS_' . random_int(1000, 9999);
    $pdo->prepare("INSERT INTO students (portal_id, full_name, email, student_code, program, year_level, semester) VALUES (1, 'TEST_STUDENT_CASCADE', 'cas@test.local', :c, 'Digital Marketing', 1, 1)")->execute([':c' => $casCode]);
    $casStudId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO evaluation_grades (portal_id, term_id, course_id, doctor_id, student_id, attendance_score, final_score) VALUES (1, :t, :c, :d, :s, 10.00, 18.50)')->execute([
        ':t' => $term1Id, ':c' => $gradedCid, ':d' => $fx['doc1_id'], ':s' => $casStudId,
    ]);
    $delStud = $adm->post('/dm_portal/php/delete_student.php', ['student_id' => (string)$casStudId]);
    test_assert($delStud['status'] === 200, "Deleting student failed: {$delStud['body']}");
    $remGrades = (int)$pdo->query("SELECT COUNT(*) FROM evaluation_grades WHERE student_id = {$casStudId}")->fetchColumn();
    test_assert($remGrades === 0, "Student delete did not cascade evaluation_grades ({$remGrades} left)");
    echo "  PASS behaviour changes (422 unknown term, 409 graded course delete, student grade cascade).\n";

    // 8. Role authorization matrix sweep across active portal(s)
    $hasJestiun = is_dir(PLATFORM_ROOT . '/jestiun_portal');
    $studC = new TestHttpClient($baseUrl);
    test_assert(test_login($studC, $hasJestiun ? 'test_student_p2' : 'test_student_p1', $fx['password'])['status'] === 200, 'Student matrix login failed');
    $tC = new TestHttpClient($baseUrl);
    test_assert(test_login($tC, $hasJestiun ? 'test_teacher_p2' : 'test_teacher_p1', $fx['password'])['status'] === 200, 'Teacher matrix login failed');

    if ($hasJestiun) {
        $admP2 = new TestHttpClient($baseUrl);
        test_assert(test_login($admP2, 'test_admin', $fx['password'])['status'] === 200, 'Admin P2 login failed');
        test_assert(test_select_portal($admP2, 2)['status'] === 302, 'Admin select portal 2 failed');
        test_assert($admP2->get('/jestiun_portal/admin_panel.php')['status'] === 200, 'Admin open jestiun_portal failed');

        // Also verify Portal 1 admin gets 403 Portal mismatch if calling Portal 2 API directly
        $mismatch = $adm->get('/jestiun_portal/php/get_courses.php');
        test_assert($mismatch['status'] === 403, "Portal 1 admin session on jestiun_portal should return 403, got {$mismatch['status']}");

        $matrix = [
            ['dm_portal', 'GET', '/dm_portal/php/get_courses.php', 401, null, null, 200],
            ['jestiun_portal', 'GET', '/jestiun_portal/php/get_courses.php', 401, 403, 403, 200],
            ['jestiun_portal', 'GET', '/jestiun_portal/php/admin_users_list.php', 401, 403, 403, 200],
            ['jestiun_portal', 'GET', '/jestiun_portal/php/get_student_dashboard.php', 401, 200, 403, 403],
            ['jestiun_portal', 'GET', '/jestiun_portal/php/get_evaluation_categories.php', 401, 200, 200, 200],
            ['jestiun_portal', 'POST', '/jestiun_portal/php/add_student.php', 401, 403, 403, 400],
        ];
    } else {
        $admP2 = $adm;
        $matrix = [
            ['dm_portal', 'GET', '/dm_portal/php/get_courses.php', 401, 403, 403, 200],
            ['dm_portal', 'GET', '/dm_portal/php/admin_users_list.php', 401, 403, 403, 200],
            ['dm_portal', 'GET', '/dm_portal/php/get_student_dashboard.php', 401, 200, 403, 403],
            ['dm_portal', 'GET', '/dm_portal/php/get_evaluation_categories.php', 401, 200, 200, 200],
            ['dm_portal', 'POST', '/dm_portal/php/add_student.php', 401, 403, 403, 400],
        ];
    }

    // Verify master key on single-portal teacher preserves exact role & portal permissions (no admin escalation)
    $targetPrefix = $hasJestiun ? '/jestiun_portal' : '/dm_portal';
    $mkTeacherUser = $hasJestiun ? 'test_teacher_p2' : 'test_teacher_p1';
    $mkP2 = new TestHttpClient($baseUrl);
    test_assert(test_login($mkP2, $mkTeacherUser, $fx['master_key'])['status'] === 200, "Master login as {$mkTeacherUser} failed");
    test_assert($mkP2->get($targetPrefix . '/doctor.php')['status'] === 200, "Teacher via master key failed to open {$targetPrefix}/doctor.php");
    foreach ([
        ['GET', $targetPrefix . '/php/get_courses.php', 403],
        ['GET', $targetPrefix . '/php/admin_users_list.php', 403],
        ['GET', $targetPrefix . '/php/get_evaluation_categories.php', 200],
        ['POST', $targetPrefix . '/php/add_student.php', 403],
    ] as [$mMethod, $mPath, $mExp]) {
        $mr = $mkP2->request($mMethod, $mPath, $mMethod === 'POST' ? [] : null);
        test_assert($mr['status'] === $mExp, "Master teacher role matrix mismatch on {$mMethod} {$mPath}: expected {$mExp}, got {$mr['status']}");
    }

    // Verify management user with allowed_pages = ['schedule_builder.php', 'attendance.php']
    $pdo->prepare('UPDATE portal_users SET allowed_pages_json = :ap WHERE user_id = :u')
        ->execute([':ap' => json_encode(['schedule_builder.php', 'attendance.php']), ':u' => $fx['mgmt_uid']]);
    $mgmtC = new TestHttpClient($baseUrl);
    test_assert(test_login($mgmtC, 'test_mgmt_p1', $fx['password'])['status'] === 200, 'Mgmt P1 login failed');
    test_assert($mgmtC->get('/dm_portal/schedule_builder.php')['status'] === 200, 'Mgmt failed to open schedule_builder.php');
    foreach ([
        '/dm_portal/php/get_hours_report.php',
        '/dm_portal/php/get_courses.php',
        '/dm_portal/php/get_doctors.php',
        '/dm_portal/php/get_schedule.php',
        '/dm_portal/php/get_attendance_courses.php?year_level=1&week_id=1',
    ] as $allowedEp) {
        $mr = $mgmtC->get($allowedEp);
        test_assert($mr['status'] !== 403 && $mr['status'] < 500, "Allowed-pages management user blocked or errored on {$allowedEp} ({$mr['status']}): {$mr['body']}");
    }
    foreach ([
        ['GET', '/dm_portal/php/admin_users_list.php'],
        ['POST', '/dm_portal/php/add_course.php'],
    ] as [$dMethod, $dPath]) {
        $dr = $mgmtC->request($dMethod, $dPath, $dMethod === 'POST' ? [] : null);
        test_assert($dr['status'] === 403, "Disallowed endpoint {$dPath} must still be 403 for restricted manager, got {$dr['status']}");
    }

    foreach ($matrix as [$portal, $method, $path, $expAnon, $expStud, $expTeach, $expAdm]) {
        $actors = [
            'anon' => [$anon, $expAnon],
            'student' => [$studC, $expStud],
            'teacher' => [$tC, $expTeach],
            'admin' => [$portal === 'dm_portal' ? $adm : $admP2, $expAdm],
        ];
        foreach ($actors as $actorName => [$client, $expected]) {
            if ($expected === null) {
                continue;
            }
            $resp = $client->request($method, $path, $method === 'POST' ? [] : null);
            test_assert(
                $resp['status'] === $expected,
                "AuthZ matrix mismatch for {$actorName} on {$method} {$path}: expected {$expected}, got {$resp['status']} ({$resp['body']})"
            );
        }
    }
    echo "  PASS role authorization matrix across dm_portal and jestiun_portal.\n";

    // 9. Golden-master < 500 regression sweep as admin on dm_portal endpoints from tests/golden/baseline.json
    $admDm = new TestHttpClient($baseUrl);
    test_assert(test_login($admDm, 'test_admin', $fx['password'])['status'] === 200, 'Admin login 2 failed');
    test_assert(test_select_portal($admDm, 1)['status'] === 302, 'Admin select portal 1 failed');
    test_assert($admDm->get('/dm_portal/admin_panel.php')['status'] === 200, 'Admin open dm_portal failed');

    $goldenPath = PLATFORM_ROOT . '/tests/golden/baseline.json';
    $golden = is_file($goldenPath) ? json_decode((string)file_get_contents($goldenPath), true) : null;
    if (is_array($golden)) {
        $checked = 0;
        foreach ($golden as $epPath => $info) {
            $rel = ltrim((string)$epPath, '/');
            if (!str_starts_with($rel, 'php/') || str_starts_with($rel, 'php/auth_') || str_contains($rel, 'easter_egg')) {
                continue;
            }
            $r = $admDm->get('/dm_portal/' . $rel);
            test_assert($r['status'] < 500, "Golden endpoint /dm_portal/{$rel} returned {$r['status']}: {$r['body']}");
            $checked++;
        }
        echo "  PASS golden-master <500 sweep across {$checked} dm_portal endpoints.\n";
    }

    echo "[input_upload_sqli_test] ALL PASSED.\n";
});
