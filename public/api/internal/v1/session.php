<?php
/**
 * POST session.php {sid} - revalidate a CRM session (plan Sec. 3.3, 6.2). The CRM calls this every two minutes while
 * a session is active. Returns the fresh identity (role, permissions, plan access), or
 * {ok:true, valid:false, reason:signed_out|inactive|expired|unknown}, which ends the CRM session.
 */
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../../../src/bootstrap.php';

$req  = InternalApi::begin(['POST'], ['session', 600, 60]);
$data = InternalApi::json($req['body']);
$sid  = $data['sid'] ?? null;
if (!is_string($sid)) InternalApi::error(400, 'invalid_request', 'sid must be text.');
try {
    $r = SsoModel::validate($sid, $req['client']);
} catch (Throwable $e) {
    Logger::error('session.php failed: ' . $e->getMessage());
    InternalApi::error(500, 'server_error', 'The session could not be checked.');
}
InternalApi::respond(200, isset($r['valid']) ? ['ok' => true] + $r : $r);
