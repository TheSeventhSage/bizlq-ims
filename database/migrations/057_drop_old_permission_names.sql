-- The two old permission names; 037a copied their grants already.
DELETE rp FROM `role_permissions` rp JOIN `permissions` p ON p.id = rp.permission_id WHERE p.`key` IN ('inventory.manage', 'day.manage');
DELETE FROM `permissions` WHERE `key` IN ('inventory.manage', 'day.manage');
