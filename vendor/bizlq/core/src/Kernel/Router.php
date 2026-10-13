<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

// Matches method and path to a route; builds URLs by route name.
final class Router
{
    /** @var list<Route> */
    private array $routes = [];
    /** @var array<string,Route> */
    private array $named = [];

    public function __construct(private string $basePath = '') {}

    public function add(string $method, string $path, callable|array $handler, string $auth = 'ability'): Route
    {
        $r = new Route(strtoupper($method), '/' . ltrim($path, '/'), $handler, $auth);
        $this->routes[] = $r;
        return $r;
    }

    public function get(string $path, callable|array $h, string $auth = 'ability'): Route { return $this->add('GET', $path, $h, $auth); }
    public function post(string $path, callable|array $h, string $auth = 'ability'): Route { return $this->add('POST', $path, $h, $auth); }

    // Old URL answers 308 to a named route; map values: 'query:x' or literal.
    public function alias(string $method, string $legacyPath, string $routeName, array $paramMap = []): Route
    {
        $r = $this->add($method, $legacyPath, static fn() => null, 'public');
        $r->aliasOf = $routeName;
        $r->aliasMap = $paramMap;
        $r->csrf(false);
        return $r;
    }

    /** @return array{0:?Route,1:array<string,string>,2:int} route, params, status (200, 404, 405) */
    public function match(string $method, string $path): array
    {
        $this->index();
        $path = '/' . trim($path, '/');
        $methodMismatch = false;
        foreach ($this->routes as $r) {
            $params = $this->matchPath($r->path, $path);
            if ($params === null) continue;
            if ($r->method === $method || ($method === 'HEAD' && $r->method === 'GET')) return [$r, $params, 200];
            $methodMismatch = true;
        }
        return [null, [], $methodMismatch ? 405 : 404];
    }

    public function url(string $name, array $params = [], array $query = []): string
    {
        $this->index();
        $r = $this->named[$name] ?? throw new \InvalidArgumentException("No route named '{$name}'.");
        $path = preg_replace_callback('/\{(\w+)\}/', static function ($m) use (&$params, $name) {
            if (!array_key_exists($m[1], $params)) throw new \InvalidArgumentException("Route '{$name}' needs '{$m[1]}'.");
            $v = rawurlencode((string)$params[$m[1]]);
            unset($params[$m[1]]);
            return $v;
        }, $r->path);
        $query = $query + $params;
        return rtrim($this->basePath, '/') . $path . ($query ? '?' . http_build_query($query) : '');
    }

    public function aliasTarget(Route $alias, Request $req): string
    {
        $params = [];
        foreach ($alias->aliasMap as $key => $src) {
            $params[$key] = str_starts_with($src, 'query:') ? (string)($req->query[substr($src, 6)] ?? '') : $src;
        }
        return $this->url((string)$alias->aliasOf, $params);
    }

    /** @return list<Route> */
    public function all(): array { return $this->routes; }

    /** @return list<string> methods that exist for this path, for a 405 Allow header */
    public function methodsFor(string $path): array
    {
        $path = '/' . trim($path, '/');
        $m = [];
        foreach ($this->routes as $r) if ($this->matchPath($r->path, $path) !== null) $m[] = $r->method;
        return array_values(array_unique($m));
    }

    private function index(): void
    {
        foreach ($this->routes as $r) {
            if ($r->name !== null && !isset($this->named[$r->name])) $this->named[$r->name] = $r;
        }
    }

    /** @return array<string,string>|null */
    private function matchPath(string $pattern, string $path): ?array
    {
        $pattern = '/' . trim($pattern, '/');
        if (!str_contains($pattern, '{')) return $pattern === $path ? [] : null;
        // An {id} or {..._id} segment matches digits only.
        $re = '#^' . preg_replace_callback('/\\\{(\w+)\\\}/', static fn($m) => '(?P<' . $m[1] . '>' . ($m[1] === 'id' || str_ends_with($m[1], '_id') ? '\d+' : '[^/]+') . ')', preg_quote($pattern, '#')) . '$#';
        if (!preg_match($re, $path, $m)) return null;
        return array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
    }
}
