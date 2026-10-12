<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

// One HTTP request; raw URI and body kept for signature checks.
final class Request
{
    /** @var array<string,mixed> route parameters set by the router */
    public array $params = [];

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @param array<string,string> $headers lower-case names
     * @param array<string,mixed> $files
     * @param array<string,string> $cookies
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly string $rawUri,
        public readonly array $query = [],
        public readonly array $post = [],
        public readonly array $headers = [],
        public readonly string $rawBody = '',
        public readonly array $files = [],
        public readonly array $cookies = [],
        public readonly string $ip = '',
        public readonly bool $secure = false,
        public readonly string $host = '',
    ) {}

    // Trusted proxies: forwarded headers count only from these addresses.
    public static function fromGlobals(string $basePath = '', array $trustedProxies = []): self
    {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $path = rawurldecode((string)(parse_url($uri, PHP_URL_PATH) ?: '/'));
        $base = rtrim($basePath, '/');
        if ($base !== '' && ($path === $base || str_starts_with($path, $base . '/'))) $path = substr($path, strlen($base)) ?: '/';
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string)$v;
        }
        if (isset($_SERVER['CONTENT_TYPE'])) $headers['content-type'] = (string)$_SERVER['CONTENT_TYPE'];
        $remote = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $viaProxy = $remote !== '' && in_array($remote, $trustedProxies, true);
        $ip = $remote;
        if ($viaProxy && !empty($headers['x-forwarded-for'])) $ip = trim(explode(',', $headers['x-forwarded-for'])[0]);
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($viaProxy && ($headers['x-forwarded-proto'] ?? '') === 'https');
        return new self(
            strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')), $path, $uri, $_GET, $_POST, $headers,
            (string)file_get_contents('php://input'), $_FILES, $_COOKIE, $ip, $secure, (string)($headers['host'] ?? ''),
        );
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->post[$key] ?? $this->query[$key] ?? $default;
    }

    public function str(string $key, string $default = ''): string
    {
        $v = $this->input($key, $default);
        return is_scalar($v) ? trim((string)$v) : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $v = $this->input($key);
        return is_scalar($v) && preg_match('/^-?\d+$/', trim((string)$v)) ? (int)$v : $default;
    }

    public function param(string $key, mixed $default = null): mixed
    {
        return $this->params[$key] ?? $default;
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    public function isUnsafe(): bool
    {
        return !in_array($this->method, ['GET', 'HEAD', 'OPTIONS'], true);
    }

    public function origin(): string
    {
        return ($this->secure ? 'https://' : 'http://') . $this->host;
    }
}
