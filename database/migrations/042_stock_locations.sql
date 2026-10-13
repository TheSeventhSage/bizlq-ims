-- 042: every movement names its location; Main is never stored.
UPDATE stock_movements m JOIN locations l ON l.tenant_id = m.tenant_id AND l.is_main = 1 SET m.location_id = l.id WHERE m.location_id IS NULL;
DELETE s FROM stock_by_location s JOIN locations l ON l.id = s.location_id WHERE l.is_main = 1;
