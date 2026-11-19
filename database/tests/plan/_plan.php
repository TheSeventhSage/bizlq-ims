<?php
// Shared harness for the system test plan run: cases, fixtures, HTTP, results.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../_test_bootstrap.php';
require_once __DIR__ . '/../_test_server.php';

$PLAN = ['results' => [], 'made' => [], 'suite' => basename($_SERVER['argv'][0] ?? 'plan', '.php'), 'run' => getenv('PLAN_RUN') ?: 'adhoc'];

/** Record one case: true pass, false fail (a finding), null blocked. */
function tcase(string $id, string $title, ?bool $ok, string $detail = '', string $rv = ''): void
{
    global $PLAN;
    $res = $ok === null ? 'BLOCKED' : ($ok ? 'PASS' : 'FAIL');
    $PLAN['results'][] = ['run' => $PLAN['run'], 'suite' => $PLAN['suite'], 'id' => $id, 'title' => $title, 'result' => $res, 'detail' => $detail, 'rv' => $rv, 'at' => date('c')];
    printf("  [%s] %s %s%s%s\n", $res, $id, $title, $rv ? " ({$rv})" : '', $detail !== '' ? "  - {$detail}" : '');
}

function planTenant(string $suffix, string $tier = 'smb', string $plan = 'pro'): int
{
    global $PLAN;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier) VALUES (?,?,?,'override',?)", ["__PLAN__ {$suffix}", 'plan' . strtolower(preg_replace('/\W/', '', $suffix)) . uniqid() . '@bizlq.local', $plan, $tier]);
    $id = (int)Database::lastInsertId();
    $PLAN['made'][] = $id;
    return $id;
}

function planUser(int $t, string $name, string $role = 'tenant_admin', ?int $roleId = null): int
{
    Database::query("INSERT INTO users (tenant_id, role_id, is_active, username, email, email_verified, password_hash) VALUES (?,?,1,?,?,1,?)",
        [$t, $role === 'tenant_admin' && $roleId === null ? ownerRole($t) : $roleId, $name, $name . '@plan.test', password_hash('pw-123456', PASSWORD_BCRYPT)]);
    return (int)Database::lastInsertId();
}

function asTenant(int $t, ?int $u = null): void
{
    $_SESSION['tenant_id'] = $t;
    if ($u) $_SESSION['user_id'] = $u; else unset($_SESSION['user_id']);
    if (class_exists('Permission')) Permission::flush();
}

/** A product whose opening stock is written through the ledger, as the app does. */
function planProduct(int $t, string $name, int $price, int $cost, float $qty = 0, string $unit = 'pieces'): int
{
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$t, 'PlanCat ' . uniqid()]);
    $c = (int)Database::lastInsertId();
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,?,?,?,?,0)", [$t, $c, $name, $cost, $price, $unit]);
    $p = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,0)", [$t, $p]);
    if ($qty > 0) {
        Database::beginTransaction();
        InventoryModel::postMovement($p, $qty, 'adjustment', null, 'Initial stock on product creation', $t);
        Database::commit();
    }
    return $p;
}

function onHand(int $p): float { return (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ?', [$p]); }

// ---- HTTP ----
function http(int $port, string $method, string $path, string $jar, array $post = []): array
{
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar];
    if ($method === 'POST') { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($post); }
    curl_setopt_array($ch, $o);
    $raw = (string)curl_exec($ch); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    unset($ch);
    $head = substr($raw, 0, $hs);
    return ['status' => $st, 'head' => $head, 'body' => substr($raw, $hs), 'location' => preg_match('/^Location:\s*(.+)$/mi', $head, $m) ? trim($m[1]) : ''];
}

function loginAs(int $port, string $user, string $jar): void
{
    $ch = curl_init("http://127.0.0.1:{$port}/login.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['username' => $user, 'password' => 'pw-123456', 'csrf_token' => ims_login_token($port, $jar)]), CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    curl_exec($ch);
    unset($ch);
}

function csrfFrom(int $port, string $path, string $jar): string
{
    $r = http($port, 'GET', $path, $jar);
    return preg_match('/name="csrf_token" value="([a-f0-9]+)"/', $r['body'], $m) ? $m[1] : '';
}

function newJar(): string { return tempnam(sys_get_temp_dir(), 'planjar'); }

register_shutdown_function(function () {
    global $PLAN;
    foreach ($PLAN['made'] as $id) {
        foreach (['order_lines', 'orders', 'integration_feed', 'integration_failures', 'return_lines', 'returns', 'credit_notes', 'customer_payments', 'invoices', 'customers',
                  'cash_up_approvals', 'cash_ups', 'financial_ledger', 'sale_batches', 'cost_lot_consumptions', 'sale_items', 'sales', 'stock_movements',
                  'closing_stock_records', 'opening_stock_records', 'business_days', 'expenses', 'product_uoms', 'stock_by_location', 'inventory', 'products',
                  'tax_classes', 'categories', 'payments', 'jobs', 'notifications', 'tenant_audit_log', 'role_permissions', 'roles', 'users', 'tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}` = ?", [$id]); } catch (Throwable $e) {}
        }
    }
    try { Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'login:%'"); } catch (Throwable $e) {}
    $dir = __DIR__ . '/results';
    if (!is_dir($dir)) mkdir($dir, 0777, true);
    $f = fopen($dir . '/' . $PLAN['run'] . '.jsonl', 'a');
    foreach ($PLAN['results'] as $r) fwrite($f, json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    fclose($f);
    $c = array_count_values(array_column($PLAN['results'], 'result'));
    printf("\n%s: %d pass, %d fail, %d blocked. Cleaned up %d test business(es).\n", $PLAN['suite'], $c['PASS'] ?? 0, $c['FAIL'] ?? 0, $c['BLOCKED'] ?? 0, count($PLAN['made']));
});
Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'login:%'");
