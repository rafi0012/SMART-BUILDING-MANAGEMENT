-- ============================================================================
-- RentEase - Smart Building Management System
-- Database Schema & Initial Seed Data
-- MySQL 8.0+ / MariaDB 10.4+ (XAMPP Compatible)
-- Designed for single-building operation with multi-building SaaS readiness
-- ============================================================================

CREATE DATABASE IF NOT EXISTS `rentease_db`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `rentease_db`;

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Drop tables in reverse dependency order for clean re-install
DROP TABLE IF EXISTS `receipts`;
DROP TABLE IF EXISTS `notifications`;
DROP TABLE IF EXISTS `expenses`;
DROP TABLE IF EXISTS `visitors`;
DROP TABLE IF EXISTS `notices`;
DROP TABLE IF EXISTS `maintenance_tasks`;
DROP TABLE IF EXISTS `complaints`;
DROP TABLE IF EXISTS `payments`;
DROP TABLE IF EXISTS `utility_bills`;
DROP TABLE IF EXISTS `rent_bills`;
DROP TABLE IF EXISTS `tenants`;
DROP TABLE IF EXISTS `units`;
DROP TABLE IF EXISTS `users`;
DROP TABLE IF EXISTS `buildings`;

SET FOREIGN_KEY_CHECKS = 1;

-- ----------------------------------------------------------------------------
-- 1. buildings (Core tenant-isolation anchor for future Multi-Building SaaS)
-- ----------------------------------------------------------------------------
CREATE TABLE `buildings` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(150) NOT NULL,
  `code` VARCHAR(30) NOT NULL,
  `address` VARCHAR(255) NOT NULL,
  `city` VARCHAR(100) NOT NULL DEFAULT 'Dhaka',
  `total_floors` TINYINT UNSIGNED NOT NULL DEFAULT 1,
  `contact_phone` VARCHAR(30) NULL,
  `contact_email` VARCHAR(150) NULL,
  `currency_symbol` VARCHAR(10) NOT NULL DEFAULT 'BDT',
  `status` ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_buildings_code` (`code`),
  KEY `idx_buildings_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 2. users (Admin / Building Owner, Tenant, Caretaker accounts)
-- ----------------------------------------------------------------------------
CREATE TABLE `users` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `building_id` BIGINT UNSIGNED NULL,
  `name` VARCHAR(120) NOT NULL,
  `email` VARCHAR(150) NOT NULL,
  `phone` VARCHAR(30) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `role` ENUM('admin', 'tenant', 'caretaker') NOT NULL,
  `specialty` VARCHAR(100) NULL COMMENT 'Caretaker skill/role e.g. Electrical, Plumbing, General',
  `monthly_salary` DECIMAL(12,2) NULL DEFAULT NULL COMMENT 'Caretaker monthly salary',
  `avatar_path` VARCHAR(255) NULL,
  `status` ENUM('active', 'inactive', 'suspended') NOT NULL DEFAULT 'active',
  `last_login_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_building_role` (`building_id`, `role`),
  KEY `idx_users_status` (`status`),
  CONSTRAINT `fk_users_building` FOREIGN KEY (`building_id`) REFERENCES `buildings` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 3. units (Flats / Apartments within a building)
-- ----------------------------------------------------------------------------
CREATE TABLE `units` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `building_id` BIGINT UNSIGNED NOT NULL,
  `unit_number` VARCHAR(30) NOT NULL,
  `floor_number` TINYINT UNSIGNED NOT NULL,
  `size_sqft` SMALLINT UNSIGNED NOT NULL,
  `bedrooms` TINYINT UNSIGNED NOT NULL DEFAULT 2,
  `bathrooms` TINYINT UNSIGNED NOT NULL DEFAULT 2,
  `monthly_rent` DECIMAL(12,2) NOT NULL,
  `status` ENUM('vacant', 'occupied', 'maintenance', 'inactive') NOT NULL DEFAULT 'vacant',
  `notes` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_units_building_unit` (`building_id`, `unit_number`),
  KEY `idx_units_building_status` (`building_id`, `status`),
  CONSTRAINT `fk_units_building` FOREIGN KEY (`building_id`) REFERENCES `buildings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 4. tenants (Tenant profile & flat assignment linked to users)
