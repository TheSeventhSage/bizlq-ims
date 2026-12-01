-- 056: each business names its own expense categories; VAT on expenses.
CREATE TABLE IF NOT EXISTS `expense_categories` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`  INT UNSIGNED NOT NULL,
  `name`       VARCHAR(60) NOT NULL,
  `is_active`  TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_expcat_name` (`tenant_id`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `expenses`
  MODIFY `category` VARCHAR(60) NOT NULL,
  ADD COLUMN `input_tax` BIGINT NOT NULL DEFAULT 0 AFTER `amount`,
  ADD COLUMN `tax_recoverable` TINYINT(1) NOT NULL DEFAULT 0 AFTER `input_tax`;

INSERT IGNORE INTO `expense_categories` (`tenant_id`, `name`) SELECT DISTINCT `tenant_id`, `category` FROM `expenses`;
INSERT IGNORE INTO `expense_categories` (`tenant_id`, `name`)
  SELECT t.`id`, d.`name` FROM `tenants` t CROSS JOIN (SELECT 'Rent' AS name UNION ALL SELECT 'Salary' UNION ALL SELECT 'Transport' UNION ALL SELECT 'Fuel'
    UNION ALL SELECT 'Utilities' UNION ALL SELECT 'Maintenance' UNION ALL SELECT 'Miscellaneous') d;
