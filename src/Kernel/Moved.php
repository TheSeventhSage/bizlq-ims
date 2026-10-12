<?php
declare(strict_types=1);

namespace Ims\Kernel;

// An old page that moved: GET gets 301, POST gets 308.
final class Moved
{
    public static function to(string $path): never
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        header('Location: ' . Urls::to($path), true, in_array($method, ['GET', 'HEAD'], true) ? 301 : 308);
        exit;
    }
}
