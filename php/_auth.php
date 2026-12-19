<?php

declare(strict_types=1);

if (!defined('PLATFORM_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

function auth_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $sessDir = STORAGE_ROOT . '/sessions';
    if (is_dir($sessDir) || @mkdir($sessDir, 0700, true)) {
        @ini_set('session.save_path', $sessDir);
    }
    @ini_set('session.use_strict_mode', '1');
    @ini_set('session.use_only_cookies', '1');
    @ini_set('session.cookie_httponly', '1');

    $isSecure = platform_is_https();
    $absTtl = max(300, (int)dmportal_env('SESSION_ABS_TTL', '28800'));

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $isSecure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    $now = time();
    $idleTtl = max(300, (int)dmportal_env('SESSION_IDLE_TTL', '7200'));

    if (!empty($_SESSION['portal_user'])) {
        $startedAt = (int)($_SESSION['auth_started_at'] ?? $now);
        $lastSeen = (int)($_SESSION['auth_last_seen'] ?? $now);
        $isMaster = !empty($_SESSION['portal_user']['is_master']);
        $masterTtl = max(60, (int)dmportal_env('MASTER_SESSION_TTL', '3600'));

        if (($now - $startedAt) > $absTtl || ($now - $lastSeen) > $idleTtl) {
            auth_destroy_session();
            session_start();
            return;
        }
        if ($isMaster && ($now - $startedAt) > $masterTtl) {
            auth_destroy_session();
            session_start();
            return;
        }
        $_SESSION['auth_last_seen'] = $now;
    }
}

function auth_destroy_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $p['path'] ?: '/',
            'domain' => $p['domain'] ?: '',
            'secure' => (bool)$p['secure'],
            'httponly' => (bool)$p['httponly'],
            'samesite' => $p['samesite'] ?: 'Lax',
        ]);
    }
    session_destroy();
}

function auth_sanitize_next(string $next, string $default = 'index.php'): string
{
    $next = trim($next);
    if ($next === '') {
        return $default;
    }
    $next = str_replace('\\', '/', $next);
    if (str_contains($next, "\r") || str_contains($next, "\n") || str_contains($next, "\0")) {
        return $default;
    }
    $parts = parse_url($next);
    if ($parts === false || isset($parts['scheme']) || isset($parts['host'])) {
        return $default;
    }
    $path = (string)($parts['path'] ?? '');
    if ($path === '' || str_starts_with($path, '//')) {
        return $default;
    }
    if (preg_match('#(^|/)\.\.(?:/|$)#', $path)) {
        return $default;
    }
    if (!preg_match('#^[A-Za-z0-9_./-]+$#', $path)) {
        return $default;
    }
    $safe = $path;
    if (isset($parts['query']) && $parts['query'] !== '') {
        $safe .= '?' . $parts['query'];
    }
    return $safe;
}

function is_master(): bool
{
    auth_session_start();
    $u = $_SESSION['portal_user'] ?? null;
    if (!is_array($u) || empty($u['is_master'])) {
        return false;
    }
    $mkEnabled = strtolower(trim((string)dmportal_env('MASTER_KEY_ENABLED', 'true')));
    if ($mkEnabled === 'false' || $mkEnabled === '0') {
        return false;
    }
    $startedAt = (int)($_SESSION['auth_started_at'] ?? 0);
    $masterTtl = max(60, (int)dmportal_env('MASTER_SESSION_TTL', '3600'));
    if ($startedAt <= 0 || (time() - $startedAt) > $masterTtl) {
        return false;
    }
    return true;
}

/**
 * @return array{user_id:int,username:string,role:string,doctor_id:int|null,student_id:int|null,allowed_pages:array<string>|null,is_master:bool}|null
 */
function auth_current_user(): ?array
{
    auth_session_start();
    $u = $_SESSION['portal_user'] ?? null;
    if (!is_array($u)) {
        return null;
    }
    return [
        'user_id' => (int)($u['user_id'] ?? 0),
        'username' => (string)($u['username'] ?? ''),
        'role' => (string)($u['role'] ?? ''),
        'doctor_id' => array_key_exists('doctor_id', $u) && $u['doctor_id'] !== null ? (int)$u['doctor_id'] : null,
        'student_id' => array_key_exists('student_id', $u) && $u['student_id'] !== null ? (int)$u['student_id'] : null,
        'allowed_pages' => isset($u['allowed_pages']) && is_array($u['allowed_pages']) ? $u['allowed_pages'] : null,
        'is_master' => is_master(),
    ];
}

