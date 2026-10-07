-- 031_integration_feed.sql - the change feed and the integration's own small tables (plan Sec. 4.2, 4.6, 7.1).
--
--   integration_feed      pointers only (entity + id). The feed endpoint renders the CURRENT state when it is read, so
--                         every event is an idempotent upsert. Rows are written inside the transaction of the change.
--   integration_nonces    request ids seen in the last ten minutes (replay protection), unique per (client, nonce)
--   integration_state     tiny key/value store: acknowledged cursor, purge watermark, circuit breaker state
--   integration_failures  what the CRM could not apply, shown on the Customer sync panel (one row per entity)
-- Idempotent.
CREATE TABLE IF NOT EXISTS `integration_feed` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`  INT UNSIGNED NOT NULL,
  `entity`     ENUM('sale','customer') NOT NULL,
  `entity_id`  INT UNSIGNED NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_feed_entity` (`tenant_id`, `entity`, `entity_id`),
  KEY `idx_feed_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `integration_nonces` (
  `client`  VARCHAR(16) NOT NULL,
  `nonce`   CHAR(64) NOT NULL,
  `seen_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`client`, `nonce`),
  KEY `idx_nonce_seen` (`seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `integration_state` (
  `name`       VARCHAR(64) NOT NULL,
  `value`      VARCHAR(255) NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `integration_failures` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`   INT UNSIGNED NOT NULL,
  `feed_id`     BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `entity`      ENUM('sale','customer') NOT NULL,
  `entity_id`   INT UNSIGNED NOT NULL,
  `code`        VARCHAR(60) NOT NULL,
  `message`     VARCHAR(300) NULL,
  `reported_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_failure_entity` (`tenant_id`, `entity`, `entity_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
