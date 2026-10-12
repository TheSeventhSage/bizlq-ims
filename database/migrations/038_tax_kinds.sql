-- Revamp Wave B: tax classes are standard, zero-rated or exempt (RV-28, S9).
ALTER TABLE `tax_classes` ADD COLUMN IF NOT EXISTS `kind` ENUM('standard','zero_rated','exempt') NOT NULL DEFAULT 'standard' AFTER `rate`;
UPDATE `tax_classes` SET `kind` = 'zero_rated' WHERE `rate` = 0 AND `kind` = 'standard';
