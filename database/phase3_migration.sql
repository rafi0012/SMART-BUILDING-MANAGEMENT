-- ============================================================================
-- RentEase - Phase 3 Safe Database Migration
-- Complaint, Maintenance & Caretaker Management
-- Non-destructive upgrade compatible with MySQL 8.0+ & MariaDB 10.4+
-- ============================================================================

USE `rentease_db`;

-- 1. Add Caretaker address & joining_date to users if missing
SET @col_addr := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'address'
);
SET @sql_addr := IF(
  @col_addr = 0,
  'ALTER TABLE `users` ADD COLUMN `address` VARCHAR(255) NULL AFTER `phone`',
  'SELECT 1'
);
PREPARE stmt_addr FROM @sql_addr;
EXECUTE stmt_addr;
DEALLOCATE PREPARE stmt_addr;

SET @col_join := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'joining_date'
);
SET @sql_join := IF(
  @col_join = 0,
  'ALTER TABLE `users` ADD COLUMN `joining_date` DATE NULL AFTER `monthly_salary`',
  'SELECT 1'
);
PREPARE stmt_join FROM @sql_join;
EXECUTE stmt_join;
DEALLOCATE PREPARE stmt_join;

-- Backfill existing caretakers' joining_date if NULL
UPDATE `users`
SET `joining_date` = DATE(`created_at`)
WHERE `role` = 'caretaker' AND `joining_date` IS NULL;

-- 2. Upgrade complaints.category to VARCHAR(80) supporting all Phase 3 categories
ALTER TABLE `complaints`
  MODIFY COLUMN `category` VARCHAR(80) NOT NULL DEFAULT 'Other';

UPDATE `complaints` SET `category` = 'Water Problem'       WHERE `category` = 'plumbing';
UPDATE `complaints` SET `category` = 'Electricity Problem' WHERE `category` = 'electrical';
UPDATE `complaints` SET `category` = 'Cleaning Problem'    WHERE `category` = 'cleaning';
UPDATE `complaints` SET `category` = 'Security Problem'    WHERE `category` = 'security';
UPDATE `complaints` SET `category` = 'Other'               WHERE `category` IN ('appliance', 'structural', 'other');

-- 3. Upgrade maintenance_tasks (status enum with 'assigned', deadline, completion_photo)
ALTER TABLE `maintenance_tasks`
  MODIFY COLUMN `status` ENUM('pending', 'assigned', 'in_progress', 'completed', 'cancelled') NOT NULL DEFAULT 'pending';

SET @col_deadline := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'maintenance_tasks' AND COLUMN_NAME = 'deadline'
);
SET @sql_deadline := IF(
  @col_deadline = 0,
  'ALTER TABLE `maintenance_tasks` ADD COLUMN `deadline` DATE NULL AFTER `scheduled_date`',
  'SELECT 1'
);
PREPARE stmt_dl FROM @sql_deadline;
EXECUTE stmt_dl;
DEALLOCATE PREPARE stmt_dl;

SET @col_cphoto := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'maintenance_tasks' AND COLUMN_NAME = 'completion_photo'
);
SET @sql_cphoto := IF(
  @col_cphoto = 0,
  'ALTER TABLE `maintenance_tasks` ADD COLUMN `completion_photo` VARCHAR(255) NULL AFTER `repair_cost`',
  'SELECT 1'
);
PREPARE stmt_cp FROM @sql_cphoto;
EXECUTE stmt_cp;
DEALLOCATE PREPARE stmt_cp;

-- 4. Create complaint_updates table for timeline, responses & internal notes
CREATE TABLE IF NOT EXISTS `complaint_updates` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `building_id` BIGINT UNSIGNED NOT NULL,
  `complaint_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NULL,
  `status` VARCHAR(40) NULL,
  `comment` TEXT NOT NULL,
  `is_internal` TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_comp_updates_complaint` (`complaint_id`, `created_at`),
  KEY `idx_comp_updates_building` (`building_id`),
  CONSTRAINT `fk_comp_updates_building` FOREIGN KEY (`building_id`) REFERENCES `buildings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_comp_updates_complaint` FOREIGN KEY (`complaint_id`) REFERENCES `complaints` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_comp_updates_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Create maintenance_updates table for progress notes & completion photos
CREATE TABLE IF NOT EXISTS `maintenance_updates` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `building_id` BIGINT UNSIGNED NOT NULL,
  `task_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NULL,
  `status` VARCHAR(40) NULL,
  `notes` TEXT NOT NULL,
  `photo_path` VARCHAR(255) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_maint_updates_task` (`task_id`, `created_at`),
  KEY `idx_maint_updates_building` (`building_id`),
  CONSTRAINT `fk_maint_updates_building` FOREIGN KEY (`building_id`) REFERENCES `buildings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_maint_updates_task` FOREIGN KEY (`task_id`) REFERENCES `maintenance_tasks` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_maint_updates_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
