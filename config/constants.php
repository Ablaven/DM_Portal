<?php

declare(strict_types=1);

if (!defined('PLATFORM_ENTRY')) {
    http_response_code(403);
    exit('Forbidden');
}

if (!defined('PLATFORM_ROOT')) {
    define('PLATFORM_ROOT', dirname(__DIR__));
}
if (!defined('STORAGE_ROOT')) {
    define('STORAGE_ROOT', PLATFORM_ROOT . '/storage');
}

// Portal-scoped tables (every table in schema.sql that requires portal_id)
const PLATFORM_PORTAL_TABLES = [
    'academic_years', 'activity_logs', 'assignments', 'assignment_submissions',
    'attendance_qr_sessions', 'attendance_records', 'attendance_sessions', 'audit_log',
    'cancelled_doctor_schedules', 'courses', 'course_doctors', 'course_doctor_hours',
    'doctors', 'doctor_availability', 'doctor_schedules', 'doctor_slot_cancellations',
    'doctor_unavailability', 'doctor_week_cancellations', 'doctor_year_colors',
    'evaluation_categories', 'evaluation_config_items', 'evaluation_configs',
    'evaluation_grade_items', 'evaluation_grades', 'events', 'floors',
    'lecture_materials', 'rooms', 'students', 'student_schedules',
    'system_settings', 'terms', 'unavailability', 'weeks',
];
