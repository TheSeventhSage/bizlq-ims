<?php
/**
 * Phase 5 customers/receivables/invoicing scenario tests (FR-CUST).
 *
 * Verifies: a credit sale raises one unpaid invoice for the sale total and grows the
 * customer balance; a cash sale attributed to a customer raises NO receivable; part-payments
 * move an invoice unpaid → partial → paid and shrink the balance; over-payment is rejected;
 * aged-receivables buckets correctly; voiding a credit sale voids its invoice (and is blocked
 * once a payment exists); and an SMB tenant is completely unaffected (INV-1).
 *
 *   php database/tests/customer_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name','ok','detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}

$made = [];
function makeTenant(string $suffix, string $tier): int {
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier) VALUES (?,?,'pro','override',?)",
        ["__CUST_TEST__ {$suffix}", "cust{$suffix}@bizlq.local", $tier]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
function makeProduct(int $t, string $name, float $qty, float $price = 100): int {
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$t, "CustCat " . uniqid()]);
    $c = (int)Database::lastInsertId();
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,?,50,?,'pieces',0)", [$t, $c, $name, $price]);
    $p = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,?)", [$t, $p, $qty]);
    return $p;
}

register_shutdown_function(function () use (&$made) {
    foreach ($made as $id) {
        foreach (['customer_payments','invoices','customers','sale_cost_lots','financial_ledger',
                  'sale_items','sales','stock_movements','closing_stock_records','opening_stock_records',
                  'business_days','inventory','products','categories','tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}`=?", [$id]); } catch (Throwable $e) {}
        }
    }
    fwrite(STDOUT, "\nCleaned up " . count($made) . " test tenant(s).\n");
});

// ── Enterprise tenant ─────────────────────────────────────────────────────────
$T = makeTenant('ent', 'enterprise');
$_SESSION['tenant_id'] = $T;
$pid = makeProduct($T, 'Widget', 100, 100); // sells at ₦100
[$cok, $cust] = CustomerModel::create(['name' => 'Acme Ltd', 'email' => 'acme@x.test', 'credit_limit' => 100000]);
BusinessDayModel::openDay();

echo "\n=== A: a credit sale raises one unpaid invoice for the sale total ===\n";
$r = SaleModel::create(date('Y-m-d'), [['product_id'=>$pid,'quantity'=>10,'unit_price'=>100]], '', ['customer_id'=>$cust,'credit'=>true]);
check('credit sale ok', $r['success'] === true, $r['error'] ?? '');
check('invoice was raised', !empty($r['invoice_id']));
$inv = InvoiceModel::find((int)$r['invoice_id']);
check('invoice total = 1000', abs((float)$inv['total'] - 1000) < 0.01, 'total=' . $inv['total']);
check('invoice status unpaid', $inv['status'] === 'unpaid');
check('customer balance = 1000', abs(CustomerModel::balance($cust) - 1000) < 0.01, 'bal=' . CustomerModel::balance($cust));

echo "\n=== B: a cash sale attributed to a customer raises NO receivable ===\n";
$r2 = SaleModel::create(date('Y-m-d'), [['product_id'=>$pid,'quantity'=>5,'unit_price'=>100]], '', ['customer_id'=>$cust,'credit'=>false]);
check('cash sale ok', $r2['success'] === true, $r2['error'] ?? '');
check('no invoice raised for cash', empty($r2['invoice_id']));
check('balance still 1000', abs(CustomerModel::balance($cust) - 1000) < 0.01, 'bal=' . CustomerModel::balance($cust));

echo "\n=== C: part-payment moves unpaid → partial, full → paid ===\n";
[$pok, $pe] = InvoiceModel::recordPayment((int)$inv['id'], 400, 'cash');
check('part-payment ok', $pok, $pe);
$inv = InvoiceModel::find((int)$inv['id']);
check('status now partial', $inv['status'] === 'partial', 'status=' . $inv['status']);
check('balance now 600', abs(CustomerModel::balance($cust) - 600) < 0.01, 'bal=' . CustomerModel::balance($cust));
[$pok2] = InvoiceModel::recordPayment((int)$inv['id'], 600, 'transfer');
$inv = InvoiceModel::find((int)$inv['id']);
check('status now paid', $inv['status'] === 'paid', 'status=' . $inv['status']);
check('balance now 0', abs(CustomerModel::balance($cust) - 0) < 0.01, 'bal=' . CustomerModel::balance($cust));

echo "\n=== D: over-payment is rejected ===\n";
$r3 = SaleModel::create(date('Y-m-d'), [['product_id'=>$pid,'quantity'=>2,'unit_price'=>100]], '', ['customer_id'=>$cust,'credit'=>true]);
$inv2 = InvoiceModel::find((int)$r3['invoice_id']); // total 200
[$bad, $be] = InvoiceModel::recordPayment((int)$inv2['id'], 500);
check('over-payment blocked', $bad === false, $be);
check('paid nothing after reject', abs((float)InvoiceModel::find((int)$inv2['id'])['amount_paid']) < 0.01);

echo "\n=== E: customer-level lump payment allocates oldest-first ===\n";
// inv2 is 200 unpaid. Add a second small credit sale (100), then pay 250 → clears inv2, part-pays the new one.
$r4 = SaleModel::create(date('Y-m-d'), [['product_id'=>$pid,'quantity'=>1,'unit_price'=>100]], '', ['customer_id'=>$cust,'credit'=>true]);
[$lok, $applied] = InvoiceModel::recordCustomerPayment($cust, 250, 'cash');
check('lump payment ok', $lok, is_string($applied) ? $applied : '');
check('applied across 2 invoices', $applied === 2, 'applied=' . var_export($applied, true));
check('balance now 50', abs(CustomerModel::balance($cust) - 50) < 0.01, 'bal=' . CustomerModel::balance($cust));

echo "\n=== F: aged receivables totals match the open balance ===\n";
$aged = CustomerModel::agedReceivables();
check('aged total == balance', abs($aged['totals']['total'] - CustomerModel::balance($cust)) < 0.01, 'aged=' . $aged['totals']['total']);
check('fresh invoices sit in current bucket', abs($aged['totals']['current'] - 50) < 0.01, 'current=' . $aged['totals']['current']);

echo "\n=== G: voiding a credit sale voids its invoice; blocked once paid ===\n";
$r5 = SaleModel::create(date('Y-m-d'), [['product_id'=>$pid,'quantity'=>3,'unit_price'=>100]], '', ['customer_id'=>$cust,'credit'=>true]);
$v = SaleModel::void((int)$r5['sale_id']);
check('void of unpaid credit sale ok', $v['success'] === true, $v['error'] ?? '');
check('its invoice is void', InvoiceModel::find((int)$r5['invoice_id'])['status'] === 'void');
// A paid credit sale cannot be voided (needs a return/credit note).
$r6 = SaleModel::create(date('Y-m-d'), [['product_id'=>$pid,'quantity'=>4,'unit_price'=>100]], '', ['customer_id'=>$cust,'credit'=>true]);
InvoiceModel::recordPayment((int)$r6['invoice_id'], 100, 'cash');
$v2 = SaleModel::void((int)$r6['sale_id']);
check('void of paid credit sale blocked', $v2['success'] === false, $v2['error'] ?? '');

echo "\n=== H: SMB tenant unaffected (no customers, INV-1) ===\n";
$S = makeTenant('smb', 'smb');
$_SESSION['tenant_id'] = $S;
$sp = makeProduct($S, 'Gizmo', 20);
BusinessDayModel::openDay();
$rs = SaleModel::create(date('Y-m-d'), [['product_id'=>$sp,'quantity'=>5,'unit_price'=>90]]);
check('SMB sale works normally', $rs['success'] === true, $rs['error'] ?? '');
check('SMB sale has no invoice', empty($rs['invoice_id']));
check('SMB wrote no invoices', (int)Database::fetchValue('SELECT COUNT(*) FROM invoices WHERE tenant_id=?', [$S]) === 0);
check('SMB sale row is cash/no customer',
    (function() use ($rs, $S) {
        $row = Database::fetchOne('SELECT customer_id, payment_type FROM sales WHERE id=? AND tenant_id=?', [$rs['sale_id'], $S]);
        return $row['customer_id'] === null && $row['payment_type'] === 'cash';
    })());

echo "\n=== E: one phone number, one customer ===\n";
$_SESSION['tenant_id'] = $T;
[$ok1, $p1] = CustomerModel::create(['name' => 'Phone One', 'phone' => '0803 555 0101']);
check('a customer with a phone is created', $ok1 === true);
[$ok2, $e2] = CustomerModel::create(['name' => 'Phone Two', 'phone' => '+234 803 555 0101']);
check('the same number typed another way is refused, naming the owner', $ok2 === false && str_contains((string)$e2, 'Phone One'), (string)$e2);
[$ok3] = CustomerModel::create(['name' => 'Phone Three', 'phone' => '2348035550101']);
check('the international form of the same number is refused too', $ok3 === false);
[$ok4, $p4] = CustomerModel::create(['name' => 'Phone Four', 'phone' => '0803 555 0102']);
check('a different number is fine', $ok4 === true);
[$ok5, $e5] = CustomerModel::update((int)$p4, ['name' => 'Phone Four', 'phone' => '08035550101', 'is_active' => 1]);
check('changing a customer to a number already in use is refused', $ok5 === false && str_contains((string)$e5, 'Phone One'));
[$ok6] = CustomerModel::update((int)$p1, ['name' => 'Phone One', 'phone' => '0803-555-0101', 'address' => 'Aba', 'is_active' => 1]);
check('saving a customer with its own number again is fine', $ok6 === true);
[$ok7] = CustomerModel::create(['name' => 'No Phone A']); [$ok8] = CustomerModel::create(['name' => 'No Phone B']);
check('customers with no phone never clash', $ok7 === true && $ok8 === true);
$B2 = makeTenant('other', 'enterprise'); $_SESSION['tenant_id'] = $B2;
[$ok9] = CustomerModel::create(['name' => 'Phone One', 'phone' => '0803 555 0101']);
check('another business may have a customer with the same number', $ok9 === true);
$_SESSION['tenant_id'] = $T;

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