/**
 * Resolve all active portals accessible by a user.
 *
 * @return list<array{portal_id:int,portal_code:string,portal_name:string,is_active:int,doctor_id:int|null,student_id:int|null}>
 */
function auth_get_accessible_portals(PDO $pdo, array $user, bool $masterSession = false): array
{
    if ($pdo instanceof PortalPDO) {
        $pdo->setGuardPaused(true);
    }
    try {
        // Fallback during Phase 1 before portals / portal_user_access exist in source DB
        $chk = $pdo->query("SHOW TABLES LIKE 'portals'");
        if (!$chk || $chk->rowCount() === 0) {
            return [[
                'portal_id' => 1,
                'portal_code' => 'dm',
                'portal_name' => 'Digital Marketing',
                'is_active' => 1,
                'doctor_id' => $user['doctor_id'] ?? null,
                'student_id' => $user['student_id'] ?? null,
            ]];
        }

        // Master key acts as password override only — never grants extra portals
        if (($user['role'] ?? '') === 'admin') {
            $st = $pdo->query('SELECT portal_id, portal_code, portal_name, is_active FROM portals WHERE is_active = 1 ORDER BY portal_id ASC');
            $rows = $st->fetchAll();
            return array_map(fn($r) => [
                'portal_id' => (int)$r['portal_id'],
                'portal_code' => (string)$r['portal_code'],
                'portal_name' => (string)$r['portal_name'],
                'is_active' => (int)$r['is_active'],
                'doctor_id' => null,
                'student_id' => null,
            ], $rows);
        }

        $st = $pdo->prepare(
            'SELECT p.portal_id, p.portal_code, p.portal_name, p.is_active, pua.doctor_id, pua.student_id '
            . 'FROM portal_user_access pua '
            . 'JOIN portals p ON p.portal_id = pua.portal_id '
            . 'WHERE pua.user_id = :uid AND p.is_active = 1 '
            . 'ORDER BY p.portal_id ASC'
        );
        $st->execute([':uid' => (int)($user['user_id'] ?? 0)]);
        $rows = $st->fetchAll();
        return array_map(fn($r) => [
            'portal_id' => (int)$r['portal_id'],
            'portal_code' => (string)$r['portal_code'],
            'portal_name' => (string)$r['portal_name'],
            'is_active' => (int)$r['is_active'],
            'doctor_id' => $r['doctor_id'] !== null ? (int)$r['doctor_id'] : null,
            'student_id' => $r['student_id'] !== null ? (int)$r['student_id'] : null,
        ], $rows);
    } finally {
        if ($pdo instanceof PortalPDO) {
            $pdo->setGuardPaused(false);
        }
    }
}

/**
 * Re-validates active account, portal status, and portal membership on every portal request.
 */
