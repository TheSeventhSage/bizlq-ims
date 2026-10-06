-- 025_category_name_per_tenant.sql - category names are unique PER TENANT, not platform-wide.
--
-- Found while seeding two tenants for the kobo verification: `uq_category_name` was a unique
-- index on `name` alone, so a second business could not create a category called "Beverages"
-- because a different business already had one. Every other tenant-owned unique key is already
-- scoped by tenant (or by a product id that implies it). Idempotent: the drop and the add are
-- each guarded by an information_schema check.
SET @has_old := (SELECT COUNT(*) FROM information_schema.statistics
                  WHERE table_schema = DATABASE() AND table_name = 'categories' AND index_name = 'uq_category_name');
SET @sql := IF(@has_old > 0, 'ALTER TABLE `categories` DROP INDEX `uq_category_name`', 'SELECT 1');
PREPARE s1 FROM @sql; EXECUTE s1; DEALLOCATE PREPARE s1;

SET @has_new := (SELECT COUNT(*) FROM information_schema.statistics
                  WHERE table_schema = DATABASE() AND table_name = 'categories' AND index_name = 'uq_category_tenant_name');
SET @sql := IF(@has_new = 0, 'ALTER TABLE `categories` ADD UNIQUE KEY `uq_category_tenant_name` (`tenant_id`, `name`)', 'SELECT 1');
PREPARE s2 FROM @sql; EXECUTE s2; DEALLOCATE PREPARE s2;
