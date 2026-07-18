-- 017_uom_batch_sku.sql — Phase 7: Units, batches & barcodes (FR-UOM, FR-BATCH, FR-SKU).
--
-- Enterprise-tier, and OPT-IN PER PRODUCT: a product with no alternate UoM, no batch tracking and
-- no barcode behaves exactly as the SMB baseline (FR-*-compat / INV-1).
--
-- CORE INVARIANT (do not break): `inventory.quantity` and every `stock_movements` row remain in the
-- product's BASE unit, always. A UoM is a presentation/entry convenience — quantities are converted
-- to base units at the boundary (sale/PO line) before touching stock, so the perpetual-ledger
-- invariant (on-hand == Σ movements) and the whole FIFO/returns/VAT stack are untouched.
--
-- Batches are a parallel subledger that mirrors `cost_lots`, but consumed FEFO (first-expiry-first-out)
-- instead of FIFO. For a batch-tracked product: Σ(batches.quantity_remaining) == on-hand.
-- Idempotent.

-- Typed stock movement for batch-tracked corrections. Repeatable MODIFY.
ALTER TABLE `stock_movements`
  MODIFY COLUMN `movement_type`
  ENUM('sale','adjustment','opening','closing','void',
       'opening_count','closing_adjustment','cycle_count','reversal','purchase','return') NOT NULL;

-- Per-product opt-ins (FR-SKU-01, FR-BATCH-01). Nullable / defaulted-off so SMB rows stay valid.
ALTER TABLE `products` ADD COLUMN IF NOT EXISTS `sku`              VARCHAR(64) NULL AFTER `name`;
ALTER TABLE `products` ADD COLUMN IF NOT EXISTS `is_batch_tracked` TINYINT(1) NOT NULL DEFAULT 0 AFTER `unit`;

-- Alternate units of measure (FR-UOM-01). `factor` = how many BASE units in one of this unit
-- (e.g. base 'piece', unit 'Carton', factor 12). The base unit itself is products.unit with an
-- implicit factor of 1 — it is NOT stored here, so a product with no rows here has no conversions.
CREATE TABLE IF NOT EXISTS `product_uoms` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`  INT UNSIGNED NOT NULL,
  `product_id` INT UNSIGNED NOT NULL,
  `name`       VARCHAR(50) NOT NULL,
  `factor`     DECIMAL(12,4) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_uom_product_name` (`product_id`, `name`),
  KEY `idx_uom_tenant` (`tenant_id`, `product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Barcodes (FR-SKU-01/02). A barcode MAY point at a UoM, so scanning a carton barcode sells a
-- carton. Unique per tenant so a scan resolves to exactly one product.
CREATE TABLE IF NOT EXISTS `product_barcodes` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`  INT UNSIGNED NOT NULL,
  `product_id` INT UNSIGNED NOT NULL,
  `barcode`    VARCHAR(64) NOT NULL,
  `uom_id`     INT UNSIGNED NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_barcode_tenant` (`tenant_id`, `barcode`),
  KEY `idx_barcode_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Batches (FR-BATCH-01/02). Quantities are in BASE units. Consumed FEFO: earliest expiry first,
-- NULL expiry (undated) last.
CREATE TABLE IF NOT EXISTS `batches` (
  `id`                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`          INT UNSIGNED NOT NULL,
  `product_id`         INT UNSIGNED NOT NULL,
  `code`               VARCHAR(80) NOT NULL,
  `expiry_date`        DATE NULL,
  `unit_cost`          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `quantity_received`  DECIMAL(12,2) NOT NULL,
  `quantity_remaining` DECIMAL(12,2) NOT NULL,
  `grn_line_id`        INT UNSIGNED NULL,
  `created_at`         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_batch_fefo` (`tenant_id`, `product_id`, `expiry_date`, `id`),
  KEY `idx_batch_expiry` (`tenant_id`, `expiry_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Which batches a sale line consumed, so a void/return restores them exactly (mirrors sale_cost_lots).
CREATE TABLE IF NOT EXISTS `sale_batches` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`    INT UNSIGNED NOT NULL,
  `sale_id`      INT UNSIGNED NOT NULL,
  `sale_item_id` INT UNSIGNED NOT NULL,
  `batch_id`     INT UNSIGNED NOT NULL,
  `quantity`     DECIMAL(12,2) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sb_sale` (`sale_id`),
  KEY `idx_sb_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- UoM presentation on a sale line (FR-UOM-01). `quantity` STAYS in base units — these columns only
-- record what the operator actually typed, so a receipt can say "2 Carton @ ₦1,200" while stock,
-- COGS, returns and the ledger all keep working in base units. factor 1 + null uom = pre-Phase-7.
ALTER TABLE `sale_items` ADD COLUMN IF NOT EXISTS `uom_id`       INT UNSIGNED NULL AFTER `product_id`;
ALTER TABLE `sale_items` ADD COLUMN IF NOT EXISTS `uom_factor`   DECIMAL(12,4) NOT NULL DEFAULT 1.0000 AFTER `uom_id`;
ALTER TABLE `sale_items` ADD COLUMN IF NOT EXISTS `uom_quantity` DECIMAL(12,2) NULL AFTER `uom_factor`;

-- Same for purchasing: buy in cartons, stock in pieces (FR-UOM-01).
ALTER TABLE `po_lines` ADD COLUMN IF NOT EXISTS `uom_id`     INT UNSIGNED NULL AFTER `product_id`;
ALTER TABLE `po_lines` ADD COLUMN IF NOT EXISTS `uom_factor` DECIMAL(12,4) NOT NULL DEFAULT 1.0000 AFTER `uom_id`;

-- The batch a GRN line landed in (null unless the product is batch-tracked).
ALTER TABLE `grn_lines` ADD COLUMN IF NOT EXISTS `batch_id` INT UNSIGNED NULL AFTER `product_id`;