function auth_require_portal_match(bool $json = false): void
{
    $currentPid = portal_id();
    if ($currentPid <= 0) {
        return;
    }

    // Allow anonymous student_qr_attendance.php? Wait: student_qr_attendance.php checks student login itself and redirects to login.php?next=...
    $u = auth_current_user();
    if (!$u) {
        if ($json) {
            platform_json_error(401, 'UNAUTHENTICATED', 'Not authenticated.');
        }
        $next = auth_sanitize_next((string)($_SERVER['REQUEST_URI'] ?? portal_url('index.php')), portal_url('index.php'));
        header('Location: ' . base_url('login.php?next=' . rawurlencode($next)), true, 302);
        exit;
    }

    $master = is_master();
    $selectedPid = (int)($_SESSION['selected_portal_id'] ?? 0);

    // Master session can enter any portal; auto-select if entering directly or require selection if 0
    if ($selectedPid !== $currentPid) {
        if ($json) {
            platform_json_error(403, 'PERMISSION_DENIED', 'Portal mismatch. Please select the portal first.');
        }
        header('Location: ' . base_url('select_portal.php'), true, 302);
        exit;
    }

    try {
        $pdo = get_pdo();
        if ($pdo instanceof PortalPDO) {
            $pdo->setGuardPaused(true);
        }

        // Re-validate user active status
        $stU = $pdo->prepare('SELECT role, is_active FROM portal_users WHERE user_id = :uid LIMIT 1');
        $stU->execute([':uid' => (int)$u['user_id']]);
        $uRow = $stU->fetch();
        if (!$uRow || (int)$uRow['is_active'] !== 1) {
            auth_destroy_session();
            if ($json) {
                platform_json_error(401, 'UNAUTHENTICATED', 'Account inactive or not found.');
            }
            header('Location: ' . base_url('login.php'), true, 302);
            exit;
        }

        // Re-validate portal active + access
        $chkP = $pdo->query("SHOW TABLES LIKE 'portals'");
        if ($chkP && $chkP->rowCount() > 0) {
            $stP = $pdo->prepare('SELECT is_active FROM portals WHERE portal_id = :pid LIMIT 1');
            $stP->execute([':pid' => $currentPid]);
            $pRow = $stP->fetch();
            if (!$pRow || (int)$pRow['is_active'] !== 1) {
                if ($json) {
                    platform_json_error(403, 'PERMISSION_DENIED', 'Portal is inactive or does not exist.');
                }
                header('Location: ' . base_url('select_portal.php'), true, 302);
                exit;
            }

            if ((string)$uRow['role'] !== 'admin') {
                $stAcc = $pdo->prepare('SELECT doctor_id, student_id FROM portal_user_access WHERE user_id = :uid AND portal_id = :pid LIMIT 1');
                $stAcc->execute([':uid' => (int)$u['user_id'], ':pid' => $currentPid]);
                $acc = $stAcc->fetch();
                if (!$acc) {
                    if ($json) {
                        platform_json_error(403, 'PERMISSION_DENIED', 'Access to this portal has been revoked.');
                    }
                    unset($_SESSION['selected_portal_id']);
                    header('Location: ' . base_url('select_portal.php'), true, 302);
                    exit;
                }
                // Keep portal-specific doctor_id / student_id synchronized in session
                $_SESSION['portal_user']['doctor_id'] = $acc['doctor_id'] !== null ? (int)$acc['doctor_id'] : null;
                $_SESSION['portal_user']['student_id'] = $acc['student_id'] !== null ? (int)$acc['student_id'] : null;
            }
        }

        // Audit every state-changing request inside a master session
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($master && !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
            platform_security_log($pdo, 'master_action', (int)$u['user_id'], $currentPid, true, [
                'method' => $method,
                'script' => $script,
            ]);
        }
    } finally {
        if (isset($pdo) && $pdo instanceof PortalPDO) {
            $pdo->setGuardPaused(false);
        }
    }
}

function auth_require_login(bool $json = false): void
{
    $u = auth_current_user();
    if ($u) {
        return;
    }
    if ($json) {
        platform_json_error(401, 'UNAUTHENTICATED', 'Not authenticated.');
    }
    $next = auth_sanitize_next((string)($_SERVER['REQUEST_URI'] ?? base_url('index.php')), base_url('index.php'));
    header('Location: ' . base_url('login.php?next=' . rawurlencode($next)), true, 302);
    exit;
}

function auth_render_forbidden_page(string $message = 'Forbidden'): void
{
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    $msg = h($message);
    $u = auth_current_user();
    $homeHref = $u ? auth_nav_home_href() : base_url('login.php');
    $homeEsc = h($homeHref);
    $loginUrl = h(base_url('login.php'));
    $logoutApi = h(base_url('php/auth_logout.php'));
    $csrf = h(platform_csrf_token());
    $nonce = h(platform_csp_nonce());

    echo "<!doctype html>\n<html lang=\"en\"><head>\n<meta charset=\"utf-8\" />\n<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\" />\n";
    echo "<meta name=\"csrf-token\" content=\"{$csrf}\" />\n";
    echo "<title>Forbidden</title>\n";
    echo "<style>body{font-family:system-ui,Segoe UI,Arial,sans-serif;margin:0;background:#0b1220;color:#e8eefc;}main{max-width:720px;margin:10vh auto;padding:24px;}h1{margin:0 0 10px 0;font-size:26px;}p{color:rgba(232,238,252,.85);line-height:1.5}.hint{margin-top:14px;color:rgba(232,238,252,.7);font-size:14px;padding:10px 12px;border:1px solid rgba(232,238,252,.15);border-radius:10px;background:rgba(255,255,255,.03);}a{color:#9bd3ff}</style>\n";
    echo "</head><body>\n<main>\n<h1>Forbidden</h1>\n<p>{$msg}</p>\n";
    if ($u) {
        echo "<p><a href=\"{$homeEsc}\">Go to my home</a></p>\n";
    }
    echo "<div class=\"hint\">Failsafe: type <strong>010101</strong> to logout and go back to <a href=\"{$loginUrl}\">Login</a>.</div>\n</main>\n";
    echo "<script nonce=\"{$nonce}\">(function(){var buf='',t=null;function reset(){buf='';if(t)clearTimeout(t);t=null;}function ign(el){if(!el)return false;var tag=(el.tagName||'').toUpperCase();return tag==='INPUT'||tag==='TEXTAREA'||tag==='SELECT'||el.isContentEditable;}function go(){reset();var fd=new FormData();fd.append('csrf_token',document.querySelector('meta[name=\"csrf-token\"]')?.content||'');fetch(" . json_encode($logoutApi) . ",{method:'POST',body:fd,credentials:'same-origin'}).finally(function(){window.location.href=" . json_encode($loginUrl) . ";});}window.addEventListener('keydown',function(e){if(ign(e.target))return;if(!/^[0-9]$/.test(e.key))return;buf+=e.key;if(buf.length>6)buf=buf.slice(-6);if(t)clearTimeout(t);t=setTimeout(reset,2000);if(buf==='010101')go();});})();</script>\n";
    echo "</body></html>";
    exit;
}

