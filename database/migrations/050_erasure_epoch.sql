-- 050: customer erasure marker for the NDPA.
ALTER TABLE customers ADD COLUMN IF NOT EXISTS erased_at DATETIME NULL;
