<?php
declare(strict_types=1);

namespace Ims\Kernel;

use Bizlq\Core\Kernel\{Abilities, App, Clock, Context, Forbidden, Request, Response, Route, Router, Session, Settings};

// The IMS hooks for the shared kernel.
final class ImsApp extends App
{
    private ?array $apiToken = null;

    public function routes(Router $r): void
    {
        $r->get('/_kernel/ping', fn(Request $q, Context $c) => Response::json(['ok' => true, 'kernel' => 'ims']), 'public')->name('kernel.ping');
        $r->get('/settings', [\Ims\Modules\Settings\Http\SettingsHandler::class, 'show'])->ability('settings.manage')->name('settings.show');
        $r->post('/settings', [\Ims\Modules\Settings\Http\SettingsHandler::class, 'save'])->ability('settings.manage')->name('settings.save');
        $r->post('/settings/brand', [\Ims\Modules\Settings\Http\BrandHandler::class, 'save'])->ability('settings.manage')->name('settings.brand');
        $loc = \Ims\Modules\Locations\Http\LocationHandler::class;
        $r->get('/locations', [$loc, 'show'])->ability('locations.manage')->feature('locations')->name('locations');
        $r->post('/locations', [$loc, 'create'])->ability('locations.manage')->feature('locations');
        $r->post('/locations/{id}', [$loc, 'update'])->ability('locations.manage')->feature('locations');
        $r->post('/locations/{id}/delete', [$loc, 'delete'])->ability('locations.manage')->feature('locations');
        $tax = \Ims\Modules\Tax\Http\TaxClassHandler::class;
        $r->get('/tax-classes', [$tax, 'show'])->ability('tax.manage')->feature('tax')->name('tax.classes');
        $r->post('/tax-classes', [$tax, 'create'])->ability('tax.manage')->feature('tax');
        $r->post('/tax-classes/categories', [$tax, 'assign'])->ability('tax.manage')->feature('tax');
        $r->post('/tax-classes/{id}', [$tax, 'update'])->ability('tax.manage')->feature('tax');
        $r->post('/tax-classes/{id}/delete', [$tax, 'delete'])->ability('tax.manage')->feature('tax');
        $prod = \Ims\Modules\Catalog\Http\ProductHandler::class;
        $r->get('/products', [$prod, 'index'])->ability('products.view')->name('products');
        $r->get('/products/new', [$prod, 'create'])->ability('products.manage');
        $r->get('/products/export', [$prod, 'export'])->ability('products.view');
        $r->get('/products/{id}/edit', [$prod, 'edit'])->ability('products.manage');
        $r->post('/products', [$prod, 'store'])->ability('products.manage');
        $r->post('/products/{id}', [$prod, 'update'])->ability('products.manage');
        $r->post('/products/{id}/delete', [$prod, 'delete'])->ability('products.manage');
        $cat = \Ims\Modules\Catalog\Http\CategoryHandler::class;
        $r->get('/categories', [$cat, 'index'])->ability('products.view')->name('categories');
        $r->post('/categories', [$cat, 'store'])->ability('products.manage');
        $r->post('/categories/{id}', [$cat, 'update'])->ability('products.manage');
        $r->post('/categories/{id}/delete', [$cat, 'delete'])->ability('products.manage');

        $auth = \Ims\Modules\Platform\Http\AuthPages::class;
        foreach (['/login.php' => 'login', '/forgot_password.php' => 'forgotPassword', '/reset_password.php' => 'resetPassword', '/logout.php' => 'logout'] as $path => $m) {
            $r->get($path, [$auth, $m], 'public');
            $r->post($path, [$auth, $m], 'public')->csrf(false);
        }
        $r->get('/login_2fa.php', [$auth, 'twoFactor'], 'public');
        $r->post('/login_2fa.php', [$auth, 'twoFactor'], 'public');
        $r->get('/register.php', [$auth, 'register'], 'public');
        $r->post('/register.php', [$auth, 'register'], 'public');
        $r->get('/verify_email.php', [$auth, 'verifyEmail'], 'public');

        $home = \Ims\Modules\Reports\Http\HomePage::class;
        $r->get('/', [$home, 'show'], 'user')->flag('expiredHome');
        $r->get('/index.php', [$home, 'show'], 'user')->flag('expiredHome');

        $rep = \Ims\Modules\Reports\Http\ReportPages::class;
        $r->get('/vat_report.php', [$rep, 'vat'])->ability('financials.view');
        $r->get('/financial.php', [$rep, 'financial'])->ability('financials.view');
        $r->get('/analytics.php', [$rep, 'analytics'])->ability('financials.view');
        $r->get('/holding_cost.php', [$rep, 'holding'])->ability('financials.view');
        $r->get('/product_lifecycle.php', [$rep, 'lifecycle'])->ability('financials.view');
        $r->get('/audit_log.php', [$rep, 'audit'])->ability('audit.view');
        $r->get('/export.php', [$rep, 'export'])->ability('financials.view');
        $r->get('/reports.php', [$rep, 'reports'])->ability('financials.view');

        $buy = \Ims\Modules\Stock\Http\BuyingPages::class;
        $r->get('/purchase_orders.php', [$buy, 'orders'])->ability('purchasing.manage');
        $r->post('/purchase_orders.php', [$buy, 'saveOrder'])->ability('purchasing.manage');
        $r->get('/reorder.php', [$buy, 'reorder'])->ability('purchasing.manage');
        $r->post('/reorder.php', [$buy, 'autodraft'])->ability('purchasing.manage');
        $r->get('/suppliers.php', [$buy, 'suppliers'], 'user');
        $r->post('/suppliers.php', [$buy, 'saveSupplier'])->ability('suppliers.manage');
        $r->get('/transfers.php', [$buy, 'transfers'])->ability('transfers.manage');
        $r->post('/transfers.php', [$buy, 'moveStock'])->ability('transfers.manage');
        $r->get('/batches.php', [$buy, 'batches'])->ability('stock.view');
        $r->post('/batches.php', [$buy, 'addBatch'])->ability('stock.receive');
        $r->get('/product_units.php', [$buy, 'units'])->ability('products.manage');
        $r->post('/product_units.php', [$buy, 'saveUnits'])->ability('products.manage');

        $adm = \Ims\Modules\Admin\Http\AdminPages::class;
        $r->get('/users.php', [$adm, 'users'])->ability('users.manage');
        $r->post('/users.php', [$adm, 'saveUser'])->ability('users.manage');
        $r->get('/roles.php', [$adm, 'roles'])->ability('users.manage');
        $r->post('/roles.php', [$adm, 'saveRole'])->ability('users.manage');
        $r->get('/api_tokens.php', [$adm, 'tokens'])->ability('api.manage');
        $r->post('/api_tokens.php', [$adm, 'saveToken'])->ability('api.manage');
        $r->get('/notifications.php', [$adm, 'notifications'])->ability('settings.manage');
        $r->post('/notifications.php', [$adm, 'saveNotifications'])->ability('settings.manage');
        $r->get('/upgrade.php', [$adm, 'plans'])->ability('billing.manage')->flag('skipPaywall');
        $r->get('/upgrade_enterprise.php', [$adm, 'enterpriseSetup'])->ability('billing.manage');
        $r->post('/upgrade_enterprise.php', [$adm, 'saveEnterpriseSetup'])->ability('billing.manage');
        $r->get('/security.php', [$adm, 'security'], 'user')->flag('skip2fa', 'skipPaywall');
        $r->post('/security.php', [$adm, 'saveSecurity'], 'user')->flag('skip2fa', 'skipPaywall');

        $pay = \Ims\Modules\Admin\Http\PaymentPages::class;
        $r->get('/payments/initiate.php', fn() => Response::redirect(Urls::to('upgrade.php')), 'user')->flag('skipPaywall');
        $r->post('/payments/initiate.php', [$pay, 'initiate'])->ability('billing.manage')->flag('skipPaywall');
        $r->get('/payments/callback.php', [$pay, 'callback'])->ability('billing.manage')->flag('skipPaywall');
        $r->post('/webhooks/paystack.php', [$pay, 'webhook'], 'signed')->flag('paystack');
        $api = \Ims\Modules\Platform\Http\ApiPages::class;
        foreach (['/api/v1.php', '/api/v1.php/{resource}'] as $path) {
            $r->get($path, [$api, 'v1'], 'signed')->flag('apiToken');
            $r->post($path, [$api, 'v1'], 'signed')->flag('apiToken');
        }

        $cus = \Ims\Modules\Customers\Http\CustomerPages::class;
        $r->get('/customers.php', [$cus, 'customers'])->ability('customers.view');
        $r->post('/customers.php', [$cus, 'saveCustomer'], 'user');
        $r->get('/invoices.php', [$cus, 'invoices'], 'user');
        $r->post('/invoices.php', [$cus, 'invoicePayment'])->ability('payments.record');
        $r->get('/invoice_print.php', [$cus, 'printInvoice'], 'user')->flag('inlineStyles');
        $r->post('/invoice_print.php', [$cus, 'emailInvoice'])->ability('customers.manage');
        // With the integration off these addresses do not exist.
        if (\Crm::enabled()) {
            $r->get('/customer_lookup.php', [$cus, 'lookup'], 'public');
            $r->get('/customer_sync.php', [$cus, 'sync'])->ability('crm.manage');
            $r->post('/customer_sync.php', [$cus, 'resend'])->ability('crm.manage');
        }

        $sal = \Ims\Modules\Sales\Http\SalePages::class;
        $r->get('/sales.php', [$sal, 'show'], 'user');
        $r->post('/sales.php', [$sal, 'save'], 'user');

        $ctr = \Ims\Modules\Sales\Http\CounterPages::class;
        $r->get('/orders.php', [$ctr, 'orders'], 'user');
        $r->post('/orders.php', [$ctr, 'saveOrder'], 'user');
        $r->get('/returns.php', [$ctr, 'returns'], 'user');
        $r->post('/returns.php', [$ctr, 'saveReturn'])->ability('returns.create');

        $stk = \Ims\Modules\Stock\Http\StockPages::class;
        $r->get('/inventory.php', [$stk, 'inventory'])->ability('stock.view');
        $r->post('/inventory.php', [$stk, 'adjust'])->ability('stock.adjust');
        $r->get('/movements.php', [$stk, 'movements'])->ability('stock.view');
        $r->get('/serials.php', [$stk, 'serials'])->ability('stock.view');
        $r->get('/stock_intake.php', [$stk, 'intake'])->ability('stock.receive');
        $r->post('/stock_intake.php', [$stk, 'receive'])->ability('stock.receive');
        $r->get('/cycle_count.php', [$stk, 'count'])->ability('stock.count');
        $r->post('/cycle_count.php', [$stk, 'saveCount'])->ability('stock.count');
        $r->get('/opening_stock.php', [$stk, 'opening'], 'user');
        $r->post('/opening_stock.php', [$stk, 'openDay'])->ability('day.open');
        $r->get('/closing_stock.php', [$stk, 'closing'], 'user');
        $r->post('/closing_stock.php', [$stk, 'closeDay'], 'user');

        $cash = \Ims\Modules\Finance\Http\CashUpPages::class;
        $r->get('/cash_up.php', [$cash, 'show'], 'user');
        $r->post('/cash_up.php', [$cash, 'save'], 'user');
        $exp = \Ims\Modules\Finance\Http\ExpensePages::class;
        $r->get('/expenses.php', [$exp, 'show'], 'user');
        $r->post('/expenses.php', [$exp, 'save'], 'user');
    }