/**
 * Deny-by-default map of portal PHP endpoint basename -> allowed page keys.
 * '__auth__' means any authenticated user in the portal.
 * '__public__' means unauthenticated access allowed (token-verified).
 *
 * @return array<string, list<string>>
 */
function auth_endpoint_page_map(): array
{
    return [
        // Common authenticated metadata / session / profile
        'auth_me.php' => ['__auth__'],
        'auth_logout.php' => ['__auth__'],
        'auth_change_password.php' => ['profile.php', '__auth__'],
        'get_current_user.php' => ['__auth__'],
        'get_disabled_pages.php' => ['__auth__'],
        'get_terms.php' => ['__auth__'],
        'get_weeks.php' => ['__auth__'],
        'get_academic_years.php' => ['__auth__'],
        'get_current_slot.php' => ['__auth__'],

        // Public token-verified QR submit
        'student_submit_qr_attendance.php' => ['__public__'],

        // Dashboard & Reports
        'get_master_list.php' => ['index.php', 'admin_panel.php'],
        'get_doctor_type_hours_summary.php' => ['index.php'],
        'get_missionnaire_hours_pie.php' => ['index.php', 'admin_courses.php'],
        'get_reports.php' => ['index.php', 'hours_report.php'],
        'get_hours_report.php' => ['hours_report.php', 'hours_report_detail.php', 'schedule_builder.php'],
        'get_hours_report_semester_summary.php' => ['hours_report.php', 'hours_report_detail.php'],
        'export_hours_report_summary_xls.php' => ['hours_report.php', 'hours_report_detail.php'],
        'export_hours_report_detail_xls.php' => ['hours_report_detail.php'],
        'export_hours_report_custom_xls.php' => ['hours_report.php', 'hours_report_detail.php'],

        // Courses
        'get_courses.php' => ['admin_courses.php', 'schedule_builder.php', 'index.php', 'lectures.php', 'assignments.php', 'evaluation.php', 'attendance.php', 'admin_panel.php', 'hours_report.php'],
        'get_course_teachers.php' => ['admin_courses.php', 'schedule_builder.php', 'evaluation.php'],
        'get_course_doctor_hours.php' => ['admin_courses.php', 'schedule_builder.php'],
        'add_course.php' => ['admin_courses.php'],
        'add_course_simple.php' => ['admin_courses.php'],
        'update_course.php' => ['admin_courses.php'],
        'delete_course.php' => ['admin_courses.php'],
        'set_course_doctors.php' => ['admin_courses.php'],
        'set_course_doctor_hours.php' => ['admin_courses.php'],
        'export_program_catalog_xls.php' => ['admin_courses.php', 'admin_panel.php'],

        // Doctors & Availability & Unavailability
        'get_doctors.php' => ['admin_doctors.php', 'schedule_builder.php', 'availability.php', 'doctor.php', 'attendance.php', 'evaluation.php', 'admin_panel.php', 'admin_courses.php', 'hours_report.php', 'hours_report_detail.php'],
        'add_doctor.php' => ['admin_doctors.php'],
        'update_doctor.php' => ['admin_doctors.php'],
        'delete_doctor.php' => ['admin_doctors.php'],
        'get_doctor_courses.php' => ['doctor.php', 'admin_doctors.php', 'schedule_builder.php', 'attendance.php', 'lectures.php', 'assignments.php'],
        'get_doctor_year_colors.php' => ['admin_doctors.php', 'schedule_builder.php', 'doctor.php'],
        'set_doctor_year_colors.php' => ['admin_doctors.php'],
        'get_doctor_availability.php' => ['availability.php', 'schedule_builder.php'],
        'set_doctor_availability.php' => ['availability.php'],
        'copy_week_availability.php' => ['availability.php', 'schedule_builder.php'],
        'get_unavailability.php' => ['availability.php', 'schedule_builder.php', 'doctor.php'],
        'add_unavailability.php' => ['availability.php', 'schedule_builder.php'],
        'add_unavailability_slot.php' => ['availability.php'],
        'delete_unavailability.php' => ['availability.php', 'schedule_builder.php'],

        // Students
        'get_students.php' => ['admin_students.php', 'students.php', 'attendance.php', 'evaluation.php', 'admin_panel.php', 'hours_report.php'],
        'get_students_by_year.php' => ['admin_students.php', 'students.php', 'attendance.php', 'evaluation.php', 'admin_panel.php'],
        'add_student.php' => ['admin_students.php'],
        'update_student.php' => ['admin_students.php'],
        'delete_student.php' => ['admin_students.php'],
        'export_students_excel.php' => ['admin_students.php'],
        'get_student_dashboard.php' => ['student_dashboard.php'],
        'get_student_profile.php' => ['student_dashboard.php', 'profile.php'],
        'get_student_schedule.php' => ['students.php', 'student_dashboard.php', 'schedule_builder.php'],
        'export_student_schedule_xls.php' => ['students.php'],

        // Schedule builder & Weeks
        'get_schedule.php' => ['schedule_builder.php', 'doctor.php', 'attendance.php', 'students.php'],
        'manage_schedule.php' => ['schedule_builder.php'],
        'check_slot_conflict.php' => ['schedule_builder.php'],
        'clone_week.php' => ['schedule_builder.php'],
        'start_week.php' => ['schedule_builder.php'],
        'stop_week.php' => ['schedule_builder.php'],
        'delete_week.php' => ['schedule_builder.php'],
        'set_week_type.php' => ['schedule_builder.php'],
        'auto_generate_prep_schedule.php' => ['schedule_builder.php'],
        'set_doctor_cancellation.php' => ['schedule_builder.php'],
        'clear_doctor_cancellation.php' => ['schedule_builder.php'],
        'set_doctor_slot_cancellation.php' => ['schedule_builder.php'],
        'clear_doctor_slot_cancellation.php' => ['schedule_builder.php'],
        'export_doctor_week_xls.php' => ['schedule_builder.php', 'doctor.php'],
        'export_all_doctors_week_xls.php' => ['schedule_builder.php'],
        'export_prep_weeks_xls.php' => ['schedule_builder.php'],
        'export_teacher_schedules_excel.php' => ['schedule_builder.php', 'admin_panel.php'],

        // Attendance & QR
        'get_attendance.php' => ['attendance.php'],
        'get_attendance_courses.php' => ['attendance.php', 'attendance_report.php'],
        'get_attendance_grid.php' => ['attendance.php'],
        'set_attendance.php' => ['attendance.php'],
        'copy_attendance_next_lecture.php' => ['attendance.php'],
        'export_attendance_xls.php' => ['attendance.php', 'attendance_report.php'],
        'get_attendance_reports_summary.php' => ['attendance_report.php', 'hours_report.php'],
        'get_attendance_tracking_report.php' => ['attendance_report.php', 'admin_panel.php'],
        'export_attendance_summary.php' => ['attendance_report.php', 'admin_panel.php'],
        'export_attendance_tracking.php' => ['attendance_report.php', 'admin_panel.php'],
        'get_student_tracking_report.php' => ['admin_panel.php', 'attendance_report.php'],
        'export_student_tracking.php' => ['admin_panel.php', 'attendance_report.php'],
        'get_professor_tracking_report.php' => ['admin_panel.php', 'hours_report.php'],
        'export_professor_tracking.php' => ['admin_panel.php', 'hours_report.php'],
        'start_qr_attendance.php' => ['attendance.php'],
        'get_qr_token.php' => ['attendance.php'],
        'get_qr_attendance_status.php' => ['attendance.php'],
        'close_qr_session.php' => ['attendance.php'],
        'generate_qr_code.php' => ['attendance.php'],

        // Evaluation
        'get_evaluation_categories.php' => ['evaluation.php', 'evaluation_reports.php'],
        'add_evaluation_category.php' => ['evaluation.php'],
        'get_evaluation_config.php' => ['evaluation.php', 'evaluation_reports.php'],
        'set_evaluation_config.php' => ['evaluation.php'],
        'get_evaluation_courses.php' => ['evaluation.php', 'evaluation_reports.php'],
        'get_evaluation_grades.php' => ['evaluation.php', 'evaluation_reports.php'],
        'set_evaluation_grade.php' => ['evaluation.php'],
        'get_evaluation_reports_summary.php' => ['evaluation_reports.php'],
        'get_student_evaluation.php' => ['evaluation.php', 'student_dashboard.php'],
        'export_evaluation_grades_xls.php' => ['evaluation.php', 'evaluation_reports.php'],
        'export_evaluation_summary_xls.php' => ['evaluation_reports.php', 'evaluation.php'],
        'export_evaluation_summary_all_xls.php' => ['evaluation_reports.php', 'evaluation.php'],

        // Lectures & Assignments
        'get_lecture_doctors.php' => ['lectures.php', 'assignments.php'],
        'get_lecture_materials.php' => ['lectures.php'],
        'get_lecture_materials_student_context.php' => ['lectures.php'],
        'upload_lecture_material.php' => ['lectures.php'],
        'move_lecture_material.php' => ['lectures.php'],
        'delete_lecture_material.php' => ['lectures.php'],
        'download_lecture_material.php' => ['lectures.php'],
        'preview_lecture_material.php' => ['lectures.php'],
        'get_assignments.php' => ['assignments.php', 'student_dashboard.php'],
        'get_assignment_detail.php' => ['assignments.php'],
        'create_assignment.php' => ['assignments.php'],
        'delete_assignment.php' => ['assignments.php'],
        'upload_assignment_submission.php' => ['assignments.php'],
        'download_assignment_submission.php' => ['assignments.php'],
        'delete_assignment_submission.php' => ['assignments.php'],

        // Users & Admin Panel & Email & Easter Egg
        'admin_users_list.php' => ['admin_users.php'],
        'admin_users_create.php' => ['admin_users.php'],
        'admin_users_update.php' => ['admin_users.php'],
        'admin_users_delete.php' => ['admin_users.php'],
        'admin_users_set_password.php' => ['admin_users.php'],
        'admin_users_toggle_active.php' => ['admin_users.php'],
        'create_academic_year.php' => ['admin_panel.php'],
        'activate_academic_year.php' => ['admin_panel.php'],
        'create_term.php' => ['admin_panel.php'],
        'activate_term.php' => ['admin_panel.php'],
        'advance_term.php' => ['admin_panel.php'],
        'reset_term_weeks.php' => ['admin_panel.php'],
        'toggle_page_access.php' => ['admin_panel.php'],
        'toggle_qr_attendance.php' => ['admin_panel.php'],
        'toggle_attendance_timeout.php' => ['admin_panel.php'],
        'get_activity_logs.php' => ['admin_panel.php'],
        'export_activity_logs.php' => ['admin_panel.php'],
        'export_database_sql.php' => ['admin_panel.php'],
        'import_database_sql.php' => ['admin_panel.php'],
        'email_recipient_options.php' => ['admin_panel.php', 'index.php'],
        'email_custom_message.php' => ['admin_panel.php', 'index.php'],
        'email_all_teachers_preview.php' => ['admin_panel.php', 'schedule_builder.php'],
        'email_all_teachers_schedule.php' => ['admin_panel.php', 'schedule_builder.php'],
        'email_doctor_schedule.php' => ['schedule_builder.php', 'admin_panel.php', 'doctor.php'],
        'email_no_schedule_teachers.php' => ['admin_panel.php', 'schedule_builder.php'],
        'email_schedule_teachers.php' => ['admin_panel.php', 'schedule_builder.php'],
        'email_student_schedule.php' => ['students.php', 'admin_panel.php'],
        'easter_egg_entry.php' => ['__auth__'],
    ];
}

