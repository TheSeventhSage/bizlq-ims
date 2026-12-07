<?php
// Builds the large test data set for speed budgets; refuses non-test databases.
// One heavy business (10,000 products, 100,000 sales, returns) plus noise businesses.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
putenv('IMS_TEST_DB=' . (getenv('IMS_TEST_DB') ?: 'ims_perf_test'));
require __DIR__ . '/../tests/_test_env.php';
require __DIR__ . '/../../config/config.php';

$opts = getopt('', ['products:', 'sales:', 'noise:', 'no-reset']);
$P = (int)($opts['products'] ?? 10000);
$S = (int)($opts['sales'] ?? 100000);
$NOISE = (int)($opts['noise'] ?? 5);
mt_srand(20261012);
$t0 = microtime(true);

$root = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!isset($opts['no-reset'])) {
    $root->exec('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
    $root->exec('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $p = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/../tests/_integration_prepend.php', __DIR__ . '/../migrate.php'],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, getenv());
    $out = stream_get_contents($pipes[1]);
    if (proc_close($p) !== 0) { echo $out; exit(1); }
    echo "Migrated " . DB_NAME . "\n";
}
$db = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+01:00', unique_checks = 0"]);

// Buffered multi-row inserts.
final class Bulk
{
    private array $rows = [];
    /** @param list<Bulk> $parents flushed first so foreign keys hold */
    public function __construct(private PDO $db, private string $table, private array $cols, private int $size = 1000, private array $parents = []) {}
    public function add(array $row): void { $this->rows[] = $row; if (count($this->rows) >= $this->size) $this->flush(); }
    public function flush(): void
    {
        if (!$this->rows) return;
        foreach ($this->parents as $p) $p->flush();
        $ph = '(' . implode(',', array_fill(0, count($this->cols), '?')) . ')';
        $sql = "INSERT INTO `{$this->table}` (`" . implode('`,`', $this->cols) . '`) VALUES ' . implode(',', array_fill(0, count($this->rows), $ph));
        $this->db->prepare($sql)->execute(array_merge(...$this->rows));
        $this->rows = [];
    }
}