    public function basePath(): string { return rtrim((string)parse_url(BASE_URL, PHP_URL_PATH), '/'); }

    public function sessionName(): string { return 'IMS_SESSION'; }

    public function idleSeconds(): int { return defined('SESSION_TIMEOUT') ? (int)SESSION_TIMEOUT : 3600; }

    /** @return list<string> */
    public function trustedProxies(): array { return defined('TRUSTED_PROXIES') ? (array)TRUSTED_PROXIES : []; }

    public function forceHttps(): bool { return APP_ENV === 'production'; }

    public function loginUrl(): string { return Urls::to('login.php'); }

    // Same rules as Auth::require: active, verified, own business only.
    public function identify(Request $req, Session $s): ?array
    {
        $uid = (int)$s->get('user_id', 0);
        $tid = (int)$s->get('tenant_id', 0);
        if ($uid <= 0 || $tid <= 0) return null;
        $u = \Database::fetchOne('SELECT id, tenant_id, username, role_id, is_active, email_verified FROM users WHERE id = ? AND tenant_id = ?', [$uid, $tid]);
        // Like Auth::require: a user no longer allowed is signed out.
        if (!$u || !(int)$u['is_active'] || !(int)$u['email_verified']) { $s->destroy(); return null; }
        return $u;
    }

