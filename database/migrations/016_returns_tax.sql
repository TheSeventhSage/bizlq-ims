-- 016_returns_tax.sql - Phase 6: Returns, tax & discounts (FR-RET, FR-TAX).
--
-- Enterprise-tier module. Additive & tier-gated (INV-1): every new column defaults to 0/NULL,
-- so with no tax class configured a sale computes exactly as it does today -
-- line_revenue = qty × price, zero tax, zero discount (FR-TAX-06). Idempotent.
--
-- ACCOUNTING NOTE: `sales.revenue` / `sale_items.line_revenue` remain NET (of both discount and
-- tax) - VAT is collected for the tax authority, it is not revenue. `gross_total` (= revenue +
-- tax_total) is what the customer actually pays and what a credit-sale invoice is raised for.
-- With no tax class, tax_total = 0 so gross_total == revenue and nothing changes for SMB.

-- Typed stock-in movement for returned goods (FR-RET-02). Repeatable MODIFY.
ALTER TABLE `stock_movements`
  MODIFY COLUMN `movement_type`
  ENUM('sale','adjustment','opening','closing','void',
       'opening_count','closing_adjustment','cycle_count','reversal','purchase','return') NOT NULL;

-- ─── TAX (FR-TAX-01/02) ──────────────────────────────────────────────────────
-- Tax classes, tenant-scoped. e.g. Standard VAT 7.5%, Zero-rated 0%, Exempt 0%.
CREATE TABLE IF NOT EXISTS `tax_classes` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`  INT UNSIGNED NOT NULL,
  `name`       VARCHAR(120) NOT NULL,
  `rate`       DECIMAL(5,2) NOT NULL DEFAULT 0.00,
  `is_default` TINYINT(1) NOT NULL DEFAULT 0,
  `is_active`  TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tax_tenant_name` (`tenant_id`, `name`),
  KEY `idx_tax_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A tax class is assignable per category (inherited) and overridable per product (FR-TAX-02).
ALTER TABLE `categories` ADD COLUMN IF NOT EXISTS `tax_class_id` INT UNSIGNED NULL AFTER `name`;
ALTER TABLE `products`   ADD COLUMN IF NOT EXISTS `tax_class_id` INT UNSIGNED NULL AFTER `category_id`;

-- Per-line discount + tax, stored at transaction time so history never re-prices (FR-TAX-03/04).
ALTER TABLE `sale_items` ADD COLUMN IF NOT EXISTS `discount_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `unit_price`;
ALTER TABLE `sale_items` ADD COLUMN IF NOT EXISTS `tax_rate`        DECIMAL(5,2)  NOT NULL DEFAULT 0.00 AFTER `discount_amount`;
ALTER TABLE `sale_items` ADD COLUMN IF NOT EXISTS `tax_amount`      DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `tax_rate`;

-- Sale header roll-ups. gross_total = revenue (net) + tax_total.
ALTER TABLE `sales` ADD COLUMN IF NOT EXISTS `discount_total` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `revenue`;
ALTER TABLE `sales` ADD COLUMN IF NOT EXISTS `tax_total`      DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `discount_total`;
ALTER TABLE `sales` ADD COLUMN IF NOT EXISTS `gross_total`    DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `tax_total`;

-- Backfill legacy rows: before tax existed, the customer paid exactly the revenue.
UPDATE `sales` SET `gross_total` = `revenue` WHERE `gross_total` = 0 AND `revenue` <> 0;

-- Input tax for the VAT report (FR-TAX-05): the rate in force when the PO line was raised.
ALTER TABLE `po_lines` ADD COLUMN IF NOT EXISTS `tax_rate` DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER `unit_cost`;

-- ─── RETURNS (FR-RET) ────────────────────────────────────────────────────────
-- A return references an original sale and is distinct from a same-day void (FR-RET-01).
-- It may be raised across closed days: stock and ledger post to the CURRENT day, referencing
-- the original sale, so a finalized day's reconciliation is never rewritten (FR-RET-04).
CREATE TABLE IF NOT EXISTS `returns` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`      INT UNSIGNED NOT NULL,
  `sale_id`        INT UNSIGNED NOT NULL,
  `customer_id`    INT UNSIGNED NULL,
  `return_date`    DATE NOT NULL,
  `refund_method`  ENUM('cash','credit_note') NOT NULL DEFAULT 'cash',
  `refund_net`     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `refund_tax`     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `refund_gross`   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `cogs_restored`  DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `reason`         VARCHAR(255) NULL,
  `created_by`     INT UNSIGNED NULL,
  `created_at`     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ret_sale` (`sale_id`),
  KEY `idx_ret_tenant_date` (`tenant_id`, `return_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `return_lines` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`    INT UNSIGNED NOT NULL,
  `return_id`    INT UNSIGNED NOT NULL,
  `sale_item_id` INT UNSIGNED NOT NULL,
  `product_id`   INT UNSIGNED NOT NULL,
  `quantity`     DECIMAL(12,2) NOT NULL,
  `unit_price`   DECIMAL(12,2) NOT NULL,
  `unit_cost`    DECIMAL(12,2) NOT NULL,
  `line_net`     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `tax_rate`     DECIMAL(5,2)  NOT NULL DEFAULT 0.00,
  `tax_amount`   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `line_cogs`    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  KEY `idx_retline_return` (`return_id`),
  KEY `idx_retline_saleitem` (`sale_item_id`),
  KEY `idx_retline_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Credit notes (FR-RET-03): a non-cash refund that offsets the customer's balance. Applied
-- oldest-invoice-first as customer_payments rows; any unapplied remainder is a standing credit.
CREATE TABLE IF NOT EXISTS `credit_notes` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`      INT UNSIGNED NOT NULL,
  `customer_id`    INT UNSIGNED NOT NULL,
  `return_id`      INT UNSIGNED NULL,
  `note_number`    VARCHAR(40) NOT NULL,
  `amount`         DECIMAL(12,2) NOT NULL,
  `applied_amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `issued_on`      DATE NOT NULL,
  `created_at`     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cn_tenant_number` (`tenant_id`, `note_number`),
  KEY `idx_cn_customer` (`tenant_id`, `customer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A credit note settles invoices through the existing AR subledger.
ALTER TABLE `customer_payments`
  MODIFY COLUMN `method` ENUM('cash','transfer','card','other','credit_note') NOT NULL DEFAULT 'cash';
