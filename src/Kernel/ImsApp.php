<?php
declare(strict_types=1);

namespace Ims\Kernel;

use Bizlq\Core\Kernel\{Abilities, App, Clock, Context, Forbidden, Request, Response, Route, Router, Session, Settings};

// The IMS hooks for the shared kernel.
final class ImsApp extends App
{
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
    }

    public function basePath(): string { return rtrim((string)parse_url(BASE_URL, PHP_URL_PATH), '/'); }

    public function sessionName(): string { return 'IMS_SESSION'; }

    public function idleSeconds(): int { return defined('SESSION_TIMEOUT') ? (int)SESSION_TIMEOUT : 3600; }

    /** @return list<string> */
    public function trustedProxies(): array { return defined('TRUSTED_PROXIES') ? (array)TRUSTED_PROXIES : []; }

    public function forceHttps(): bool { return APP_ENV === 'production'; }

    public function loginUrl(): string { return rtrim(BASE_URL, '/') . '/login.php'; }

    // Same rules as Auth::require: active, verified, own business only.
    public function identify(Request $req, Session $s): ?array
    {
        $uid = (int)$s->get('user_id', 0);
        $tid = (int)$s->get('tenant_id', 0);
        if ($uid <= 0 || $tid <= 0) return null;
        $u = \Database::fetchOne('SELECT id, tenant_id, username, role, role_id, is_active, email_verified FROM users WHERE id = ? AND tenant_id = ?', [$uid, $tid]);
        // Like Auth::require: a user no longer allowed is signed out.
        if (!$u || !(int)$u['is_active'] || !(int)$u['email_verified']) { $s->destroy(); return null; }
        return $u;
    }

    public function context(Request $req, ?array $user, Clock $clock, string $nonce, string $requestId): Context
    {
        // Nothing cached by an earlier request in this process leaks.
        \Bizlq\Core\Kernel\Reset::run();
        \CurrentContext::set(null);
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

    public function gate(Request $req, Context $ctx, Route $route): ?Response
    {
        if (!in_array($route->auth, ['user', 'ability'], true) || $route->has('skip2fa')) return null;
        if (\Auth::mustEnrollTwoFactor()) return Response::redirect(rtrim(BASE_URL, '/') . '/security.php');
        return null;
    }

    // Matches the paywall: expired businesses go to the plan page.
    public function access(Request $req, Context $ctx, Route $route): ?Response
    {
        // Expired: reads stay open, writes go to the plan page.
        if ($ctx->access === 'expired' && !$route->has('skipPaywall') && $req->isUnsafe()) return Response::redirect(rtrim(BASE_URL, '/') . '/upgrade.php');
        if ($ctx->access === 'expired') return null;
        return parent::access($req, $ctx, $route);
    }

    public function csp(Route $route, string $nonce): string
    {
        return $route->csp ?? "default-src 'self'; script-src 'self' 'nonce-{$nonce}'; style-src 'self'; img-src 'self' data:; font-src 'self'; "
            . "form-action 'self'; frame-ancestors 'none'; object-src 'none'; base-uri 'self'";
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
