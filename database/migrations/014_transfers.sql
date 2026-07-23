-- 014_transfers.sql - Phase 4: Multi-location & transfers (FR-LOC-03).
--
-- `locations` and `stock_by_location` already exist (migration 010). This adds the transfer
-- audit record. Model: the Main Location holds the balancing remainder (its on-hand = the
-- product's total minus the sum of the OTHER locations), so ordinary sales/receipts never
-- need to change per-location rows and SMB is entirely unaffected (INV-1). A transfer only
-- moves quantity between location rows; the product total (inventory) is unchanged.
CREATE TABLE IF NOT EXISTS `stock_transfers` (
  `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`        INT UNSIGNED NOT NULL,
  `product_id`       INT UNSIGNED NOT NULL,
  `from_location_id` INT UNSIGNED NOT NULL,
  `to_location_id`   INT UNSIGNED NOT NULL,
  `quantity`         DECIMAL(12,2) NOT NULL,
  `note`             VARCHAR(255) NULL,
  `created_by`       INT UNSIGNED NULL,
  `created_at`       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_transfer_tenant` (`tenant_id`, `created_at`),
  KEY `idx_transfer_product` (`tenant_id`, `product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
