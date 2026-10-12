<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

// The hooks each app fills in; defaults are safe and minimal.
abstract class App
{
    abstract public function routes(Router $r): void;

    abstract public function sessionName(): string;

    // The signed-in user row, or null; reads the session the app wrote at login.
    abstract public function identify(Request $req, Session $s): ?array;

    // Build the full context for a signed-in user, or the anonymous one.
    abstract public function context(Request $req, ?array $user, Clock $clock, string $nonce, string $requestId): Context;

    public function basePath(): string { return ''; }

    /** @return list<string> */
    public function trustedProxies(): array { return []; }

    public function idleSeconds(): int { return 3600; }

    public function loginUrl(): string { return '/login'; }

    // Null continues; a Response ends the request and the kernel signs out first.
    public function revalidate(Request $req, Session $s, array $user): ?Response { return null; }

    // Email verification and forced 2FA enrolment; null continues.
    public function gate(Request $req, Context $ctx, Route $route): ?Response { return null; }

    // Paywall: what an expired or read-only business may do on this route.
    public function access(Request $req, Context $ctx, Route $route): ?Response
    {
        if ($ctx->access === 'expired' && !$route->has('skipPaywall')) return Response::status(402);
        if ($ctx->access === 'read_only' && $req->isUnsafe() && !$route->has('readOnlyAllowed')) return Response::status(403, 'This business is read-only.');
        return null;
    }

    // Signed server-to-server routes; null when the signature holds.
    public function signed(Request $req, Route $route): ?Response { return Response::status(401, 'Signature required.'); }

    // Production redirects plain HTTP to HTTPS and sends HSTS.
    public function forceHttps(): bool { return false; }

    // Null allows; a Response (usually 429) refuses.
    public function rateLimit(Request $req, ?Context $ctx, Route $route): ?Response { return null; }

    public function csp(Route $route, string $nonce): string
    {
        return $route->csp ?? "default-src 'self'; script-src 'self'" . ($nonce !== '' ? " 'nonce-{$nonce}'" : '')
            . "; style-src 'self'; img-src 'self' data:; font-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'";
    }

    public function useNonce(Route $route): bool { return true; }

    public function denied(Context $ctx, Request $req, Forbidden $e): void {}

    public function error(int $status, Request $req, ?Context $ctx, string $message = ''): Response
    {
        return Response::status($status, $message);
    }

    public function log(Request $req, Response $res, float $seconds, array $db): void {}

    public function handle(object $handler, string $method, Request $req, Context $ctx): Response
    {
        return $handler->$method($req, $ctx);
    }

    // Build a handler class; apps with a factory override this.
    public function make(string $class): object { return new $class(); }
}
