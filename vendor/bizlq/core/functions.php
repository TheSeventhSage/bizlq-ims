<?php
/**
 * Small global helpers shared by BIZLQ apps. Load explicitly (it is not autoloaded):
 *
 *     require __DIR__ . '/vendor/bizlq/core/functions.php';
 *
 * Every function is guarded, so an app that already defines one keeps its own. They read BASE_URL and
 * ITEMS_PER_PAGE from the app's config.php.
 */

if (!function_exists('e')) {
    /** Escape HTML output. Every echo of dynamic text goes through this. */
    function e(?string $v): string
    {
        return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('redirect')) {
    function redirect(string $path): never
    {
        header('Location: ' . BASE_URL . '/' . ltrim($path, '/'));
        exit;
    }
}

if (!function_exists('naira')) {
    /** Naira for views: kobo in, formatted string out. */
    function naira(int|string|null $kobo): string
    {
        return \Bizlq\Core\Money::naira((int)$kobo);
    }
}

if (!function_exists('paginate')) {
    /** Pagination arithmetic. */
    function paginate(int $total, int $page, int $perPage = ITEMS_PER_PAGE): array
    {
        $totalPages = max(1, (int)ceil($total / $perPage));
        $page       = max(1, min($page, $totalPages));
        $offset     = ($page - 1) * $perPage;
        return compact('total', 'page', 'perPage', 'totalPages', 'offset');
    }
}

if (!function_exists('url_with')) {
    /** Build a query string from the current GET, overriding some keys (null or empty removes a key). */
    function url_with(array $override, ?array $base = null): string
    {
        $q = $base ?? $_GET;
        foreach ($override as $k => $v) {
            if ($v === null || $v === '') unset($q[$k]); else $q[$k] = $v;
        }
        return http_build_query($q);
    }
}
