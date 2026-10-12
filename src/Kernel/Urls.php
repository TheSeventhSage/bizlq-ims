<?php
declare(strict_types=1);

namespace Ims\Kernel;

// Path-only links for routed pages, valid on any host.
final class Urls
{
    public static function to(string $path): string
    {
        return rtrim((string)parse_url(BASE_URL, PHP_URL_PATH), '/') . '/' . ltrim($path, '/');
    }
}
