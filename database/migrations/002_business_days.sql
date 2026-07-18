-- IMS Migration 002 — Business Day Lifecycle
-- Adds the business_days table and edit-reason columns to closing_stock_records.

CREATE TABLE IF NOT EXISTS `business_days` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `date`        DATE NOT NULL,
  `status`      ENUM('open', 'closed') NOT NULL DEFAULT 'open',
  `opened_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `closed_at`   TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_business_day_date` (`date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Edit-reason metadata for closing stock variances.
ALTER TABLE `closing_stock_records`
  ADD COLUMN `edit_reason` VARCHAR(100) NULL AFTER `notes`,
  ADD COLUMN `edit_note`   TEXT NULL AFTER `edit_reason`;

