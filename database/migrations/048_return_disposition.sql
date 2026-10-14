-- 048: each returned line goes back on the shelf or is written off.
ALTER TABLE return_lines ADD COLUMN IF NOT EXISTS disposition ENUM('restock','write_off') NOT NULL DEFAULT 'restock' AFTER line_cogs;
