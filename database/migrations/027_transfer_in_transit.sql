-- 027_transfer_in_transit.sql - transfers get an in-transit state (FR-LOC-03).
--
-- A transfer can now be dispatched (stock leaves the source and is "in transit"), then received at the
-- destination, or cancelled (stock returns to the source). Existing transfers were single-step and
-- already complete, so they become `received` and keep their meaning. The product total never changes
-- during any of this; in-transit stock is simply not at any location, so Main's derived on-hand is
-- (total - held at other locations - in transit). Ledger rows for in-transit use location_id 0 so that
-- the per-location ledger stays provable and each step nets to zero on the product total.
-- Additive, defaulted, idempotent.

ALTER TABLE `stock_transfers`
  ADD COLUMN IF NOT EXISTS `status` ENUM('in_transit','received','cancelled') NOT NULL DEFAULT 'received' AFTER `quantity`;
ALTER TABLE `stock_transfers` ADD COLUMN IF NOT EXISTS `received_at` TIMESTAMP NULL DEFAULT NULL AFTER `created_at`;
ALTER TABLE `stock_transfers` ADD COLUMN IF NOT EXISTS `received_by` INT UNSIGNED NULL DEFAULT NULL AFTER `received_at`;
ALTER TABLE `stock_transfers` ADD INDEX IF NOT EXISTS `idx_transfer_status` (`tenant_id`, `status`, `product_id`);
