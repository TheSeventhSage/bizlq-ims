-- 028_user_locations.sql - assign users to locations (FR-RBAC-06).
--
-- Roles stay tenant-wide (WHAT a person may do). This adds WHERE: a user with no rows here may work at
-- every location (today's behaviour, and always true for an Owner); a user with rows may only sell,
-- adjust, count, send, receive and cash up at those locations. Additive and idempotent.

CREATE TABLE IF NOT EXISTS `user_locations` (
  `tenant_id`   INT UNSIGNED NOT NULL,
  `user_id`     INT UNSIGNED NOT NULL,
  `location_id` INT UNSIGNED NOT NULL,
  `created_at`  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`, `location_id`),
  KEY `idx_userloc_tenant` (`tenant_id`, `location_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