    public function context(Request $req, ?array $user, Clock $clock, string $nonce, string $requestId): Context
    {
        // Nothing cached by an earlier request in this process leaks.
        \Bizlq\Core\Kernel\Reset::run();
        \CurrentContext::set(null);
        [$token, $this->apiToken] = [$this->apiToken, null];
        if ($user === null && $token !== null) {
            $tid = (int)$token['tenant_id'];
            $business = \Database::fetchOne('SELECT * FROM tenants WHERE id = ?', [$tid]) ?? [];
            $features = array_fill_keys(\Tier::FEATURES, ($business['tier'] ?? 'smb') === 'enterprise');
            $ctx = new Context($tid, null, Abilities::none(), Settings::empty(), $clock, \Plan::accessOf($business, $clock->now()->getTimestamp()), $business,
                ['token_id' => (int)$token['id']], $features, $requestId, $nonce, tokenScope: (string)$token['scopes']);
            \CurrentContext::set($ctx);
            return $ctx;
        }
        if ($user === null) {
            $ctx = new Context(null, null, Abilities::none(), Settings::empty(), $clock, 'active', [], [], [], $requestId, $nonce);
            \CurrentContext::set($ctx);
            return $ctx;
        }
        $tid = (int)$user['tenant_id'];
        $business = \Database::fetchOne('SELECT * FROM tenants WHERE id = ?', [$tid]) ?? [];
        $owner = \Permission::isOwner();
        $abilities = new Abilities($owner ? [] : \Permission::keys(), [], $owner);
        $enterprise = ($business['tier'] ?? 'smb') === 'enterprise';
        $features = array_fill_keys(\Tier::FEATURES, $enterprise);
        $access = \Plan::accessOf($business, $clock->now()->getTimestamp());
        $ctx = new Context($tid, (int)$user['id'], $abilities, Settings::empty(), $clock, $access, $business, $user, $features, $requestId, $nonce);
        \CurrentContext::set($ctx);
        return $ctx;
    }