-- ----------------------------------------------------------------------------
CREATE TABLE `tenants` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `building_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `unit_id` BIGINT UNSIGNED NULL,
  `nid_number` VARCHAR(50) NOT NULL,
  `permanent_address` VARCHAR(255) NOT NULL,
  `present_address` VARCHAR(255) NULL,
  `emergency_contact_name` VARCHAR(120) NULL,
  `emergency_contact_phone` VARCHAR(30) NULL,
  `move_in_date` DATE NOT NULL,
  `move_out_date` DATE NULL,
  `security_deposit` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `status` ENUM('active', 'inactive', 'former') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tenants_user` (`user_id`),
  UNIQUE KEY `uq_tenants_building_nid` (`building_id`, `nid_number`),
  KEY `idx_tenants_building_status` (`building_id`, `status`),
  KEY `idx_tenants_unit` (`unit_id`),
  CONSTRAINT `fk_tenants_building` FOREIGN KEY (`building_id`) REFERENCES `buildings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_tenants_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_tenants_unit` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 5. rent_bills (Monthly rent invoices per tenant/unit)
-- ----------------------------------------------------------------------------
CREATE TABLE `rent_bills` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `building_id` BIGINT UNSIGNED NOT NULL,
  `unit_id` BIGINT UNSIGNED NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `bill_month` TINYINT UNSIGNED NOT NULL,
  `bill_year` SMALLINT UNSIGNED NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `paid_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `due_date` DATE NOT NULL,
  `status` ENUM('unpaid', 'partial', 'paid', 'overdue') NOT NULL DEFAULT 'unpaid',
  `notes` VARCHAR(255) NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_rent_bill_period` (`tenant_id`, `unit_id`, `bill_month`, `bill_year`),
  KEY `idx_rent_bills_building_period` (`building_id`, `bill_year`, `bill_month`),
  KEY `idx_rent_bills_status` (`building_id`, `status`),
  CONSTRAINT `fk_rent_bills_building` FOREIGN KEY (`building_id`) REFERENCES `buildings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_rent_bills_unit` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_rent_bills_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_rent_bills_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. utility_bills (Gas, Water, Electricity, Other monthly utility invoices)
-- ----------------------------------------------------------------------------
CREATE TABLE `utility_bills` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `building_id` BIGINT UNSIGNED NOT NULL,
  `unit_id` BIGINT UNSIGNED NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `bill_month` TINYINT UNSIGNED NOT NULL,
  `bill_year` SMALLINT UNSIGNED NOT NULL,
  `gas_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `water_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `electricity_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `other_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `other_description` VARCHAR(255) NULL,
  `total_amount` DECIMAL(12,2) GENERATED ALWAYS AS (`gas_amount` + `water_amount` + `electricity_amount` + `other_amount`) STORED,
  `paid_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `due_date` DATE NOT NULL,
  `status` ENUM('unpaid', 'partial', 'paid', 'overdue') NOT NULL DEFAULT 'unpaid',
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_utility_bill_period` (`tenant_id`, `unit_id`, `bill_month`, `bill_year`),
  KEY `idx_utility_bills_building_period` (`building_id`, `bill_year`, `bill_month`),
  KEY `idx_utility_bills_status` (`building_id`, `status`),
  CONSTRAINT `fk_utility_bills_building` FOREIGN KEY (`building_id`) REFERENCES `buildings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_utility_bills_unit` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_utility_bills_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_utility_bills_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 7. payments (Manual Cash, Bank, bKash, Nagad submissions + Admin verification)
