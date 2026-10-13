<?php
/**
 * GET customer_lookup.php?phone=...[&enrich=1] - the sale screen's live fill-in (plan Sec. 5). Same origin, signed-in
 * users only, 120 requests per user per minute. Without enrich it answers from this business's own sales in
 * milliseconds; with enrich it adds the CRM's view (one signed call, 1 s hard timeout, circuit breaker). The browser
 * already has the local answer by then, so a slow or absent CRM costs nothing.
 */
require_once __DIR__ . '/../src/bootstrap.php';

if (!Crm::enabled()) Crm::notFound();                 // before the database
if (!Auth::check()) jsonResponse(['error' => 'Sign in first.'], 401);
if (!Permission::canAny(PageGuard::needed('customer_lookup.php', 'GET', $_GET, []) ?? [])) {
    Permission::recordDenial('sales.record|crm.view');
    jsonResponse(['error' => 'You do not have permission to look up customers.'], 403);
}
if (!Crm::tenantEnabled()) Crm::notFound();

$tenantId = Tenant::id();
if (!RateLimiter::check('lookup:' . (int)$_SESSION['user_id'], 120, 60)) {
    jsonResponse(['error' => 'Too many lookups. Wait a moment.'], 429);
}

$phone = Phone::normalize((string)($_GET['phone'] ?? ''));
if ($phone === null) jsonResponse(['valid' => false, 'phone' => null, 'found' => false]);

$out = LookupModel::local($tenantId, $phone);
if (($_GET['enrich'] ?? '') === '1' && $out['enrich']) $out['crm'] = LookupModel::enrich($tenantId, $phone);
jsonResponse($out);
