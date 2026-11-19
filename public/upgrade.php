<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

$planRow  = Tenant::plan();
$level    = Plan::level(); // 'free' | 'pro' | 'enterprise'
$proPrice = defined('PRO_PLAN_PRICE_NGN') ? PRO_PLAN_PRICE_NGN : 550000;
$entPrice = defined('ENTERPRISE_PLAN_PRICE_NGN') ? ENTERPRISE_PLAN_PRICE_NGN : 1500000;

$proFeatures = [
    'Everything to run a single shop end-to-end',
    'Advanced analytics & forecasting',
    'Product lifecycle & stock-out projection',
    'Priority support',
];
$entFeatures = [
    'Everything in Pro, plus:',
    'Multiple locations & stock transfers',
    'Team members with roles & permissions',
    'Purchasing, suppliers & invoicing',
];

ob_start();
require FRONTEND_PATH . '/pages/admin/upgrade.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Plans', 'content' => $content]);
