-- ============================================================================
-- RentEase - Phase 4 Safe Database Migration
-- Notice Board, Visitor Management & Expense Management
-- Non-destructive upgrade compatible with MySQL 8.0+ & MariaDB 10.4+
-- ============================================================================

USE `rentease_db`;

-- 1. Upgrade notices table (priority, is_pinned, publish_date, draft status)
ALTER TABLE `notices`
  MODIFY COLUMN `status` ENUM('active', 'draft', 'archived') NOT NULL DEFAULT 'active';

SET @col_nprio := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notices' AND COLUMN_NAME = 'priority'
);
SET @sql_nprio := IF(
  @col_nprio = 0,
  "ALTER TABLE `notices` ADD COLUMN `priority` ENUM('normal', 'important', 'urgent') NOT NULL DEFAULT 'normal' AFTER `target_audience`",
  'SELECT 1'
);
PREPARE stmt_np FROM @sql_nprio;
EXECUTE stmt_np;
DEALLOCATE PREPARE stmt_np;

SET @col_npin := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notices' AND COLUMN_NAME = 'is_pinned'
);
SET @sql_npin := IF(
  @col_npin = 0,
  'ALTER TABLE `notices` ADD COLUMN `is_pinned` TINYINT(1) NOT NULL DEFAULT 0 AFTER `priority`',
  'SELECT 1'
);
PREPARE stmt_npin FROM @sql_npin;
EXECUTE stmt_npin;
DEALLOCATE PREPARE stmt_npin;

SET @col_npub := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notices' AND COLUMN_NAME = 'publish_date'
);
SET @sql_npub := IF(
  @col_npub = 0,
  'ALTER TABLE `notices` ADD COLUMN `publish_date` DATE NULL AFTER `is_pinned`',
  'SELECT 1'
);
PREPARE stmt_npub FROM @sql_npub;
EXECUTE stmt_npub;
DEALLOCATE PREPARE stmt_npub;

UPDATE `notices` SET `priority` = 'urgent', `is_pinned` = 1 WHERE `is_urgent` = 1 AND `priority` = 'normal';
UPDATE `notices` SET `publish_date` = DATE(`created_at`) WHERE `publish_date` IS NULL;

-- 2. Upgrade visitors table (authorized_by, notes, active visitor index)
SET @col_vauth := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'visitors' AND COLUMN_NAME = 'authorized_by'
);
SET @sql_vauth := IF(
  @col_vauth = 0,
  'ALTER TABLE `visitors` ADD COLUMN `authorized_by` VARCHAR(120) NULL AFTER `logged_by`',
  'SELECT 1'
);
PREPARE stmt_va FROM @sql_vauth;
EXECUTE stmt_va;
DEALLOCATE PREPARE stmt_va;

SET @col_vnotes := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'visitors' AND COLUMN_NAME = 'notes'
);
SET @sql_vnotes := IF(
  @col_vnotes = 0,
  'ALTER TABLE `visitors` ADD COLUMN `notes` TEXT NULL AFTER `authorized_by`',
  'SELECT 1'
);
PREPARE stmt_vn FROM @sql_vnotes;
EXECUTE stmt_vn;
DEALLOCATE PREPARE stmt_vn;

SET @idx_vactive := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'visitors' AND INDEX_NAME = 'idx_visitors_active'
);
SET @sql_vactive := IF(
  @idx_vactive = 0,
  'ALTER TABLE `visitors` ADD KEY `idx_visitors_active` (`building_id`, `exit_time`)',
  'SELECT 1'
);
PREPARE stmt_vi FROM @sql_vactive;
EXECUTE stmt_vi;
DEALLOCATE PREPARE stmt_vi;

-- 3. Upgrade expenses table (VARCHAR category, payment_method, receipt_path)
ALTER TABLE `expenses`
  MODIFY COLUMN `category` VARCHAR(80) NOT NULL DEFAULT 'Other';

UPDATE `expenses` SET `category` = 'Caretaker Salary'          WHERE `category` = 'caretaker_salary';
UPDATE `expenses` SET `category` = 'Cleaning'                  WHERE `category` = 'cleaning';
UPDATE `expenses` SET `category` = 'Repairs'                   WHERE `category` = 'repairs';
UPDATE `expenses` SET `category` = 'Lift Servicing'            WHERE `category` = 'lift_servicing';
UPDATE `expenses` SET `category` = 'Electricity (Common Area)' WHERE `category` = 'utility_common';
UPDATE `expenses` SET `category` = 'Security'                  WHERE `category` = 'security';
UPDATE `expenses` SET `category` = 'Other'                     WHERE `category` = 'other';

SET @col_epm := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND COLUMN_NAME = 'payment_method'
);
SET @sql_epm := IF(
  @col_epm = 0,
  "ALTER TABLE `expenses` ADD COLUMN `payment_method` ENUM('cash', 'bank', 'bkash', 'nagad', 'other') NOT NULL DEFAULT 'cash' AFTER `expense_date`",
  'SELECT 1'
);
PREPARE stmt_epm FROM @sql_epm;
EXECUTE stmt_epm;
DEALLOCATE PREPARE stmt_epm;

SET @col_erec := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'expenses' AND COLUMN_NAME = 'receipt_path'
);
SET @sql_erec := IF(
  @col_erec = 0,
  'ALTER TABLE `expenses` ADD COLUMN `receipt_path` VARCHAR(255) NULL AFTER `description`',
  'SELECT 1'
);
PREPARE stmt_erec FROM @sql_erec;
EXECUTE stmt_erec;
DEALLOCATE PREPARE stmt_erec;
