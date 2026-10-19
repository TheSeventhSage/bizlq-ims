-- 050: customer erasure marker (NDPA); the feed epoch lives in integration_state.
ALTER TABLE customers ADD COLUMN IF NOT EXISTS erased_at DATETIME NULL;
