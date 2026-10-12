<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

use Bizlq\Core\Database;
use Bizlq\Core\Flash;
use Bizlq\Core\Logger;
use Throwable;

// Front controller: one fixed pipeline from request to response.
final class Kernel
{
    private Router $router;
    private ?Idempotency $idempotency = null;

    public function __construct(private App $app, private Clock $clock = new SystemClock())
    {
        $this->router = new Router($app->basePath());
        $app->routes($this->router);
        foreach ($this->router->all() as $r) {
            if ($r->auth === 'ability' && $r->ability === null && $r->aliasOf === null) throw new \LogicException("Route {$r->method} {$r->path} needs an ability.");
        }
    }

    public function router(): Router { return $this->router; }

    public function withIdempotency(Idempotency $i): self { $this->idempotency = $i; return $this; }

    public function run(): void
    {
        $req = Request::fromGlobals($this->app->basePath(), $this->app->trustedProxies());
        $this->handle($req)->send();
    }

    public function handle(Request $req): Response
    {
        $t0 = microtime(true);
        $db0 = Database::stats();
        $nonce = '';
        $route = null;
        $ctx = null;
        $session = null;
        try {
            if ($this->app->forceHttps() && !$req->secure) {
                return $this->finish($req, Response::redirect('https://' . $req->host . $req->rawUri, 301), null, null, '', $t0, $db0);
            }
            [$route, $params, $status] = $this->router->match($req->method, $req->path);
            if ($route === null) {
                $res = $this->app->error($status, $req, null);
                if ($status === 405) $res->headers['Allow'] = implode(', ', $this->router->methodsFor($req->path));
                return $this->finish($req, $res, null, null, '', $t0, $db0);
            }
            $req->params = $params;
            if ($route->aliasOf !== null) {
                return $this->finish($req, Response::redirect($this->router->aliasTarget($route, $req), 308), $route, null, '', $t0, $db0);
            }
            $nonce = $this->app->useNonce($route) ? rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=') : '';
            $requestId = bin2hex(random_bytes(8));

            if ($route->auth === 'signed') {
                $refused = $this->app->signed($req, $route);
                if ($refused) return $this->finish($req, $refused, $route, null, '', $t0, $db0);
                $ctx = $this->app->context($req, null, $this->clock, $nonce, $requestId);
            } else {
                $session = new Session($this->app->sessionName(), $this->app->idleSeconds(), $this->clock);
                $session->start($req->secure);
                $user = $this->app->identify($req, $session);
                $needsUser = in_array($route->auth, ['user', 'ability'], true);
                if ($needsUser && $user === null) {
                    if ($req->method === 'GET') $session->rememberReturn($req->rawUri);
                    return $this->finish($req, Response::redirect($this->app->loginUrl(), 302), $route, null, $nonce, $t0, $db0, $session);
                }
                if ($user !== null) {
                    $ended = $this->app->revalidate($req, $session, $user);
                    if ($ended) { $session->destroy(); return $this->finish($req, $ended, $route, null, $nonce, $t0, $db0); }
                    $session->touch();
                }
                $ctx = $this->app->context($req, $user, $this->clock, $nonce, $requestId);
                if ($user !== null && ($r = $this->app->gate($req, $ctx, $route))) return $this->finish($req, $r, $route, $ctx, $nonce, $t0, $db0, $session);
                if ($needsUser && ($r = $this->app->access($req, $ctx, $route))) return $this->finish($req, $r, $route, $ctx, $nonce, $t0, $db0, $session);
            }

            if ($route->feature !== null && !$ctx->feature($route->feature)) {
                return $this->finish($req, $this->app->error(404, $req, $ctx), $route, $ctx, $nonce, $t0, $db0, $session);
            }
            if ($route->auth === 'ability') {
                if ($route->ability === null) throw new \LogicException("Route {$route->method} {$route->path} needs an ability.");
                $ctx->authorize($route->ability);
            }
            if ($route->needsCsrf() && !$this->csrfOk($req)) {
                return $this->finish($req, $this->app->error(403, $req, $ctx, 'Invalid request token. Go back, refresh the page and try again.'), $route, $ctx, $nonce, $t0, $db0, $session);
            }
            if (!$route->noRateLimit && ($r = $this->app->rateLimit($req, $ctx, $route))) {
                return $this->finish($req, $r, $route, $ctx, $nonce, $t0, $db0, $session);
            }

            if ($session !== null && $route->has('closeSession')) $session->close();

            $scoped = null;
            if ($route->has('idempotent') && $req->isUnsafe() && $this->idempotency !== null) {
                $key = $req->str(Idempotency::FIELD);
                if (!preg_match('/^[a-f0-9]{32}$/', $key)) {
                    return $this->finish($req, $this->app->error(400, $req, $ctx, 'This form has expired. Reload the page and try again.'), $route, $ctx, $nonce, $t0, $db0, $session);
                }
                $scoped = Idempotency::scope($key, (string)session_id() . '|' . ($ctx->userId ?? 0));
                [$state, $replay] = $this->idempotency->claim($scoped, $ctx->businessId);
                if ($state !== 'new') return $this->finish($req, $replay, $route, $ctx, $nonce, $t0, $db0, $session);
            }

            try {
                $res = $this->call($route, $req, $ctx);
            } catch (Throwable $e) {
                if (Database::inTransaction()) Database::rollback();
                if ($scoped !== null) $this->idempotency->release($scoped);
                throw $e;
            }
            if ($scoped !== null) $this->idempotency->finish($scoped, $res);
            return $this->finish($req, $res, $route, $ctx, $nonce, $t0, $db0, $session);
        } catch (Forbidden $e) {
            // Roll back first, so the audit row is not lost with it.
            if (Database::inTransaction()) Database::rollback();
            if ($ctx !== null) $this->app->denied($ctx, $req, $e);
            return $this->finish($req, $this->app->error(403, $req, $ctx, $e->getMessage()), $route, $ctx, $nonce, $t0, $db0, $session);
        } catch (HttpError $e) {
            if (Database::inTransaction()) Database::rollback();
            return $this->finish($req, $this->app->error($e->status, $req, $ctx, $e->getMessage()), $route, $ctx, $nonce, $t0, $db0, $session);
        } catch (Throwable $e) {
            Logger::error('Unhandled ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
            if (Database::inTransaction()) Database::rollback();
            return $this->finish($req, $this->app->error(500, $req, $ctx), $route, $ctx, $nonce, $t0, $db0, $session);
        }
    }

    private function call(Route $route, Request $req, Context $ctx): Response
    {
        $h = $route->handler;
        $res = is_array($h) && is_string($h[0])
            ? $this->app->handle($this->app->make($h[0]), $h[1], $req, $ctx)
            : $h($req, $ctx);
        if (!$res instanceof Response) throw new \LogicException("Handler for {$route->method} {$route->path} did not return a Response.");
        return $res;
    }

    // Form field or X-CSRF-Token header against the session token.
    private function csrfOk(Request $req): bool
    {
        $expected = $_SESSION['csrf_token'] ?? '';
        $given = $req->post['csrf_token'] ?? $req->header('x-csrf-token');
        return is_string($expected) && $expected !== '' && is_string($given) && hash_equals($expected, $given);
    }

    private function finish(Request $req, Response $res, ?Route $route, ?Context $ctx, string $nonce, float $t0, array $db0, ?Session $session = null): Response
    {
        $res = $res->forPostOrigin($req);
        if ($session !== null) {
            foreach ($res->flash as [$type, $msg]) Flash::set($type, $msg);
            $session->close();
        }
        $res->headers += [
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(self), microphone=(), geolocation=()',
        ];
        if (!isset($res->headers['Content-Security-Policy'])) {
            $res->headers['Content-Security-Policy'] = $route !== null ? $this->app->csp($route, $nonce) : "default-src 'none'; frame-ancestors 'none'";
        }
        if ($this->app->forceHttps() && $req->secure) $res->headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        $db1 = Database::stats();
        $this->app->log($req, $res, microtime(true) - $t0, ['queries' => $db1['queries'] - $db0['queries'], 'seconds' => $db1['seconds'] - $db0['seconds']]);
        return $res;
    }
}
