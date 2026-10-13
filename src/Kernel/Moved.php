<?php
declare(strict_types=1);

namespace Ims\Kernel;

// An old page that moved: GET 301, POST 308.
final class Moved
{
    public static function to(string $path, array $query = []): never
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $query = array_filter($query, fn($x) => $x !== null && $x !== '');
        header('Location: ' . Urls::to($path) . ($query ? '?' . http_build_query($query) : ''), true, in_array($method, ['GET', 'HEAD'], true) ? 301 : 308);
        exit;
    }

    // An old form post: action and id become the path.
    public static function action(string $base, array $extra = []): never
    {
        $act = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
        $id = (int)($_POST['id'] ?? 0);
        self::to($extra[$act] ?? match (true) { $act === 'update' && $id > 0 => "{$base}/{$id}", $act === 'delete' && $id > 0 => "{$base}/{$id}/delete", default => $base });
    }
}
