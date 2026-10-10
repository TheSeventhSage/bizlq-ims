-- 035_stock_movement_detail.sql: richer stock ledger rows.
--   created_by      the person who made the change (NULL for the system or old rows)
--   balance_after   the product's on-hand total right after this row
--   reference_type  what reference_id points at: sale, grn, return, transfer
ALTER TABLE `stock_movements` ADD COLUMN IF NOT EXISTS `created_by` INT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE `stock_movements` ADD COLUMN IF NOT EXISTS `balance_after` DECIMAL(12,2) NULL DEFAULT NULL;
ALTER TABLE `stock_movements` ADD COLUMN IF NOT EXISTS `reference_type` VARCHAR(24) NULL DEFAULT NULL;
ALTER TABLE `stock_movements` ADD INDEX IF NOT EXISTS `idx_sm_tenant_time` (`tenant_id`, `created_at`);
ALTER TABLE `stock_movements` ADD INDEX IF NOT EXISTS `idx_sm_product_id` (`product_id`, `id`);
