<?php
/**
 * GET entity.php?entity=sale|customer&id=N - re-render one entity (the CRM's Retry), plan Sec. 6.2.
 */
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../../../src/bootstrap.php';

InternalApi::begin(['GET'], ['entity', 120, 60]);
$entity = (string)($_GET['entity'] ?? '');
$id     = isset($_GET['id']) && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
if (!in_array($entity, ['sale', 'customer'], true) || $id <= 0) {
    InternalApi::error(400, 'invalid_request', 'entity must be sale or customer and id a positive integer.');
}
$tenant = FeedModel::ownerOf($entity, $id);
if ($tenant === null || !Crm::tenantEnabled($tenant)) InternalApi::error(404, 'not_found', 'No such entity.');
$event = FeedModel::entityEvent($entity, $id, $tenant);
if ($event === null) InternalApi::error(404, 'not_found', 'That entity has no phone number, so it is not synced.');
InternalApi::respond(200, ['ok' => true, 'event' => $event]);
