<?php
/**
 * GET snapshot.php?kind=sales|customers&tenant_id=N&after_id=0&limit=500 - the first-time backfill and the resync,
 * plan Sec. 6.2. Same shapes as feed events plus `id`; sales in id order, cancelled ones included. A business that
 * is switched off answers with an empty page and `enabled:false`, never an error.
 */
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../../../src/bootstrap.php';

InternalApi::begin(['GET'], ['snapshot', 600, 60]);
$kind   = (string)($_GET['kind'] ?? '');
$tenant = isset($_GET['tenant_id']) && ctype_digit((string)$_GET['tenant_id']) ? (int)$_GET['tenant_id'] : 0;
$after  = isset($_GET['after_id']) && ctype_digit((string)$_GET['after_id']) ? (int)$_GET['after_id'] : 0;
$limit  = isset($_GET['limit']) && ctype_digit((string)$_GET['limit']) ? (int)$_GET['limit'] : 500;
if (!in_array($kind, ['sales', 'customers'], true) || $tenant <= 0) {
    InternalApi::error(400, 'invalid_request', 'kind must be sales or customers and tenant_id a positive integer.');
}
try {
    $page = FeedModel::snapshot($kind, $tenant, $after, $limit);
} catch (Throwable $e) {
    Logger::error('snapshot.php failed: ' . $e->getMessage());
    InternalApi::error(500, 'server_error', 'The snapshot could not be read.');
}
InternalApi::respond(200, ['ok' => true, 'enabled' => $page['enabled'], 'data' => $page['data'], 'next_after_id' => $page['next_after_id']]);
