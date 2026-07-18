-- 015_customers.sql — Phase 5: Customers, receivables & invoicing (FR-CUST).
--
-- Enterprise-tier module: customer master, invoices (receivables for credit sales), and
-- customer payments (the AR subledger). Additive & tier-gated (INV-1) — SMB tenants never
-- touch these tables and their sales keep posting revenue/COGS exactly as before. The
-- existing financial_ledger stays the P&L (revenue recognised at the point of sale); these
-- tables are the accounts-receivable side and never re-post revenue, so reconciliation is
-- uncorrupted. Idempotent.

-- Customer master (FR-CUST-01).
CREATE TABLE IF NOT EXISTS `customers` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`    INT UNSIGNED NOT NULL,
  `name`         VARCHAR(160) NOT NULL,
  `email`        VARCHAR(200) NULL,
  `phone`        VARCHAR(60)  NULL,
  `address`      VARCHAR(400) NULL,
  `credit_limit` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `notes`        VARCHAR(500) NULL,
  `is_active`    TINYINT(1) NOT NULL DEFAULT 1,
  `created_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_customer_tenant_name` (`tenant_id`, `name`),
  KEY `idx_customer_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Invoices / receivables (FR-CUST-03). A credit sale creates one unpaid invoice; the
-- customer balance is Σ(total − amount_paid) over its open invoices. status is derived
-- from amount_paid vs total (unpaid → partial → paid); 'void' mirrors a voided sale.
CREATE TABLE IF NOT EXISTS `invoices` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`      INT UNSIGNED NOT NULL,
  `customer_id`    INT UNSIGNED NOT NULL,
  `sale_id`        INT UNSIGNED NULL,
  `invoice_number` VARCHAR(40)  NOT NULL,
  `invoice_date`   DATE NOT NULL,
  `due_date`       DATE NULL,
  `total`          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `amount_paid`    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `status`         ENUM('unpaid','partial','paid','void') NOT NULL DEFAULT 'unpaid',
  `notes`          VARCHAR(500) NULL,
  `created_at`     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_invoice_tenant_number` (`tenant_id`, `invoice_number`),
  KEY `idx_invoice_customer` (`tenant_id`, `customer_id`, `status`),
  KEY `idx_invoice_sale` (`sale_id`),
  KEY `idx_invoice_due` (`tenant_id`, `status`, `due_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Customer payments (FR-CUST-04): the AR subledger. Each payment reduces an invoice's
-- outstanding balance. This never posts to financial_ledger — revenue was already
-- recognised when the sale was recorded; a receipt against AR is not new revenue.
CREATE TABLE IF NOT EXISTS `customer_payments` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`   INT UNSIGNED NOT NULL,
  `customer_id` INT UNSIGNED NOT NULL,
  `invoice_id`  INT UNSIGNED NOT NULL,
  `amount`      DECIMAL(12,2) NOT NULL,
  `method`      ENUM('cash','transfer','card','other') NOT NULL DEFAULT 'cash',
  `reference`   VARCHAR(120) NULL,
  `note`        VARCHAR(255) NULL,
  `paid_on`     DATE NOT NULL,
  `created_by`  INT UNSIGNED NULL,
  `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_cp_invoice` (`invoice_id`),
  KEY `idx_cp_customer` (`tenant_id`, `customer_id`),
  KEY `idx_cp_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Attribute a sale to a customer (FR-CUST-02) and record how it was paid. Both nullable /
-- defaulted so an SMB anonymous cash sale is unchanged (INV-1). ADD COLUMN IF NOT EXISTS
-- keeps this idempotent (MariaDB 10.4+).
ALTER TABLE `sales` ADD COLUMN IF NOT EXISTS `customer_id`  INT UNSIGNED NULL AFTER `tenant_id`;
ALTER TABLE `sales` ADD COLUMN IF NOT EXISTS `payment_type` ENUM('cash','credit') NOT NULL DEFAULT 'cash' AFTER `status`;
