-- IMS Migration 005 - Super Admin
-- Platform-level accounts, fully separate from tenant users (different table,
-- different session cookie, no tenant_id), plus an audit log of every super-admin
-- action (overrides + read-only tenant data views), per FR-SA-01/06.

CREATE TABLE IF NOT EXISTS `super_admins` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username`        VARCHAR(100) NOT NULL,
  `password_hash`   VARCHAR(255) NOT NULL,
  `failed_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until`    DATETIME NULL,
  `created_at`      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sa_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `super_admin_audit_log` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `super_admin_id`  INT UNSIGNED NOT NULL,
  `tenant_id`       INT UNSIGNED NULL,
  `action_type`     VARCHAR(50) NOT NULL,
  `details`         TEXT,
  `created_at`      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sa` (`super_admin_id`),
  KEY `idx_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- First super admin (FR-SA-01 / Migration Step 8): created via direct SQL, never a UI.
-- The hash below is bcrypt for the password 'ChangeMe!Admin2026' - CHANGE IT immediately
-- after first login. To generate your own offline:
--   php -r "echo password_hash('YOUR_PASSWORD', PASSWORD_BCRYPT);"
INSERT INTO `super_admins` (`username`, `password_hash`) VALUES
  ('superadmin', '$2y$10$ZMmwocDHna0/0VUWMKu1pudY//ONYL8ulgiBI5JcDWKdR/1LZshNe')
ON DUPLICATE KEY UPDATE `username` = `username`;