/** @param list<string> $roles */
function auth_require_roles(array $roles, bool $json = false): void
{
    auth_require_login($json);

    $u = auth_current_user();
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $basename = basename($script);
    $isEndpoint = str_contains($script, '/php/');

    // Deny-by-default check for portal endpoints when explicit allowed_pages override is active
    $explicitAllowed = $u['allowed_pages'] ?? null;
    if (is_array($explicitAllowed) && count($explicitAllowed) > 0) {
        if ($isEndpoint) {
            $map = auth_endpoint_page_map();
            if (!isset($map[$basename])) {
                platform_json_error(403, 'PERMISSION_DENIED', 'Endpoint not permitted.');
            }
            $pageKeys = $map[$basename];
            if (in_array('__auth__', $pageKeys, true) || in_array('__public__', $pageKeys, true)) {
                return;
            }
            foreach ($pageKeys as $pk) {
                if (in_array($pk, $explicitAllowed, true)) {
                    return;
                }
            }
            // Fall through to role check? No: explicit allowed_pages overrides role, so deny if no page key matches!
            platform_json_error(403, 'PERMISSION_DENIED', 'Forbidden (endpoint page access denied).');
        } else {
            if ($basename !== '' && in_array($basename, $explicitAllowed, true)) {
                return;
            }
        }
    }

    $role = (string)($u['role'] ?? '');
    if (in_array($role, $roles, true)) {
        return;
    }

    if ($json) {
        platform_json_error(403, 'PERMISSION_DENIED', 'Forbidden.');
    }
    auth_render_forbidden_page('Forbidden.');
}

