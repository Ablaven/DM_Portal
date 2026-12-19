-- =====================================================================
--  001_remove_defaults.sql   (run LAST, after every endpoint is portal-aware)
--
--  Removes the "default = Digital Marketing" crutch:
--    * portal_id DEFAULT 1 on every portal table
--    * term_id / academic_year_id DEFAULT 1 (they point at Digital Marketing's
--      first term/year, which is wrong for any other portal)
--
--  After this, an INSERT that forgets portal_id (or term_id) FAILS with
--  "Field 'portal_id' doesn't have a default value" instead of silently
--  saving into Digital Marketing. That is the point: a bug becomes loud.
--
--  Prerequisites (all must be true):
--    1. tests/security/static_scan.php reports zero statements without portal_id
--    2. the full test suite is green
--    3. a backup exists
--  Rollback = restore the backup, or run 001_rollback_defaults.sql.
--  Safe to run twice.
-- =====================================================================
SET NAMES utf8mb4;
ALTER TABLE `academic_years` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `activity_logs` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `assignments` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `assignment_submissions` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `attendance_qr_sessions` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `attendance_records` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `attendance_sessions` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `audit_log` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `cancelled_doctor_schedules` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `courses` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `course_doctors` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `course_doctor_hours` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `doctors` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `doctor_availability` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `doctor_schedules` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `doctor_slot_cancellations` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `doctor_unavailability` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `doctor_week_cancellations` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `doctor_year_colors` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `evaluation_categories` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `evaluation_configs` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `evaluation_config_items` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `evaluation_grades` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `evaluation_grade_items` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `events` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `floors` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `lecture_materials` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `portal_users` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `rooms` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `students` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `student_schedules` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `system_settings` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `terms` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `unavailability` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `weeks` ALTER COLUMN `portal_id` DROP DEFAULT;
ALTER TABLE `attendance_records` ALTER COLUMN `term_id` DROP DEFAULT;
ALTER TABLE `evaluation_configs` ALTER COLUMN `term_id` DROP DEFAULT;
ALTER TABLE `evaluation_grades` ALTER COLUMN `term_id` DROP DEFAULT;
ALTER TABLE `terms` ALTER COLUMN `academic_year_id` DROP DEFAULT;
ALTER TABLE `weeks` ALTER COLUMN `term_id` DROP DEFAULT;
