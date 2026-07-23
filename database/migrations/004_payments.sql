-- IMS Migration 004 - Payments
-- Records every Paystack transaction attempt. The UNIQUE(reference) constraint is
-- what makes webhook processing idempotent (FR-PAY-06): a duplicate delivery for an
-- already-recorded reference is a no-op, never a second plan extension.

CREATE TABLE IF NOT EXISTS `payments` (
  `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `tenant_id`         INT UNSIGNED NOT NULL,
  `reference`         VARCHAR(100) NOT NULL,
  `amount`            DECIMAL(12,2) NOT NULL,
  `status`            ENUM('pending','success','failed') NOT NULL DEFAULT 'pending',
  `gateway_response`  TEXT,
  `paid_at`           DATETIME NULL,
  `created_at`        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_reference` (`reference`),
  KEY `idx_tenant` (`tenant_id`),
  CONSTRAINT `fk_pay_tenant` FOREIGN KEY (`tenant_id`) REFERENCES `tenants`(`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
