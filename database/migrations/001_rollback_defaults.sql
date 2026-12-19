-- =====================================================================
--  001_rollback_defaults.sql
--  Puts the "default = 1 (Digital Marketing)" back. Emergency use only.
-- =====================================================================
SET NAMES utf8mb4;
ALTER TABLE `academic_years` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `activity_logs` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `assignments` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `assignment_submissions` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `attendance_qr_sessions` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `attendance_records` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `attendance_sessions` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `audit_log` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `cancelled_doctor_schedules` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `courses` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `course_doctors` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `course_doctor_hours` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `doctors` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `doctor_availability` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `doctor_schedules` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `doctor_slot_cancellations` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `doctor_unavailability` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `doctor_week_cancellations` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `doctor_year_colors` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `evaluation_categories` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `evaluation_configs` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `evaluation_config_items` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `evaluation_grades` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `evaluation_grade_items` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `events` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `floors` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `lecture_materials` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `portal_users` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `rooms` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `students` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `student_schedules` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `system_settings` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `terms` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `unavailability` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `weeks` ALTER COLUMN `portal_id` SET DEFAULT 1;
ALTER TABLE `attendance_records` ALTER COLUMN `term_id` SET DEFAULT 1;
ALTER TABLE `evaluation_configs` ALTER COLUMN `term_id` SET DEFAULT 1;
ALTER TABLE `evaluation_grades` ALTER COLUMN `term_id` SET DEFAULT 1;
ALTER TABLE `terms` ALTER COLUMN `academic_year_id` SET DEFAULT 1;
ALTER TABLE `weeks` ALTER COLUMN `term_id` SET DEFAULT 1;
