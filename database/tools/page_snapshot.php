<?php
/**
 * Page snapshot tool: logs in over HTTP and saves a normalised copy of every readable page
 * for one tenant, so two runs (before and after a risky change) can be diffed.
 *
 *   php database/tools/page_snapshot.php --user=U --pass=P --tenant=ID --out=DIR
 *        [--base=http://localhost/BIZLQ-mini/ims/public]
 *   diff -r DIRA DIRB
 *
 * Normalisation strips CSRF and other 64-hex session tokens and collapses whitespace. Only GET
 * requests are issued, but the export URLs write tenant audit rows, so audit_log.php differs
 * between runs by design (ignore it when diffing). Point it at a local or staging database only (it logs in with a real password).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';

$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $a, $m)) $opt[$m[1]] = $m[2];
}
foreach (['user', 'pass', 'tenant', 'out'] as $k) {
    if (!isset($opt[$k])) { fwrite(STDERR, "Missing --{$k}\n"); exit(1); }
}
$base     = rtrim($opt['base'] ?? 'http://localhost/BIZLQ-mini/ims/public', '/');
$basePath = parse_url($base, PHP_URL_PATH);
$cfgPath  = parse_url(BASE_URL, PHP_URL_PATH); // redirects use the configured path; map it back
$T        = (int)$opt['tenant'];
$out      = rtrim(str_replace('\\', '/', $opt['out']), '/');
if (!is_dir($out)) mkdir($out, 0777, true);
$jar = tempnam(sys_get_temp_dir(), 'snapjar');

function http(string $url, ?array $post = null, int $hops = 0): array
{
    global $jar, $base, $basePath, $cfgPath;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 60,
    ]);
    if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
    $raw  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs   = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $head = substr((string)$raw, 0, $hs); $body = substr((string)$raw, $hs);
    $ch = null; // destroying the handle is what flushes the cookie jar (curl_close is a no-op since PHP 8)
    if ($code >= 300 && $code < 400 && $hops < 5 && preg_match('/^Location:\s*(\S+)/mi', $head, $m)) {
        $loc = $m[1];
        $loc = preg_replace('#^https?://[^/]+#', '', $loc);
        if ($cfgPath && str_starts_with($loc, $cfgPath)) $loc = $basePath . substr($loc, strlen($cfgPath));
        $origin = preg_replace('#^(https?://[^/]+).*$#', '$1', $base);
        return http($origin . $loc, null, $hops + 1);
    }
    return ['code' => $code, 'body' => $body, 'head' => $head];
}

$r = http($base . '/login.php', ['username' => $opt['user'], 'password' => $opt['pass']]);
if (!str_contains($r['body'], 'logout')) {
    fwrite(STDERR, "Login failed (HTTP {$r['code']}): " . trim(preg_replace('/\s+/', ' ', strip_tags($r['body']))) . "\n");
    exit(1);
}

// Discover ids for detail pages from this tenant's own data.
$id = fn(string $sql) => Database::fetchValue($sql, [$T]);
$saleId   = $id('SELECT MIN(id) FROM sales WHERE tenant_id=? AND status="completed"');
$creditId = $id('SELECT MIN(sale_id) FROM invoices WHERE tenant_id=?');
$invId    = $id('SELECT MIN(id) FROM invoices WHERE tenant_id=?');
$custId   = $id('SELECT MIN(id) FROM customers WHERE tenant_id=?');
$retId    = $id('SELECT MIN(id) FROM `returns` WHERE tenant_id=?');
$poId     = $id('SELECT MIN(id) FROM purchase_orders WHERE tenant_id=?');
$prodId   = $id('SELECT MIN(id) FROM products WHERE tenant_id=? AND is_deleted=0');
$expId    = $id('SELECT MIN(id) FROM expenses WHERE tenant_id=?');
$today    = date('Y-m-d');
$from     = date('Y-m-d', strtotime('-30 days'));

$pages = [
  'index.php', 'products.php', 'products.php?action=edit&id=' . $prodId, 'products.php?action=create',
  'products.php?export=csv', 'inventory.php', 'inventory.php?export=csv', 'inventory.php?movements=1',
  'sales.php', 'sales.php?action=new', "sales.php?action=view&id={$saleId}", "sales.php?action=view&id={$creditId}",
  "sales.php?action=receipt&id={$saleId}", "sales.php?action=receipt&id={$creditId}", "sales.php?from={$from}&to={$today}",
  "financial.php?from={$from}&to={$today}", "financial.php?from={$from}&to={$today}&daily=1",
  "financial.php?from={$from}&to={$today}&export=csv", "reports.php?report=inventory", "reports.php?report=sales&from={$from}&to={$today}",
  "reports.php?report=expenses&from={$from}&to={$today}", "reports.php?report=movements&from={$from}&to={$today}",
  "reports.php?report=reconciliation&date={$today}", "analytics.php", "analytics.php?range=30",
  "product_lifecycle.php", "product_lifecycle.php?product_id={$prodId}",
  'invoices.php', "invoices.php?action=view&id={$invId}", 'invoices.php?action=aged', 'invoices.php?open=1',
  "invoice_print.php?id={$invId}", 'customers.php', "customers.php?action=view&id={$custId}",
  'returns.php', "returns.php?action=view&id={$retId}", "returns.php?action=new&sale_id={$saleId}",
  'purchase_orders.php', "purchase_orders.php?id={$poId}", 'cash_up.php', "cash_up.php?date={$today}",
  "expenses.php", "expenses.php?edit={$expId}", "vat_report.php?from={$from}&to={$today}",
  "export.php?type=pl&from={$from}&to={$today}", "export.php?type=vat&from={$from}&to={$today}",
  'batches.php', 'reorder.php', 'locations.php', 'transfers.php', 'closing_stock.php', 'opening_stock.php',
  'movements.php', "movements.php?export=csv", 'tax_classes.php', 'notifications.php', 'categories.php',
  'suppliers.php', 'users.php', 'roles.php', 'audit_log.php', 'api_tokens.php', 'upgrade.php',
  'cycle_count.php', 'stock_intake.php', "product_units.php?product={$prodId}",
];

$n = 0; $bad = 0;
foreach ($pages as $p) {
    $r = http($base . '/' . $p);
    $body = $r['body'];
    $body = preg_replace('/(name="csrf_token"\s+value=")[0-9a-f]+/', '$1X', $body);
    $body = preg_replace('/(csrf[_-]?token["\']?\s*[:=]\s*["\'])[0-9a-f]{16,}/i', '$1X', $body);
    $body = preg_replace('/\b[0-9a-f]{64}\b/', 'X64', $body); // any per-session token
    $body = preg_replace('/[ \t]+/', ' ', $body);
    $body = preg_replace("/\n\s*\n+/", "\n", $body);
    $name = preg_replace('/[^A-Za-z0-9_.=-]+/', '_', $p);
    file_put_contents("{$out}/{$name}.txt", "HTTP {$r['code']}\n" . $body);
    $flag = ($r['code'] >= 500 || preg_match('/(Warning|Notice|Fatal error|Parse error|Deprecated)<\/b>|Uncaught/', $body)) ? '  <-- ERROR' : '';
    if ($flag) $bad++;
    printf("%3d %-70s %s%s\n", $r['code'], $p, strlen($body) . ' bytes', $flag);
    $n++;
}
@unlink($jar);
echo "\n{$n} pages saved to {$out}" . ($bad ? " ({$bad} with errors)" : '') . "\n";
exit($bad ? 2 : 0);
