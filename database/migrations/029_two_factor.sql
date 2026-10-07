-- 029_two_factor.sql - optional TOTP two-factor sign-in (FR-RBAC-03, NFR-SEC-09).
--
--   users.totp_secret       the authenticator secret, ENCRYPTED (AES-256-GCM, key from APP_KEY)
--   users.totp_enabled      1 once the user has proven they can produce a code
--   users.totp_last_step    the last accepted 30-second step, so a code cannot be reused
--   user_recovery_codes     single-use recovery codes, stored only as hashes
--   tenants.require_2fa     the Owner can require it for everyone in the business
-- Off by default and additive: nobody is asked for a code until they (or their Owner) turn it on. Idempotent.
ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `totp_secret` VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `totp_enabled` TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE `users` ADD COLUMN IF NOT EXISTS `totp_last_step` BIGINT NULL DEFAULT NULL;
ALTER TABLE `tenants` ADD COLUMN IF NOT EXISTS `require_2fa` TINYINT(1) NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS `user_recovery_codes` (
  `id`        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`   INT UNSIGNED NOT NULL,
  `code_hash` CHAR(64) NOT NULL,
  `used_at`   TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_recovery_user` (`user_id`, `code_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
