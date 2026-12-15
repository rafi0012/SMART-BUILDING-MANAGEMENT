-- ============================================================================
-- RentEase - Phase 2 Safe Database Migration
-- Upgrades existing Phase 1 database without dropping tables or seed data.
-- Compatible with MySQL 8.0+ and MariaDB 10.4+ (XAMPP)
-- ============================================================================

USE `rentease_db`;

-- 1. Support safe flat deactivation ('inactive') in units.status
ALTER TABLE `units`
  MODIFY COLUMN `status` ENUM('vacant', 'occupied', 'maintenance', 'inactive') NOT NULL DEFAULT 'vacant';

-- 2. Add present_address column to tenants if not already present
SET @col_exists := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'tenants'
    AND COLUMN_NAME = 'present_address'
);
SET @sql_add_col := IF(
  @col_exists = 0,
  'ALTER TABLE `tenants` ADD COLUMN `present_address` VARCHAR(255) NULL AFTER `permanent_address`',
  'SELECT 1'
);
PREPARE stmt_col FROM @sql_add_col;
EXECUTE stmt_col;
DEALLOCATE PREPARE stmt_col;

-- Backfill present_address for existing active tenants if NULL
UPDATE `tenants` t
LEFT JOIN `units` u ON u.id = t.unit_id
LEFT JOIN `buildings` b ON b.id = t.building_id
SET t.present_address = CONCAT(
  COALESCE(CONCAT('Flat ', u.unit_number, ', '), ''),
  COALESCE(b.name, 'Building'),
  IF(b.address IS NOT NULL AND b.address <> '', CONCAT(', ', b.address), '')
)
WHERE t.present_address IS NULL;

-- 3. Upgrade tenants.status to ('active', 'inactive', 'former') safely
ALTER TABLE `tenants`
  MODIFY COLUMN `status` ENUM('active', 'inactive', 'former', 'moved_out') NOT NULL DEFAULT 'active';

UPDATE `tenants`
SET `status` = 'former'
WHERE `status` = 'moved_out';

ALTER TABLE `tenants`
  MODIFY COLUMN `status` ENUM('active', 'inactive', 'former') NOT NULL DEFAULT 'active';

-- 4. Prevent duplicate NID numbers within the same building
SET @idx_exists := (
  SELECT COUNT(*)
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'tenants'
    AND INDEX_NAME = 'uq_tenants_building_nid'
);
SET @sql_add_idx := IF(
  @idx_exists = 0,
  'ALTER TABLE `tenants` ADD UNIQUE KEY `uq_tenants_building_nid` (`building_id`, `nid_number`)',
  'SELECT 1'
);
PREPARE stmt_idx FROM @sql_add_idx;
EXECUTE stmt_idx;
DEALLOCATE PREPARE stmt_idx;
