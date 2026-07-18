-- IMS Database Schema v1.0
-- Run this file once to set up the database.

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ─── CATEGORIES ──────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `categories` (
  `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `name`        VARCHAR(100)    NOT NULL,
  `description` TEXT,
  `created_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_category_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── PRODUCTS ────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `products` (
  `id`            INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `category_id`   INT UNSIGNED    NOT NULL,
  `name`          VARCHAR(200)    NOT NULL,
  `image_path`    VARCHAR(500)    DEFAULT NULL,
  `cost_price`    DECIMAL(12,2)   NOT NULL,
  `selling_price` DECIMAL(12,2)   NOT NULL,
  `unit`          VARCHAR(50)     NOT NULL DEFAULT 'pieces',
  `reorder_level` INT UNSIGNED    NOT NULL DEFAULT 0,
  `description`   TEXT,
  `is_deleted`    TINYINT(1)      NOT NULL DEFAULT 0,
  `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_category` (`category_id`),
  KEY `idx_is_deleted` (`is_deleted`),
  CONSTRAINT `fk_products_category` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── INVENTORY ───────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `inventory` (
  `id`          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `product_id`  INT UNSIGNED    NOT NULL,
  `quantity`    DECIMAL(12,2)   NOT NULL DEFAULT 0,
  `updated_at`  TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_inventory_product` (`product_id`),
  CONSTRAINT `fk_inventory_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`),
  CONSTRAINT `chk_inventory_qty` CHECK (`quantity` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── STOCK MOVEMENTS ─────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `stock_movements` (
  `id`            INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `product_id`    INT UNSIGNED    NOT NULL,
  `movement_type` ENUM('sale','adjustment','opening','closing','void') NOT NULL,
  `quantity`      DECIMAL(12,2)   NOT NULL COMMENT 'Positive = increase, Negative = decrease',
  `reference_id`  INT UNSIGNED    DEFAULT NULL,
  `notes`         TEXT,
  `created_at`    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sm_product` (`product_id`),
  KEY `idx_sm_type` (`movement_type`),
  KEY `idx_sm_created` (`created_at`),
  CONSTRAINT `fk_sm_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── OPENING STOCK ───────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `opening_stock_records` (
  `id`                INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `product_id`        INT UNSIGNED    NOT NULL,
  `record_date`       DATE            NOT NULL,
  `quantity_recorded` DECIMAL(12,2)   NOT NULL,
  `notes`             TEXT,
  `created_at`        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_opening_product_date` (`product_id`, `record_date`),
  CONSTRAINT `fk_opening_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── CLOSING STOCK ───────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `closing_stock_records` (
  `id`                INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `product_id`        INT UNSIGNED    NOT NULL,
  `record_date`       DATE            NOT NULL,
  `physical_quantity` DECIMAL(12,2)   NOT NULL,
  `expected_quantity` DECIMAL(12,2)   NOT NULL,
  `variance`          DECIMAL(12,2)   NOT NULL,
  `notes`             TEXT,
  `created_at`        TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_closing_product_date` (`product_id`, `record_date`),
  CONSTRAINT `fk_closing_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── SALES ───────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `sales` (
  `id`           INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `sale_date`    DATE            NOT NULL,
  `revenue`      DECIMAL(12,2)   NOT NULL DEFAULT 0,
  `cogs`         DECIMAL(12,2)   NOT NULL DEFAULT 0,
  `gross_profit` DECIMAL(12,2)   NOT NULL DEFAULT 0,
  `status`       ENUM('completed','cancelled') NOT NULL DEFAULT 'completed',
  `notes`        TEXT,
  `created_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_sales_date` (`sale_date`),
  KEY `idx_sales_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── SALE ITEMS ──────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `sale_items` (
  `id`                INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `sale_id`           INT UNSIGNED    NOT NULL,
  `product_id`        INT UNSIGNED    NOT NULL,
  `quantity`          DECIMAL(12,2)   NOT NULL,
  `unit_price`        DECIMAL(12,2)   NOT NULL,
  `unit_cost`         DECIMAL(12,2)   NOT NULL,
  `line_revenue`      DECIMAL(12,2)   NOT NULL,
  `line_cogs`         DECIMAL(12,2)   NOT NULL,
  `line_gross_profit` DECIMAL(12,2)   NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_si_sale` (`sale_id`),
  KEY `idx_si_product` (`product_id`),
  CONSTRAINT `fk_si_sale`    FOREIGN KEY (`sale_id`)    REFERENCES `sales` (`id`),
  CONSTRAINT `fk_si_product` FOREIGN KEY (`product_id`) REFERENCES `products` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── EXPENSES ────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `expenses` (
  `id`           INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `category`     ENUM('Rent','Salary','Transport','Fuel','Utilities','Maintenance','Miscellaneous') NOT NULL,
  `amount`       DECIMAL(12,2)   NOT NULL,
  `expense_date` DATE            NOT NULL,
  `description`  TEXT,
  `created_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_expenses_date` (`expense_date`),
  KEY `idx_expenses_cat` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── FINANCIAL LEDGER ────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `financial_ledger` (
  `id`             INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  `type`           ENUM('revenue','cogs','expense') NOT NULL,
  `amount`         DECIMAL(12,2)   NOT NULL,
  `reference_id`   INT UNSIGNED    DEFAULT NULL,
  `reference_type` VARCHAR(50)     DEFAULT NULL,
  `ledger_date`    DATE            NOT NULL,
  `description`    TEXT,
  `created_at`     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_fl_date` (`ledger_date`),
  KEY `idx_fl_type` (`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── SETTINGS ────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `settings` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `key`        VARCHAR(100) NOT NULL,
  `value`      TEXT         NOT NULL,
  `updated_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_settings_key` (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ─── USERS (single user auth) ────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `users` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username`       VARCHAR(100) NOT NULL,
  `password_hash`  VARCHAR(255) NOT NULL,
  `failed_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until`   DATETIME DEFAULT NULL,
  `created_at`     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET FOREIGN_KEY_CHECKS = 1;

-- ─── DEFAULT SETTINGS ────────────────────────────────────────────────────────
INSERT IGNORE INTO `settings` (`key`, `value`) VALUES
  ('business_name',   'My Business'),
  ('currency_symbol', '₦'),
  ('session_timeout', '3600'),
  ('items_per_page',  '20');

-- ─── DEFAULT ADMIN USER (password: admin123) ─────────────────────────────────
-- Change this password immediately after first login!
INSERT IGNORE INTO `users` (`username`, `password_hash`) VALUES
  ('admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi');
