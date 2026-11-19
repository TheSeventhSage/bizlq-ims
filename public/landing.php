<?php
// Public marketing landing page, no sign-in needed.
require_once __DIR__ . '/../src/bootstrap.php';

$loggedIn = Auth::check();
$trial    = (int)(defined('TRIAL_DAYS') ? TRIAL_DAYS : 14);
$proPrice  = defined('PRO_PLAN_PRICE_NGN') ? PRO_PLAN_PRICE_NGN : 550000;
$entPrice  = defined('ENTERPRISE_PLAN_PRICE_NGN') ? ENTERPRISE_PLAN_PRICE_NGN : 1500000;
$cur      = defined('CURRENCY_SYMBOL') ? CURRENCY_SYMBOL : '₦';

$features = [
  ['M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10', 'Real-time inventory', 'A perpetual, append-only stock ledger keeps on-hand quantities always correct - with cycle counts, low-stock alerts and a full movement history.'],
  ['M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17', 'Fast sales & POS', 'Record sales in seconds, auto-deduct stock, and prevent overselling with concurrency-safe stock locking.'],
  ['M9 17v-2a4 4 0 014-4h4M3 7l9 6 9-6', 'Business-day control', 'Open and close each trading day with opening/closing counts, variance reconciliation and a cash-up at the till.'],
  ['M13 7h8m0 0v8m0-8l-8 8-4-4-6 6', 'Financial clarity', 'Revenue, cost of goods, gross and net profit, expenses and P&L - with exportable reports your accountant will love.'],
  ['M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21', 'Multi-location', 'Grow into many warehouses and stores with per-location stock and transfers - without changing how you work today.'],
  ['M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622', 'Roles & permissions', 'Add your team with granular roles - Owner, Manager, Cashier, Accountant or your own - each seeing only what they should.'],
  ['M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4', 'Purchasing & suppliers', 'Purchase orders, goods-received notes and cost lots for accurate costing as you scale up buying.'],
  ['M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2', 'Insight & forecasting', 'Reorder suggestions, sales velocity and demand trends so you never run out of your best sellers.'],
];

$faqs = [
  ['Do I need a credit card to start?', "No. Every account starts with a {$trial}-day free trial - no card required. You only pay if you choose to continue on Pro."],
  ['Will my data be safe as I grow?', 'Yes. BIZLQ is built as one system that grows from a single shop to a multi-location enterprise. Upgrading is a guided, non-destructive process - nothing is ever re-entered or lost.'],
  ['Can I add my staff?', 'On Enterprise you can add unlimited team members with role-based permissions, so cashiers, managers and accountants each get exactly the access they need.'],
  ['What happens when my trial ends?', 'You can move to Pro to keep full access, or your data stays safely stored until you decide. You are never locked out of your own records.'],
];
require FRONTEND_PATH . '/pages/public/landing.php';
