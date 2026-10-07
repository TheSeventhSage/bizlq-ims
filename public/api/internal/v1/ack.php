<?php
/**
 * POST ack.php {through_id, applied, failed[], links[]} - the CRM reports how far it got (plan Sec. 4.4, 6.2).
 * Best effort on the CRM side: nothing depends on it for correctness. Stores the cursor, shows failures on the
 * Customer sync panel, and writes the CRM customer ids back for "view in Customers" links.
 */
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../../../src/bootstrap.php';

$req = InternalApi::begin(['POST'], ['ack', 120, 60]);
$ack = InternalApi::json($req['body']);
if (!isset($ack['through_id']) || !is_int($ack['through_id']) || $ack['through_id'] < 0) {
    InternalApi::error(400, 'invalid_request', 'through_id must be a non-negative integer.');
}
foreach (['failed', 'links'] as $list) {
    if (isset($ack[$list]) && !is_array($ack[$list])) InternalApi::error(400, 'invalid_request', "{$list} must be a list.");
}
$ack['failed'] = array_slice((array)($ack['failed'] ?? []), 0, 500);
$ack['links']  = array_slice((array)($ack['links'] ?? []), 0, 2000);
try {
    FeedModel::acknowledge($ack);
} catch (Throwable $e) {
    Logger::error('ack.php failed: ' . $e->getMessage());
    InternalApi::error(500, 'server_error', 'The acknowledgement could not be stored.');
}
InternalApi::respond(200, ['ok' => true]);
