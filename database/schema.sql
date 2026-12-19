-- =====================================================================
--  DATABASE SCHEMA: ONE DATABASE FOR ALL PORTALS
--
--  * The `portals` table lists the portals (1 = Digital Marketing).
--  * Every table that holds portal data has a `portal_id` column
--    (NOT NULL, DEFAULT 1 = Digital Marketing), a key on it, and a foreign
--    key to `portals`.
--  * Original DM Portal table names are kept (students, courses, doctors ...).
--
--  Tables WITHOUT portal_id, on purpose:
--     portals          the list of portals itself
--     portal_users     one global login per person. Its portal_id is only the
--                      "home" portal; role = 'admin' means access to ALL portals
--     portal_user_access  which portals an account may enter (and which
--                      doctor/student record it is in each). It has its own portal_id.
--     admins           the global admin directory
--     schema_versions  version of this database
--     login_attempts   login throttling (global)
--     security_log     security audit trail incl. every master-key use (global,
--                      keep at least 12 months, never purged with activity_logs)
--
--  A person who works in several portals has ONE account (portal_users) and one
--  row in portal_user_access per portal. Teacher/student records (doctors,
--  students) belong to exactly one portal each, so the rule
--  "WHERE portal_id = <current portal>" is valid for every data table.
--
--  portal_id DEFAULT 1 exists ONLY so that code that does not send a portal_id
--  yet keeps working for Digital Marketing during the migration. Once every
--  endpoint passes portal_id explicitly, remove the defaults (see the
--  prompt, "Remove the defaults"): then a forgotten portal_id is an error
--  instead of silently saving into Digital Marketing.
--
--  To add a portal: run add_portal.sql (it creates the portals row and the
--  starting academic year, terms and evaluation categories for it).
--
--  Safe to run in phpMyAdmin (Import tab, empty database selected).
--  Creates tables only if they do not exist; seeds use INSERT IGNORE.
-- =====================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ----------------------------------------
-- portals
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `portals` (
  `portal_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_code` varchar(50) NOT NULL COMMENT 'Short code: dm, business, engineering',
  `portal_name` varchar(200) NOT NULL COMMENT 'Display name: Digital Marketing, Business Admin',
  `is_active` tinyint(1) NOT NULL DEFAULT 1 COMMENT '1=active, 0=deactivated',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`portal_id`),
  UNIQUE KEY `uq_portal_code` (`portal_code`),
  UNIQUE KEY `uq_portal_name` (`portal_name`),
  KEY `idx_portal_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- portal_users
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `portal_users` (
  `user_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned DEFAULT 1 COMMENT 'home portal; admins are global (role=admin)',
  `username` varchar(80) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('admin','management','teacher','student') NOT NULL,
  `doctor_id` bigint(20) unsigned DEFAULT NULL,
  `student_id` bigint(20) unsigned DEFAULT NULL,
  `allowed_pages_json` longtext DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `uniq_username` (`username`),
  KEY `idx_role` (`role`),
  KEY `idx_doctor_id` (`doctor_id`),
  KEY `idx_student_id` (`student_id`),
  KEY `idx_portal_users_portal` (`portal_id`),
  CONSTRAINT `fk_portal_users_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- admins
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `admins` (
  `admin_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `full_name` varchar(200) NOT NULL,
  `email` varchar(254) NOT NULL,
  `role` varchar(100) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`admin_id`),
  UNIQUE KEY `uq_admins_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- academic_years
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `academic_years` (
  `academic_year_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `label` varchar(50) NOT NULL,
  `status` enum('active','closed') NOT NULL DEFAULT 'closed',
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`academic_year_id`),
  UNIQUE KEY `uq_academic_year_label_portal` (`label`,`portal_id`),
  KEY `idx_academic_year_status` (`status`),
  KEY `idx_academic_years_portal` (`portal_id`),
  CONSTRAINT `fk_academic_years_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- terms
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `terms` (
  `term_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `academic_year_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `label` varchar(120) NOT NULL,
  `semester` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `status` enum('active','closed') NOT NULL DEFAULT 'closed',
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`term_id`),
  KEY `idx_terms_academic_year` (`academic_year_id`),
  KEY `idx_terms_semester` (`semester`),
  KEY `idx_terms_status` (`status`),
  KEY `idx_terms_portal` (`portal_id`),
  CONSTRAINT `fk_terms_academic_year` FOREIGN KEY (`academic_year_id`) REFERENCES `academic_years` (`academic_year_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_terms_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- weeks
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `weeks` (
  `week_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `term_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `label` varchar(50) NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date DEFAULT NULL,
  `status` enum('active','closed') NOT NULL DEFAULT 'active',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `is_prep` tinyint(1) NOT NULL DEFAULT 0,
  `is_ramadan` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`week_id`),
  UNIQUE KEY `uq_weeks_label` (`term_id`,`label`),
  KEY `idx_weeks_term_id` (`term_id`),
  KEY `idx_weeks_portal` (`portal_id`),
  CONSTRAINT `fk_weeks_term` FOREIGN KEY (`term_id`) REFERENCES `terms` (`term_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_weeks_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- doctors
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `doctors` (
  `doctor_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `full_name` varchar(200) NOT NULL,
  `email` varchar(254) NOT NULL,
  `phone_number` varchar(32) DEFAULT NULL,
  `color_code` char(7) NOT NULL DEFAULT '#0055A4' COMMENT 'Hex color like #RRGGBB',
  `doctor_type` varchar(16) NOT NULL DEFAULT 'Egyptian',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`doctor_id`),
  UNIQUE KEY `uq_doctors_email_portal` (`email`,`portal_id`),
  UNIQUE KEY `uq_doctors_color_portal` (`color_code`,`portal_id`),
  KEY `idx_doctors_portal` (`portal_id`),
  CONSTRAINT `fk_doctors_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- students
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `students` (
  `student_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `full_name` varchar(200) NOT NULL,
  `email` varchar(254) NOT NULL,
  `student_code` varchar(50) NOT NULL,
  `program` varchar(100) NOT NULL DEFAULT 'Digital Marketing',
  `year_level` tinyint(3) unsigned NOT NULL,
  `semester` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`student_id`),
  UNIQUE KEY `uq_students_email_portal` (`email`,`portal_id`),
  UNIQUE KEY `uq_students_code_portal` (`student_code`,`portal_id`),
  KEY `idx_students_program_year` (`program`,`year_level`),
  KEY `idx_students_portal_year` (`portal_id`,`year_level`),
  KEY `idx_students_portal` (`portal_id`),
  CONSTRAINT `fk_students_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- courses
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `courses` (
  `course_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `course_name` varchar(200) NOT NULL,
  `program` varchar(120) NOT NULL DEFAULT 'Digital Marketing',
  `year_level` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `semester` tinyint(3) unsigned NOT NULL DEFAULT 1,
  `course_type` enum('R','LAS','ZH') NOT NULL DEFAULT 'R',
  `subject_code` varchar(30) NOT NULL,
  `total_hours` decimal(5,2) NOT NULL DEFAULT 10.00,
  `course_hours` decimal(5,2) NOT NULL DEFAULT 10.00,
  `default_room_code` varchar(50) DEFAULT NULL,
  `coefficient` decimal(6,2) NOT NULL DEFAULT 1.00,
  `doctor_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`course_id`),
  KEY `idx_courses_year_sem_code` (`year_level`,`semester`,`subject_code`),
  KEY `idx_courses_doctor_id` (`doctor_id`),
  KEY `idx_courses_program_year` (`program`,`year_level`),
  KEY `idx_courses_semester` (`semester`),
  KEY `idx_courses_portal_year_sem` (`portal_id`,`year_level`,`semester`),
  KEY `idx_courses_portal` (`portal_id`),
  CONSTRAINT `fk_courses_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_courses_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- course_doctors
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `course_doctors` (
  `course_id` bigint(20) unsigned NOT NULL,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `doctor_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`course_id`,`doctor_id`),
  KEY `idx_course_doctor_doctor` (`doctor_id`),
  KEY `idx_course_doctors_portal` (`portal_id`),
  CONSTRAINT `fk_course_doctors_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`course_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_course_doctors_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_course_doctors_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- course_doctor_hours
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `course_doctor_hours` (
  `course_id` bigint(20) unsigned NOT NULL,
  `doctor_id` bigint(20) unsigned NOT NULL,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `allocated_hours` decimal(6,2) NOT NULL DEFAULT 0.00,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`course_id`,`doctor_id`,`portal_id`),
  KEY `idx_course_doctor_hours_portal` (`portal_id`),
  KEY `idx_course_doctor_hours_doctor` (`doctor_id`),
  CONSTRAINT `fk_cdh_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`course_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_cdh_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_course_doctor_hours_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- doctor_year_colors
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `doctor_year_colors` (
  `doctor_id` bigint(20) unsigned NOT NULL,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `year_level` tinyint(3) unsigned NOT NULL COMMENT '1-3',
  `color_code` char(7) NOT NULL DEFAULT '#0055A4',
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`doctor_id`,`year_level`),
  KEY `idx_doctor_year_colors_portal` (`portal_id`),
  CONSTRAINT `fk_doctor_year_colors_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_doctor_year_colors_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- doctor_availability
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `doctor_availability` (
  `availability_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `week_id` bigint(20) unsigned NOT NULL,
  `doctor_id` bigint(20) unsigned NOT NULL,
  `day_of_week` varchar(3) NOT NULL,
  `slot_number` tinyint(3) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`availability_id`),
  UNIQUE KEY `uq_doctor_availability` (`week_id`,`doctor_id`,`day_of_week`,`slot_number`),
  KEY `idx_doctor_availability_week` (`week_id`),
  KEY `idx_doctor_availability_doctor` (`doctor_id`),
  KEY `idx_doctor_availability_portal` (`portal_id`),
  CONSTRAINT `fk_availability_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_availability_week` FOREIGN KEY (`week_id`) REFERENCES `weeks` (`week_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_doctor_availability_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- doctor_unavailability
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `doctor_unavailability` (
  `unavailability_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `doctor_id` bigint(20) unsigned NOT NULL,
  `start_datetime` datetime NOT NULL,
  `end_datetime` datetime NOT NULL,
  `reason` varchar(255) DEFAULT NULL COMMENT 'e.g., Sick Leave, Conference, Personal',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`unavailability_id`),
  KEY `idx_unavailability_range` (`doctor_id`,`start_datetime`,`end_datetime`),
  KEY `idx_doctor_unavailability_portal` (`portal_id`),
  CONSTRAINT `fk_unavailability_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_doctor_unavailability_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- unavailability
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `unavailability` (
  `unavailability_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `doctor_id` int(10) unsigned NOT NULL,
  `start_datetime` datetime NOT NULL,
  `end_datetime` datetime NOT NULL,
  `reason` varchar(255) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`unavailability_id`),
  KEY `idx_doctor_dates` (`doctor_id`,`start_datetime`,`end_datetime`),
  KEY `idx_unavailability_portal` (`portal_id`),
  CONSTRAINT `fk_unavailability_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- doctor_week_cancellations
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `doctor_week_cancellations` (
  `cancellation_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `week_id` bigint(20) unsigned NOT NULL,
  `doctor_id` bigint(20) unsigned NOT NULL,
  `day_of_week` enum('Sun','Mon','Tue','Wed','Thu') NOT NULL,
  `reason` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`cancellation_id`),
  UNIQUE KEY `uq_week_doctor_day` (`week_id`,`doctor_id`,`day_of_week`),
  KEY `fk_cancel_doctor` (`doctor_id`),
  KEY `idx_doctor_week_cancellations_portal` (`portal_id`),
  CONSTRAINT `fk_cancel_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_cancel_week` FOREIGN KEY (`week_id`) REFERENCES `weeks` (`week_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_doctor_week_cancellations_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- doctor_slot_cancellations
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `doctor_slot_cancellations` (
  `slot_cancellation_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `week_id` bigint(20) unsigned NOT NULL,
  `doctor_id` bigint(20) unsigned NOT NULL,
  `day_of_week` enum('Sun','Mon','Tue','Wed','Thu') NOT NULL,
  `slot_number` tinyint(3) unsigned NOT NULL COMMENT '1-5',
  `reason` varchar(255) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`slot_cancellation_id`),
  UNIQUE KEY `uq_week_doctor_day_slot` (`week_id`,`doctor_id`,`day_of_week`,`slot_number`),
  KEY `idx_slot_cancel_week` (`week_id`),
  KEY `fk_slot_cancel_doctor` (`doctor_id`),
  KEY `idx_doctor_slot_cancellations_portal` (`portal_id`),
  CONSTRAINT `fk_slot_cancel_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_slot_cancel_week` FOREIGN KEY (`week_id`) REFERENCES `weeks` (`week_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_doctor_slot_cancellations_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- doctor_schedules
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `doctor_schedules` (
  `schedule_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `week_id` bigint(20) unsigned NOT NULL,
  `doctor_id` bigint(20) unsigned NOT NULL,
  `course_id` bigint(20) unsigned NOT NULL,
  `day_of_week` enum('Sun','Mon','Tue','Wed','Thu') NOT NULL,
  `slot_number` tinyint(3) unsigned NOT NULL COMMENT '1-5 (each slot = 1.5 hours)',
  `room_code` varchar(50) DEFAULT NULL,
  `counts_towards_hours` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'Only count/subtract hours when true',
  `extra_minutes` tinyint(3) unsigned NOT NULL DEFAULT 0 COMMENT '0,15,30,45 extra minutes deducted from course hours',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`schedule_id`),
  UNIQUE KEY `uq_week_doctor_day_slot` (`week_id`,`doctor_id`,`day_of_week`,`slot_number`),
  UNIQUE KEY `uq_week_room_day_slot` (`week_id`,`room_code`,`day_of_week`,`slot_number`),
  KEY `idx_course` (`course_id`),
  KEY `idx_week` (`week_id`),
  KEY `idx_room` (`room_code`),
  KEY `fk_doctor_schedules_doctor` (`doctor_id`),
  KEY `idx_schedules_portal_week` (`portal_id`,`week_id`),
  KEY `idx_doctor_schedules_portal` (`portal_id`),
  CONSTRAINT `fk_doctor_schedules_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`course_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_doctor_schedules_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_doctor_schedules_week` FOREIGN KEY (`week_id`) REFERENCES `weeks` (`week_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_doctor_schedules_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- cancelled_doctor_schedules
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `cancelled_doctor_schedules` (
  `cancelled_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `week_id` bigint(20) unsigned NOT NULL,
  `doctor_id` bigint(20) unsigned NOT NULL,
  `day_of_week` enum('Sun','Mon','Tue','Wed','Thu') NOT NULL,
  `slot_number` tinyint(3) unsigned DEFAULT NULL COMMENT '1-5, NULL when scope = day',
  `course_id` bigint(20) unsigned NOT NULL,
  `room_code` varchar(50) NOT NULL,
  `counts_towards_hours` tinyint(1) NOT NULL DEFAULT 1,
  `cancelled_scope` enum('day','slot') NOT NULL,
  `cancelled_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`cancelled_id`),
  UNIQUE KEY `uq_cancelled_day` (`week_id`,`doctor_id`,`day_of_week`,`cancelled_scope`,`slot_number`),
  KEY `idx_cancelled_doctor_schedules_portal` (`portal_id`),
  KEY `idx_cancelled_course` (`course_id`),
  CONSTRAINT `fk_cancelled_week` FOREIGN KEY (`week_id`) REFERENCES `weeks` (`week_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_cancelled_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_cancelled_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`course_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_cancelled_doctor_schedules_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- student_schedules
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `student_schedules` (
  `student_schedule_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `student_id` bigint(20) unsigned NOT NULL,
  `schedule_id` bigint(20) unsigned NOT NULL,
  `assigned_by_admin_id` bigint(20) unsigned DEFAULT NULL,
  `assigned_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`student_schedule_id`),
  UNIQUE KEY `uq_student_schedule` (`student_id`,`schedule_id`),
  KEY `idx_student` (`student_id`),
  KEY `idx_schedule` (`schedule_id`),
  KEY `idx_admin` (`assigned_by_admin_id`),
  KEY `idx_student_schedules_portal` (`portal_id`),
  CONSTRAINT `fk_student_schedule_admin` FOREIGN KEY (`assigned_by_admin_id`) REFERENCES `admins` (`admin_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_student_schedule_schedule` FOREIGN KEY (`schedule_id`) REFERENCES `doctor_schedules` (`schedule_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_student_schedule_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_student_schedules_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- attendance_sessions
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `attendance_sessions` (
  `term_id` bigint(20) unsigned NOT NULL,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `schedule_id` bigint(20) unsigned NOT NULL,
  `doctor_id` bigint(20) unsigned NOT NULL,
  `opened_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `opened_by_user_id` bigint(20) unsigned NOT NULL DEFAULT 0,
  `hours_counted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`term_id`,`schedule_id`,`portal_id`),
  KEY `idx_attendance_sessions_schedule` (`schedule_id`),
  KEY `idx_attendance_sessions_doctor` (`doctor_id`),
  KEY `idx_attendance_sessions_portal` (`portal_id`),
  CONSTRAINT `fk_attendance_sessions_term` FOREIGN KEY (`term_id`) REFERENCES `terms` (`term_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_sessions_schedule` FOREIGN KEY (`schedule_id`) REFERENCES `doctor_schedules` (`schedule_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_sessions_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_sessions_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- attendance_records
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `attendance_records` (
  `attendance_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `term_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `schedule_id` bigint(20) unsigned NOT NULL,
  `student_id` bigint(20) unsigned NOT NULL,
  `status` enum('PRESENT','ABSENT') NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`attendance_id`),
  UNIQUE KEY `uq_attendance_term_schedule_student` (`term_id`,`schedule_id`,`student_id`,`portal_id`),
  KEY `idx_attendance_term` (`term_id`,`schedule_id`),
  KEY `idx_attendance_student` (`student_id`),
  KEY `idx_attendance_schedule` (`schedule_id`),
  KEY `idx_attendance_portal_term` (`portal_id`,`term_id`),
  KEY `idx_attendance_records_portal` (`portal_id`),
  CONSTRAINT `fk_attendance_schedule` FOREIGN KEY (`schedule_id`) REFERENCES `doctor_schedules` (`schedule_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_records_term` FOREIGN KEY (`term_id`) REFERENCES `terms` (`term_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_records_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- attendance_qr_sessions
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `attendance_qr_sessions` (
  `session_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `schedule_id` bigint(20) unsigned NOT NULL,
  `token` varchar(64) NOT NULL,
  `expires_at` datetime NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `is_closed` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`session_id`),
  UNIQUE KEY `uq_schedule_portal` (`schedule_id`,`portal_id`),
  KEY `idx_token_expires` (`token`,`expires_at`),
  KEY `idx_attendance_qr_sessions_portal` (`portal_id`),
  CONSTRAINT `fk_attendance_qr_schedule` FOREIGN KEY (`schedule_id`) REFERENCES `doctor_schedules` (`schedule_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_attendance_qr_sessions_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- assignments
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `assignments` (
  `assignment_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `course_id` bigint(20) unsigned NOT NULL,
  `doctor_id` bigint(20) unsigned NOT NULL,
  `year_level` int(11) NOT NULL,
  `semester` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `description` text DEFAULT NULL,
  `deadline` datetime NOT NULL,
  `allow_multiple_files` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`assignment_id`),
  KEY `idx_assignment_course` (`course_id`),
  KEY `idx_assignment_doctor` (`doctor_id`),
  KEY `idx_assignment_year_sem` (`year_level`,`semester`),
  KEY `idx_assignment_deadline` (`deadline`),
  KEY `idx_assignments_portal` (`portal_id`),
  CONSTRAINT `fk_assignment_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`course_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_assignment_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_assignments_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- assignment_submissions
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `assignment_submissions` (
  `submission_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `assignment_id` bigint(20) unsigned NOT NULL,
  `student_id` bigint(20) unsigned NOT NULL,
  `original_filename` varchar(255) NOT NULL,
  `stored_filename` varchar(255) NOT NULL,
  `file_type` enum('pdf','pptx','zip','rar') NOT NULL,
  `file_size_bytes` bigint(20) unsigned NOT NULL,
  `submitted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`submission_id`),
  UNIQUE KEY `uq_submission_stored_filename` (`stored_filename`),
  KEY `idx_submission_assignment` (`assignment_id`),
  KEY `idx_submission_student` (`student_id`),
  KEY `idx_submission_date` (`submitted_at`),
  KEY `idx_assignment_submissions_portal` (`portal_id`),
  CONSTRAINT `fk_submission_assignment` FOREIGN KEY (`assignment_id`) REFERENCES `assignments` (`assignment_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_submission_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_assignment_submissions_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- lecture_materials
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `lecture_materials` (
  `material_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `course_id` bigint(20) unsigned NOT NULL,
  `doctor_id` bigint(20) unsigned NOT NULL,
  `original_filename` varchar(255) NOT NULL,
  `stored_filename` varchar(255) NOT NULL,
  `file_type` enum('pdf','pptx','zip','rar') NOT NULL,
  `file_size_bytes` bigint(20) unsigned NOT NULL,
  `uploaded_by_user_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`material_id`),
  UNIQUE KEY `uq_stored_filename` (`stored_filename`),
  KEY `idx_lm_course` (`course_id`),
  KEY `idx_lm_doctor` (`doctor_id`),
  KEY `idx_lm_uploader` (`uploaded_by_user_id`),
  KEY `idx_lecture_materials_portal` (`portal_id`),
  CONSTRAINT `fk_lm_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`course_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_lm_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_lm_user` FOREIGN KEY (`uploaded_by_user_id`) REFERENCES `portal_users` (`user_id`) ON DELETE CASCADE,
  CONSTRAINT `fk_lecture_materials_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- evaluation_categories
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `evaluation_categories` (
  `category_key` varchar(40) NOT NULL,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `label` varchar(120) NOT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`category_key`,`portal_id`),
  KEY `idx_evaluation_categories_portal` (`portal_id`),
  CONSTRAINT `fk_evaluation_categories_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- evaluation_configs
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `evaluation_configs` (
  `config_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `term_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `course_id` bigint(20) unsigned NOT NULL,
  `doctor_id` bigint(20) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`config_id`),
  UNIQUE KEY `uq_eval_config_portal` (`term_id`,`course_id`,`doctor_id`,`portal_id`),
  KEY `idx_eval_config_term` (`term_id`),
  KEY `idx_eval_config_course` (`course_id`),
  KEY `idx_eval_config_doctor` (`doctor_id`),
  KEY `idx_evaluation_configs_portal` (`portal_id`),
  CONSTRAINT `fk_eval_config_term` FOREIGN KEY (`term_id`) REFERENCES `terms` (`term_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_eval_config_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`course_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_evaluation_configs_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- evaluation_config_items
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `evaluation_config_items` (
  `item_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `config_id` bigint(20) unsigned NOT NULL,
  `category_key` varchar(40) NOT NULL,
  `item_label` varchar(120) NOT NULL,
  `weight` decimal(6,2) NOT NULL DEFAULT 0.00,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`item_id`),
  KEY `idx_eval_item_config` (`config_id`),
  KEY `idx_eval_item_category` (`category_key`),
  KEY `idx_eval_item_category_portal` (`category_key`,`portal_id`),
  KEY `idx_evaluation_config_items_portal` (`portal_id`),
  CONSTRAINT `fk_eval_item_config` FOREIGN KEY (`config_id`) REFERENCES `evaluation_configs` (`config_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_eval_item_category` FOREIGN KEY (`category_key`,`portal_id`) REFERENCES `evaluation_categories` (`category_key`,`portal_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_evaluation_config_items_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- evaluation_grades
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `evaluation_grades` (
  `grade_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `term_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `course_id` bigint(20) unsigned NOT NULL,
  `doctor_id` bigint(20) unsigned NOT NULL,
  `student_id` bigint(20) unsigned NOT NULL,
  `attendance_score` decimal(5,2) DEFAULT NULL,
  `final_score` decimal(5,2) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`grade_id`),
  UNIQUE KEY `uq_eval_grade_portal` (`term_id`,`course_id`,`doctor_id`,`student_id`,`portal_id`),
  KEY `idx_eval_grade_term` (`term_id`),
  KEY `idx_eval_grade_course` (`course_id`),
  KEY `idx_eval_grade_doctor` (`doctor_id`),
  KEY `idx_eval_grade_student` (`student_id`),
  KEY `idx_evaluation_grades_portal` (`portal_id`),
  CONSTRAINT `fk_eval_grade_term` FOREIGN KEY (`term_id`) REFERENCES `terms` (`term_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_eval_grade_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`course_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_eval_grade_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_evaluation_grades_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- evaluation_grade_items
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `evaluation_grade_items` (
  `grade_item_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `grade_id` bigint(20) unsigned NOT NULL,
  `item_id` bigint(20) unsigned NOT NULL,
  `score` decimal(5,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`grade_item_id`),
  UNIQUE KEY `uq_eval_grade_item` (`grade_id`,`item_id`),
  KEY `idx_eval_grade_item_grade` (`grade_id`),
  KEY `idx_eval_grade_item_item` (`item_id`),
  KEY `idx_evaluation_grade_items_portal` (`portal_id`),
  CONSTRAINT `fk_eval_grade_item_grade` FOREIGN KEY (`grade_id`) REFERENCES `evaluation_grades` (`grade_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_evaluation_grade_items_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- floors
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `floors` (
  `floor_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `floor_name` varchar(80) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`floor_id`),
  UNIQUE KEY `uq_floors_name_portal` (`floor_name`,`portal_id`),
  KEY `idx_floors_portal` (`portal_id`),
  CONSTRAINT `fk_floors_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- rooms
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `rooms` (
  `room_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `floor_id` bigint(20) unsigned NOT NULL,
  `room_code` varchar(50) NOT NULL,
  `label` varchar(80) NOT NULL,
  `room_type` enum('room','lab') NOT NULL DEFAULT 'room',
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`room_id`),
  UNIQUE KEY `uq_rooms_code_portal` (`room_code`,`portal_id`),
  KEY `idx_rooms_floor` (`floor_id`),
  KEY `idx_rooms_active_floor` (`floor_id`,`is_active`),
  KEY `idx_rooms_portal` (`portal_id`),
  CONSTRAINT `fk_rooms_floor` FOREIGN KEY (`floor_id`) REFERENCES `floors` (`floor_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_rooms_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- events
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `events` (
  `event_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `title` varchar(200) NOT NULL,
  `description` text DEFAULT NULL,
  `week_id` bigint(20) unsigned DEFAULT NULL,
  `doctor_id` bigint(20) unsigned DEFAULT NULL,
  `room_code` varchar(50) DEFAULT NULL,
  `event_date` date NOT NULL,
  `start_time` time NOT NULL,
  `end_time` time NOT NULL,
  `created_by_admin_id` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`event_id`),
  KEY `idx_events_date` (`event_date`),
  KEY `idx_events_week` (`week_id`),
  KEY `idx_events_doctor` (`doctor_id`),
  KEY `idx_events_room` (`room_code`),
  KEY `idx_events_admin` (`created_by_admin_id`),
  KEY `idx_events_portal` (`portal_id`),
  CONSTRAINT `fk_events_admin` FOREIGN KEY (`created_by_admin_id`) REFERENCES `admins` (`admin_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_events_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_events_week` FOREIGN KEY (`week_id`) REFERENCES `weeks` (`week_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_events_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- audit_log
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `audit_log` (
  `audit_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `action` varchar(60) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `admin_id` bigint(20) unsigned DEFAULT NULL,
  `doctor_id` bigint(20) unsigned DEFAULT NULL,
  `course_id` bigint(20) unsigned DEFAULT NULL,
  `week_id` bigint(20) unsigned DEFAULT NULL,
  `schedule_id` bigint(20) unsigned DEFAULT NULL,
  `entity_type` varchar(60) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `entity_id` varchar(60) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `meta_json` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL,
  `ip_address` varchar(45) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_agent` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`audit_id`),
  KEY `idx_audit_action` (`action`),
  KEY `idx_audit_created` (`created_at`),
  KEY `idx_audit_admin` (`admin_id`),
  KEY `idx_audit_doctor` (`doctor_id`),
  KEY `idx_audit_course` (`course_id`),
  KEY `idx_audit_week` (`week_id`),
  KEY `idx_audit_schedule` (`schedule_id`),
  KEY `idx_audit_log_portal` (`portal_id`),
  CONSTRAINT `fk_audit_admin` FOREIGN KEY (`admin_id`) REFERENCES `admins` (`admin_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_audit_course` FOREIGN KEY (`course_id`) REFERENCES `courses` (`course_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_audit_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_audit_schedule` FOREIGN KEY (`schedule_id`) REFERENCES `doctor_schedules` (`schedule_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_audit_week` FOREIGN KEY (`week_id`) REFERENCES `weeks` (`week_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_audit_log_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- system_settings
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `system_settings` (
  `setting_key` varchar(100) NOT NULL,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `setting_value` text NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`,`portal_id`),
  KEY `idx_system_settings_portal` (`portal_id`),
  CONSTRAINT `fk_system_settings_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- activity_logs
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `activity_logs` (
  `log_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `portal_id` bigint(20) unsigned NOT NULL DEFAULT 1,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `username` varchar(100) DEFAULT NULL,
  `role` enum('admin','management','teacher','student') DEFAULT NULL,
  `action_type` varchar(50) NOT NULL,
  `action_category` varchar(50) NOT NULL,
  `target_type` varchar(50) DEFAULT NULL,
  `target_id` varchar(100) DEFAULT NULL,
  `target_name` varchar(255) DEFAULT NULL,
  `details` text DEFAULT NULL,
  `old_value` text DEFAULT NULL,
  `new_value` text DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text DEFAULT NULL,
  `page_url` varchar(500) DEFAULT NULL,
  `result` enum('success','failure','error') NOT NULL DEFAULT 'success',
  `error_message` text DEFAULT NULL,
  `response_time_ms` int(10) unsigned DEFAULT NULL COMMENT 'Request duration in milliseconds',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`log_id`),
  KEY `idx_user_id` (`user_id`),
  KEY `idx_username` (`username`),
  KEY `idx_action_type` (`action_type`),
  KEY `idx_action_category` (`action_category`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_result` (`result`),
  KEY `idx_response_time` (`response_time_ms`),
  KEY `idx_activity_logs_portal` (`portal_id`),
  CONSTRAINT `fk_activity_logs_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE NO ACTION ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- schema_versions
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `schema_versions` (
  `schema_name` varchar(64) NOT NULL,
  `version` int(11) NOT NULL,
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`schema_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- portal_user_access
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `portal_user_access` (
  `user_id` bigint(20) unsigned NOT NULL,
  `portal_id` bigint(20) unsigned NOT NULL,
  `doctor_id` bigint(20) unsigned DEFAULT NULL COMMENT 'this person''s doctor record in this portal',
  `student_id` bigint(20) unsigned DEFAULT NULL COMMENT 'this person''s student record in this portal',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`,`portal_id`),
  KEY `idx_pua_portal` (`portal_id`),
  KEY `idx_pua_doctor` (`doctor_id`),
  KEY `idx_pua_student` (`student_id`),
  CONSTRAINT `fk_pua_user` FOREIGN KEY (`user_id`) REFERENCES `portal_users` (`user_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_pua_portal` FOREIGN KEY (`portal_id`) REFERENCES `portals` (`portal_id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_pua_doctor` FOREIGN KEY (`doctor_id`) REFERENCES `doctors` (`doctor_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_pua_student` FOREIGN KEY (`student_id`) REFERENCES `students` (`student_id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- login_attempts (global: login throttling)
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `login_attempts` (
  `attempt_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `identifier` varchar(190) DEFAULT NULL COMMENT 'username that was tried',
  `ip` varbinary(16) DEFAULT NULL COMMENT 'INET6_ATON(ip)',
  `succeeded` tinyint(1) NOT NULL DEFAULT 0,
  `attempted_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`attempt_id`),
  KEY `idx_la_identifier` (`identifier`,`attempted_at`),
  KEY `idx_la_ip` (`ip`,`attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------
-- security_log (global: security audit, keep 12+ months, never purged with activity_logs)
-- ----------------------------------------
CREATE TABLE IF NOT EXISTS `security_log` (
  `log_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `occurred_at` datetime NOT NULL DEFAULT current_timestamp(),
  `event` varchar(60) NOT NULL COMMENT 'login, login_failed, portal_selected, master_login, master_action, permission_change ...',
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `portal_id` bigint(20) unsigned DEFAULT NULL COMMENT 'portal the event happened in (NULL = global)',
  `ip` varbinary(16) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `is_master` tinyint(1) NOT NULL DEFAULT 0 COMMENT '1 = done in a master-key session',
  `details` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'JSON. Never contains passwords, tokens or the master key',
  PRIMARY KEY (`log_id`),
  KEY `idx_sl_event` (`event`,`occurred_at`),
  KEY `idx_sl_user` (`user_id`,`occurred_at`),
  KEY `idx_sl_portal` (`portal_id`,`occurred_at`),
  KEY `idx_sl_master` (`is_master`,`occurred_at`),
  CONSTRAINT `chk_security_log_details_json` CHECK (`details` IS NULL OR JSON_VALID(`details`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
--  Seed data: the Digital Marketing portal (portal_id = 1) and what the app
--  assumes exists (academic year 1, terms 1 and 2, evaluation categories).
-- =====================================================================
INSERT IGNORE INTO `portals` (`portal_id`, `portal_code`, `portal_name`, `is_active`) VALUES (1, 'dm', 'Digital Marketing', 1);

INSERT IGNORE INTO `academic_years` (`academic_year_id`, `portal_id`, `label`, `status`) VALUES (1, 1, '2025-2026', 'active');

INSERT IGNORE INTO `terms` (`term_id`, `portal_id`, `academic_year_id`, `label`, `semester`, `status`) VALUES
  (1, 1, 1, 'Semester 1', 1, 'closed'),
  (2, 1, 1, 'Semester 2', 2, 'active');

INSERT IGNORE INTO `evaluation_categories` (`category_key`, `portal_id`, `label`, `sort_order`) VALUES
  ('attendance',    1, 'Attendance',    0),
  ('participation', 1, 'Participation', 1),
  ('projects',      1, 'Projects',      2),
  ('quizzes',       1, 'Quizzes',       3),
  ('exams',         1, 'Exams',         4),
  ('presentations', 1, 'Presentations', 5),
  ('assignments',   1, 'Assignments',   6);

INSERT INTO `schema_versions` (`schema_name`, `version`) VALUES ('dmportal', 6)
  ON DUPLICATE KEY UPDATE `version` = GREATEST(`version`, 6);
INSERT INTO `schema_versions` (`schema_name`, `version`) VALUES ('single_database', 1)
  ON DUPLICATE KEY UPDATE `version` = GREATEST(`version`, 1);

SET FOREIGN_KEY_CHECKS = 1;
