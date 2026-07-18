-- IMS Migration 003 — Multi-Tenancy
-- Converts the single-tenant v1 schema to multi-tenant with strict per-tenant
-- isolation, preserving all existing data under a single 'default' tenant
-- (tenant_id = 1), per SRS Section 8 (Migration Strategy).
--
-- ⚠️  RUN ORDER MATTERS. Take a verified backup first (NFR-REL-01). The whole
--     script is designed to run top-to-bottom in one shot; the NOT NULL + FK
--     step is only safe AFTER the backfill, which this file performs inline.
--
-- ⚠️  This migration is NOT idempotent — the ALTER TABLE ... ADD COLUMN statements
--     error if re-run because the columns already exist. Run it exactly once.

SET NAMES utf8mb4;

-- ─── Step 1: tenants table ──────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `tenants` (
  `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `business_name`    VARCHAR(200) NOT NULL,
  `plan`             ENUM('free','pro') NOT NULL DEFAULT 'free',
  `plan_expires_at`  DATETIME NULL DEFAULT NULL,
  `plan_source`      ENUM('none','paystack','override') NOT NULL DEFAULT 'none',
  `created_at`       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── Step 2: insert the existing business as tenant_id = 1 ──────────────────────
INSERT INTO `tenants` (`id`, `business_name`, `plan`, `plan_source`)
VALUES (1, 'Default Business', 'free', 'none')
ON DUPLICATE KEY UPDATE `business_name` = `business_name`;

-- ─── Step 3: add tenant_id (nullable first) to every business table ─────────────
ALTER TABLE `categories`              ADD COLUMN `tenant_id` INT UNSIGNED NULL AFTER `id`;
ALTER TABLE `products`                ADD COLUMN `tenant_id` INT UNSIGNED NULL AFTER `id`;
ALTER TABLE `inventory`               ADD COLUMN `tenant_id` INT UNSIGNED NULL AFTER `id`;
ALTER TABLE `stock_movements`         ADD COLUMN `tenant_id` INT UNSIGNED NULL AFTER `id`;
ALTER TABLE `opening_stock_records`   ADD COLUMN `tenant_id` INT UNSIGNED NULL AFTER `id`;
ALTER TABLE `closing_stock_records`   ADD COLUMN `tenant_id` INT UNSIGNED NULL AFTER `id`;
ALTER TABLE `sales`                   ADD COLUMN `tenant_id` INT UNSIGNED NULL AFTER `id`;
ALTER TABLE `sale_items`              ADD COLUMN `tenant_id` INT UNSIGNED NULL AFTER `id`;
ALTER TABLE `expenses`                ADD COLUMN `tenant_id` INT UNSIGNED NULL AFTER `id`;
ALTER TABLE `financial_ledger`        ADD COLUMN `tenant_id` INT UNSIGNED NULL AFTER `id`;
ALTER TABLE `business_days`           ADD COLUMN `tenant_id` INT UNSIGNED NULL AFTER `id`;
ALTER TABLE `settings`                ADD COLUMN `tenant_id` INT UNSIGNED NULL AFTER `id`;
ALTER TABLE `users`                   ADD COLUMN `tenant_id` INT UNSIGNED NULL AFTER `id`;
ALTER TABLE `users`                   ADD COLUMN `role` ENUM('tenant_admin') NOT NULL DEFAULT 'tenant_admin' AFTER `tenant_id`;

-- ─── Step 4: backfill all existing rows to tenant_id = 1 ────────────────────────
UPDATE `categories`            SET `tenant_id` = 1 WHERE `tenant_id` IS NULL;
UPDATE `products`              SET `tenant_id` = 1 WHERE `tenant_id` IS NULL;
UPDATE `inventory`             SET `tenant_id` = 1 WHERE `tenant_id` IS NULL;
UPDATE `stock_movements`       SET `tenant_id` = 1 WHERE `tenant_id` IS NULL;
UPDATE `opening_stock_records` SET `tenant_id` = 1 WHERE `tenant_id` IS NULL;
UPDATE `closing_stock_records` SET `tenant_id` = 1 WHERE `tenant_id` IS NULL;
UPDATE `sales`                 SET `tenant_id` = 1 WHERE `tenant_id` IS NULL;
UPDATE `sale_items`            SET `tenant_id` = 1 WHERE `tenant_id` IS NULL;
UPDATE `expenses`              SET `tenant_id` = 1 WHERE `tenant_id` IS NULL;
UPDATE `financial_ledger`      SET `tenant_id` = 1 WHERE `tenant_id` IS NULL;
UPDATE `business_days`         SET `tenant_id` = 1 WHERE `tenant_id` IS NULL;
UPDATE `settings`              SET `tenant_id` = 1 WHERE `tenant_id` IS NULL;
UPDATE `users`                 SET `tenant_id` = 1 WHERE `tenant_id` IS NULL;

-- ─── Step 5: verify zero NULLs before proceeding ────────────────────────────────
-- Run these manually and confirm every count is 0 before running Step 6.
-- The accompanying runner script (run_003_verify.sql) does this automatically.
--   SELECT COUNT(*) FROM categories            WHERE tenant_id IS NULL;
--   SELECT COUNT(*) FROM products              WHERE tenant_id IS NULL;
--   SELECT COUNT(*) FROM inventory             WHERE tenant_id IS NULL;
--   SELECT COUNT(*) FROM stock_movements       WHERE tenant_id IS NULL;
--   SELECT COUNT(*) FROM opening_stock_records WHERE tenant_id IS NULL;
--   SELECT COUNT(*) FROM closing_stock_records WHERE tenant_id IS NULL;
--   SELECT COUNT(*) FROM sales                 WHERE tenant_id IS NULL;
--   SELECT COUNT(*) FROM sale_items            WHERE tenant_id IS NULL;
--   SELECT COUNT(*) FROM expenses              WHERE tenant_id IS NULL;
--   SELECT COUNT(*) FROM financial_ledger      WHERE tenant_id IS NULL;
--   SELECT COUNT(*) FROM business_days         WHERE tenant_id IS NULL;
--   SELECT COUNT(*) FROM settings              WHERE tenant_id IS NULL;
--   SELECT COUNT(*) FROM users                 WHERE tenant_id IS NULL;

-- ─── Step 6: enforce NOT NULL + add FKs + indexes ───────────────────────────────
ALTER TABLE `categories`            MODIFY `tenant_id` INT UNSIGNED NOT NULL,
                                     ADD INDEX `idx_tenant` (`tenant_id`),
                                     ADD CONSTRAINT `fk_cat_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`);
ALTER TABLE `products`              MODIFY `tenant_id` INT UNSIGNED NOT NULL,
                                     ADD INDEX `idx_tenant` (`tenant_id`),
                                     ADD CONSTRAINT `fk_prod_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`);
ALTER TABLE `inventory`             MODIFY `tenant_id` INT UNSIGNED NOT NULL,
                                     ADD INDEX `idx_tenant` (`tenant_id`),
                                     ADD CONSTRAINT `fk_inv_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`);
ALTER TABLE `stock_movements`       MODIFY `tenant_id` INT UNSIGNED NOT NULL,
                                     ADD INDEX `idx_tenant` (`tenant_id`),
                                     ADD CONSTRAINT `fk_sm_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`);
ALTER TABLE `opening_stock_records` MODIFY `tenant_id` INT UNSIGNED NOT NULL,
                                     ADD INDEX `idx_tenant` (`tenant_id`),
                                     ADD CONSTRAINT `fk_osr_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`);
ALTER TABLE `closing_stock_records` MODIFY `tenant_id` INT UNSIGNED NOT NULL,
                                     ADD INDEX `idx_tenant` (`tenant_id`),
                                     ADD CONSTRAINT `fk_csr_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`);
ALTER TABLE `sales`                 MODIFY `tenant_id` INT UNSIGNED NOT NULL,
                                     ADD INDEX `idx_tenant_date` (`tenant_id`, `sale_date`),
                                     ADD CONSTRAINT `fk_sales_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`);
ALTER TABLE `sale_items`            MODIFY `tenant_id` INT UNSIGNED NOT NULL,
                                     ADD INDEX `idx_tenant` (`tenant_id`),
                                     ADD CONSTRAINT `fk_si_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`);
ALTER TABLE `expenses`              MODIFY `tenant_id` INT UNSIGNED NOT NULL,
                                     ADD INDEX `idx_tenant_date` (`tenant_id`, `expense_date`),
                                     ADD CONSTRAINT `fk_exp_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`);
ALTER TABLE `financial_ledger`      MODIFY `tenant_id` INT UNSIGNED NOT NULL,
                                     ADD INDEX `idx_tenant_date` (`tenant_id`, `ledger_date`),
                                     ADD CONSTRAINT `fk_fl_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`);

-- business_days previously had UNIQUE(date) only (constraint name: uq_business_day_date,
-- confirmed via SHOW CREATE TABLE). Replace it with UNIQUE(tenant_id, date) so each
-- tenant gets its own one-record-per-day lifecycle.
ALTER TABLE `business_days`         DROP INDEX `uq_business_day_date`;
ALTER TABLE `business_days`         MODIFY `tenant_id` INT UNSIGNED NOT NULL,
                                     ADD UNIQUE `uq_tenant_date` (`tenant_id`, `date`),
                                     ADD CONSTRAINT `fk_bd_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`);

-- settings previously had UNIQUE(`key`); make it unique per tenant instead.
ALTER TABLE `settings`              DROP INDEX `uq_settings_key`;
ALTER TABLE `settings`              MODIFY `tenant_id` INT UNSIGNED NOT NULL,
                                     ADD UNIQUE `uq_tenant_setting` (`tenant_id`, `key`),
                                     ADD CONSTRAINT `fk_set_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`);
ALTER TABLE `users`                 MODIFY `tenant_id` INT UNSIGNED NOT NULL,
                                     ADD INDEX `idx_tenant` (`tenant_id`),
                                     ADD CONSTRAINT `fk_users_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`);
