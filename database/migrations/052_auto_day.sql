-- 052: business days open and close by themselves by default.
ALTER TABLE tenants MODIFY operating_mode ENUM('daily','continuous','auto') NOT NULL DEFAULT 'auto';
UPDATE tenants SET operating_mode = 'auto' WHERE operating_mode = 'daily';
UPDATE tenant_settings SET `value` = '"auto"' WHERE `key` = 'day.mode' AND `value` = '"daily"';
