<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/http_client.php';
require_once dirname(__DIR__) . '/lib/test_bootstrap.php';

test_with_server_context(function (string $baseUrl, string $dbName, PDO $pdo, array $fx): void {
    echo "[auth_master_csrf_test] Running against {$baseUrl} (db={$dbName})...\n";
    $c = new TestHttpClient($baseUrl);

    // 1. Anonymous requests blocked across both portals + cookie flags + headers + enforced CSP
    $anonPage = $c->get('/dm_portal/index.php');
    test_assert($anonPage['status'] === 302, 'Anon dm_portal/index.php should redirect (302)');
    test_assert(($anonPage['headers']['x-content-type-options'] ?? '') === 'nosniff', 'Missing X-Content-Type-Options: nosniff');
    test_assert(($anonPage['headers']['x-frame-options'] ?? '') === 'DENY', 'Missing X-Frame-Options: DENY');
    test_assert(($anonPage['headers']['referrer-policy'] ?? '') === 'same-origin', 'Missing Referrer-Policy: same-origin');
    test_assert(!empty($anonPage['headers']['content-security-policy']), 'Missing enforced Content-Security-Policy header');
    test_assert(str_contains($anonPage['headers']['content-security-policy'], "'nonce-"), 'CSP should include nonce');

    $hasJestiun = is_dir(PLATFORM_ROOT . '/jestiun_portal');
    $anonApi = $c->get('/dm_portal/php/get_students.php');
    test_assert($anonApi['status'] === 401, "Anon API dm_portal expected 401, got {$anonApi['status']}");
    if ($hasJestiun) {
        $anonApiJ = $c->get('/jestiun_portal/php/get_students.php');
        test_assert($anonApiJ['status'] === 401, "Anon API jestiun_portal expected 401, got {$anonApiJ['status']}");
    }
    echo "  PASS anonymous blocking, security headers, and enforced CSP.\n";

    // 2. Old default master key 'admin11' MUST be rejected
    $rOld = test_login($c, 'test_admin', 'admin11');
    test_assert($rOld['status'] === 401, "Old master key admin11 must return 401, got {$rOld['status']}");
    echo "  PASS legacy admin11 rejected.\n";

    // 3. Session cookie flags check on login page / login
    $rLoginGet = $c->get('/login.php');
    $cookieJoined = strtolower(implode(' | ', $rLoginGet['set_cookies']));
    if ($cookieJoined !== '') {
        test_assert(str_contains($cookieJoined, 'httponly'), 'Session cookie missing HttpOnly flag');
        test_assert(str_contains($cookieJoined, 'samesite=lax'), 'Session cookie missing SameSite=Lax flag');
    }

    // 4. CSRF enforcement on state-changing endpoints (missing / invalid / foreign Origin)
    $rAdmLogin = test_login($c, 'test_admin', $fx['password']);
    test_assert($rAdmLogin['status'] === 200 && !empty($rAdmLogin['json']['success']), 'Admin login failed');
    test_assert(!empty($rAdmLogin['json']['data']['needs_portal_selection']), 'Admin must need portal selection');
    $sel = test_select_portal($c, 1);
    test_assert($sel['status'] === 302, 'Admin select portal 1 expected 302');
    $prof = $c->get('/dm_portal/profile.php');
    test_assert($prof['status'] === 200, 'Admin profile page failed after selecting portal');
    test_assert(str_contains(strtolower($prof['headers']['cache-control'] ?? ''), 'no-store'), 'Authenticated page missing Cache-Control: no-store');

    // Missing CSRF header
    $noCsrf = $c->post('/dm_portal/php/add_student.php', [
        'full_name' => 'CSRF Fail',
        'email' => 'csrffail@test.local',
        'student_code' => 'CSRF1',
        'year_level' => '1',
    ], ['X-CSRF-Token' => '']);
    test_assert($noCsrf['status'] === 403 && ($noCsrf['json']['code'] ?? '') === 'CSRF_FAILED', "Missing CSRF expected 403 CSRF_FAILED, got {$noCsrf['status']}: {$noCsrf['body']}");

    // Foreign Origin
    $badOrigin = $c->post('/dm_portal/php/add_student.php', [
        'full_name' => 'Origin Fail',
        'email' => 'origfail@test.local',
        'student_code' => 'ORIG1',
        'year_level' => '1',
    ], ['Origin' => 'https://evil.example']);
    test_assert($badOrigin['status'] === 403 && ($badOrigin['json']['code'] ?? '') === 'CSRF_FAILED', "Foreign Origin expected 403 CSRF_FAILED, got {$badOrigin['status']}: {$badOrigin['body']}");

    // Logout requires CSRF
    $badLogout = $c->post('/php/auth_logout.php', [], ['X-CSRF-Token' => 'wrong-token']);
    test_assert($badLogout['status'] === 403, 'Logout without valid CSRF should fail 403');
    $okLogout = $c->post('/php/auth_logout.php', []);
    test_assert($okLogout['status'] === 200, 'Valid logout should succeed');
    echo "  PASS CSRF protection, cookie flags, and no-store cache headers.\n";

    // 5. Login rate limit / lockout check on repeated bad attempts
    $c->clearCookies();
    $rlHit = false;
    for ($i = 0; $i < 12; $i++) {
        $resp = test_login($c, 'test_teacher_p1', 'WrongPass_' . $i);
        if ($resp['status'] === 429) {
            $rlHit = true;
            break;
        }
        test_assert($resp['status'] === 401, "Expected 401 before rate limit, got {$resp['status']}");
    }
    test_assert($rlHit, 'Login throttling did not trigger 429 after repeated failures');
    $pdo->exec("DELETE FROM login_attempts WHERE identifier = 'test_teacher_p1' OR ip = INET6_ATON('127.0.0.1')");
    echo "  PASS login rate limiting triggers 429.\n";

    // 6. Master key full lifecycle (password override only — zero role or portal escalation):
    // - disabled user (is_active=0) is still rejected even with master key
    // - student signed in via master key keeps strictly student role & single portal (no select_portal, no admin access)
    // - admin signed in via master key keeps admin capabilities across portals
    // - shows master banner on pages
    // - logs master_login + master_action in security_log without leaking plaintext key
    // - still enforces CSRF and validation
    $c->clearCookies();
    $mkDisabled = test_login($c, 'test_disabled', $fx['master_key']);
    test_assert($mkDisabled['status'] === 401, "Inactive user must remain blocked even with master key, got {$mkDisabled['status']}");

    $mkStud = new TestHttpClient($baseUrl);
    $mkStudLogin = test_login($mkStud, 'test_student_p1', $fx['master_key']);
    test_assert($mkStudLogin['status'] === 200 && !empty($mkStudLogin['json']['data']['is_master']), "Master key login for student failed: {$mkStudLogin['body']}");
    test_assert(($mkStudLogin['json']['data']['role'] ?? '') === 'student', 'Master login on student must preserve student role');
    test_assert(empty($mkStudLogin['json']['data']['needs_portal_selection']), 'Single-portal student via master key must NOT get portal switcher');
    $studPage = $mkStud->get('/dm_portal/students.php');
    test_assert($studPage['status'] === 200 && !str_contains($studPage['body'], 'openCreatePortalBtn'), 'Master login on student must NOT see admin UI');
    test_assert($mkStud->get('/dm_portal/php/admin_users_list.php')['status'] === 403, 'Master login on student must NOT bypass admin API role check');
    test_assert($mkStud->post('/php/create_portal.php', ['portal_name' => 'Esc', 'portal_code' => 'esc_test'])['status'] === 403, 'Master login on student must NOT create portals');
    if ($hasJestiun) {
        test_assert($mkStud->get('/jestiun_portal/php/get_student_dashboard.php')['status'] === 403, 'Master login on student P1 must NOT enter Portal 2');
    }

    // Now test master key on an actual admin account (retains admin role across active portals + audits)
    $mkLogin = test_login($c, 'test_admin', $fx['master_key']);
    test_assert(
        $mkLogin['status'] === 200 && !empty($mkLogin['json']['data']['is_master']),
        "Master key login for admin failed (status={$mkLogin['status']}, body={$mkLogin['body']})"
    );
    test_assert(!empty($mkLogin['json']['data']['needs_portal_selection']), 'Master session on admin must show portal selection');

    $selPage = $c->get('/select_portal.php');
    test_assert(str_contains($selPage['body'], 'dm') && str_contains($selPage['body'], 'jestiun'), 'Master session on admin select_portal should list both portals');

    $targetPortalId = $hasJestiun ? 2 : 1;
    $targetPrefix = $hasJestiun ? '/jestiun_portal' : '/dm_portal';
    $selTarget = test_select_portal($c, $targetPortalId);
    test_assert($selTarget['status'] === 302, "Master session admin select portal {$targetPortalId} failed");

    $pTargetPage = $c->get($targetPrefix . '/admin_panel.php');
    test_assert($pTargetPage['status'] === 200, "Master session on admin could not open {$targetPrefix}/admin_panel.php");
    test_assert(stripos($pTargetPage['body'], 'master') !== false, 'Master session banner missing on portal page');

    // Admin via master key can access admin-only endpoint in target portal
    $pTargetAdminApi = $c->get($targetPrefix . '/php/admin_users_list.php');
    test_assert($pTargetAdminApi['status'] === 200 && !empty($pTargetAdminApi['json']['success']), "Master admin login failed on admin_users_list.php ({$pTargetAdminApi['status']})");

    // Master still blocked by missing CSRF on POST
    $mkNoCsrf = $c->post($targetPrefix . '/php/toggle_qr_attendance.php', ['enabled' => '1'], ['X-CSRF-Token' => 'bad']);
    test_assert($mkNoCsrf['status'] === 403, 'Master key must NOT bypass CSRF check');

    // Valid master state-changing action must write security_log(is_master=1)
    $mkValidPost = $c->post($targetPrefix . '/php/toggle_qr_attendance.php', ['enabled' => '1']);
    test_assert($mkValidPost['status'] === 200, "Master POST toggle_qr_attendance failed ({$mkValidPost['status']})");

    $logs = $pdo->query("SELECT event, is_master, details FROM security_log WHERE is_master = 1 ORDER BY log_id DESC LIMIT 10")->fetchAll();
    $events = array_column($logs, 'event');
    test_assert(in_array('master_login', $events, true), 'security_log missing master_login');
    test_assert(in_array('master_action', $events, true), 'security_log missing master_action');
    foreach ($logs as $lg) {
        test_assert(!str_contains((string)($lg['details'] ?? ''), $fx['master_key']), 'Plaintext master key leaked in security_log!');
    }

    // Verify Activity Monitoring endpoint collects non-admin login_failed, login_success, logout, and page_view
    // and NEVER collects or returns admin activity logs.
    $pdo->exec("DELETE FROM activity_logs WHERE role = 'admin' OR username = 'test_admin'");
    $actClient = new TestHttpClient($baseUrl);
    test_assert(test_login($actClient, 'test_admin', $fx['password'])['status'] === 200, 'Admin activity log test login failed');
    test_assert(test_select_portal($actClient, 1)['status'] === 302, 'Admin select portal 1 for activity logs failed');
    test_assert($actClient->get('/dm_portal/admin_panel.php')['status'] === 200, 'Admin failed to open admin_panel.php');
    $admActivityCount = (int)$pdo->query("SELECT COUNT(*) FROM activity_logs WHERE role = 'admin' OR username = 'test_admin'")->fetchColumn();
    test_assert($admActivityCount === 0, "Admin activity must NOT be collected in activity_logs (found {$admActivityCount})");

    // Trigger a regular non-admin logout on student session so logout appears in activity_logs
    test_assert($mkStud->post('/php/auth_logout.php', [])['status'] === 200, 'Student logout failed');

    // Code-based student username (e.g., MG224553 linked to Mohamed Gamal Ali Hassan) must resolve to first 3 names "Mohamed Gamal Ali"
    $codePassHash = password_hash($fx['password'], PASSWORD_BCRYPT, ['cost' => 10]);
    $pdo->prepare("INSERT INTO students (portal_id, full_name, email, student_code, program, year_level, semester) VALUES (1, 'Mohamed Gamal Ali Hassan', 'mg224553@test.local', 'MG224553', 'Digital Marketing', 1, 1)")->execute();
    $codeStudId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO portal_users (portal_id, username, password_hash, role, student_id, is_active) VALUES (1, 'MG224553', :h, 'student', :s, 1)")->execute([':h' => $codePassHash, ':s' => $codeStudId]);
    $codeUid = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO portal_user_access (user_id, portal_id, student_id) VALUES (:u, 1, :s)")->execute([':u' => $codeUid, ':s' => $codeStudId]);

    $codeClient = new TestHttpClient($baseUrl);
    test_assert(test_login($codeClient, 'MG224553', $fx['password'])['status'] === 200, 'Code student MG224553 login failed');
    test_assert($codeClient->get('/dm_portal/students.php')['status'] === 200, 'Code student failed to open students.php');

    $today = date('Y-m-d');
    $actResp = $actClient->get('/dm_portal/php/get_activity_logs.php?limit=100&dateFrom=' . $today . '&dateTo=' . $today);
    test_assert($actResp['status'] === 200 && !empty($actResp['json']['success']), "get_activity_logs.php failed ({$actResp['status']}): {$actResp['body']}");
    $actRows = $actResp['json']['data'] ?? [];
    $actTypes = array_column($actRows, 'action_type');
    $actRoles = array_column($actRows, 'role');
    test_assert(in_array('login_success', $actTypes, true), 'activity_logs missing login_success');
    test_assert(in_array('login_failed', $actTypes, true), 'activity_logs missing login_failed');
    test_assert(in_array('logout', $actTypes, true), 'activity_logs missing logout');
    test_assert(in_array('page_view', $actTypes, true), 'activity_logs missing page_view');
    test_assert(in_array('student', $actRoles, true), 'activity_logs should include student activity');
    test_assert(!in_array('admin', $actRoles, true), 'activity_logs must NOT return admin rows');

    // Assert MG224553 displays as first 3 names "Mohamed Gamal Ali" with raw_username = "MG224553", and filter matches
    $foundMohamed = false;
    foreach ($actRows as $ar) {
        if ((int)($ar['user_id'] ?? 0) === $codeUid) {
            test_assert(($ar['username'] ?? '') === 'Mohamed Gamal Ali', "Expected code username MG224553 to resolve to 'Mohamed Gamal Ali', got: " . ($ar['username'] ?? ''));
            test_assert(($ar['raw_username'] ?? '') === 'MG224553', "Expected raw_username 'MG224553', got: " . ($ar['raw_username'] ?? ''));
            $foundMohamed = true;
        }
    }
    test_assert($foundMohamed, 'Expected MG224553 student logs resolved as Mohamed Gamal Ali in get_activity_logs.php');
    $searchNameResp = $actClient->get('/dm_portal/php/get_activity_logs.php?username=Mohamed&dateFrom=' . $today . '&dateTo=' . $today);
    test_assert($searchNameResp['status'] === 200 && count($searchNameResp['json']['data'] ?? []) >= 1, 'Filtering activity logs by first name Mohamed should match MG224553 rows');

    foreach ($actRows as $ar) {
        if (str_starts_with((string)($ar['username'] ?? ''), 'test_') || ($ar['raw_username'] ?? '') === 'MG224553') {
            $det = (string)($ar['details'] ?? '');
            test_assert(!str_contains($det, '"session_id"'), 'session_id should not be logged in new activity_logs');
            test_assert(!str_contains($det, $fx['master_key']), 'Master key leaked in activity_logs');
        }
    }
    echo "  PASS master key password-override scoping, activity_logs (admin excluded, code->first name), banner, CSRF, and audit logging.\n";

    // 7. Master key kill switch (MASTER_KEY_ENABLED=false), missing hash, and non-allowed IP
    $masterHash = password_hash($fx['master_key'], PASSWORD_BCRYPT, ['cost' => 10]);
    foreach ([
        'kill switch MASTER_KEY_ENABLED=false' => ['MASTER_KEY_ENABLED' => 'false', 'PLATFORM_MASTER_KEY_HASH' => $masterHash, 'MASTER_KEY_ALLOWED_IPS' => ''],
        'empty hash' => ['MASTER_KEY_ENABLED' => 'true', 'PLATFORM_MASTER_KEY_HASH' => '', 'MASTER_KEY_ALLOWED_IPS' => ''],
        'IP allowlist mismatch' => ['MASTER_KEY_ENABLED' => 'true', 'PLATFORM_MASTER_KEY_HASH' => $masterHash, 'MASTER_KEY_ALLOWED_IPS' => '10.250.250.250'],
    ] as $label => $envOv) {
        $envOv['DB_NAME'] = $dbName;
        $envOv['DMPORTAL_DB'] = $dbName;
        $srv = test_start_server($envOv);
        try {
            $mc = new TestHttpClient($srv['url']);
            $res = test_login($mc, 'test_admin', $fx['master_key']);
            test_assert($res['status'] === 401, "Master key must be refused when {$label}, got {$res['status']}");
        } finally {
            test_stop_server($srv);
        }
    }
    $pdo->exec("DELETE FROM login_attempts WHERE identifier = 'test_admin'");
    echo "  PASS master key kill switch, empty hash guard, and IP restriction.\n";

    echo "[auth_master_csrf_test] ALL PASSED.\n";
});
