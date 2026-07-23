-- IMS Migration 008 - Rate limiting
-- Fixed-window per-key counters used to throttle auth and abuse-prone endpoints
-- (login, super-admin login, registration, webhook) on top of the existing per-account
-- lockout. Platform-level (not tenant-scoped).

CREATE TABLE IF NOT EXISTS `rate_limits` (
  `bucket`       VARCHAR(191) NOT NULL,
  `attempts`     INT UNSIGNED NOT NULL DEFAULT 0,
  `window_start` DATETIME NOT NULL,
  PRIMARY KEY (`bucket`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
