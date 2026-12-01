-- 055: cash put into or taken out of the drawer during the day.
CREATE TABLE IF NOT EXISTS `cash_movements` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`     INT UNSIGNED NOT NULL,
  `location_id`   INT UNSIGNED NULL,
  `business_date` DATE NOT NULL,
  `kind`          ENUM('pay_in','drop','supplier') NOT NULL,
  `amount`        BIGINT NOT NULL,
  `supplier_id`   INT UNSIGNED NULL,
  `note`          VARCHAR(255) NULL,
  `created_by`    INT UNSIGNED NULL,
  `created_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_cashmove_day` (`tenant_id`, `business_date`, `location_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
