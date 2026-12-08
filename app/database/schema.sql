-- Grade Book v2 Schema (Philippine College Class Record)
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `audit_log`;
DROP TABLE IF EXISTS `period_submissions`;
DROP TABLE IF EXISTS `student_class_statuses`;
DROP TABLE IF EXISTS `student_scores`;
DROP TABLE IF EXISTS `assessments`;
DROP TABLE IF EXISTS `class_enrollments`;
DROP TABLE IF EXISTS `grading_components`;
DROP TABLE IF EXISTS `class_sections`;
DROP TABLE IF EXISTS `grading_scale`;
DROP TABLE IF EXISTS `grading_settings`;
DROP TABLE IF EXISTS `grading_periods`;
DROP TABLE IF EXISTS `terms`;
DROP TABLE IF EXISTS `login_lockouts`;
DROP TABLE IF EXISTS `users`;

CREATE TABLE `users` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_code` VARCHAR(40) NULL,
  `email` VARCHAR(190) NOT NULL,
  `first_name` VARCHAR(100) NOT NULL,
  `last_name` VARCHAR(100) NOT NULL,
  `role` ENUM('admin','faculty','student') NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `must_change_password` TINYINT(1) NOT NULL DEFAULT 0,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`),
  UNIQUE KEY `uq_users_code` (`user_code`),
  KEY `idx_users_role_active` (`role`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `login_lockouts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `scope_type` ENUM('account','ip') NOT NULL,
  `scope_key` VARCHAR(190) NOT NULL,
  `failed_attempts` INT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until` DATETIME NULL,
  `last_attempt_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_lockout_scope` (`scope_type`, `scope_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `terms` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(120) NOT NULL,
  `is_active` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_terms_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `grading_periods` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `term_id` BIGINT UNSIGNED NOT NULL,
  `name` VARCHAR(60) NOT NULL,
  `weight_percent` DECIMAL(5,2) NOT NULL,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_term_period` (`term_id`, `name`),
  CONSTRAINT `fk_periods_term` FOREIGN KEY (`term_id`) REFERENCES `terms` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `grading_settings` (
  `setting_key` VARCHAR(60) NOT NULL,
  `setting_value` VARCHAR(120) NOT NULL,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `grading_scale` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `min_score` DECIMAL(5,2) NOT NULL,
  `max_score` DECIMAL(5,2) NOT NULL,
  `equivalent` VARCHAR(10) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_scale_range` (`min_score`, `max_score`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `class_sections` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `term_id` BIGINT UNSIGNED NOT NULL,
  `subject_code` VARCHAR(40) NOT NULL,
  `subject_name` VARCHAR(150) NOT NULL,
  `units` DECIMAL(3,1) NOT NULL DEFAULT 3.0,
  `section` VARCHAR(80) NOT NULL,
  `faculty_id` BIGINT UNSIGNED NOT NULL,
  `setup_unlocked` TINYINT(1) NOT NULL DEFAULT 0,
  `setup_unlock_reason` VARCHAR(500) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_term_subject_section` (`term_id`, `subject_code`, `section`),
  KEY `idx_class_faculty` (`faculty_id`),
  CONSTRAINT `fk_class_term` FOREIGN KEY (`term_id`) REFERENCES `terms` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_class_faculty` FOREIGN KEY (`faculty_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `grading_components` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_section_id` BIGINT UNSIGNED NOT NULL,
  `name` VARCHAR(80) NOT NULL,
  `weight_percent` DECIMAL(5,2) NOT NULL,
  `sort_order` INT UNSIGNED NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_class_component` (`class_section_id`, `name`),
  CONSTRAINT `fk_component_class` FOREIGN KEY (`class_section_id`) REFERENCES `class_sections` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `class_enrollments` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_section_id` BIGINT UNSIGNED NOT NULL,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `enrolled_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_enrollment` (`class_section_id`, `student_id`),
  KEY `idx_enrollment_student` (`student_id`),
  CONSTRAINT `fk_enroll_class` FOREIGN KEY (`class_section_id`) REFERENCES `class_sections` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_enroll_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `assessments` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_section_id` BIGINT UNSIGNED NOT NULL,
  `period_id` BIGINT UNSIGNED NOT NULL,
  `component_id` BIGINT UNSIGNED NOT NULL,
  `title` VARCHAR(150) NOT NULL,
  `max_score` DECIMAL(8,2) NOT NULL,
  `assessment_date` DATE NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_assessment_unique` (`class_section_id`, `period_id`, `component_id`, `title`),
  KEY `idx_assess_class_period` (`class_section_id`, `period_id`),
  CONSTRAINT `fk_assess_class` FOREIGN KEY (`class_section_id`) REFERENCES `class_sections` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_assess_period` FOREIGN KEY (`period_id`) REFERENCES `grading_periods` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_assess_component` FOREIGN KEY (`component_id`) REFERENCES `grading_components` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `student_scores` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `assessment_id` BIGINT UNSIGNED NOT NULL,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `status` ENUM('scored','excused') NOT NULL DEFAULT 'scored',
  `score` DECIMAL(8,2) NULL,
  `updated_by` BIGINT UNSIGNED NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_assessment_student` (`assessment_id`, `student_id`),
  KEY `idx_scores_student` (`student_id`),
  CONSTRAINT `fk_score_assessment` FOREIGN KEY (`assessment_id`) REFERENCES `assessments` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_score_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `student_class_statuses` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_section_id` BIGINT UNSIGNED NOT NULL,
  `student_id` BIGINT UNSIGNED NOT NULL,
  `special_status` ENUM('NONE','INC','DRP') NOT NULL DEFAULT 'NONE',
  `note` VARCHAR(500) NULL,
  `updated_by` BIGINT UNSIGNED NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_class_student_status` (`class_section_id`, `student_id`),
  CONSTRAINT `fk_status_class` FOREIGN KEY (`class_section_id`) REFERENCES `class_sections` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_status_student` FOREIGN KEY (`student_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `period_submissions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `class_section_id` BIGINT UNSIGNED NOT NULL,
  `period_id` BIGINT UNSIGNED NOT NULL,
  `status` ENUM('open','submitted') NOT NULL DEFAULT 'open',
  `submitted_by` BIGINT UNSIGNED NULL,
  `submitted_at` DATETIME NULL,
  `unlocked_by` BIGINT UNSIGNED NULL,
  `unlocked_at` DATETIME NULL,
  `unlock_reason` VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_class_period_sub` (`class_section_id`, `period_id`),
  CONSTRAINT `fk_sub_class` FOREIGN KEY (`class_section_id`) REFERENCES `class_sections` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_sub_period` FOREIGN KEY (`period_id`) REFERENCES `grading_periods` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `audit_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor_id` BIGINT UNSIGNED NULL,
  `actor_name` VARCHAR(150) NOT NULL,
  `actor_role` VARCHAR(20) NOT NULL,
  `action_type` VARCHAR(40) NOT NULL,
  `class_section_id` BIGINT UNSIGNED NULL,
  `period_id` BIGINT UNSIGNED NULL,
  `student_id` BIGINT UNSIGNED NULL,
  `assessment_id` BIGINT UNSIGNED NULL,
  `student_label` VARCHAR(200) NULL,
  `assessment_label` VARCHAR(200) NULL,
  `old_value` VARCHAR(255) NULL,
  `new_value` VARCHAR(255) NULL,
  `reason` VARCHAR(500) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_class_time` (`class_section_id`, `created_at`),
  KEY `idx_audit_cell` (`assessment_id`, `student_id`, `created_at`),
  KEY `idx_audit_actor_time` (`actor_id`, `created_at`),
  KEY `idx_audit_time` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
