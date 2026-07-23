-- 012_enterprise_billing.sql - paid Enterprise tier (business model: Trial → Pro → Enterprise).
--
-- Enterprise becomes a paid billing level in the single price ladder. `plan` gains an
-- 'enterprise' value (superset of pro); a payment records which plan it is for so the webhook
-- grants the right level. Additive & idempotent - existing free/pro rows are untouched.

-- Extend the billing ladder. Existing 'free'/'pro' values keep their meaning.
ALTER TABLE `tenants`
  MODIFY COLUMN `plan` ENUM('free','pro','enterprise') NOT NULL DEFAULT 'free';

-- Record what a payment purchases, so the webhook grants pro vs enterprise correctly.
ALTER TABLE `payments`
  ADD COLUMN IF NOT EXISTS `plan` ENUM('pro','enterprise') NOT NULL DEFAULT 'pro' AFTER `amount`;
