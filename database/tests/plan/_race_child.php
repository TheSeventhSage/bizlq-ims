<?php
// One person in a race case: runs one real app action.
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../_test_bootstrap.php';
$a = json_decode($argv[1], true);
$_SESSION['tenant_id'] = $a['tenant'];
$_SESSION['user_id'] = $a['user'];
ob_start();
try {
    switch ($a['do']) {
        case 'close_day':
            BusinessDayModel::closeDay();
            echo 'ok';
            break;
        case 'return':
            $r = ReturnModel::create($a['sale'], [['sale_item_id' => $a['item'], 'quantity' => $a['qty']]], 'cash', 'race');
            echo $r['success'] ? 'ok' : 'refused: ' . $r['error'];
            break;
        case 'sale_as_page':
            if (!ReconPolicy::salesAllowed()) { echo 'refused: day not open'; break; }
            $r = SaleModel::create(date('Y-m-d'), [['product_id' => $a['product'], 'quantity' => 1, 'unit_price' => 50000]]);
            echo $r['success'] ? 'ok' : 'refused: ' . $r['error'];
            break;
        case 'deactivate':
            [$ok, $err] = UserModel::setActive($a['target'], false);
            echo $ok ? 'ok' : 'refused: ' . $err;
            break;
        case 'credit_sale':
            $r = SaleModel::create(date('Y-m-d'), [['product_id' => $a['product'], 'quantity' => 1, 'unit_price' => 50000]], '', ['customer_id' => $a['customer'], 'credit' => true]);
            echo $r['success'] ? 'ok' : 'refused: ' . $r['error'];
            break;
    }
} catch (Throwable $e) { echo 'error: ' . $e->getMessage(); }
echo trim((string)ob_get_clean()) . '@' . sprintf('%.4f', microtime(true));
