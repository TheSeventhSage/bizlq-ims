-- Revamp Wave A: the approved ability catalogue (plan 3.5) and per-role limits.
INSERT INTO `permissions` (`key`, `label`, `group`) VALUES
  ('products.view',        'See products and categories',                                  'Catalog'),
  ('products.manage',      'Add, edit and delete products and categories',                 'Catalog'),
  ('prices.manage',        'Change selling prices',                                        'Catalog'),
  ('stock.view',           'See stock levels and stock changes',                           'Stock'),
  ('stock.adjust',         'Adjust stock by hand',                                         'Stock'),
  ('stock.count',          'Post stock counts',                                            'Stock'),
  ('stock.receive',        'Receive stock and batches',                                    'Stock'),
  ('transfers.manage',     'Move stock between locations',                                 'Stock'),
  ('day.open',             'Open the business day (with its opening count)',               'Business day'),
  ('day.close',            'Close the business day (with its closing count)',              'Business day'),
  ('day.reopen',           'Reopen a closed day (recorded)',                               'Business day'),
  ('sales.record',         'Record sales',                                                 'Sales'),
  ('sales.view_all',       'See sales made by other people',                               'Sales'),
  ('sales.void',           'Void a sale',                                                  'Sales'),
  ('sales.discount',       'Give a discount (up to the role limit)',                       'Sales'),
  ('sales.price_override', 'Change a price at the till (up to the role limit)',            'Sales'),
  ('sales.below_cost',     'Sell below cost',                                              'Sales'),
  ('returns.create',       'Record returns and refunds',                                   'Sales'),
  ('returns.writeoff',     'Write off damaged returns',                                    'Sales'),
  ('customers.view',       'See customers',                                                'Customers'),
  ('customers.create',     'Add a customer at the till',                                   'Customers'),
  ('customers.manage',     'Edit and delete customers',                                    'Customers'),
  ('payments.record',      'Record customer payments',                                     'Customers'),
  ('credit.sell',          'Sell on credit (within the customer limit)',                   'Customers'),
  ('credit.override',      'Sell on credit over the customer limit',                       'Customers'),
  ('orders.manage',        'Confirm and cancel online orders',                             'Orders'),
  ('orders.settings',      'Change the online order page',                                 'Orders'),
  ('cash.count',           'Count a cash drawer',                                          'Money'),
  ('cash.approve',         'Approve cash-up differences',                                  'Money'),
  ('expenses.record',      'Record expenses',                                              'Money'),
  ('expenses.manage',      'Edit and delete expenses',                                     'Money'),
  ('financials.view',      'See cost, profit, margin and stock value',                     'Money'),
  ('reports.view',         'See reports',                                                  'Money'),
  ('purchasing.manage',    'Raise and receive purchase orders',                            'Purchasing'),
  ('suppliers.manage',     'Manage suppliers',                                             'Purchasing'),
  ('tax.manage',           'Manage tax classes',                                           'Tax'),
  ('settings.manage',      'Change business settings',                                     'Administration'),
  ('users.manage',         'Manage users and roles',                                       'Administration'),
  ('billing.manage',       'Change the plan and pay for it',                               'Administration'),
  ('audit.view',           'See the audit log',                                            'Administration'),
  ('api.manage',           'Manage API tokens',                                            'Administration'),
  ('locations.manage',     'Manage locations',                                             'Administration'),
  ('crm.export',           'Export customers from the Customers app',                      'Customers (CRM)')
ON DUPLICATE KEY UPDATE `label` = VALUES(`label`), `group` = VALUES(`group`);

-- The two keys the catalogue renamed stay for old grants, shown as old names.
UPDATE `permissions` SET `label` = 'Old name for: adjust stock', `group` = 'Old names' WHERE `key` = 'inventory.manage';
UPDATE `permissions` SET `label` = 'Old name for: open and close the day', `group` = 'Old names' WHERE `key` = 'day.manage';

ALTER TABLE `role_permissions` ADD COLUMN IF NOT EXISTS `limits` TEXT NULL;
