<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/http_client.php';
require_once dirname(__DIR__) . '/lib/test_bootstrap.php';

test_with_server_context(function (string $baseUrl, string $dbName, PDO $pdo, array $fx): void {
    echo "[portal_isolation_test] Running against {$baseUrl} (db={$dbName})...\n";

    // 1. Multi-portal teacher gets select_portal.php and can switch between Portal 1 and Portal 2
    //    even via raw HTML <form method="POST"> hidden input without X-CSRF-Token header
    $multi = new TestHttpClient($baseUrl);
    $rMulti = test_login($multi, 'test_teacher_multi', $fx['password']);
    test_assert($rMulti['status'] === 200 && !empty($rMulti['json']['data']['needs_portal_selection']), 'Multi-portal teacher should get portal selection screen');
    $selScreen = $multi->get('/select_portal.php');
    test_assert($selScreen['status'] === 200 && str_contains($selScreen['body'], 'dm') && str_contains($selScreen['body'], 'jestiun'), 'Multi-portal user must see both portals');
    test_assert((bool)preg_match('/<input[^>]+name=["\']csrf_token["\'][^>]+value=["\']([^"\']+)["\']/i', $selScreen['body'], $fm), 'select_portal.php HTML missing embedded hidden csrf_token input');
    $htmlFormToken = html_entity_decode($fm[1], ENT_QUOTES, 'UTF-8');

    $hasJestiun = is_dir(PLATFORM_ROOT . '/jestiun_portal');

    if ($hasJestiun) {
        // Enter Jestiun (Portal 2) via form field (no X-CSRF-Token header), then switch back to DM (Portal 1) using the rendered form token
        $enterP2Form = $multi->post('/select_portal.php', ['portal_id' => '2', 'csrf_token' => $htmlFormToken], ['X-CSRF-Token' => '']);
        test_assert($enterP2Form['status'] === 302, "Form submit select Portal 2 failed ({$enterP2Form['status']}): {$enterP2Form['body']}");
    }
    $enterP1Form = $multi->post('/select_portal.php', ['portal_id' => '1', 'csrf_token' => $htmlFormToken], ['X-CSRF-Token' => '']);
    test_assert($enterP1Form['status'] === 302, "Form submit select Portal 1 failed ({$enterP1Form['status']}): {$enterP1Form['body']}");

    // Select portal 1 -> sees Portal 1 doctor & course, NOT Portal 2
    test_assert(test_select_portal($multi, 1)['status'] === 302, 'Multi teacher failed to select portal 1');
    test_assert($multi->get('/dm_portal/profile.php')['status'] === 200, 'Multi teacher failed to open dm_portal');
    $p1Docs = $multi->get('/dm_portal/php/get_doctors.php');
    test_assert($p1Docs['status'] === 200 && is_array($p1Docs['json']['data'] ?? null), "get_doctors P1 failed ({$p1Docs['status']}): {$p1Docs['body']}");
    $p1DocIds = array_map(fn($d) => (int)$d['doctor_id'], $p1Docs['json']['data']);
    test_assert(in_array($fx['doc1_id'], $p1DocIds, true), 'Portal 1 doctor missing from Portal 1 response');
    test_assert(!in_array($fx['doc2_id'], $p1DocIds, true), 'CROSS-PORTAL LEAK: Portal 2 doctor appeared in Portal 1');

    if ($hasJestiun) {
        // Switch to portal 2 -> sees Portal 2 doctor, NOT Portal 1
        test_assert(test_select_portal($multi, 2)['status'] === 302, 'Multi teacher failed to switch to portal 2');
        test_assert($multi->get('/jestiun_portal/profile.php')['status'] === 200, 'Multi teacher failed to open jestiun_portal');
        $p2Docs = $multi->get('/jestiun_portal/php/get_doctors.php');
        test_assert($p2Docs['status'] === 200, "get_doctors P2 failed ({$p2Docs['status']}): {$p2Docs['body']}");
        $p2DocIds = array_map(fn($d) => (int)$d['doctor_id'], $p2Docs['json']['data'] ?? []);
        test_assert(in_array($fx['doc2_id'], $p2DocIds, true), 'Portal 2 doctor missing from Portal 2 response');
        test_assert(!in_array($fx['doc1_id'], $p2DocIds, true), 'CROSS-PORTAL LEAK: Portal 1 doctor appeared in Portal 2');
    }
    echo "  PASS multi-portal user switching & strict portal data isolation.\n";

    // 2. Single-portal teacher (Portal 1 only): cannot select or enter Portal 2
    $t1 = new TestHttpClient($baseUrl);
    $rt1 = test_login($t1, 'test_teacher_p1', $fx['password']);
    test_assert($rt1['status'] === 200 && empty($rt1['json']['data']['needs_portal_selection']), 'Single-portal user should auto-land without portal selection');
    $forbiddenSelect = test_select_portal($t1, 2);
    test_assert($forbiddenSelect['status'] === 403, "Single-portal P1 user selecting P2 should fail 403, got {$forbiddenSelect['status']}");
    if ($hasJestiun) {
        $forbiddenP2Page = $t1->get('/jestiun_portal/doctor.php');
        test_assert($forbiddenP2Page['status'] === 302, 'Entering portal 2 folder without portal 2 selection should redirect');
        $forbiddenP2Api = $t1->get('/jestiun_portal/php/get_doctors.php');
        test_assert($forbiddenP2Api['status'] === 403, "Calling portal 2 API with portal 1 session must return 403, got {$forbiddenP2Api['status']}");
    }
    echo "  PASS single-portal user auto-landing and Portal 2 lockout.\n";

    // 3. Revoking portal_user_access takes effect immediately on next request
    $pdo->prepare('DELETE FROM portal_user_access WHERE user_id = :u AND portal_id = 1')->execute([':u' => $fx['teacher_p1_uid']]);
    $revokedResp = $t1->get('/dm_portal/php/get_doctors.php');
    test_assert($revokedResp['status'] === 403, "Revoked portal access must deny next request (403), got {$revokedResp['status']}");
    $pdo->prepare('INSERT INTO portal_user_access (user_id, portal_id, doctor_id) VALUES (:u, 1, :d)')->execute([':u' => $fx['teacher_p1_uid'], ':d' => $fx['doc1_id']]);
    echo "  PASS revoking portal_user_access takes immediate effect.\n";

    // 4. Cross-portal IDOR tests as Admin in Portal 1 trying to read/mutate/delete Portal 2 records (and tampering portal_id=2)
    $adm = new TestHttpClient($baseUrl);
    test_assert(test_login($adm, 'test_admin', $fx['password'])['status'] === 200, 'Admin login failed');
    test_assert(test_select_portal($adm, 1)['status'] === 302, 'Admin select portal 1 failed');
    test_assert($adm->get('/dm_portal/admin_panel.php')['status'] === 200, 'Admin failed to open dm_portal');

    // Reads in P1 must exclude P2 student/doctor/course even if portal_id=2 query param is injected
    $sList = $adm->get('/dm_portal/php/get_students.php?portal_id=2');
    test_assert($sList['status'] === 200, 'get_students P1 failed');
    $sIds = array_map(fn($s) => (int)$s['student_id'], $sList['json']['data'] ?? []);
    test_assert(in_array($fx['stud1_id'], $sIds, true), 'P1 student missing from P1');
    test_assert(!in_array($fx['stud2_id'], $sIds, true), 'IDOR LEAK: P2 student returned in P1 via ?portal_id=2');

    // Update/Delete Portal 2 course/student/doctor while in Portal 1 -> 404 (not found in this portal)
    $delP2Course = $adm->post('/dm_portal/php/delete_course.php', ['course_id' => (string)$fx['course2_id'], 'portal_id' => '2']);
    test_assert($delP2Course['status'] === 404, "Deleting P2 course from P1 must return 404, got {$delP2Course['status']}");

    $delP2Student = $adm->post('/dm_portal/php/delete_student.php', ['student_id' => (string)$fx['stud2_id'], 'portal_id' => '2']);
    test_assert($delP2Student['status'] === 404, "Deleting P2 student from P1 must return 404, got {$delP2Student['status']}");

    $delP2Doc = $adm->post('/dm_portal/php/delete_doctor.php', ['doctor_id' => (string)$fx['doc2_id'], 'portal_id' => '2']);
    test_assert($delP2Doc['status'] === 404, "Deleting P2 doctor from P1 must return 404, got {$delP2Doc['status']}");

    // Verify P2 records remain completely untouched in DB
    test_assert((int)$pdo->query('SELECT COUNT(*) FROM courses WHERE course_id = ' . (int)$fx['course2_id'])->fetchColumn() === 1, 'P2 course was deleted!');
    test_assert((int)$pdo->query('SELECT COUNT(*) FROM students WHERE student_id = ' . (int)$fx['stud2_id'])->fetchColumn() === 1, 'P2 student was deleted!');
    test_assert((int)$pdo->query('SELECT COUNT(*) FROM doctors WHERE doctor_id = ' . (int)$fx['doc2_id'])->fetchColumn() === 1, 'P2 doctor was deleted!');

    if ($hasJestiun) {
        // Creating a student while in Portal 2 saves strictly under portal_id=2 (never defaults to 1)
        test_assert(test_select_portal($adm, 2)['status'] === 302, 'Admin switch to P2 failed');
        test_assert($adm->get('/jestiun_portal/admin_students.php')['status'] === 200, 'Admin open P2 admin_students failed');
        $newCode = 'JEST_NEW_' . random_int(1000, 9999);
        $addJ = $adm->post('/jestiun_portal/php/add_student.php', [
            'full_name' => 'TEST_STUDENT_P2_CREATED',
            'email' => strtolower($newCode) . '@test.local',
            'student_code' => $newCode,
            'year_level' => '1',
            'portal_id' => '1', // tamper attempt must be ignored
        ]);
        test_assert($addJ['status'] === 200 && !empty($addJ['json']['success']), 'Adding student in jestiun_portal failed: ' . $addJ['body']);
        $newSid = (int)$addJ['json']['data']['student_id'];
        $savedPid = (int)$pdo->query("SELECT portal_id FROM students WHERE student_id = {$newSid}")->fetchColumn();
        test_assert($savedPid === 2, "Student created in jestiun_portal got portal_id={$savedPid} instead of 2!");
    }
    echo "  PASS cross-portal IDOR blocking and portal_id tamper immunity.\n";

    // 4b. Student schedule slot returns doctor_id + course_id for lecture deep-linking (without cross-portal leak)
    $term1Id = (int)$pdo->query('SELECT term_id FROM terms WHERE portal_id = 1 ORDER BY term_id DESC LIMIT 1')->fetchColumn();
    $pdo->prepare("INSERT INTO weeks (portal_id, term_id, label, start_date, status) VALUES (1, :t, 'W_TEST_P1', CURDATE(), 'active')")->execute([':t' => $term1Id]);
    $wk1Id = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO doctor_schedules (portal_id, week_id, doctor_id, day_of_week, slot_number, course_id, room_code) VALUES (1, :w, :d, 'Sun', 1, :c, '129')")->execute([
        ':w' => $wk1Id, ':d' => $fx['doc1_id'], ':c' => $fx['course1_id'],
    ]);
    $stud1Client = new TestHttpClient($baseUrl);
    test_assert(test_login($stud1Client, 'test_student_p1', $fx['password'])['status'] === 200, 'Student P1 login failed');
    $schedP1 = $stud1Client->get('/dm_portal/php/get_student_schedule.php?program=' . rawurlencode('Digital Marketing') . '&year_level=1&semester=1&week_id=' . $wk1Id . '&term_id=' . $term1Id);
    test_assert($schedP1['status'] === 200 && !empty($schedP1['json']['success']), "get_student_schedule P1 failed: {$schedP1['body']}");
    $sunSlot1 = $schedP1['json']['data']['grid']['Sun']['1'] ?? null;
    test_assert(
        is_array($sunSlot1)
        && (int)($sunSlot1['doctor_id'] ?? 0) === $fx['doc1_id']
        && (int)($sunSlot1['course_id'] ?? 0) === $fx['course1_id'],
        'Student schedule slot missing doctor_id/course_id for lecture deep-link: ' . json_encode($sunSlot1)
    );
    $lecDocs = $stud1Client->get('/dm_portal/php/get_lecture_doctors.php?year_level=1&semester=1&program=' . rawurlencode('Digital Marketing'));
    test_assert($lecDocs['status'] === 200 && count($lecDocs['json']['data'] ?? []) >= 1, 'Student P1 get_lecture_doctors missing scheduled teacher');
    $lecMats = $stud1Client->get('/dm_portal/php/get_lecture_materials.php?course_id=' . $fx['course1_id']);
    test_assert($lecMats['status'] === 200 && !empty($lecMats['json']['success']), "Student P1 get_lecture_materials failed: {$lecMats['body']}");
    // Verify Portal 1 student cannot view Portal 2 schedule/lectures (404 not found in Portal 1, 403 on Portal 2)
    $crossLect = $stud1Client->get('/dm_portal/php/get_lecture_materials.php?course_id=' . $fx['course2_id']);
    test_assert($crossLect['status'] === 404, "Student P1 accessing P2 course_id inside dm_portal must return 404, got {$crossLect['status']}");
    if ($hasJestiun) {
        test_assert($stud1Client->get('/jestiun_portal/php/get_lecture_materials.php?course_id=' . $fx['course2_id'])['status'] === 403, 'Student P1 should be 403 on P2 lecture materials');
    }
    echo "  PASS student schedule slot doctor_id/course_id metadata & lecture deep-link isolation.\n";

    // 5. Admin Create & Edit Portal modals (/php/create_portal.php & /php/update_portal.php) end-to-end test
    $tmpSuffix = random_int(100, 999);
    $tmpCode = 'tmp_ui_' . $tmpSuffix;
    $tmpEditedCode = 'tmp_ed_' . $tmpSuffix;
    $tmpFolder = PLATFORM_ROOT . '/' . $tmpCode . '_portal';
    $tmpEditedFolder = PLATFORM_ROOT . '/' . $tmpEditedCode . '_portal';
    $tmpStorage = STORAGE_ROOT . '/' . $tmpCode;
    $tmpEditedStorage = STORAGE_ROOT . '/' . $tmpEditedCode;
    try {
        // Button + modal visible to admin on select_portal.php & dm_portal/index.php, hidden from management/teacher
        $selAdmPage = $adm->get('/select_portal.php');
        test_assert($selAdmPage['status'] === 200 && str_contains($selAdmPage['body'], 'openCreatePortalBtn'), 'select_portal.php missing + New Portal button for admin');
        test_assert(str_contains($selAdmPage['body'], 'js-edit-portal-btn'), 'select_portal.php missing Edit portal buttons for admin');
        test_assert(test_select_portal($adm, 1)['status'] === 302, 'Admin switch back to portal 1 failed');
        $admDash = $adm->get('/dm_portal/index.php');
        test_assert($admDash['status'] === 200 && str_contains($admDash['body'], 'openCreatePortalBtn'), "Admin dashboard missing + New Portal button (status={$admDash['status']})");
        $mgmtCheck = new TestHttpClient($baseUrl);
        test_assert(test_login($mgmtCheck, 'test_mgmt_p1', $fx['password'])['status'] === 200, 'Mgmt login failed');
        $mgmtDash = $mgmtCheck->get('/dm_portal/index.php');
        test_assert(!str_contains($mgmtDash['body'], 'openCreatePortalBtn'), 'Non-admin manager must not see + New Portal button');

        // Non-admin blocked from /php/create_portal.php & /php/update_portal.php (403)
        $mgmtCreate = $mgmtCheck->post('/php/create_portal.php', ['portal_name' => 'Nope', 'portal_code' => 'nope_' . random_int(10, 99)]);
        test_assert($mgmtCreate['status'] === 403, "Management creating portal must fail 403, got {$mgmtCreate['status']}");
        $mgmtEdit = $mgmtCheck->post('/php/update_portal.php', ['portal_id' => '1', 'portal_name' => 'Nope', 'portal_code' => 'dm', 'is_active' => '1']);
        test_assert($mgmtEdit['status'] === 403, "Management editing portal must fail 403, got {$mgmtEdit['status']}");

        // Admin missing CSRF blocked (403)
        $noCsrfCreate = $adm->post('/php/create_portal.php', ['portal_name' => 'NoCsrf', 'portal_code' => $tmpCode], ['X-CSRF-Token' => '']);
        test_assert($noCsrfCreate['status'] === 403, 'Create portal without CSRF must fail 403');
        $noCsrfEdit = $adm->post('/php/update_portal.php', ['portal_id' => '1', 'portal_name' => 'NoCsrf', 'portal_code' => 'dm', 'is_active' => '1'], ['X-CSRF-Token' => '']);
        test_assert($noCsrfEdit['status'] === 403, 'Update portal without CSRF must fail 403');

        // Admin valid POST clones dm_portal -> <tmpCode>_portal and provisions DB + storage
        $okCreate = $adm->post('/php/create_portal.php', [
            'portal_name' => 'Temp UI Program',
            'portal_code' => $tmpCode,
            'academic_year' => '2026-2027',
        ]);
        test_assert($okCreate['status'] === 200 && !empty($okCreate['json']['success']), "Admin create_portal failed ({$okCreate['status']}): {$okCreate['body']}");
        $newPid = (int)($okCreate['json']['data']['portal_id'] ?? 0);
        test_assert($newPid > 2, "Expected new portal_id > 2, got {$newPid}");
        test_assert(is_dir($tmpFolder) && is_file($tmpFolder . '/portal.json'), 'Cloned portal folder or portal.json missing');
        $meta = json_decode((string)file_get_contents($tmpFolder . '/portal.json'), true);
        test_assert((int)($meta['portal_id'] ?? 0) === $newPid && ($meta['code'] ?? '') === $tmpCode, 'portal.json metadata mismatch');
        test_assert(is_dir($tmpStorage . '/Assignments') && is_dir($tmpStorage . '/Lectures'), 'Storage subfolders missing for new portal');

        // Duplicate portal rejected (409)
        $dupCreate = $adm->post('/php/create_portal.php', ['portal_name' => 'Dup', 'portal_code' => $tmpCode]);
        test_assert($dupCreate['status'] === 409, "Duplicate portal code expected 409, got {$dupCreate['status']}");

        // Admin edits existing portal: rename name, rename code/folder, set inactive then re-enable
        $deactEdit = $adm->post('/php/update_portal.php', [
            'portal_id' => (string)$newPid,
            'portal_name' => 'Renamed Program',
            'portal_code' => $tmpEditedCode,
            'is_active' => '0',
        ]);
        test_assert($deactEdit['status'] === 200 && !empty($deactEdit['json']['success']), "Admin update_portal failed ({$deactEdit['status']}): {$deactEdit['body']}");
        test_assert(!is_dir($tmpFolder) && is_dir($tmpEditedFolder), 'Portal folder was not renamed on code change');
        test_assert(!is_dir($tmpStorage) && is_dir($tmpEditedStorage . '/Assignments'), 'Portal storage folder was not renamed on code change');
        $editedMeta = json_decode((string)file_get_contents($tmpEditedFolder . '/portal.json'), true);
        test_assert(($editedMeta['code'] ?? '') === $tmpEditedCode && ($editedMeta['name'] ?? '') === 'Renamed Program', 'Updated portal.json mismatch');

        // Inactive portal card still appears on select_portal.php for admin (marked Inactive) and cannot be entered directly
        $selAfterDeact = $adm->get('/select_portal.php');
        test_assert(str_contains($selAfterDeact['body'], 'Renamed Program') && str_contains($selAfterDeact['body'], '(Inactive)'), 'Inactive portal card missing from admin switcher');
        test_assert(test_select_portal($adm, $newPid)['status'] === 403, 'Non-master admin must not enter inactive portal');

        // Re-activate edited portal and enter renamed folder cleanly
        $reactEdit = $adm->post('/php/update_portal.php', [
            'portal_id' => (string)$newPid,
            'portal_name' => 'Renamed Program Active',
            'portal_code' => $tmpEditedCode,
            'is_active' => '1',
        ]);
        test_assert($reactEdit['status'] === 200, 'Re-activating portal failed');

        // Admin can switch into newly created & renamed folder & query isolated DB data
        test_assert(test_select_portal($adm, $newPid)['status'] === 302, 'Admin failed to select newly created portal');
        $newDash = $adm->get('/' . $tmpEditedCode . '_portal/index.php');
        test_assert($newDash['status'] === 200, "Failed to open /{$tmpEditedCode}_portal/index.php ({$newDash['status']})");
        $newCourses = $adm->get('/' . $tmpEditedCode . '_portal/php/get_courses.php');
        test_assert($newCourses['status'] === 200 && is_array($newCourses['json']['data'] ?? null) && count($newCourses['json']['data']) === 0, 'New portal courses should start empty and isolated');

        // Delete portal checks: non-admin 403, missing CSRF 403, wrong confirmation 422, valid delete removes DB + folder + storage
        test_assert($mgmtCheck->post('/php/delete_portal.php', ['portal_id' => (string)$newPid, 'confirm_code' => $tmpEditedCode])['status'] === 403, 'Non-admin delete portal must return 403');
        test_assert($adm->post('/php/delete_portal.php', ['portal_id' => (string)$newPid, 'confirm_code' => $tmpEditedCode], ['X-CSRF-Token' => ''])['status'] === 403, 'Delete portal without CSRF must return 403');
        test_assert($adm->post('/php/delete_portal.php', ['portal_id' => (string)$newPid, 'confirm_code' => 'wrong_code'])['status'] === 422, 'Delete portal with mismatched confirmation code must return 422');

        $delRes = $adm->post('/php/delete_portal.php', ['portal_id' => (string)$newPid, 'confirm_code' => $tmpEditedCode]);
        test_assert($delRes['status'] === 200 && !empty($delRes['json']['success']), "Admin delete_portal failed ({$delRes['status']}): {$delRes['body']}");
        test_assert(!is_dir($tmpEditedFolder), 'Deleted portal folder still exists on disk');
        test_assert(!is_dir($tmpEditedStorage), 'Deleted portal storage folder still exists on disk');
        $remPortalCnt = (int)$pdo->query("SELECT COUNT(*) FROM portals WHERE portal_id = {$newPid}")->fetchColumn();
        test_assert($remPortalCnt === 0, 'Deleted portal row still exists in portals table');
        echo "  PASS in-app + New Portal / Edit / Delete Portal modals, folder clone/rename/cleanup, isolation, and duplicate guard.\n";
    } finally {
        $rmTree = static function (string $d) use (&$rmTree): void {
            if (!is_dir($d)) {
                return;
            }
            foreach (scandir($d) ?: [] as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $p = $d . DIRECTORY_SEPARATOR . $item;
                is_dir($p) ? $rmTree($p) : @unlink($p);
            }
            @rmdir($d);
        };
        $rmTree($tmpFolder);
        $rmTree($tmpEditedFolder);
        $rmTree($tmpStorage);
        $rmTree($tmpEditedStorage);
    }

    echo "[portal_isolation_test] ALL PASSED.\n";
});