    // Server-to-server calls prove themselves before any write.
    public function signed(Request $req, Route $route): ?Response
    {
        if ($route->has('apiToken')) return $this->bearer($req);
        if (!$route->has('paystack')) return parent::signed($req, $route);
        if (!\RateLimiter::check('webhook:' . \RateLimiter::clientIp(), 120, 60)) return Response::status(429);
        if (\Paystack::verifySignature($req->rawBody, $req->header('x-paystack-signature'))) return null;
        \Logger::error('Paystack webhook: invalid signature');
        return Response::status(400);
    }

    // Some servers hide Authorization; ?access_token is the fallback.
    private function bearer(Request $req): ?Response
    {
        $auth = $req->header('authorization') ?: (string)($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        $plain = stripos($auth, 'Bearer ') === 0 ? trim(substr($auth, 7)) : (string)($req->query['access_token'] ?? '');
        $this->apiToken = \ApiTokenModel::resolve($plain);
        return $this->apiToken ? null : Response::json(['error' => 'Invalid or missing API token.'], 401);
    }

    public function gate(Request $req, Context $ctx, Route $route): ?Response
    {
        if (!in_array($route->auth, ['user', 'ability'], true) || $route->has('skip2fa')) return null;
        if (\Auth::mustEnrollTwoFactor()) return Response::redirect(Urls::to('security.php'))->withFlash('warning', 'Your business requires two-factor sign-in. Set it up to continue.');
        return null;
    }

    // Expired: reads stay open; writes and the dashboard go to plans.
    public function access(Request $req, Context $ctx, Route $route): ?Response
    {
        if ($ctx->access !== 'expired') return parent::access($req, $ctx, $route);
        if ($route->has('skipPaywall') || (!$req->isUnsafe() && !$route->has('expiredHome'))) return null;
        if ($ctx->can('billing.manage')) return Response::redirect(Urls::to('upgrade.php'));
        $html = '<div class="max-w-lg mx-auto mt-16 text-center"><h2 class="text-xl font-bold text-ink">This business&rsquo;s plan has ended</h2>'
              . '<p class="mt-2 text-sm text-ink-2">Ask the business owner to renew it. Your work is kept and will be here when they do.</p></div>';
        return Pages::shell('Plan ended', $html, '', 402);
    }

    public function csp(Route $route, string $nonce): string
    {
        // Printed documents keep inline styles so they survive email.
        $style = $route->has('inlineStyles') ? "'self' 'unsafe-inline'" : "'self'";
        return $route->csp ?? "default-src 'self'; script-src 'self' 'nonce-{$nonce}'; style-src {$style}; img-src 'self' data:; font-src 'self'; "
            . "form-action 'self'; frame-ancestors 'none'; object-src 'none'; base-uri 'self'";
    }

    // Signed-in people get a branded refusal or not-found page.
    public function error(int $status, Request $req, ?Context $ctx, string $message = ''): Response
    {
        if ($ctx === null || $ctx->userId === null || !in_array($status, [403, 404], true) || str_contains($req->header('accept'), 'application/json')) {
            return parent::error($status, $req, $ctx, $message);
        }
        require_once dirname(__DIR__) . '/Views/view_helper.php';
        $refused = $status === 403 && !str_contains($message, 'token');
        [$title, $line, $note] = match (true) {
            $status === 404 => ['Not found', "We can't find that record.", 'It may have been removed, or it belongs to a different account.'],
            $refused => ['Not allowed', 'You do not have permission for this', 'Ask the business owner if you need it. The attempt has been recorded.'],
            default => ['Not allowed', $message, ''],
        };
        $html = bz_page($title) . bz_card_open(['class' => 'max-w-lg'])
            . '<p class="text-base font-semibold text-ink">' . e($line) . '</p>'
            . ($note !== '' ? '<p class="mt-1 text-base text-ink-3">' . e($note) . '</p>' : '')
            . '<div class="mt-6">' . bz_button('Back to dashboard', ['href' => Urls::to('index.php'), 'size' => 'lg', 'class' => 'w-full sm:w-auto']) . '</div>'
            . bz_card_close();
        return Pages::shell($title, $html, '', $status);
    }

    // Refusals are audited for every plan, outside any transaction.
    public function denied(Context $ctx, Request $req, Forbidden $e): void
    {
        if ($ctx->businessId === null) return;
        try {
            \Ims\Modules\Platform\Audit::record($ctx, 'permission.denied', 'route', null, null,
                ['ability' => $e->ability, 'method' => $req->method, 'path' => $req->path], $req->ip);
        } catch (\Throwable $t) {
            \Logger::error('Could not audit a refusal: ' . $t->getMessage());
        }
    }

    public function log(Request $req, Response $res, float $seconds, array $db): void
    {
        \CurrentContext::set(null);
        if ($seconds > 1.0 || $db['queries'] > 40) {
            \Logger::warning(sprintf('slow %s %s: %d in %.3fs, %d queries', $req->method, $req->path, $res->status, $seconds, $db['queries']));
        }
    }
}
