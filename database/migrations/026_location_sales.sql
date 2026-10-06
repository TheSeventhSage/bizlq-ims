-- 026_location_sales.sql - per-location sales, adjustments and transfers (FR-LOC-04, FR-RECON-07).
--
-- Main Location stays DERIVED (product total minus the other locations), so no stock is moved and
-- nothing is backfilled. What this adds is the ability to say WHERE a movement happened:
--   * stock_movements.location_id - the ledger can now be summed per location. NULL means the Main
--     Location (or a tenant that has no locations, i.e. every SMB tenant), exactly as before.
--   * a 'transfer' movement type, so a transfer writes a paired -qty / +qty row (net zero on the
--     product total) and the per-location ledger stays provable.
--   * sales.location_id - the location a sale was made at (NULL = Main / no locations). Voids and
--     returns restore stock to this location; cash-up can be scoped by it.
-- All additive and nullable (INV-1): an SMB row is valid with none of it. Idempotent.

ALTER TABLE `stock_movements` ADD COLUMN IF NOT EXISTS `location_id` INT UNSIGNED NULL AFTER `product_id`;
ALTER TABLE `stock_movements` ADD INDEX IF NOT EXISTS `idx_sm_tenant_location` (`tenant_id`, `location_id`);
ALTER TABLE `stock_movements` MODIFY COLUMN `movement_type`
  ENUM('sale','adjustment','opening','closing','void','opening_count','closing_adjustment','cycle_count','reversal','purchase','return','transfer') NOT NULL;

ALTER TABLE `sales` ADD COLUMN IF NOT EXISTS `location_id` INT UNSIGNED NULL AFTER `customer_id`;
ALTER TABLE `sales` ADD INDEX IF NOT EXISTS `idx_sales_tenant_location` (`tenant_id`, `location_id`, `sale_date`);