function auth_allowed_pages_for_user(array $user): ?array
{
    $ap = $user['allowed_pages'] ?? null;
    if (is_array($ap)) {
        $list = array_values(array_unique(array_filter(array_map('strval', $ap), fn($v) => $v !== '')));
        if (count($list) > 0) {
            return $list;
        }
    }

    $role = (string)($user['role'] ?? '');
    if ($role === 'admin' || $role === 'management') {
        return null;
    }
    if ($role === 'teacher') {
        return ['doctor.php', 'availability.php', 'attendance.php', 'evaluation.php', 'hours_report.php', 'hours_report_detail.php', 'attendance_report.php', 'evaluation_reports.php', 'profile.php', 'lectures.php', 'assignments.php'];
    }
    if ($role === 'student') {
        return ['students.php', 'student_dashboard.php', 'profile.php', 'lectures.php', 'assignments.php', 'student_qr_attendance.php'];
    }
    return [];
}

function auth_is_allowed_pages_override_mode(): bool
{
    $u = auth_current_user();
    if (!$u) return false;
    $ap = $u['allowed_pages'] ?? null;
    return is_array($ap) && count(array_filter($ap, fn($v) => $v !== '')) > 0;
}

function auth_can_access_page(string $pageBasename): bool
{
    $u = auth_current_user();
    if (!$u) return false;

    $role = (string)($u['role'] ?? '');
    if ($role !== 'admin' && defined('PORTAL_ROOT')) {
        $sysHelper = PORTAL_ROOT . '/php/_system_settings_helpers.php';
        if (is_file($sysHelper)) {
            require_once $sysHelper;
            try {
                if (dmportal_is_page_disabled(get_pdo(), $pageBasename, $role)) {
                    return false;
                }
            } catch (Throwable $e) {
                error_log('Page disabled check error: ' . $e->getMessage());
            }
        }
    }

    if ($pageBasename === 'profile.php') {
        return true;
    }

    $allowed = auth_allowed_pages_for_user($u);
    if ($allowed === null) {
        return true;
    }
    return in_array($pageBasename, $allowed, true);
}

