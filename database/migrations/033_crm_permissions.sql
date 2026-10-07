-- 033_crm_permissions.sql - the two permissions the CRM uses (plan Sec. 3.2, decision D3).
--   crm.view    see customers and their purchase history
--   crm.manage  edit customers, tags, notes, messages, imports (implies view in the CRM)
-- Built-in roles on every existing tenant: Owner both, Manager both, Cashier view, Accountant none.
-- RoleModel::SYSTEM_ROLES carries the same grants for new tenants. Idempotent. The group is hidden in the role
-- editor while the integration is off.
INSERT INTO `permissions` (`key`, `label`, `group`) VALUES
  ('crm.view',   'View customers and their purchases (Customers app)', 'Customers (CRM)'),
  ('crm.manage', 'Manage customers, tags, messages and imports (Customers app)', 'Customers (CRM)')
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `group` = VALUES(`group`);

INSERT IGNORE INTO `role_permissions` (`tenant_id`, `role_id`, `permission_id`)
SELECT r.`tenant_id`, r.`id`, p.`id`
  FROM `roles` r JOIN `permissions` p ON p.`key` IN ('crm.view', 'crm.manage')
 WHERE r.`is_system` = 1 AND r.`name` IN ('Owner', 'Manager');

INSERT IGNORE INTO `role_permissions` (`tenant_id`, `role_id`, `permission_id`)
SELECT r.`tenant_id`, r.`id`, p.`id`
  FROM `roles` r JOIN `permissions` p ON p.`key` = 'crm.view'
 WHERE r.`is_system` = 1 AND r.`name` = 'Cashier';