function business(PDO $db, string $name, int $products, int $sales, int $returnsPerThousand): array
{
    $db->prepare("INSERT INTO tenants (business_name, email, plan, plan_source, tier, enterprise_eligible, tier_activated_at) VALUES (?, ?, 'enterprise', 'override', 'enterprise', 1, NOW())")
       ->execute([$name, strtolower(preg_replace('/\W/', '', $name)) . '@perf.test']);
    $T = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO tenant_settings (tenant_id, `key`, `value`, updated_at) VALUES (?, 'day.mode', '\"daily\"', NOW())")->execute([$T]);
    $db->prepare("INSERT INTO users (tenant_id, role_id, is_active, username, email, email_verified, password_hash) VALUES (?, ?, 1, ?, ?, 1, ?)")
       ->execute([$T, 'perf' . $T, "perf{$T}@perf.test", password_hash('perfpass123', PASSWORD_BCRYPT)]);
    $U = (int)$db->lastInsertId();
    $db->prepare("INSERT INTO tax_classes (tenant_id, name, rate, is_default) VALUES (?, 'VAT', 7.50, 0)")->execute([$T]);
    $vat = (int)$db->lastInsertId();
    $cats = [];
    for ($c = 1; $c <= max(1, intdiv($products, 100)); $c++) {
        $db->prepare('INSERT INTO categories (tenant_id, name) VALUES (?, ?)')->execute([$T, "Category {$c}"]);
        $cats[] = (int)$db->lastInsertId();
    }
    // Products and opening stock.
    $prod = new Bulk($db, 'products', ['tenant_id', 'category_id', 'tax_class_id', 'name', 'cost_price', 'selling_price', 'unit', 'reorder_level']);
    for ($i = 1; $i <= $products; $i++) {
        $cost = mt_rand(50, 50000) * 100;
        $prod->add([$T, $cats[$i % count($cats)], $i % 2 ? $vat : null, "Product {$T}-{$i}", $cost, (int)round($cost * mt_rand(110, 160) / 100), 'pieces', 10]);
    }
    $prod->flush();
    $first = (int)$db->query("SELECT MIN(id) FROM products WHERE tenant_id = {$T}")->fetchColumn();
    $pids = range($first, $first + $products - 1);
    $info = [];
    foreach ($db->query("SELECT id, cost_price, selling_price, tax_class_id FROM products WHERE tenant_id = {$T}") as $r) {
        $info[(int)$r['id']] = [(int)$r['cost_price'], (int)$r['selling_price'], $r['tax_class_id'] ? 7.5 : 0.0];
    }
    $mov = new Bulk($db, 'stock_movements', ['tenant_id', 'product_id', 'movement_type', 'quantity', 'reference_id', 'reference_type', 'notes', 'created_at', 'created_by', 'balance_after']);
    $bal = [];
    $start = (new DateTimeImmutable('today', new DateTimeZone('Africa/Lagos')))->modify('-365 days');
    foreach ($pids as $pid) {
        $bal[$pid] = mt_rand(500, 2000);
        $mov->add([$T, $pid, 'adjustment', $bal[$pid], null, null, 'Opening stock', $start->format('Y-m-d 07:00:00'), $U, $bal[$pid]]);
    }
    $mov->flush();

    // Sales in time order, with explicit ids.
    $nextSale = (int)$db->query('SELECT COALESCE(MAX(id),0) + 1 FROM sales')->fetchColumn();
    $nextItem = (int)$db->query('SELECT COALESCE(MAX(id),0) + 1 FROM sale_items')->fetchColumn();
    $nextRet = (int)$db->query('SELECT COALESCE(MAX(id),0) + 1 FROM `returns`')->fetchColumn();
    $saleB = new Bulk($db, 'sales', ['id', 'tenant_id', 'created_by', 'sale_date', 'revenue', 'discount_total', 'tax_total', 'gross_total', 'cogs', 'gross_profit', 'status', 'payment_type', 'created_at']);
    $itemB = new Bulk($db, 'sale_items', ['id', 'tenant_id', 'sale_id', 'product_id', 'quantity', 'unit_price', 'discount_amount', 'tax_rate', 'tax_amount', 'unit_cost', 'line_revenue', 'line_cogs', 'line_gross_profit'], 1000, [$saleB]);
    $ledB = new Bulk($db, 'financial_ledger', ['tenant_id', 'type', 'amount', 'reference_id', 'reference_type', 'ledger_date', 'description']);
    $retB = new Bulk($db, 'returns', ['id', 'tenant_id', 'sale_id', 'return_date', 'refund_method', 'refund_net', 'refund_tax', 'refund_gross', 'cogs_restored', 'created_by', 'created_at'], 1000, [$saleB]);
    $rlB = new Bulk($db, 'return_lines', ['tenant_id', 'return_id', 'sale_item_id', 'product_id', 'quantity', 'unit_price', 'unit_cost', 'line_net', 'tax_rate', 'tax_amount', 'line_cogs'], 1000, [$retB, $itemB]);
    $times = [];
    for ($s = 0; $s < $sales; $s++) $times[] = $start->getTimestamp() + 86400 + mt_rand(0, 364 * 86400 - 1);
    sort($times);
    $returns = 0;
    foreach ($times as $ts) {
        $at = (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Africa/Lagos'));
        $sid = $nextSale++;
        $lines = [];
        $want = mt_rand(1, 3); $pick = [];
        while (count($pick) < $want) $pick[$pids[mt_rand(0, count($pids) - 1)]] = true;
        foreach (array_keys($pick) as $pid) {
            $qty = mt_rand(1, 5);
            if ($bal[$pid] < $qty) continue;
            [$cost, $price, $rate] = $info[$pid];
            $net = $price * $qty;
            $tax = intdiv($net * (int)round($rate * 100) + 5000, 10000);
            $cogs = $cost * $qty;
            $lines[] = [$nextItem++, $pid, $qty, $price, $cost, $net, $tax, $cogs, $rate];
            $bal[$pid] -= $qty;
        }
        if (!$lines) { $nextSale--; continue; }
        $rev = array_sum(array_column($lines, 5)); $tax = array_sum(array_column($lines, 6)); $cogs = array_sum(array_column($lines, 7));
        // The sale row goes in before its lines, so a flush never orphans a line.
        $saleB->add([$sid, $T, $U, $at->format('Y-m-d'), $rev, 0, $tax, $rev + $tax, $cogs, $rev - $cogs, 'completed', 'cash', $at->format('Y-m-d H:i:s')]);
        foreach ($lines as [$iid, $pid, $qty, $price, $cost, $net, $ltax, $lcogs, $rate]) {
            $itemB->add([$iid, $T, $sid, $pid, $qty, $price, 0, $rate, $ltax, $cost, $net, $lcogs, $net - $lcogs]);
            $mov->add([$T, $pid, 'sale', -$qty, $sid, 'sale', "Sale #{$sid}", $at->format('Y-m-d H:i:s'), $U, $bal[$pid]]);
        }
        $ledB->add([$T, 'revenue', $rev, $sid, 'sale', $at->format('Y-m-d'), "Sale #{$sid}"]);
        $ledB->add([$T, 'cogs', $cogs, $sid, 'sale', $at->format('Y-m-d'), "Sale #{$sid}"]);
        // Some sales get a one-unit return a little later the same day.
        if (mt_rand(1, 1000) <= $returnsPerThousand) {
            [$iid, $pid, , $price, $cost, , , , $rate] = $lines[0];
            $rid = $nextRet++;
            $rat = $at->modify('+1 minute');
            $rtax = intdiv($price * (int)round($rate * 100) + 5000, 10000);
            $retB->add([$rid, $T, $sid, $rat->format('Y-m-d'), 'cash', $price, $rtax, $price + $rtax, $cost, $U, $rat->format('Y-m-d H:i:s')]);
            $rlB->add([$T, $rid, $iid, $pid, 1, $price, $cost, $price, $rate, $rtax, $cost]);
            $bal[$pid] += 1;
            $mov->add([$T, $pid, 'return', 1, $rid, 'return', "Return #{$rid}", $rat->format('Y-m-d H:i:s'), $U, $bal[$pid]]);
            $ledB->add([$T, 'revenue', -$price, $rid, 'return', $rat->format('Y-m-d'), "Return #{$rid}"]);
            $ledB->add([$T, 'cogs', -$cost, $rid, 'return', $rat->format('Y-m-d'), "Return #{$rid}"]);
            $returns++;
        }
    }
    foreach ([$saleB, $itemB, $mov, $retB, $rlB, $ledB] as $b) $b->flush();
    $inv = new Bulk($db, 'inventory', ['tenant_id', 'product_id', 'quantity']);
    foreach ($bal as $pid => $q) $inv->add([$T, $pid, $q]);
    $inv->flush();
    return [$T, $returns];
}

[$heavy, $r] = business($db, 'Perf Heavy Store', $P, $S, 10);
printf("Heavy business #%d: %d products, %d sales, %d returns (%.0fs)\n", $heavy, $P, $S, $r, microtime(true) - $t0);
for ($n = 1; $n <= $NOISE; $n++) {
    [$t] = business($db, "Perf Noise {$n}", 200, 2000, 10);
    printf("Noise business #%d (%.0fs)\n", $t, microtime(true) - $t0);
}

// The data set must obey the ledger rules before any budget is measured on it.
$drift = (int)$db->query('SELECT COUNT(*) FROM inventory i WHERE ABS(i.quantity - (SELECT COALESCE(SUM(m.quantity),0) FROM stock_movements m WHERE m.product_id = i.product_id)) > 0.0001')->fetchColumn();
$lastBal = (int)$db->query('SELECT COUNT(*) FROM inventory i WHERE ABS(i.quantity - (SELECT m.balance_after FROM stock_movements m WHERE m.product_id = i.product_id ORDER BY m.id DESC LIMIT 1)) > 0.0001')->fetchColumn();
$ledger = $db->query("SELECT (SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE type = 'revenue') - ((SELECT COALESCE(SUM(line_revenue),0) FROM sale_items) - (SELECT COALESCE(SUM(line_net),0) FROM return_lines))")->fetchColumn();
printf("Checks: stock drift %d, last balance mismatch %d, ledger revenue minus lines %s\n", $drift, $lastBal, $ledger);
printf("Done in %.0fs. Sign in on serve.php with IMS_TEST_DB=%s as perf%d / perfpass123.\n", microtime(true) - $t0, DB_NAME, $heavy);
exit($drift === 0 && $lastBal === 0 && (int)$ledger === 0 ? 0 : 1);
