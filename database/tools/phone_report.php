<?php
// Read-only: stored phone numbers that the core 2.0 rule refuses.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
// --db=<name> reads another database (read-only), e.g. a test copy.
$__db = getopt('', ['db:'])['db'] ?? null;
if ($__db !== null) { if (!preg_match('/^[a-z0-9_]+$/', $__db)) exit("Bad database name.\n"); define('DB_NAME', $__db); }
require_once __DIR__ . '/../../src/bootstrap.php';

use Bizlq\Core\Phone as CorePhone;

$sources = [
    'customers.phone_e164' => "SELECT tenant_id, id, phone_e164 AS phone FROM customers WHERE phone_e164 IS NOT NULL AND phone_e164 <> ''",
    'sales.customer_phone'  => "SELECT tenant_id, id, customer_phone AS phone FROM sales WHERE customer_phone IS NOT NULL AND customer_phone <> ''",
    'orders.customer_phone' => "SELECT tenant_id, id, customer_phone AS phone FROM orders WHERE customer_phone IS NOT NULL AND customer_phone <> ''",
];
$bad = 0; $seen = 0;
echo "Database: " . DB_NAME . "\n";
foreach ($sources as $label => $sql) {
    $rows = Database::fetchAll($sql);
    $seen += count($rows);
    $fails = array_filter($rows, fn($r) => !CorePhone::stillValid((string)$r['phone']));
    printf("  %-24s %5d stored, %d no longer valid\n", $label, count($rows), count($fails));
    foreach ($fails as $r) { printf("      business #%d row #%d: %s\n", $r['tenant_id'], $r['id'], $r['phone']); $bad++; }
}
echo $bad ? "\n{$bad} of {$seen} stored numbers fail the new rule; they can never match a new sale.\n" : "\nAll {$seen} stored numbers pass the new rule.\n";
exit($bad ? 1 : 0);
