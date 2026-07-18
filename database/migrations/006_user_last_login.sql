-- IMS Migration 006 — Track last login per tenant user
-- Supports the super-admin tenant directory's "last login" column (FR-SA-02), which
-- the v1 schema did not record. Set by Auth::attempt() on each successful login.

ALTER TABLE `users` ADD COLUMN `last_login_at` DATETIME NULL DEFAULT NULL AFTER `locked_until`;
