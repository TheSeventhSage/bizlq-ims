-- 010_tier_foundation.sql
-- Phase 1 - Tier & upgrade wizard foundation (FR-TIER-01/02, FR-UPG-02/08, FR-TIER-07).
--
-- Additive and tier-gated (INV-1 / NFR-COMPAT-01): every column is nullable or defaulted
-- so existing SMB tenants remain valid with no enterprise data. Idempotent - uses
-- MariaDB's ADD COLUMN IF NOT EXISTS and CREATE TABLE IF NOT EXISTS so re-running is a no-op.

-- ── Tier axis on tenants (orthogonal to plan) ────────────────────────────────────
-- tier: the *shape* of the system (smb|enterprise). Independent of plan (free|pro).
-- enterprise_eligible: unlocks the upgrade wizard (self-serve qualification or super-admin
--   grant). Setting it NEVER changes tier (FR-TIER-02/03).
-- tier_activated_at: stamped by the wizard commit when tier flips to enterprise.
ALTER TABLE `tenants`
  ADD COLUMN IF NOT EXISTS `tier` ENUM('smb','enterprise') NOT NULL DEFAULT 'smb' AFTER `plan_source`,
  ADD COLUMN IF NOT EXISTS `enterprise_eligible` TINYINT(1) NOT NULL DEFAULT 0 AFTER `tier`,
  ADD COLUMN IF NOT EXISTS `tier_activated_at` DATETIME NULL DEFAULT NULL AFTER `enterprise_eligible`;

-- ── Resumable upgrade wizard state (FR-UPG-02) ───────────────────────────────────
-- One row per upgrade attempt. `data` is the accumulated stage payload (JSON as TEXT).
-- The tenant keeps operating as SMB while a session is in_progress.
CREATE TABLE IF NOT EXISTS `upgrade_sessions` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`  INT UNSIGNED NOT NULL,
  `status`     ENUM('in_progress','committed','abandoned') NOT NULL DEFAULT 'in_progress',
  `stage`      VARCHAR(32) NOT NULL DEFAULT 'scaffold',
  `data`       LONGTEXT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_upgrade_tenant_status` (`tenant_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Tier snapshots (hide-don't-delete / recoverable upgrade) - FR-UPG-08, FR-TIER-07 ─
-- A point-in-time JSON capture taken by an upgrade commit or a downgrade, so an upgrade is
-- recoverable and a downgrade is reversible-by-hiding (INV-2 / NFR-REL-03).
CREATE TABLE IF NOT EXISTS `tier_snapshots` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`  INT UNSIGNED NOT NULL,
  `kind`       ENUM('upgrade','downgrade') NOT NULL,
  `snapshot`   LONGTEXT NOT NULL,
  `note`       VARCHAR(255) NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_snapshot_tenant` (`tenant_id`, `kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Locations (FR-LOC-01) - the foundational enterprise structure ────────────────
-- Every enterprise tenant has >=1 (the Main Location). SMB tenants have none and operate
-- against a single implicit location (INV-1). The upgrade backfill (FR-UPG-09) creates the
-- Main Location and assigns all existing inventory to it, quantities preserved exactly.
CREATE TABLE IF NOT EXISTS `locations` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`  INT UNSIGNED NOT NULL,
  `name`       VARCHAR(120) NOT NULL,
  `is_main`    TINYINT(1) NOT NULL DEFAULT 0,
  `address`    VARCHAR(255) NULL,
  `is_active`  TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_location_tenant_name` (`tenant_id`, `name`),
  KEY `idx_location_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Per-location stock (FR-LOC-02) ───────────────────────────────────────────────
-- Enterprise inventory is tracked per location; the product-level total is the sum across
-- locations. Seeded at upgrade from the existing single-bucket `inventory` rows.
CREATE TABLE IF NOT EXISTS `stock_by_location` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`   INT UNSIGNED NOT NULL,
  `location_id` INT UNSIGNED NOT NULL,
  `product_id`  INT UNSIGNED NOT NULL,
  `quantity`    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sbl_tenant_loc_product` (`tenant_id`, `location_id`, `product_id`),
  KEY `idx_sbl_tenant_product` (`tenant_id`, `product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