function auth_admin_only_page_basenames(): array
{
    return ['index.php', 'admin_courses.php', 'admin_users.php'];
}

function auth_nav_home_href(): string
{
    $u = auth_current_user();
    if (!$u) {
        return base_url('login.php');
    }
    $role = (string)($u['role'] ?? '');
    $isAdminOrMgmt = $role === 'admin' || $role === 'management';
    $adminOnly = auth_admin_only_page_basenames();

    $allowed = auth_allowed_pages_for_user($u);
    if (is_array($allowed)) {
        foreach ($allowed as $page) {
            if ($page === '') continue;
            if (!$isAdminOrMgmt && in_array($page, $adminOnly, true)) continue;
            return $page;
        }
    }

    if ($role === 'student') return 'students.php';
    if ($role === 'teacher') return 'doctor.php';
    if ($role === 'management') return 'schedule_builder.php';
    return 'index.php';
}

function auth_render_nav_link(string $href, string $label, string $activePage): void
{
    if (!auth_can_access_page($href)) {
        return;
    }
    $isActive = ($href === $activePage);
    $class = 'navlink' . ($isActive ? ' active' : '');
    $aria = $isActive ? ' aria-current="page"' : '';
    echo '<a class="' . $class . '"' . $aria . ' href="' . h($href) . '">' . h($label) . '</a>';
}

