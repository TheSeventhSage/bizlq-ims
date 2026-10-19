<?php
/**
 * BIZLQ REST API v1 (FR-API-01). Tenant-scoped, Bearer-token authenticated, rate-limited, audited.
 *
 * Auth:   Authorization: Bearer bizlq_xxx   (or ?access_token=bizlq_xxx)
 * Routing: /ims/public/api/v1.php/<resource>  or  ?resource=<resource>
 * Resources (read scope): products, inventory, sales, purchase-orders
 * Scopes: 'read' (all GETs), 'write' reserved for future mutating endpoints.
 *
 * Stateless: the token resolves the tenant and we set the tenant context in-memory for this one
 * request (no cookie/session). Every call is rate-limited per token and recorded in the audit log.
 */
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

function apiOut(array $data, int $code = 200): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// Money in responses: v1 has always returned naira as a decimal number, and keeps doing so, so
// existing clients do not break. Every money field also has an exact integer `<field>_kobo`
// twin (the stored value); new integrations should read those.
function apiMoney(int $kobo): float { return (float)Money::input($kobo); }

// ── Authenticate ───────────────────────────────────────────────────────────────
// Some server setups (CGI/FastCGI, and often XAMPP) don't expose the Authorization header in
// $_SERVER, so also look via getallheaders(); ?access_token= is the last-resort fallback.
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if ($auth === '' && function_exists('getallheaders')) {
    foreach (getallheaders() as $k => $v) { if (strcasecmp($k, 'Authorization') === 0) { $auth = $v; break; } }
}
$bearer = '';
if (stripos($auth, 'Bearer ') === 0) $bearer = trim(substr($auth, 7));
if ($bearer === '') $bearer = (string)($_GET['access_token'] ?? '');

$token = ApiTokenModel::resolve($bearer);
if (!$token) apiOut(['error' => 'Invalid or missing API token.'], 401);

// The tenant must still be Enterprise with the API feature on (a lapse revokes API access).
$_SESSION['tenant_id'] = (int)$token['tenant_id'];
if (!Tier::feature('api')) apiOut(['error' => 'The API is not enabled for this account.'], 403);

// ── Rate limit (per token: 120 requests / minute) ───────────────────────────────
if (!RateLimiter::check('api_' . $token['id'], 120, 60)) {
    apiOut(['error' => 'Rate limit exceeded. Try again shortly.'], 429);
}

// ── Route ────────────────────────────────────────────────────────────────────────
$resource = $_GET['resource'] ?? '';
if ($resource === '' && !empty($_SERVER['PATH_INFO'])) {
    $resource = trim($_SERVER['PATH_INFO'], '/');
}
$resource = strtolower(trim($resource, '/'));
$method   = $_SERVER['REQUEST_METHOD'];
$tenantId = (int)$token['tenant_id'];
$page     = max(1, (int)($_GET['page'] ?? 1));

// v1 is read-only; a write-scoped mutation surface is reserved (returns 403 without the scope).
if ($method !== 'GET') {
    if (!ApiTokenModel::hasScope($token, 'write')) apiOut(['error' => 'This token is read-only.'], 403);
    apiOut(['error' => 'No writable endpoints in v1.'], 501);
}

if (!ApiTokenModel::hasScope($token, 'read:' . $resource)) apiOut(['error' => 'This token may not read that resource.'], 403);

AuditModel::log('api.request', 'api', (int)$token['id'], null, ['resource' => $resource, 'method' => $method], $tenantId);

switch ($resource) {
    case 'products':
        $rows = Database::fetchAll(
            "SELECT p.id, p.name, p.sku, p.unit, p.selling_price, p.cost_price, p.reorder_level,
                    COALESCE(i.quantity,0) AS quantity
               FROM products p LEFT JOIN inventory i ON i.product_id = p.id AND i.tenant_id = p.tenant_id
              WHERE p.tenant_id = ? AND p.is_deleted = 0 ORDER BY p.name",
            [$tenantId]
        );
        apiOut(['data' => array_map(fn($p) => [
            'id' => (int)$p['id'], 'name' => $p['name'], 'sku' => $p['sku'],
            'unit' => $p['unit'],
            'selling_price' => apiMoney((int)$p['selling_price']), 'selling_price_kobo' => (int)$p['selling_price'],
            'cost_price' => apiMoney((int)$p['cost_price']), 'cost_price_kobo' => (int)$p['cost_price'],
            'quantity' => (float)$p['quantity'],
            'reorder_level' => (float)$p['reorder_level'],
        ], $rows), 'count' => count($rows)]);

    case 'inventory':
        $rows = Database::fetchAll(
            "SELECT p.id AS product_id, p.name, COALESCE(i.quantity,0) AS quantity, p.reorder_level
               FROM products p LEFT JOIN inventory i ON i.product_id = p.id AND i.tenant_id = p.tenant_id
              WHERE p.tenant_id = ? AND p.is_deleted = 0 ORDER BY p.name",
            [$tenantId]
        );
        apiOut(['data' => array_map(fn($r) => [
            'product_id' => (int)$r['product_id'], 'name' => $r['name'],
            'quantity' => (float)$r['quantity'], 'reorder_level' => (float)$r['reorder_level'],
        ], $rows), 'count' => count($rows)]);

    case 'sales':
        $res = SaleModel::all([], $page, $tenantId);
        apiOut(['data' => array_map(fn($s) => [
            'id' => (int)$s['id'], 'sale_date' => $s['sale_date'], 'status' => $s['status'],
            'revenue' => apiMoney((int)$s['revenue']), 'revenue_kobo' => (int)$s['revenue'],
            'tax_total' => apiMoney((int)($s['tax_total'] ?? 0)), 'tax_total_kobo' => (int)($s['tax_total'] ?? 0),
            'gross_total' => apiMoney((int)($s['gross_total'] ?? $s['revenue'])), 'gross_total_kobo' => (int)($s['gross_total'] ?? $s['revenue']),
            'gross_profit' => apiMoney((int)$s['gross_profit']), 'gross_profit_kobo' => (int)$s['gross_profit'],
        ], $res['data']), 'pagination' => $res['pagination']]);

    case 'purchase-orders':
        $res = PurchaseOrderModel::all([], $page, $tenantId);
        apiOut(['data' => array_map(fn($po) => [
            'id' => (int)$po['id'], 'status' => $po['status'], 'supplier_id' => (int)$po['supplier_id'],
            'subtotal' => apiMoney((int)$po['subtotal']), 'subtotal_kobo' => (int)$po['subtotal'], 'created_at' => $po['created_at'],
        ], $res['data']), 'pagination' => $res['pagination']]);

    case '':
        apiOut(['name' => 'BIZLQ API', 'version' => 'v1',
                'resources' => ['products', 'inventory', 'sales', 'purchase-orders']]);

    default:
        apiOut(['error' => "Unknown resource '{$resource}'."], 404);
}
