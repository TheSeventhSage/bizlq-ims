-- 048: a returned line is restocked or written off.
ALTER TABLE return_lines ADD COLUMN IF NOT EXISTS disposition ENUM('restock','write_off') NOT NULL DEFAULT 'restock' AFTER line_cogs;
