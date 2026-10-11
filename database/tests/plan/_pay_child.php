<?php
// Child process for the payment race: waits for a shared start instant, then marks one reference paid.
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../_test_bootstrap.php';
[$ref, $startAt] = [$argv[1], (float)$argv[2]];
while (microtime(true) < $startAt) { usleep(200); }
try { PaymentModel::markPaid($ref, '{"event":"charge.success"}'); echo "ok\n"; } catch (Throwable $e) { echo 'err ' . $e->getMessage() . "\n"; }
