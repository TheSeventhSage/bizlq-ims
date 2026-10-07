<?php
/**
 * Switch Customer sync on or off for one business (rollout step 6), and show what the CRM should end up holding.
 *
 *   php database/crm_enable.php --tenant=4            switch on (fills customer phones first)
 *   php database/crm_enable.php --tenant=4 --off      switch off
 *   php database/crm_enable.php --tenant=4 --status   show state and the counts to compare with the CRM backfill summary
 *
 * Needs INTEGRATION_ENABLED in config.php; the per-business switch is tenants.crm_enabled. After switching on, run
 * `php database/backfill_from_ims.php --tenant=ID` in the CRM, twice (the second run must change nothing), and compare.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../src/bootstrap.php';

$o = getopt('', ['tenant:', 'off', 'status']);
$id = isset($o['tenant']) ? (int)$o['tenant'] : 0;
$t = $id > 0 ? Database::fetchOne('SELECT id, business_name, crm_enabled FROM tenants WHERE id = ?', [$id]) : null;
if (!$t) { fwrite(STDERR, "Usage: php database/crm_enable.php --tenant=ID [--off|--status]\n"); exit(2); }
if (!Crm::enabled() && !isset($o['status'])) { fwrite(STDERR, "INTEGRATION_ENABLED is false in config.php. Switch it on first.\n"); exit(1); }

if (isset($o['off'])) {
    FeedModel::disableTenant($id);
    echo "Customer sync is now OFF for #{$id} {$t['business_name']}.\n";
    exit(0);
}
if (!isset($o['status'])) {
    $c = FeedModel::enableTenant($id);
    echo "Customer sync is now ON for #{$id} {$t['business_name']}.\n";
} else {
    $c = FeedModel::counts($id);
    echo "#{$id} {$t['business_name']}: Customer sync is " . ((int)$t['crm_enabled'] === 1 ? 'ON' : 'OFF') . ".\n";
}
printf("  sales with a phone:       %d (completed: %d)\n", $c['sales_with_phone'], $c['completed_with_phone']);
printf("  distinct buyer phones:    %d\n", $c['distinct_phones']);
printf("  customers with a phone:   %d\n", $c['customers_with_phone']);
echo "After the CRM backfill, its purchases for this business should equal the sales above, and its customers at least the distinct phones.\n";
