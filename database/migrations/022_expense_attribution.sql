-- 022_expense_attribution.sql -- Backlog F: attach a receipt image + the recording
-- operator to each expense. Additive/nullable (INV-1): an existing expense row (or
-- one created without a receipt/session) is valid with both columns NULL.

ALTER TABLE `expenses` ADD COLUMN IF NOT EXISTS `created_by` INT UNSIGNED NULL AFTER `tenant_id`;
ALTER TABLE `expenses` ADD COLUMN IF NOT EXISTS `receipt_path` VARCHAR(255) NULL AFTER `description`;
