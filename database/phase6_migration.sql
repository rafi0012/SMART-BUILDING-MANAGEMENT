-- ============================================================================
-- RentEase - Phase 6 Safe Database Migration
-- Payment Management & Digital Receipts
-- Non-destructive upgrade compatible with MySQL 8.0+ & MariaDB 10.4+
-- ============================================================================

USE `rentease_db`;

-- 1. Expand payments.payment_method to support Rocket and Other alongside Cash, Bank, bKash, Nagad
ALTER TABLE `payments`
  MODIFY COLUMN `payment_method` ENUM('cash', 'bank', 'bkash', 'nagad', 'rocket', 'other') NOT NULL DEFAULT 'cash';

-- 2. Add index on (building_id, payment_method, transaction_id) if not already present
SET @idx_pay_tx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND INDEX_NAME = 'idx_payments_building_tx'
);
SET @sql_pay_tx := IF(
  @idx_pay_tx = 0,
  'ALTER TABLE `payments` ADD KEY `idx_payments_building_tx` (`building_id`, `payment_method`, `transaction_id`)',
  'SELECT 1'
);
PREPARE stmt_ptx FROM @sql_pay_tx;
EXECUTE stmt_ptx;
DEALLOCATE PREPARE stmt_ptx;
