<?php
/**
 * GET changes.php?after_id=N&limit=200 - a page of the change feed for the CRM (plan Sec. 6.2).
 * Events are the CURRENT state of each entity in feed-id order, duplicates coalesced. A cursor older than the
 * retained feed is answered with 409 resync_needed and no events (Sec. 4.6): the IMS never skips ahead silently.
 */
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../../../src/bootstrap.php';

InternalApi::begin(['GET'], ['changes', 120, 60]);
$after = isset($_GET['after_id']) && ctype_digit((string)$_GET['after_id']) ? (int)$_GET['after_id'] : 0;
$limit = isset($_GET['limit']) && ctype_digit((string)$_GET['limit']) ? (int)$_GET['limit'] : 200;

try {
    $page = FeedModel::page($after, $limit);
} catch (Throwable $e) {
    Logger::error('changes.php failed: ' . $e->getMessage());
    InternalApi::error(500, 'server_error', 'The feed could not be read.');
}
if ($page['resync']) {
    InternalApi::respond(409, [
        'ok' => false,
        'error' => ['code' => 'resync_needed', 'message' => 'Your cursor is older than the retained feed.'],
        'epoch' => FeedModel::epoch(), 'head_id' => $page['head_id'], 'oldest_retained_id' => $page['oldest_retained_id'],
    ]);
}
InternalApi::respond(200, ['ok' => true, 'epoch' => FeedModel::epoch(), 'head_id' => $page['head_id'], 'next_after_id' => $page['next_after_id'], 'events' => $page['events']]);
