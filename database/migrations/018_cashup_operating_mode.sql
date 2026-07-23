-- 018_cashup_operating_mode.sql - Phase 8: Cash-up, variance approval & the Enterprise operating
-- model (FR-CASH, FR-RECON-10/11). See docs/BUSINESS-DAY-MODEL.md.
--
-- Additive & tier-gated (INV-1). Every new column is defaulted so an SMB row stays valid and behaves
-- exactly as before: operating_mode defaults to 'daily' (the existing open→close lifecycle), the
-- period lock is null, and the variance threshold is 0. Idempotent.

-- Enterprise operating model (FR-RECON-10/11). SMB tenants stay 'daily' forever; only Enterprise may
-- switch to 'continuous'. period_lock_date freezes backdated mutation in continuous mode.
ALTER TABLE `tenants` ADD COLUMN IF NOT EXISTS `operating_mode` ENUM('daily','continuous') NOT NULL DEFAULT 'daily' AFTER `tier`;
ALTER TABLE `tenants` ADD COLUMN IF NOT EXISTS `period_lock_date` DATE NULL DEFAULT NULL AFTER `operating_mode`;
ALTER TABLE `tenants` ADD COLUMN IF NOT EXISTS `cash_variance_threshold` DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER `period_lock_date`;

-- Cash-up (FR-CASH-01/02): one per (tenant, business_date, location, shift). location_id NULL = the
-- implicit Main / whole tenant until per-location sales land (FR-RECON-07).
CREATE TABLE IF NOT EXISTS `cash_ups` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`      INT UNSIGNED NOT NULL,
  `location_id`    INT UNSIGNED NULL,
  `business_date`  DATE NOT NULL,
  `shift`          VARCHAR(40) NOT NULL DEFAULT 'default',
  `expected_cash`  DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `counted_cash`   DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `variance`       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `status`         ENUM('open','counted','approved','rejected') NOT NULL DEFAULT 'open',
  `note`           VARCHAR(500) NULL,
  `opened_by`      INT UNSIGNED NULL,
  `counted_by`     INT UNSIGNED NULL,
  `opened_at`      TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  `counted_at`     TIMESTAMP NULL DEFAULT NULL,
  `finalized_at`   TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cashup_scope` (`tenant_id`, `business_date`, `location_id`, `shift`),
  KEY `idx_cashup_tenant` (`tenant_id`, `business_date`),
  KEY `idx_cashup_status` (`tenant_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Approval / rejection audit for a cash-up (FR-CASH-04). Append-only: each decision is a row.
CREATE TABLE IF NOT EXISTS `cash_up_approvals` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`  INT UNSIGNED NOT NULL,
  `cash_up_id` INT UNSIGNED NOT NULL,
  `action`     ENUM('approved','rejected') NOT NULL,
  `actor_id`   INT UNSIGNED NULL,
  `reason`     VARCHAR(500) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_cua_cashup` (`cash_up_id`),
  KEY `idx_cua_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- New RBAC permission: approve a cash-up variance (FR-CASH-03). Owner already implies all keys;
-- grant it to the Manager system role via the seeding in RoleModel::SYSTEM_ROLES.
INSERT INTO `permissions` (`key`, `label`, `group`) VALUES
  ('cash.approve', 'Approve cash-up variances', 'Money')
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `group` = VALUES(`group`);