function auth_require_page_access(string $pageBasename, bool $json = false): void
{
    auth_require_login($json);
    $u = auth_current_user();
    if (!$u) {
        return;
    }

    $role = (string)($u['role'] ?? '');
    if ($role !== 'admin' && defined('PORTAL_ROOT')) {
        $sysHelper = PORTAL_ROOT . '/php/_system_settings_helpers.php';
        if (is_file($sysHelper)) {
            require_once $sysHelper;
            try {
                if (dmportal_is_page_disabled(get_pdo(), $pageBasename, $role)) {
                    if ($json) {
                        platform_json_error(403, 'PERMISSION_DENIED', 'This page has been temporarily disabled.');
                    }
                    http_response_code(403);
                    header('Content-Type: text/html; charset=utf-8');
                    $home = h(auth_nav_home_href());
                    echo "<!doctype html><html lang=\"en\"><head><meta charset=\"utf-8\" /><title>Page Disabled</title><link rel=\"stylesheet\" href=\"css/style.css\" /></head><body style=\"display:flex;align-items:center;justify-content:center;min-height:100vh;\"><main style=\"max-width:600px;padding:32px;\"><div class=\"card\" style=\"text-align:center;padding:48px 32px;\"><h1>Page Temporarily Disabled</h1><p class=\"muted\">This page has been temporarily disabled by an administrator.</p><a href=\"{$home}\" class=\"btn\">Go to Home</a></div></main></body></html>";
                    exit;
                }
            } catch (Throwable $e) {
                error_log('Page disabled check error: ' . $e->getMessage());
            }
        }
    }

    $allowed = auth_allowed_pages_for_user($u);
    if ($allowed === null || in_array($pageBasename, $allowed, true)) {
        if (!$json && defined('PORTAL_ROOT') && PHP_SAPI !== 'cli' && ($u['role'] ?? '') !== 'admin' && empty($GLOBALS['__platform_page_view_logged'])) {
            $GLOBALS['__platform_page_view_logged'] = true;
            try {
                platform_record_activity_log(
                    get_pdo(),
                    'page_view',
                    'view',
                    portal_id() > 0 ? portal_id() : null,
                    (int)$u['user_id'],
                    (string)$u['username'],
                    (string)$u['role'],
                    'success',
                    ['page' => $pageBasename],
                    'page',
                    null,
                    $pageBasename
                );
            } catch (Throwable $e) {
            }
        }
        return;
    }

    if ($json) {
        platform_json_error(403, 'PERMISSION_DENIED', 'Forbidden (page not allowed).');
    }
    $home = auth_nav_home_href();
    $current = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($home === $current) {
        auth_render_forbidden_page('Forbidden (page not allowed).');
    } else {
        header('Location: ' . $home, true, 302);
        exit;
    }
}

function auth_require_api_access(): void
{
    auth_require_login(true);
}

function auth_require_teacher_own_doctor(int $doctorId, bool $json = false): void
{
    auth_require_login($json);
    $u = auth_current_user();
    if (!$u) {
        return;
    }
    if (($u['role'] ?? '') === 'admin' || ($u['role'] ?? '') === 'management') {
        return;
    }
    if (($u['role'] ?? '') !== 'teacher') {
        auth_require_roles(['teacher'], $json);
    }
    $ownId = (int)($u['doctor_id'] ?? 0);
    if ($ownId > 0 && $doctorId === $ownId) {
        return;
    }
    if ($json) {
        platform_json_error(403, 'PERMISSION_DENIED', 'Forbidden (not your doctor account).');
    }
    auth_render_forbidden_page('Forbidden (not your doctor account).');
}
