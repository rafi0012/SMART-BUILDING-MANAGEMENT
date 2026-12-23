-- ============================================================================
-- RentEase - Phase 5 Safe Database Migration
-- Monthly Rent Management & Utility Bill Management
-- Non-destructive upgrade compatible with MySQL 8.0+ & MariaDB 10.4+
-- ============================================================================

USE `rentease_db`;

-- 1. Upgrade rent_bills with issue_date, base_rent, discount_amount, adjustment_amount, late_fee
SET @col_rb_issue := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rent_bills' AND COLUMN_NAME = 'issue_date'
);
SET @sql_rb_issue := IF(
  @col_rb_issue = 0,
  'ALTER TABLE `rent_bills` ADD COLUMN `issue_date` DATE NULL AFTER `bill_year`',
  'SELECT 1'
);
PREPARE stmt_rbi FROM @sql_rb_issue;
EXECUTE stmt_rbi;
DEALLOCATE PREPARE stmt_rbi;

SET @col_rb_base := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rent_bills' AND COLUMN_NAME = 'base_rent'
);
SET @sql_rb_base := IF(
  @col_rb_base = 0,
  'ALTER TABLE `rent_bills` ADD COLUMN `base_rent` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `issue_date`',
  'SELECT 1'
);
PREPARE stmt_rbb FROM @sql_rb_base;
EXECUTE stmt_rbb;
DEALLOCATE PREPARE stmt_rbb;

SET @col_rb_disc := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rent_bills' AND COLUMN_NAME = 'discount_amount'
);
SET @sql_rb_disc := IF(
  @col_rb_disc = 0,
  'ALTER TABLE `rent_bills` ADD COLUMN `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `base_rent`',
  'SELECT 1'
);
PREPARE stmt_rbd FROM @sql_rb_disc;
EXECUTE stmt_rbd;
DEALLOCATE PREPARE stmt_rbd;

SET @col_rb_adj := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rent_bills' AND COLUMN_NAME = 'adjustment_amount'
);
SET @sql_rb_adj := IF(
  @col_rb_adj = 0,
  'ALTER TABLE `rent_bills` ADD COLUMN `adjustment_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `discount_amount`',
  'SELECT 1'
);
PREPARE stmt_rba FROM @sql_rb_adj;
EXECUTE stmt_rba;
DEALLOCATE PREPARE stmt_rba;

SET @col_rb_late := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rent_bills' AND COLUMN_NAME = 'late_fee'
);
SET @sql_rb_late := IF(
  @col_rb_late = 0,
  'ALTER TABLE `rent_bills` ADD COLUMN `late_fee` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `adjustment_amount`',
  'SELECT 1'
);
PREPARE stmt_rbl FROM @sql_rb_late;
EXECUTE stmt_rbl;
DEALLOCATE PREPARE stmt_rbl;

UPDATE `rent_bills` SET `issue_date` = DATE(`created_at`) WHERE `issue_date` IS NULL;
UPDATE `rent_bills` SET `base_rent` = `amount` WHERE `base_rent` = 0.00 AND `amount` > 0;

-- 2. Upgrade utility_bills for category-based bills, issue_date, and optional reference
SET @col_ub_cat := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'utility_bills' AND COLUMN_NAME = 'utility_category'
);
SET @sql_ub_cat := IF(
  @col_ub_cat = 0,
  "ALTER TABLE `utility_bills` ADD COLUMN `utility_category` VARCHAR(60) NOT NULL DEFAULT 'Other Utility Bill' AFTER `bill_year`",
  'SELECT 1'
);
PREPARE stmt_ubc FROM @sql_ub_cat;
EXECUTE stmt_ubc;
DEALLOCATE PREPARE stmt_ubc;

SET @col_ub_issue := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'utility_bills' AND COLUMN_NAME = 'issue_date'
);
SET @sql_ub_issue := IF(
  @col_ub_issue = 0,
  'ALTER TABLE `utility_bills` ADD COLUMN `issue_date` DATE NULL AFTER `utility_category`',
  'SELECT 1'
);
PREPARE stmt_ubi FROM @sql_ub_issue;
EXECUTE stmt_ubi;
DEALLOCATE PREPARE stmt_ubi;

SET @col_ub_ref := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'utility_bills' AND COLUMN_NAME = 'bill_reference'
);
SET @sql_ub_ref := IF(
  @col_ub_ref = 0,
  'ALTER TABLE `utility_bills` ADD COLUMN `bill_reference` VARCHAR(100) NULL AFTER `other_description`',
  'SELECT 1'
);
PREPARE stmt_ubr FROM @sql_ub_ref;
EXECUTE stmt_ubr;
DEALLOCATE PREPARE stmt_ubr;

UPDATE `utility_bills` SET `issue_date` = DATE(`created_at`) WHERE `issue_date` IS NULL;

-- Replace old single-row-per-month unique key so multiple categories / distinct references work
SET @idx_old_ub := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'utility_bills' AND INDEX_NAME = 'uq_utility_bill_period'
);
SET @sql_drop_ub := IF(
  @idx_old_ub > 0,
  'ALTER TABLE `utility_bills` DROP INDEX `uq_utility_bill_period`',
  'SELECT 1'
);
PREPARE stmt_dub FROM @sql_drop_ub;
EXECUTE stmt_dub;
DEALLOCATE PREPARE stmt_dub;

SET @idx_new_ub := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'utility_bills' AND INDEX_NAME = 'uq_utility_cat_period_ref'
);
SET @sql_new_ub := IF(
  @idx_new_ub = 0,
  'ALTER TABLE `utility_bills` ADD UNIQUE KEY `uq_utility_cat_period_ref` (`tenant_id`, `utility_category`, `bill_month`, `bill_year`, `bill_reference`)',
  'SELECT 1'
);
PREPARE stmt_nub FROM @sql_new_ub;
EXECUTE stmt_nub;
DEALLOCATE PREPARE stmt_nub;
