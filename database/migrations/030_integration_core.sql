-- 030_integration_core.sql - the customer-sync integration with the CRM (docs/CRM-INTEGRATION-PLAN.md Sec. 9.1).
--
--   sales.customer_phone / customer_name   optional person on a sale (normalised +234...), the join key to the CRM
--   sales.crm_customer_id                  written back by the CRM acknowledgement, only for a "view in Customers" link
--   sales.voided_at                        when the sale was voided (set only while the integration is on for the tenant)
--   sales.payment_method / payment_ref / order_ref   reserved and always NULL in v1 (plan Sec. 10.1)
--   customers.phone_e164 / crm_customer_id  the Enterprise customer's normalised phone and the CRM link
--   tenants.crm_enabled                    per-business switch, default OFF
-- All additive, nullable or defaulted, idempotent. With the integration off nothing reads or writes any of it.
ALTER TABLE `sales` ADD COLUMN IF NOT EXISTS `customer_phone` VARCHAR(16) NULL DEFAULT NULL;
ALTER TABLE `sales` ADD COLUMN IF NOT EXISTS `customer_name` VARCHAR(160) NULL DEFAULT NULL;
ALTER TABLE `sales` ADD COLUMN IF NOT EXISTS `crm_customer_id` BIGINT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE `sales` ADD COLUMN IF NOT EXISTS `voided_at` DATETIME NULL DEFAULT NULL;
ALTER TABLE `sales` ADD COLUMN IF NOT EXISTS `payment_method` VARCHAR(40) NULL DEFAULT NULL;
ALTER TABLE `sales` ADD COLUMN IF NOT EXISTS `payment_ref` VARCHAR(120) NULL DEFAULT NULL;
ALTER TABLE `sales` ADD COLUMN IF NOT EXISTS `order_ref` VARCHAR(120) NULL DEFAULT NULL;
ALTER TABLE `sales` ADD INDEX IF NOT EXISTS `idx_sales_phone` (`tenant_id`, `customer_phone`);

ALTER TABLE `customers` ADD COLUMN IF NOT EXISTS `phone_e164` VARCHAR(16) NULL DEFAULT NULL;
ALTER TABLE `customers` ADD COLUMN IF NOT EXISTS `crm_customer_id` BIGINT UNSIGNED NULL DEFAULT NULL;
ALTER TABLE `customers` ADD INDEX IF NOT EXISTS `idx_customers_phone` (`tenant_id`, `phone_e164`);

ALTER TABLE `tenants` ADD COLUMN IF NOT EXISTS `crm_enabled` TINYINT(1) NOT NULL DEFAULT 0;
