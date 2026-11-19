<?php
declare(strict_types=1);

namespace Ims\Kernel;

use Bizlq\Core\Kernel\{Response, View};

// Routed pages: render a module view inside the app shell.
final class Pages
{
    public static function view(string $module): View
    {
        require_once dirname(__DIR__) . '/Views/view_helper.php';
        return new View([FRONTEND_PATH . '/pages/' . strtolower($module)]);
    }

    public static function shell(string $title, string $content, string $activeNav = '', int $status = 200): Response
    {
        require_once dirname(__DIR__) . '/Views/view_helper.php';
        ob_start();
        try {
            renderView('', ['pageTitle' => $title, 'content' => $content, 'activeNav' => $activeNav]);
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return Response::html((string)ob_get_clean(), $status);
    }
}
