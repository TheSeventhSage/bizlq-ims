<?php
/**
 * POST sso_exchange.php {code} - redeem an authorization code for the identity and a session id (plan Sec. 3.1, 6.2).
 * The code is single use and lives 60 seconds; a second use, an expired or an unknown code is 400 invalid_code.
 */
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../../../src/bootstrap.php';

$req  = InternalApi::begin(['POST'], ['sso_exchange', 30, 60]);
$data = InternalApi::json($req['body']);
$code = $data['code'] ?? null;
if (!is_string($code)) InternalApi::error(400, 'invalid_request', 'code must be text.');
try {
    $identity = SsoModel::exchange($code, $req['client']);
} catch (Throwable $e) {
    Logger::error('sso_exchange failed: ' . $e->getMessage());
    InternalApi::error(500, 'server_error', 'The code could not be exchanged.');
}
if ($identity === null) InternalApi::error(400, 'invalid_code', 'The code is invalid, already used or expired.');
InternalApi::respond(200, $identity);
