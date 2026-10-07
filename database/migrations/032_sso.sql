-- 032_sso.sql - the IMS as identity provider for the CRM (plan Sec. 3).
--
--   sso_codes     authorization codes: 60 seconds, single use, stored only as sha256(code)
--   sso_sessions  one row per CRM session (the sid), stored only as sha256(sid). Revoked when the user signs out
--                 of the IMS; the CRM revalidates every two minutes and so notices.
-- Idempotent.
CREATE TABLE IF NOT EXISTS `sso_codes` (
  `code_hash`    CHAR(64) NOT NULL,
  `client`       VARCHAR(16) NOT NULL,
  `user_id`      INT UNSIGNED NOT NULL,
  `tenant_id`    INT UNSIGNED NOT NULL,
  `redirect_uri` VARCHAR(255) NOT NULL,
  `expires_at`   DATETIME NOT NULL,
  `used_at`      DATETIME NULL DEFAULT NULL,
  `created_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`code_hash`),
  KEY `idx_sso_code_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `sso_sessions` (
  `sid_hash`     CHAR(64) NOT NULL,
  `client`       VARCHAR(16) NOT NULL,
  `user_id`      INT UNSIGNED NOT NULL,
  `tenant_id`    INT UNSIGNED NOT NULL,
  `created_at`   DATETIME NOT NULL,
  `last_seen_at` DATETIME NOT NULL,
  `revoked_at`   DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`sid_hash`),
  KEY `idx_sso_sess_user` (`user_id`, `revoked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
