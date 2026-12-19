<?php

declare(strict_types=1);

if (!defined('PLATFORM_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

function render_platform_head_meta(): void
{
    $csrf = h(platform_csrf_token());
    $base = h(rtrim(base_url(''), '/'));
    $portalName = h(portal_name());
    $csrfJs = h(base_url('js/csrf.js?v=20261211a'));
    $nonce = h(platform_csp_nonce());
    echo "<meta name=\"csrf-token\" content=\"{$csrf}\" />\n";
    echo "<meta name=\"platform-base-url\" content=\"{$base}\" />\n";
    echo "<meta name=\"portal-name\" content=\"{$portalName}\" />\n";
    echo "<script nonce=\"{$nonce}\">window.PLATFORM_BASE_URL=" . json_encode($base) . ";window.PLATFORM_PORTAL_NAME=" . json_encode(portal_name()) . ";window.PLATFORM_CSRF_TOKEN=" . json_encode(platform_csrf_token()) . ";</script>\n";
    echo "<script src=\"{$csrfJs}\"></script>\n";
}

function render_master_session_banner(): void
{
    if (!is_master()) {
        return;
    }
    $u = auth_current_user();
    $uname = h($u['username'] ?? 'unknown');
    $urole = h($u['role'] ?? 'unknown');
    echo '<div role="alert" style="background:#991b1b;color:#fff;text-align:center;padding:8px 14px;font-weight:700;font-size:13px;letter-spacing:0.04em;border-bottom:2px solid #f87171;">';
    echo 'MASTER KEY SESSION — Signed in as ' . $uname . ' (' . $urole . '); actions audited';
    echo '</div>';
}

function render_portal_brand_header(string $href = 'index.php'): void
{
    render_platform_head_meta();
    render_master_session_banner();
    echo '<header class="navbar">';
    echo '<a class="brand" href="' . h($href) . '">' . h(portal_name()) . ' Portal</a>';
    echo '<div class="nav-actions" style="margin-left:auto;">';
    echo '<button id="themeToggle" class="btn btn-secondary btn-small" type="button" aria-label="Toggle theme">Theme</button>';
    echo '</div>';
    echo '</header>';
}

function render_portal_navbar(string $activePage): void
{
    render_platform_head_meta();
    render_master_session_banner();

    $u = auth_current_user();
    $role = (string)($u['role'] ?? '');

    $canSwitchPortal = false;
    if ($u) {
        if ($role === 'admin') {
            $canSwitchPortal = true;
        } else {
            try {
                $portals = auth_get_accessible_portals(get_pdo(), $u, false);
                $canSwitchPortal = count($portals) > 1;
            } catch (Throwable $e) {
                $canSwitchPortal = false;
            }
        }
    }

    $adminPages = [
        'admin_courses.php', 'admin_doctors.php', 'admin_students.php', 'admin_users.php',
        'admin_panel.php', 'hours_report.php', 'hours_report_detail.php',
        'evaluation_reports.php', 'attendance_report.php', 'lectures.php', 'assignments.php',
    ];
    $adminDropdownActive = in_array($activePage, $adminPages, true);

    echo '<header class="navbar">';
    echo '<a class="brand" href="' . h(auth_nav_home_href()) . '">' . h(portal_name()) . ' Portal</a>';
    echo '<nav class="navlinks" aria-label="Main navigation">';
    echo '<div class="nav-row nav-row-primary">';

    auth_render_nav_link('index.php', 'Dashboard', $activePage);
    auth_render_nav_link('schedule_builder.php', 'Schedule Builder', $activePage);
    auth_render_nav_link('availability.php', 'Availability', $activePage);
    auth_render_nav_link('attendance.php', 'Attendance', $activePage);

    if ($role === 'student') {
        auth_render_nav_link('students.php', 'My Schedule', $activePage);
    } else {
        auth_render_nav_link('students.php', 'Student Schedule', $activePage);
    }

    auth_render_nav_link('evaluation.php', 'Evaluation', $activePage);

    if ($role === 'teacher' && auth_can_access_page('doctor.php')) {
        auth_render_nav_link('doctor.php', 'My Schedule', $activePage);
    }
    if ($role === 'teacher' || $role === 'student') {
        auth_render_nav_link('lectures.php', 'Lectures', $activePage);
        auth_render_nav_link('assignments.php', 'Assignments', $activePage);
    }
    if ($role === 'student' && auth_can_access_page('student_dashboard.php')) {
        auth_render_nav_link('student_dashboard.php', 'My Dashboard', $activePage);
    }

    auth_render_nav_link('profile.php', 'Profile', $activePage);

    if ($role === 'admin' || $role === 'management') {
        $btnClass = 'navlink navlink-button' . ($adminDropdownActive ? ' active' : '');
        $dotHtml = $adminDropdownActive ? '<span class="admin-indicator-dot" aria-hidden="true"></span>' : '';
        echo '<div class="nav-dropdown" id="adminNav">';
        echo '<button class="' . $btnClass . '" type="button" aria-haspopup="true" aria-expanded="false">Admin' . $dotHtml . '</button>';
        echo '<div class="dropdown" role="menu" aria-label="Admin menu">';

        $ddItem = function (string $href, string $icon, string $label, string $sub, bool $isActive): void {
            $activeClass = $isActive ? ' active' : '';
            $ariaCurrent = $isActive ? ' aria-current="page"' : '';
            echo '<a class="dropdown-item dropdown-item-rich' . $activeClass . '"' . $ariaCurrent . ' href="' . h($href) . '">';
            echo '<span class="ddi-icon" aria-hidden="true">' . $icon . '</span>';
            echo '<span class="ddi-body"><span class="ddi-label">' . h($label) . '</span>';
            if ($sub !== '') echo '<span class="ddi-sub">' . h($sub) . '</span>';
            echo '</span></a>';
        };

        echo '<div class="dropdown-section-label">Manage</div>';
        if (auth_can_access_page('admin_courses.php')) $ddItem('admin_courses.php', '📚', 'Courses', 'Add, edit & assign courses', $activePage === 'admin_courses.php');
        if (auth_can_access_page('admin_doctors.php')) $ddItem('admin_doctors.php', '🧑‍🏫', 'Doctors', 'Manage teaching staff', $activePage === 'admin_doctors.php');
        if (auth_can_access_page('admin_students.php')) $ddItem('admin_students.php', '🎓', 'Students', 'View & manage students', $activePage === 'admin_students.php');
        if (auth_can_access_page('admin_users.php')) $ddItem('admin_users.php', '🔑', 'User Accounts', 'Logins & permissions', $activePage === 'admin_users.php');
        if (auth_can_access_page('lectures.php')) $ddItem('lectures.php', '🗂️', 'Lectures', 'Upload & manage lecture materials', $activePage === 'lectures.php');
        if (auth_can_access_page('assignments.php')) $ddItem('assignments.php', '📝', 'Assignments', 'View & manage assignments', $activePage === 'assignments.php');

        if ($role === 'admin') {
            echo '<div class="dropdown-section-label">Tools</div>';
            if (auth_can_access_page('admin_panel.php')) $ddItem('admin_panel.php', '⚙️', 'Admin Panel', 'Semesters, terms & settings', $activePage === 'admin_panel.php');
            $ddItem('architecture_map.php', '🗺️', 'Architecture Map', 'Interactive portal schema explorer', $activePage === 'architecture_map.php');
            echo '<a href="#" class="dropdown-item dropdown-item-rich" data-admin-email-trigger="1">';
            echo '<span class="ddi-icon" aria-hidden="true">✉️</span>';
            echo '<span class="ddi-body"><span class="ddi-label">Send Email</span><span class="ddi-sub">Email teachers or students</span></span></a>';
        }

        echo '<div class="dropdown-section-label">Reports</div>';
        if (auth_can_access_page('hours_report.php')) $ddItem('hours_report.php', '🗂️', $role === 'teacher' ? 'My Reports' : 'Reports Hub', 'Overview of all report modules', $activePage === 'hours_report.php');
        if (auth_can_access_page('hours_report_detail.php')) $ddItem('hours_report_detail.php', '⏱️', $role === 'teacher' ? 'My Hours' : 'Hours Report', 'Doctor hours & course breakdown', $activePage === 'hours_report_detail.php');
        if (auth_can_access_page('evaluation_reports.php')) $ddItem('evaluation_reports.php', '📝', 'Evaluation Reports', 'Grades & assessment summaries', $activePage === 'evaluation_reports.php');
        if (auth_can_access_page('attendance_report.php')) $ddItem('attendance_report.php', '✅', 'Attendance Report', 'Participation rates & history', $activePage === 'attendance_report.php');

        echo '</div></div>';
    }

    if (auth_can_access_page('doctor.php') && $role !== 'teacher') {
        echo '<div class="nav-dropdown" id="doctorsNav">';
        echo '<button class="navlink navlink-button" type="button" aria-haspopup="true" aria-expanded="false">Doctors</button>';
        echo '<div class="dropdown" role="menu" aria-label="Doctors list"><div class="dropdown-item muted">Loading…</div></div>';
        echo '</div>';
    }

    echo '</div>';
    echo '<div class="nav-actions">';
    if ($canSwitchPortal) {
        echo '<a class="btn btn-secondary btn-small" href="' . h(base_url('select_portal.php')) . '">Switch Portal</a>';
    }
    echo '<button id="themeToggle" class="btn btn-secondary btn-small" type="button" aria-label="Toggle theme">Theme</button>';
    echo '<button id="logoutBtn" class="btn btn-secondary btn-small nav-logout" type="button">Logout</button>';
    echo '</div>';
    echo '</nav></header>';
}
