-- 034_order_requests.sql - the public order page: a customer picks items and sends an ORDER REQUEST; the business
-- confirms it into a sale. No payment is taken and no stock is reserved (the payment version is the deferred D5).
--
--   tenants.order_slug      the business's address on the page (/o/<slug>), unique, NULL until the owner sets it
--   tenants.orders_enabled  off by default; the owner switches the page on
--   tenants.order_intro     one or two lines shown at the top of the page
--   orders / order_lines    what a customer sent. Prices are copied at the time of the request (kobo).
-- Idempotent.
ALTER TABLE `tenants` ADD COLUMN IF NOT EXISTS `order_slug` VARCHAR(40) NULL DEFAULT NULL;
ALTER TABLE `tenants` ADD COLUMN IF NOT EXISTS `orders_enabled` TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE `tenants` ADD COLUMN IF NOT EXISTS `order_intro` VARCHAR(300) NULL DEFAULT NULL;
ALTER TABLE `tenants` ADD UNIQUE INDEX IF NOT EXISTS `uq_tenants_order_slug` (`order_slug`);

CREATE TABLE IF NOT EXISTS `orders` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`      INT UNSIGNED NOT NULL,
  `ref`            CHAR(6)      NOT NULL,                          -- short code the customer quotes, unique per business
  `token`          CHAR(32)     NOT NULL,                          -- unguessable, shown only in the customer's own link
  `status`         ENUM('new','confirming','confirmed','cancelled') NOT NULL DEFAULT 'new',
  `customer_name`  VARCHAR(160) NOT NULL,
  `customer_phone` VARCHAR(20)  NOT NULL,                          -- normalised +234...
  `note`           VARCHAR(500) NULL,
  `total_kobo`     BIGINT       NOT NULL DEFAULT 0,
  `sale_id`        INT UNSIGNED NULL,
  `handled_by`     INT UNSIGNED NULL,
  `handled_at`     TIMESTAMP    NULL,
  `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_orders_ref` (`tenant_id`, `ref`),
  UNIQUE KEY `uq_orders_token` (`token`),
  KEY `idx_orders_status` (`tenant_id`, `status`, `created_at`),
  KEY `idx_orders_phone` (`tenant_id`, `customer_phone`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `order_lines` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`       INT UNSIGNED NOT NULL,
  `order_id`        INT UNSIGNED NOT NULL,
  `product_id`      INT UNSIGNED NOT NULL,
  `product_name`    VARCHAR(200) NOT NULL,
  `quantity`        DECIMAL(12,2) NOT NULL,
  `unit_price_kobo` BIGINT       NOT NULL,
  `line_total_kobo` BIGINT       NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_order_lines_order` (`order_id`),
  CONSTRAINT `fk_order_lines_order` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
