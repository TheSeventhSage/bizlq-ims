-- 023_sale_summary.sql -- Post-Enterprise backlog: a sale summary confirmation modal (category +
-- product names, shown right after a sale is recorded), reusing the existing `sales.notes` column
-- (appended to, not replaced) so the admin can add more to it any time after the sale - no new
-- column needed there. Adds only a per-user "don't show this confirmation again" preference.
-- Additive/nullable (INV-1): an existing user row is valid with the column at its default.

ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `hide_sale_summary_modal` TINYINT(1) NOT NULL DEFAULT 0 AFTER `last_login_at`;
