-- 047: a blank count means "not counted": no figure, no variance.
ALTER TABLE closing_stock_records MODIFY physical_quantity DECIMAL(14,4) NULL, MODIFY variance DECIMAL(14,4) NULL;
