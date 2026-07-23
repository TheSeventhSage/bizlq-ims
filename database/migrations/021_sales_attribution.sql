-- 021_sales_attribution.sql -- Backlog D: record who recorded each sale (operator
-- attribution), surfaced alongside the existing customer attribution on the sale
-- list/detail (C4: a clearer "who bought / who recorded" reference).
-- Additive/nullable (INV-1): an SMB sale row is valid with created_by NULL exactly
-- as before; no FK (mirrors the created_by columns on purchase_orders/stock_transfers/
-- returns -- a plain "who submitted this" stamp, not an enforced reference).

ALTER TABLE `sales` ADD COLUMN IF NOT EXISTS `created_by` INT UNSIGNED NULL AFTER `tenant_id`;
