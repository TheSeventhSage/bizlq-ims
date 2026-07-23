-- IMS Migration 007 - Tenant registration, email verification, and free trial
-- (Renumbered from the prompt's "006" because 006_user_last_login.sql already exists.)
--
-- Adds self-service sign-up with email verification, plus a time-limited free trial
-- that satisfies the hard paywall: a tenant may use the app while EITHER Pro (paid /
-- override) OR still inside its trial window. Trial is NOT Pro - plan stays 'free' and
-- the "only two writers of plan='pro'" rule is preserved.

SET NAMES utf8mb4;

-- Email verification tokens
CREATE TABLE IF NOT EXISTS `email_verifications` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`  INT UNSIGNED NOT NULL,
  `user_id`    INT UNSIGNED NOT NULL,
  `token`      VARCHAR(100) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `used_at`    DATETIME NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_token` (`token`),
  KEY `idx_tenant` (`tenant_id`),
  CONSTRAINT `fk_ev_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- User email + verification flag
ALTER TABLE `users`
  ADD COLUMN `email` VARCHAR(200) NULL AFTER `username`,
  ADD COLUMN `email_verified` TINYINT(1) NOT NULL DEFAULT 0 AFTER `email`,
  ADD UNIQUE KEY `uq_user_email` (`email`);

-- Tenant contact email + trial window
ALTER TABLE `tenants`
  ADD COLUMN `email` VARCHAR(200) NULL AFTER `business_name`,
  ADD COLUMN `trial_ends_at` DATETIME NULL DEFAULT NULL AFTER `plan_expires_at`;

-- ─── Backfill / rollout for existing data ───────────────────────────────────────
-- Existing users predate email verification; mark them verified so the new Gate 1
-- doesn't lock them out.
UPDATE `users` SET `email_verified` = 1;

-- The existing 'Default Business' (tenant 1) is on the free plan; under the hard
-- paywall it would be locked out. Grant it a comp Pro override (no expiry) so it keeps
-- working. This uses the legitimate super-admin override path (plan_source='override').
UPDATE `tenants` SET `plan` = 'pro', `plan_source` = 'override', `plan_expires_at` = NULL
WHERE `id` = 1;