-- ----------------------------------------------------------------------------
CREATE TABLE `payments` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `building_id` BIGINT UNSIGNED NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `bill_type` ENUM('rent', 'utility') NOT NULL,
  `rent_bill_id` BIGINT UNSIGNED NULL,
  `utility_bill_id` BIGINT UNSIGNED NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `payment_method` ENUM('cash', 'bank', 'bkash', 'nagad') NOT NULL,
  `transaction_id` VARCHAR(100) NULL,
  `payment_date` DATE NOT NULL,
  `notes` TEXT NULL,
  `status` ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
  `verified_by` BIGINT UNSIGNED NULL,
  `verified_at` DATETIME NULL,
  `rejection_reason` VARCHAR(255) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_payments_building_status` (`building_id`, `status`),
  KEY `idx_payments_tenant` (`tenant_id`),
  KEY `idx_payments_date` (`payment_date`),
  CONSTRAINT `fk_payments_building` FOREIGN KEY (`building_id`) REFERENCES `buildings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_payments_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT `fk_payments_rent_bill` FOREIGN KEY (`rent_bill_id`) REFERENCES `rent_bills` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_payments_utility_bill` FOREIGN KEY (`utility_bill_id`) REFERENCES `utility_bills` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_payments_verifier` FOREIGN KEY (`verified_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 8. complaints (Tenant complaints assigned to caretakers)
-- ----------------------------------------------------------------------------
CREATE TABLE `complaints` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `building_id` BIGINT UNSIGNED NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `unit_id` BIGINT UNSIGNED NOT NULL,
  `title` VARCHAR(180) NOT NULL,
  `category` ENUM('plumbing', 'electrical', 'cleaning', 'security', 'appliance', 'structural', 'other') NOT NULL DEFAULT 'other',
  `description` TEXT NOT NULL,
  `photo_path` VARCHAR(255) NULL,
  `priority` ENUM('low', 'medium', 'high', 'urgent') NOT NULL DEFAULT 'medium',
  `status` ENUM('pending', 'assigned', 'in_progress', 'resolved', 'rejected') NOT NULL DEFAULT 'pending',
  `assigned_to` BIGINT UNSIGNED NULL,
  `assigned_at` DATETIME NULL,
  `resolved_at` DATETIME NULL,
  `resolution_notes` TEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_complaints_building_status` (`building_id`, `status`),
  KEY `idx_complaints_tenant` (`tenant_id`),
  KEY `idx_complaints_assigned` (`assigned_to`, `status`),
  CONSTRAINT `fk_complaints_building` FOREIGN KEY (`building_id`) REFERENCES `buildings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_complaints_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_complaints_unit` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_complaints_caretaker` FOREIGN KEY (`assigned_to`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 9. maintenance_tasks (Scheduled or reactive tasks assigned to caretakers)
-- ----------------------------------------------------------------------------
CREATE TABLE `maintenance_tasks` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `building_id` BIGINT UNSIGNED NOT NULL,
  `unit_id` BIGINT UNSIGNED NULL COMMENT 'NULL indicates building common area',
  `complaint_id` BIGINT UNSIGNED NULL,
  `title` VARCHAR(180) NOT NULL,
  `description` TEXT NULL,
  `category` VARCHAR(60) NOT NULL DEFAULT 'general',
  `priority` ENUM('low', 'medium', 'high', 'urgent') NOT NULL DEFAULT 'medium',
  `assigned_to` BIGINT UNSIGNED NULL,
  `status` ENUM('pending', 'in_progress', 'completed', 'cancelled') NOT NULL DEFAULT 'pending',
  `scheduled_date` DATE NULL,
  `completed_date` DATE NULL,
  `repair_cost` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `notes` TEXT NULL,
  `created_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_maintenance_building_status` (`building_id`, `status`),
  KEY `idx_maintenance_assigned` (`assigned_to`, `status`),
  CONSTRAINT `fk_maintenance_building` FOREIGN KEY (`building_id`) REFERENCES `buildings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_maintenance_unit` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_maintenance_complaint` FOREIGN KEY (`complaint_id`) REFERENCES `complaints` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_maintenance_caretaker` FOREIGN KEY (`assigned_to`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_maintenance_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 10. notices (Building announcements & urgent alerts)
-- ----------------------------------------------------------------------------
CREATE TABLE `notices` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `building_id` BIGINT UNSIGNED NOT NULL,
  `title` VARCHAR(180) NOT NULL,
  `content` TEXT NOT NULL,
  `target_audience` ENUM('all', 'tenants', 'caretakers') NOT NULL DEFAULT 'all',
  `is_urgent` TINYINT(1) NOT NULL DEFAULT 0,
  `published_by` BIGINT UNSIGNED NULL,
  `expires_at` DATE NULL,
  `status` ENUM('active', 'archived') NOT NULL DEFAULT 'active',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notices_building_status` (`building_id`, `status`, `is_urgent`),
  CONSTRAINT `fk_notices_building` FOREIGN KEY (`building_id`) REFERENCES `buildings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_notices_publisher` FOREIGN KEY (`published_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 11. visitors (Gate/lobby visitor check-in & check-out history)
-- ----------------------------------------------------------------------------
CREATE TABLE `visitors` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `building_id` BIGINT UNSIGNED NOT NULL,
  `unit_id` BIGINT UNSIGNED NOT NULL,
  `visitor_name` VARCHAR(120) NOT NULL,
  `visitor_phone` VARCHAR(30) NOT NULL,
  `purpose` VARCHAR(180) NULL,
  `entry_time` DATETIME NOT NULL,
  `exit_time` DATETIME NULL,
  `logged_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_visitors_building_entry` (`building_id`, `entry_time`),
  KEY `idx_visitors_unit` (`unit_id`),
  CONSTRAINT `fk_visitors_building` FOREIGN KEY (`building_id`) REFERENCES `buildings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_visitors_unit` FOREIGN KEY (`unit_id`) REFERENCES `units` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_visitors_logger` FOREIGN KEY (`logged_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 12. expenses (Building operational expenses)
-- ----------------------------------------------------------------------------
CREATE TABLE `expenses` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `building_id` BIGINT UNSIGNED NOT NULL,
  `category` ENUM('caretaker_salary', 'cleaning', 'repairs', 'lift_servicing', 'utility_common', 'security', 'other') NOT NULL,
  `title` VARCHAR(180) NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `expense_date` DATE NOT NULL,
  `vendor_name` VARCHAR(120) NULL,
  `description` TEXT NULL,
  `recorded_by` BIGINT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_expenses_building_date` (`building_id`, `expense_date`),
  KEY `idx_expenses_category` (`building_id`, `category`),
  CONSTRAINT `fk_expenses_building` FOREIGN KEY (`building_id`) REFERENCES `buildings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_expenses_recorder` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 13. notifications (Per-user in-app alerts)
-- ----------------------------------------------------------------------------
CREATE TABLE `notifications` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `building_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `type` ENUM('new_bill', 'payment_update', 'complaint_update', 'notice', 'bill_reminder', 'maintenance_task', 'general') NOT NULL DEFAULT 'general',
  `title` VARCHAR(180) NOT NULL,
  `message` TEXT NOT NULL,
  `link_url` VARCHAR(255) NULL,
  `is_read` TINYINT(1) NOT NULL DEFAULT 0,
  `read_at` DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notifications_user_read` (`user_id`, `is_read`, `created_at`),
  KEY `idx_notifications_building` (`building_id`),
  CONSTRAINT `fk_notifications_building` FOREIGN KEY (`building_id`) REFERENCES `buildings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_notifications_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 14. receipts (Issued digital payment receipts for PDF download)
-- ----------------------------------------------------------------------------
CREATE TABLE `receipts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `building_id` BIGINT UNSIGNED NOT NULL,
  `payment_id` BIGINT UNSIGNED NOT NULL,
  `tenant_id` BIGINT UNSIGNED NOT NULL,
  `receipt_number` VARCHAR(50) NOT NULL,
  `amount` DECIMAL(12,2) NOT NULL,
  `issued_at` DATETIME NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_receipts_payment` (`payment_id`),
  UNIQUE KEY `uq_receipts_number` (`receipt_number`),
  KEY `idx_receipts_building_tenant` (`building_id`, `tenant_id`),
  CONSTRAINT `fk_receipts_building` FOREIGN KEY (`building_id`) REFERENCES `buildings` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_receipts_payment` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT `fk_receipts_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- SEED DATA (Single Building: Skyline Residency)
-- Passwords:
--   Admin:     Admin@123
--   Tenants:   Tenant@123
--   Caretaker: Caretaker@123
-- ============================================================================

INSERT INTO `buildings` (`id`, `name`, `code`, `address`, `city`, `total_floors`, `contact_phone`, `contact_email`, `currency_symbol`, `status`)
VALUES
  (1, 'Skyline Residency', 'SKY-01', 'House 42, Road 11, Banani', 'Dhaka', 6, '+880 1711-000100', 'management@skylineresidency.local', 'BDT', 'active');

INSERT INTO `users` (`id`, `building_id`, `name`, `email`, `phone`, `password_hash`, `role`, `specialty`, `monthly_salary`, `status`)
VALUES
  (1, 1, 'Tariqul Islam', 'admin@rentease.local', '+880 1711-100001', '$2y$10$tYZ0EHNBnk0li/PyR7oRJeX06nOKQ9Gn1Gz915VIxi1Mye6C7Eaj.', 'admin', NULL, NULL, 'active'),
  (2, 1, 'Nusrat Jahan', 'nusrat@rentease.local', '+880 1711-200001', '$2y$10$BAv1j7oLRUcTFU3JdnUWnePpFlFmNisy0ERokMnwIQ54f2LqZjJ4y', 'tenant', NULL, NULL, 'active'),
  (3, 1, 'Rafiqul Hasan', 'rafiqul@rentease.local', '+880 1711-200002', '$2y$10$BAv1j7oLRUcTFU3JdnUWnePpFlFmNisy0ERokMnwIQ54f2LqZjJ4y', 'tenant', NULL, NULL, 'active'),
  (4, 1, 'Farhana Akter', 'farhana@rentease.local', '+880 1711-200003', '$2y$10$BAv1j7oLRUcTFU3JdnUWnePpFlFmNisy0ERokMnwIQ54f2LqZjJ4y', 'tenant', NULL, NULL, 'active'),
  (5, 1, 'Kamal Uddin', 'caretaker@rentease.local', '+880 1711-300001', '$2y$10$w3LHtn.v7As4LfYSYP6oe.M5RJk49W.OCy3vD2P8n3flz57jdgrpu', 'caretaker', 'Plumbing & General Maintenance', 18000.00, 'active'),
  (6, 1, 'Sohel Mia', 'sohel.caretaker@rentease.local', '+880 1711-300002', '$2y$10$w3LHtn.v7As4LfYSYP6oe.M5RJk49W.OCy3vD2P8n3flz57jdgrpu', 'caretaker', 'Electrical & Lift Support', 19500.00, 'active');

INSERT INTO `units` (`id`, `building_id`, `unit_number`, `floor_number`, `size_sqft`, `bedrooms`, `bathrooms`, `monthly_rent`, `status`, `notes`)
VALUES
  (1, 1, '1A', 1, 1350, 3, 2, 24000.00, 'occupied', 'South-facing 3BR family unit'),
  (2, 1, '2A', 2, 1350, 3, 2, 25000.00, 'occupied', 'Corner unit with balcony'),
  (3, 1, '3B', 3, 1150, 2, 2, 21000.00, 'occupied', 'Modern 2BR apartment'),
  (4, 1, '4A', 4, 1400, 3, 3, 27000.00, 'vacant', 'Freshly painted, ready for move-in'),
  (5, 1, '5A', 5, 1450, 3, 3, 28500.00, 'vacant', 'Top-tier front view unit');

INSERT INTO `tenants` (`id`, `building_id`, `user_id`, `unit_id`, `nid_number`, `permanent_address`, `emergency_contact_name`, `emergency_contact_phone`, `move_in_date`, `security_deposit`, `status`)
VALUES
  (1, 1, 2, 1, '1991452890123', '22/B Lake Circus, Kalabagan, Dhaka', 'Mahmudul Hasan', '+880 1819-001122', DATE_SUB(CURDATE(), INTERVAL 14 MONTH), 48000.00, 'active'),
  (2, 1, 3, 2, '1988673412098', '14 Station Road, Cumilla', 'Shahnaz Begum', '+880 1911-334455', DATE_SUB(CURDATE(), INTERVAL 9 MONTH), 50000.00, 'active'),
  (3, 1, 4, 3, '1994120987456', '88 Nasirabad Housing, Chattogram', 'Imran Hossain', '+880 1612-778899', DATE_SUB(CURDATE(), INTERVAL 5 MONTH), 42000.00, 'active');

-- Current & Previous Month Rent Bills (evergreen relative to CURDATE)
INSERT INTO `rent_bills` (`id`, `building_id`, `unit_id`, `tenant_id`, `bill_month`, `bill_year`, `amount`, `paid_amount`, `due_date`, `status`, `created_by`)
VALUES
  -- 2 months ago (all paid)
  (1, 1, 1, 1, MONTH(DATE_SUB(CURDATE(), INTERVAL 2 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 2 MONTH)), 24000.00, 24000.00, DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 2 MONTH), '%Y-%m-01'), INTERVAL 9 DAY), 'paid', 1),
  (2, 1, 2, 2, MONTH(DATE_SUB(CURDATE(), INTERVAL 2 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 2 MONTH)), 25000.00, 25000.00, DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 2 MONTH), '%Y-%m-01'), INTERVAL 9 DAY), 'paid', 1),
  (3, 1, 3, 3, MONTH(DATE_SUB(CURDATE(), INTERVAL 2 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 2 MONTH)), 21000.00, 21000.00, DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 2 MONTH), '%Y-%m-01'), INTERVAL 9 DAY), 'paid', 1),
  -- 1 month ago (all paid)
  (4, 1, 1, 1, MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 24000.00, 24000.00, DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01'), INTERVAL 9 DAY), 'paid', 1),
  (5, 1, 2, 2, MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 25000.00, 25000.00, DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01'), INTERVAL 9 DAY), 'paid', 1),
  (6, 1, 3, 3, MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 21000.00, 21000.00, DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01'), INTERVAL 9 DAY), 'paid', 1),
  -- Current month (1 paid, 2 unpaid)
  (7, 1, 1, 1, MONTH(CURDATE()), YEAR(CURDATE()), 24000.00, 24000.00, DATE_ADD(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 9 DAY), 'paid', 1),
  (8, 1, 2, 2, MONTH(CURDATE()), YEAR(CURDATE()), 25000.00, 0.00, DATE_ADD(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 9 DAY), 'unpaid', 1),
  (9, 1, 3, 3, MONTH(CURDATE()), YEAR(CURDATE()), 21000.00, 0.00, DATE_ADD(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 9 DAY), 'unpaid', 1);

-- Utility Bills
INSERT INTO `utility_bills` (`id`, `building_id`, `unit_id`, `tenant_id`, `bill_month`, `bill_year`, `gas_amount`, `water_amount`, `electricity_amount`, `other_amount`, `other_description`, `paid_amount`, `due_date`, `status`, `created_by`)
VALUES
  (1, 1, 1, 1, MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 1080.00, 650.00, 2450.00, 500.00, 'Service & Waste Charge', 4680.00, DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01'), INTERVAL 14 DAY), 'paid', 1),
  (2, 1, 2, 2, MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)), 1080.00, 700.00, 2890.00, 500.00, 'Service & Waste Charge', 5170.00, DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01'), INTERVAL 14 DAY), 'paid', 1),
  (3, 1, 1, 1, MONTH(CURDATE()), YEAR(CURDATE()), 1080.00, 650.00, 2320.00, 500.00, 'Service & Waste Charge', 0.00, DATE_ADD(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 14 DAY), 'unpaid', 1),
  (4, 1, 2, 2, MONTH(CURDATE()), YEAR(CURDATE()), 1080.00, 700.00, 2650.00, 500.00, 'Service & Waste Charge', 0.00, DATE_ADD(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 14 DAY), 'unpaid', 1),
  (5, 1, 3, 3, MONTH(CURDATE()), YEAR(CURDATE()), 1080.00, 600.00, 1980.00, 500.00, 'Service & Waste Charge', 0.00, DATE_ADD(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 14 DAY), 'unpaid', 1);

-- Payments (approved historical + pending current verification)
INSERT INTO `payments` (`id`, `building_id`, `tenant_id`, `bill_type`, `rent_bill_id`, `utility_bill_id`, `amount`, `payment_method`, `transaction_id`, `payment_date`, `notes`, `status`, `verified_by`, `verified_at`)
VALUES
  (1, 1, 1, 'rent', 1, NULL, 24000.00, 'bank', 'BNK-991024', DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 2 MONTH), '%Y-%m-01'), INTERVAL 4 DAY), 'Monthly rent transfer', 'approved', 1, DATE_SUB(NOW(), INTERVAL 55 DAY)),
  (2, 1, 2, 'rent', 2, NULL, 25000.00, 'bkash', 'BKH-774120', DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 2 MONTH), '%Y-%m-01'), INTERVAL 5 DAY), 'Paid via bKash merchant', 'approved', 1, DATE_SUB(NOW(), INTERVAL 54 DAY)),
  (3, 1, 3, 'rent', 3, NULL, 21000.00, 'nagad', 'NGD-550192', DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 2 MONTH), '%Y-%m-01'), INTERVAL 6 DAY), 'Nagad app transfer', 'approved', 1, DATE_SUB(NOW(), INTERVAL 53 DAY)),
  (4, 1, 1, 'rent', 4, NULL, 24000.00, 'bank', 'BNK-994301', DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01'), INTERVAL 4 DAY), 'Monthly rent', 'approved', 1, DATE_SUB(NOW(), INTERVAL 25 DAY)),
  (5, 1, 2, 'rent', 5, NULL, 25000.00, 'bkash', 'BKH-812093', DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01'), INTERVAL 5 DAY), 'Monthly rent', 'approved', 1, DATE_SUB(NOW(), INTERVAL 24 DAY)),
  (6, 1, 3, 'rent', 6, NULL, 21000.00, 'cash', 'CASH-1029', DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01'), INTERVAL 6 DAY), 'Paid in office', 'approved', 1, DATE_SUB(NOW(), INTERVAL 23 DAY)),
  (7, 1, 1, 'utility', NULL, 1, 4680.00, 'bkash', 'BKH-819001', DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01'), INTERVAL 10 DAY), 'Utility bill payment', 'approved', 1, DATE_SUB(NOW(), INTERVAL 20 DAY)),
  (8, 1, 2, 'utility', NULL, 2, 5170.00, 'nagad', 'NGD-618204', DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01'), INTERVAL 11 DAY), 'Utility bill payment', 'approved', 1, DATE_SUB(NOW(), INTERVAL 19 DAY)),
  (9, 1, 1, 'rent', 7, NULL, 24000.00, 'bank', 'BNK-998812', DATE_FORMAT(CURDATE(), '%Y-%m-03'), 'Current month rent', 'approved', 1, DATE_SUB(NOW(), INTERVAL 2 DAY)),
  (10, 1, 2, 'rent', 8, NULL, 25000.00, 'bkash', 'BKH-902114', CURDATE(), 'Submitted via bKash, awaiting admin verification', 'pending', NULL, NULL);

-- Receipts for approved payments
INSERT INTO `receipts` (`id`, `building_id`, `payment_id`, `tenant_id`, `receipt_number`, `amount`, `issued_at`)
VALUES
  (1, 1, 1, 1, 'RCP-2026-0001', 24000.00, DATE_SUB(NOW(), INTERVAL 55 DAY)),
  (2, 1, 2, 2, 'RCP-2026-0002', 25000.00, DATE_SUB(NOW(), INTERVAL 54 DAY)),
  (3, 1, 3, 3, 'RCP-2026-0003', 21000.00, DATE_SUB(NOW(), INTERVAL 53 DAY)),
  (4, 1, 4, 1, 'RCP-2026-0004', 24000.00, DATE_SUB(NOW(), INTERVAL 25 DAY)),
  (5, 1, 5, 2, 'RCP-2026-0005', 25000.00, DATE_SUB(NOW(), INTERVAL 24 DAY)),
  (6, 1, 6, 3, 'RCP-2026-0006', 21000.00, DATE_SUB(NOW(), INTERVAL 23 DAY)),
  (7, 1, 7, 1, 'RCP-2026-0007', 4680.00, DATE_SUB(NOW(), INTERVAL 20 DAY)),
  (8, 1, 8, 2, 'RCP-2026-0008', 5170.00, DATE_SUB(NOW(), INTERVAL 19 DAY)),
  (9, 1, 9, 1, 'RCP-2026-0009', 24000.00, DATE_SUB(NOW(), INTERVAL 2 DAY));

-- Complaints
INSERT INTO `complaints` (`id`, `building_id`, `tenant_id`, `unit_id`, `title`, `category`, `description`, `priority`, `status`, `assigned_to`, `assigned_at`)
VALUES
  (1, 1, 1, 1, 'Kitchen sink pipe leaking', 'plumbing', 'Water is dripping slowly from the joint under the kitchen sink.', 'high', 'in_progress', 5, DATE_SUB(NOW(), INTERVAL 1 DAY)),
  (2, 1, 2, 2, 'Balcony circuit breaker tripping', 'electrical', 'Main balcony light switch trips the sub-breaker when turned on.', 'urgent', 'assigned', 6, DATE_SUB(NOW(), INTERVAL 12 HOUR)),
  (3, 1, 3, 3, 'Corridor sensor light dim', 'electrical', '3rd floor corridor motion light flickers at night.', 'low', 'pending', NULL, NULL);

-- Maintenance Tasks
INSERT INTO `maintenance_tasks` (`id`, `building_id`, `unit_id`, `complaint_id`, `title`, `description`, `category`, `priority`, `assigned_to`, `status`, `scheduled_date`, `repair_cost`, `created_by`)
VALUES
  (1, 1, 1, 1, 'Replace kitchen P-trap gasket in 1A', 'Inspect and replace worn rubber washer under sink.', 'Plumbing', 'high', 5, 'in_progress', CURDATE(), 450.00, 1),
  (2, 1, NULL, NULL, 'Rooftop water tank cleaning & chlorination', 'Routine quarterly overhead tank sanitization.', 'Cleaning', 'medium', 5, 'pending', DATE_ADD(CURDATE(), INTERVAL 3 DAY), 2500.00, 1),
  (3, 1, 2, 2, 'Inspect 2A balcony wiring & MCB', 'Check wiring insulation and replace faulty switch if needed.', 'Electrical', 'urgent', 6, 'pending', CURDATE(), 800.00, 1);

-- Notices
INSERT INTO `notices` (`id`, `building_id`, `title`, `content`, `target_audience`, `is_urgent`, `published_by`, `expires_at`, `status`)
VALUES
  (1, 1, 'Scheduled Water Supply Maintenance', 'Overhead water tank cleaning will take place this Friday from 10:00 AM to 2:00 PM. Please store sufficient water in advance.', 'all', 1, 1, DATE_ADD(CURDATE(), INTERVAL 7 DAY), 'active'),
  (2, 1, 'Monthly Rent & Utility Due Reminder', 'Kindly submit current month rent by the 10th and utility bills by the 15th through Cash, Bank, bKash, or Nagad.', 'tenants', 0, 1, DATE_ADD(CURDATE(), INTERVAL 15 DAY), 'active');

-- Visitors
INSERT INTO `visitors` (`id`, `building_id`, `unit_id`, `visitor_name`, `visitor_phone`, `purpose`, `entry_time`, `exit_time`, `logged_by`)
VALUES
  (1, 1, 1, 'Arifur Rahman', '+880 1755-889900', 'Family visit', DATE_SUB(NOW(), INTERVAL 3 HOUR), DATE_SUB(NOW(), INTERVAL 1 HOUR), 5),
  (2, 1, 2, 'Parcel Courier (Steadfast)', '+880 1844-112233', 'Package delivery', DATE_SUB(NOW(), INTERVAL 40 MINUTE), NULL, 5);

-- Expenses (last 3 months for dashboard income vs expense chart)
INSERT INTO `expenses` (`id`, `building_id`, `category`, `title`, `amount`, `expense_date`, `vendor_name`, `description`, `recorded_by`)
VALUES
  (1, 1, 'caretaker_salary', 'Caretaker Salaries (2 Months Ago)', 37500.00, DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 2 MONTH), '%Y-%m-01'), INTERVAL 1 DAY), 'Internal Payroll', 'Monthly salaries for Kamal & Sohel', 1),
  (2, 1, 'lift_servicing', 'Elevator Routine Maintenance', 6500.00, DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 2 MONTH), '%Y-%m-01'), INTERVAL 12 DAY), 'Sigma Elevators BD', 'Monthly lift checkup & lubrication', 1),
  (3, 1, 'caretaker_salary', 'Caretaker Salaries (Last Month)', 37500.00, DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01'), INTERVAL 1 DAY), 'Internal Payroll', 'Monthly salaries for Kamal & Sohel', 1),
  (4, 1, 'cleaning', 'Common Area & Stairwell Deep Clean', 4200.00, DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01'), INTERVAL 10 DAY), 'CleanPro Services', 'Lobby, garage and corridor cleaning', 1),
  (5, 1, 'repairs', 'Main Gate Intercom Repair', 3200.00, DATE_ADD(DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m-01'), INTERVAL 18 DAY), 'SecureTech BD', 'Replaced audio relay module', 1),
  (6, 1, 'lift_servicing', 'Elevator Monthly Servicing', 6500.00, DATE_FORMAT(CURDATE(), '%Y-%m-02'), 'Sigma Elevators BD', 'Current month scheduled servicing', 1),
  (7, 1, 'utility_common', 'Common Area & Lift Electricity', 5800.00, DATE_FORMAT(CURDATE(), '%Y-%m-04'), 'DESCO', 'Stairwell lighting, water pump & lift meter', 1);

-- Notifications
INSERT INTO `notifications` (`id`, `building_id`, `user_id`, `type`, `title`, `message`, `link_url`, `is_read`)
VALUES
  (1, 1, 1, 'payment_update', 'New Payment Awaiting Verification', 'Rafiqul Hasan (Flat 2A) submitted BDT 25,000 via bKash (BKH-902114).', 'admin/dashboard.php', 0),
  (2, 1, 2, 'new_bill', 'New Utility Bill Generated', 'Your current month utility bill (BDT 4,550.00) is ready.', 'tenant/dashboard.php', 0),
  (3, 1, 3, 'bill_reminder', 'Rent Payment Reminder', 'Your current month rent bill (BDT 25,000.00) is pending verification.', 'tenant/dashboard.php', 0),
  (4, 1, 5, 'maintenance_task', 'Assigned Plumbing Task', 'You have been assigned: Kitchen sink pipe leaking (Flat 1A).', 'caretaker/dashboard.php', 0),
  (5, 1, 6, 'complaint_update', 'Urgent Electrical Complaint Assigned', 'Flat 2A balcony circuit breaker tripping requires inspection.', 'caretaker/dashboard.php', 0);
