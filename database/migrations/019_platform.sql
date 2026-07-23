-- 019_platform.sql - Phase 9: Analytics, audit, notifications & API
-- (FR-ANALYTICS, FR-AUDIT, FR-NOTIF, FR-API).
--
-- Enterprise-tier platform layer. Additive & tier-gated (INV-1): SMB tenants never write to any of
-- these tables and nothing here changes existing behaviour. Idempotent.

-- Tenant-side audit log (FR-AUDIT-01). Complements the existing super-admin audit. before/after are
-- JSON snapshots so a privileged change is fully reconstructable (who/what/when/before→after).
CREATE TABLE IF NOT EXISTS `tenant_audit_log` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`   INT UNSIGNED NOT NULL,
  `actor_id`    INT UNSIGNED NULL,
  `actor_name`  VARCHAR(100) NULL,
  `action`      VARCHAR(80) NOT NULL,
  `entity_type` VARCHAR(60) NULL,
  `entity_id`   INT UNSIGNED NULL,
  `before_json` TEXT NULL,
  `after_json`  TEXT NULL,
  `ip`          VARCHAR(45) NULL,
  `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_tenant_time` (`tenant_id`, `created_at`),
  KEY `idx_audit_action` (`tenant_id`, `action`),
  KEY `idx_audit_entity` (`tenant_id`, `entity_type`, `entity_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Durable job queue (NFR-REL-01): a request must never block on SMTP. Notifications are enqueued
-- here and drained by database/run_jobs.php (cron/scheduled task).
CREATE TABLE IF NOT EXISTS `jobs` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`  INT UNSIGNED NULL,
  `type`       VARCHAR(60) NOT NULL,
  `payload`    TEXT NULL,
  `status`     ENUM('pending','running','done','failed') NOT NULL DEFAULT 'pending',
  `attempts`   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `last_error` VARCHAR(500) NULL,
  `run_after`  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_jobs_claim` (`status`, `run_after`, `id`),
  KEY `idx_jobs_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Per-tenant notification preferences (FR-NOTIF-02). A missing row = defaults (all on, owner email).
CREATE TABLE IF NOT EXISTS `notification_prefs` (
  `tenant_id`        INT UNSIGNED NOT NULL,
  `email_to`         VARCHAR(200) NULL,
  `low_stock`        TINYINT(1) NOT NULL DEFAULT 1,
  `near_expiry`      TINYINT(1) NOT NULL DEFAULT 1,
  `trial_ending`     TINYINT(1) NOT NULL DEFAULT 1,
  `payment_receipt`  TINYINT(1) NOT NULL DEFAULT 1,
  `daily_summary`    TINYINT(1) NOT NULL DEFAULT 0,
  `low_stock_last_sent`   DATE NULL,
  `near_expiry_last_sent` DATE NULL,
  `daily_summary_last_sent` DATE NULL,
  `updated_at`       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- API tokens (FR-API-01 / NFR-SEC-10): hashed at rest, scoped, revocable. Only `last_four` is kept
-- for display - the plaintext token is shown exactly once, at creation.
CREATE TABLE IF NOT EXISTS `api_tokens` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`    INT UNSIGNED NOT NULL,
  `name`         VARCHAR(120) NOT NULL,
  `token_hash`   CHAR(64) NOT NULL,
  `last_four`    CHAR(4) NOT NULL,
  `scopes`       VARCHAR(255) NOT NULL DEFAULT 'read',
  `last_used_at` DATETIME NULL,
  `revoked_at`   DATETIME NULL,
  `created_by`   INT UNSIGNED NULL,
  `created_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_token_hash` (`token_hash`),
  KEY `idx_token_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- New RBAC permissions for the platform layer. Owner implies all keys; granted to system roles via
-- RoleModel::SYSTEM_ROLES.
INSERT INTO `permissions` (`key`, `label`, `group`) VALUES
  ('audit.view',  'View the tenant audit log',        'Administration'),
  ('api.manage',  'Create & revoke API tokens',       'Administration')
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `group` = VALUES(`group`);
