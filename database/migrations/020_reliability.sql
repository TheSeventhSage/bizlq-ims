-- 020_reliability.sql -- Phase 10: production reliability (NFR-REL).
--
-- Supports the Paystack reconciliation sweep, charge.failed handling, and renewal reminders.
-- Additive and idempotent. No behaviour changes for existing rows.

-- Throttle column for the renewal/trial-ending reminder (mirrors the other *_last_sent columns).
ALTER TABLE `notification_prefs` ADD COLUMN IF NOT EXISTS `renewal_last_sent` DATE NULL AFTER `daily_summary_last_sent`;

-- The reconciliation sweep scans pending payments by age; index status + created_at for it.
ALTER TABLE `payments` ADD INDEX IF NOT EXISTS `idx_payments_status` (`status`, `created_at`);
-- markPaid / the sweep look a payment up by its Paystack reference; index it.
ALTER TABLE `payments` ADD INDEX IF NOT EXISTS `idx_payments_reference` (`reference`);
