-- 009_integrity_ledger.sql
-- Phase 0.1 reconciliation integrity (FR-RECON-05/08/09).
-- The stock ledger becomes append-only and DELTA-based: opening/closing counts are
-- recorded as the *change* they cause, not as absolute snapshots. Adds the movement
-- types the new write path uses. Additive and idempotent (re-running MODIFY to the
-- same definition is a no-op).
ALTER TABLE `stock_movements`
  MODIFY COLUMN `movement_type`
  ENUM('sale','adjustment','opening','closing','void',
       'opening_count','closing_adjustment','cycle_count','reversal') NOT NULL;
