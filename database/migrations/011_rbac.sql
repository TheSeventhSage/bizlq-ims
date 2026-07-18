-- 011_rbac.sql — Phase 2: Identity & RBAC (FR-RBAC).
--
-- Additive & backward-compatible (INV-1 / FR-RBAC-08): existing single-admin tenants keep
-- working unchanged — their user stays role='tenant_admin' with role_id NULL, and the
-- Permission layer treats that legacy admin as a full-access Owner. RBAC only becomes
-- visible for Enterprise tenants (Tier::feature('rbac')). Idempotent.

-- users: add a role link + active flag; widen the legacy role enum to allow non-owner members.
ALTER TABLE `users`
  ADD COLUMN IF NOT EXISTS `role_id`   INT UNSIGNED NULL DEFAULT NULL AFTER `role`,
  ADD COLUMN IF NOT EXISTS `is_active` TINYINT(1) NOT NULL DEFAULT 1 AFTER `role_id`;
ALTER TABLE `users`
  MODIFY COLUMN `role` ENUM('tenant_admin','member') NOT NULL DEFAULT 'tenant_admin';

-- roles: named permission sets, tenant-scoped. is_system marks the built-ins.
CREATE TABLE IF NOT EXISTS `roles` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`   INT UNSIGNED NOT NULL,
  `name`        VARCHAR(60) NOT NULL,
  `is_system`   TINYINT(1) NOT NULL DEFAULT 0,
  `description` VARCHAR(200) NULL,
  `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_role_tenant_name` (`tenant_id`, `name`),
  KEY `idx_role_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- permissions: GLOBAL catalog of privilege keys (not tenant-scoped), seeded below.
CREATE TABLE IF NOT EXISTS `permissions` (
  `id`     INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `key`    VARCHAR(64) NOT NULL,
  `label`  VARCHAR(120) NOT NULL,
  `group`  VARCHAR(60) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_permission_key` (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- role_permissions: which permissions a role grants (tenant-scoped for isolation).
CREATE TABLE IF NOT EXISTS `role_permissions` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`     INT UNSIGNED NOT NULL,
  `role_id`       INT UNSIGNED NOT NULL,
  `permission_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_role_permission` (`role_id`, `permission_id`),
  KEY `idx_rp_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- password_resets: emailed one-time reset tokens (FR-RBAC-02). Token stored hashed.
CREATE TABLE IF NOT EXISTS `password_resets` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`  INT UNSIGNED NOT NULL,
  `user_id`    INT UNSIGNED NOT NULL,
  `token_hash` CHAR(64) NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `used_at`    DATETIME NULL DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pwreset_token` (`token_hash`),
  KEY `idx_pwreset_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Seed the global permission catalogue (idempotent).
INSERT IGNORE INTO `permissions` (`key`, `label`, `group`) VALUES
  ('products.manage',   'Manage products & categories',    'Catalogue'),
  ('inventory.manage',  'Adjust inventory & cycle counts', 'Stock'),
  ('day.manage',        'Open & close the business day',    'Stock'),
  ('sales.record',      'Record sales',                    'Sales'),
  ('sales.void',        'Void sales',                      'Sales'),
  ('expenses.manage',   'Manage expenses',                 'Money'),
  ('financials.view',   'View financials & reports',       'Money'),
  ('purchasing.manage', 'Suppliers & purchase orders',     'Purchasing'),
  ('locations.manage',  'Locations & stock transfers',     'Locations'),
  ('customers.manage',  'Customers & invoicing',           'Customers'),
  ('users.manage',      'Manage users & roles',            'Administration'),
  ('settings.manage',   'Manage business settings',        'Administration');
