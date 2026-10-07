<?php
/**
 * GET sso/authorize.php?client_id=crm&state=...&redirect_uri=... - the IMS as identity provider (plan Sec. 3.1).
 *
 * The redirect_uri must match the allowlist EXACTLY, otherwise a plain error page is shown and nothing is redirected
 * (an open redirect would hand out sign-in codes). A user who is not signed in goes through the normal login and is
 * brought back here. Then a 60-second single-use code is issued and the browser is sent to the CRM with it.
 * An expired plan still gets a code: the CRM reads access=expired from the identity and shows the notice.
 */
require_once __DIR__ . '/../../src/bootstrap.php';

if (!Crm::enabled()) Crm::notFound();

function ssoMessage(int $status, string $title, string $body): never
{
    http_response_code($status);
    ?><!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($title) ?> - IMS</title><link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/app.css"></head>
<body class="bg-slate-900 flex items-center justify-center min-h-screen">
  <div class="max-w-md w-full bg-slate-800 rounded-2xl p-8 text-center">
    <h1 class="text-xl font-bold text-white mb-3"><?= e($title) ?></h1>
    <p class="text-slate-300 text-sm mb-6"><?= e($body) ?></p>
    <a href="<?= BASE_URL ?>/index.php" class="inline-block px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white text-sm font-semibold rounded-lg">Back to the dashboard</a>
  </div>
</body></html><?php
    exit;
}

$client = (string)($_GET['client_id'] ?? '');
$state  = (string)($_GET['state'] ?? '');
$uri    = (string)($_GET['redirect_uri'] ?? '');

if (!Crm::ssoRedirectAllowed($client, $uri) || !preg_match('/^[A-Za-z0-9_-]{16,128}$/', $state)) {
    Logger::warning('SSO authorize refused: client=' . substr($client, 0, 20) . ' redirect_uri=' . substr($uri, 0, 120));
    ssoMessage(400, 'This sign-in link is not valid', 'The application that sent you here is not recognised. Close this tab and open it again from the Customers app.');
}

if (!Auth::check()) {
    $_SESSION['login_next'] = 'sso/authorize.php?' . http_build_query(['client_id' => $client, 'state' => $state, 'redirect_uri' => $uri]);
    redirect('login.php');
}

$user = Database::fetchOne('SELECT * FROM users WHERE id = ?', [(int)$_SESSION['user_id']]);
if (!$user || (int)$user['is_active'] !== 1 || (int)$user['email_verified'] !== 1) {
    ssoMessage(403, 'Account not available', 'This account cannot use the Customers app right now. Contact your administrator.');
}
$tenantId = (int)$user['tenant_id'];
if (!Crm::tenantEnabled($tenantId)) {
    ssoMessage(403, 'Customers is not switched on', 'The Customers app has not been enabled for your business yet.');
}
if (!SsoModel::mayUseCrm($user)) {
    ssoMessage(403, 'No access to Customers', 'Your role does not include access to the Customers app. Ask the owner of the business to grant it.');
}

$code = SsoModel::issueCode($client, (int)$user['id'], $tenantId, $uri);
header('Location: ' . $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query(['code' => $code, 'state' => $state]));
exit;
