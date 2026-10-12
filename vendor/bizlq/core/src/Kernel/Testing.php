<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

use Bizlq\Core\Database;

// Test helpers: the database guard and in-process requests.
final class Testing
{
    // Name from an env var, default otherwise; anything not ending _test stops.
    public static function testDatabaseName(string $envVar, string $default): string
    {
        $name = getenv($envVar) ?: $default;
        if (!preg_match('/^[a-z0-9_]+_test$/', $name)) {
            fwrite(STDERR, "Refusing to run: test database must end in _test, got '{$name}'.\n");
            exit(2);
        }
        return $name;
    }

    public static function assertTestDatabase(): void
    {
        if (!str_ends_with((string)Database::fetchValue('SELECT DATABASE()'), '_test')) {
            fwrite(STDERR, "Refusing to run: connected database is not a test database.\n");
            exit(2);
        }
    }

    // Runs one request through the kernel without HTTP.
    public static function request(Kernel $k, string $method, string $path, array $post = [], array $query = [], array $headers = [], string $body = ''): Response
    {
        $uri = $path . ($query ? '?' . http_build_query($query) : '');
        $req = new Request(strtoupper($method), $path, $uri, $query, $post, array_change_key_case($headers), $body, [], [], '127.0.0.1', false, 'localhost');
        return $k->handle($req);
    }

    // Body of a response, streams included.
    public static function body(Response $r): string
    {
        if ($r->stream === null) return $r->body;
        ob_start();
        ($r->stream)();
        return (string)ob_get_clean();
    }
}
