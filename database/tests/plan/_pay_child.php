<?php
// Child process for the payment race: waits for a shared start instant, then marks one reference paid.
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../_test_bootstrap.php';
[$ref, $startAt] = [$argv[1], (float)$argv[2]];
while (microtime(true) < $startAt) { usleep(200); }
$amount = (int)Database::fetchValue('SELECT amount FROM payments WHERE reference = ?', [$ref]);
try { PaymentModel::markPaid($ref, json_encode(['event' => 'charge.success', 'data' => ['reference' => $ref, 'amount' => $amount, 'currency' => 'NGN', 'status' => 'success']])); echo "ok\n"; } catch (Throwable $e) { echo 'err ' . $e->getMessage() . "\n"; }
