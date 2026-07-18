-- 013_purchasing.sql — Phase 3: Purchasing & suppliers (FR-PUR).
--
-- Enterprise-tier module: suppliers, purchase orders, goods-received notes (GRN), and cost
-- lots for FIFO COGS. Additive & tier-gated (INV-1) — SMB tenants never touch these tables and
-- their sales keep using static product cost. Idempotent.

-- Typed stock-in movement for goods received (FR-PUR-03). Repeatable MODIFY.
ALTER TABLE `stock_movements`
  MODIFY COLUMN `movement_type`
  ENUM('sale','adjustment','opening','closing','void',
       'opening_count','closing_adjustment','cycle_count','reversal','purchase') NOT NULL;

-- Supplier master (FR-PUR-01).
CREATE TABLE IF NOT EXISTS `suppliers` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`    INT UNSIGNED NOT NULL,
  `name`         VARCHAR(160) NOT NULL,
  `contact_name` VARCHAR(120) NULL,
  `email`        VARCHAR(200) NULL,
  `phone`        VARCHAR(60)  NULL,
  `terms`        VARCHAR(200) NULL,
  `is_active`    TINYINT(1) NOT NULL DEFAULT 1,
  `is_system`    TINYINT(1) NOT NULL DEFAULT 0,
  `created_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_supplier_tenant_name` (`tenant_id`, `name`),
  KEY `idx_supplier_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Purchase orders (FR-PUR-02): draft → sent → partial/received → cancelled.
CREATE TABLE IF NOT EXISTS `purchase_orders` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`     INT UNSIGNED NOT NULL,
  `supplier_id`   INT UNSIGNED NOT NULL,
  `status`        ENUM('draft','sent','partial','received','cancelled') NOT NULL DEFAULT 'draft',
  `note`          VARCHAR(255) NULL,
  `expected_date` DATE NULL,
  `subtotal`      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `created_by`    INT UNSIGNED NULL,
  `created_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_po_tenant_status` (`tenant_id`, `status`),
  KEY `idx_po_supplier` (`supplier_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `po_lines` (
  `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`         INT UNSIGNED NOT NULL,
  `po_id`             INT UNSIGNED NOT NULL,
  `product_id`        INT UNSIGNED NOT NULL,
  `quantity_ordered`  DECIMAL(12,2) NOT NULL,
  `unit_cost`         DECIMAL(12,2) NOT NULL,
  `quantity_received` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  KEY `idx_poline_po` (`po_id`),
  KEY `idx_poline_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Goods-received notes (FR-PUR-03): a receiving event against a PO.
CREATE TABLE IF NOT EXISTS `goods_receipts` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`   INT UNSIGNED NOT NULL,
  `po_id`       INT UNSIGNED NOT NULL,
  `supplier_id` INT UNSIGNED NOT NULL,
  `note`        VARCHAR(255) NULL,
  `received_by` INT UNSIGNED NULL,
  `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_grn_po` (`po_id`),
  KEY `idx_grn_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `grn_lines` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`  INT UNSIGNED NOT NULL,
  `grn_id`     INT UNSIGNED NOT NULL,
  `po_line_id` INT UNSIGNED NOT NULL,
  `product_id` INT UNSIGNED NOT NULL,
  `quantity`   DECIMAL(12,2) NOT NULL,
  `unit_cost`  DECIMAL(12,2) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_grnline_grn` (`grn_id`),
  KEY `idx_grnline_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Cost lots (FR-PUR-04/05): each receipt is a lot consumed FIFO for COGS.
CREATE TABLE IF NOT EXISTS `cost_lots` (
  `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`         INT UNSIGNED NOT NULL,
  `product_id`        INT UNSIGNED NOT NULL,
  `grn_line_id`       INT UNSIGNED NULL,
  `unit_cost`         DECIMAL(12,2) NOT NULL,
  `quantity_received` DECIMAL(12,2) NOT NULL,
  `quantity_remaining`DECIMAL(12,2) NOT NULL,
  `created_at`        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_lot_product` (`tenant_id`, `product_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- FIFO allocations: which lots a sale line consumed, so a void restores them exactly.
CREATE TABLE IF NOT EXISTS `sale_cost_lots` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`    INT UNSIGNED NOT NULL,
  `sale_id`      INT UNSIGNED NOT NULL,
  `sale_item_id` INT UNSIGNED NOT NULL,
  `lot_id`       INT UNSIGNED NOT NULL,
  `quantity`     DECIMAL(12,2) NOT NULL,
  `unit_cost`    DECIMAL(12,2) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_scl_sale` (`sale_id`),
  KEY `idx_scl_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
