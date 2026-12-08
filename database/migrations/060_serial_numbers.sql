-- 060: serial numbers, one row per unit, with its history.
ALTER TABLE `products` ADD COLUMN IF NOT EXISTS `track_serials` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_batch_tracked`;

CREATE TABLE IF NOT EXISTS `product_serials` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`    INT UNSIGNED NOT NULL,
  `product_id`   INT UNSIGNED NOT NULL,
  `serial`       VARCHAR(80) NOT NULL,
  `status`       ENUM('in_stock','sold','removed') NOT NULL DEFAULT 'in_stock',
  `sale_id`      INT UNSIGNED NULL,
  `sale_item_id` INT UNSIGNED NULL,
  `received_at`  DATETIME NULL,
  `created_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_serial` (`tenant_id`, `product_id`, `serial`),
  KEY `idx_serial_find` (`tenant_id`, `serial`),
  KEY `idx_serial_stock` (`tenant_id`, `product_id`, `status`),
  KEY `idx_serial_item` (`tenant_id`, `sale_item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `serial_events` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`  INT UNSIGNED NOT NULL,
  `serial_id`  INT UNSIGNED NOT NULL,
  `event`      ENUM('received','sold','returned','voided','removed','found','written_off') NOT NULL,
  `ref_type`   VARCHAR(16) NULL,
  `ref_id`     INT UNSIGNED NULL,
  `note`       VARCHAR(160) NULL,
  `created_by` INT UNSIGNED NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_serial_events` (`tenant_id`, `serial_id`),
  KEY `idx_serial_ref` (`tenant_id`, `ref_type`, `ref_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
