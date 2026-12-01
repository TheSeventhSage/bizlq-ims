<?php
declare(strict_types=1);

namespace Ims\Kernel;

use Bizlq\Core\Kernel\{Context, Forbidden, HttpError, Request, Response, Session};

// Shared steps for routed pages: render, redirect, guard, not found.
trait Page
{
    // A frontend screen inside the app shell.
    protected function page(string $view, array $vars, string $title, string $nav = '', int $status = 200): Response
    {
        return Pages::shell($title, self::screen($view, $vars), $nav, $status);
    }

    // A frontend screen as HTML, without the shell.
    protected static function screen(string $view, array $vars): string
    {
        require_once dirname(__DIR__) . '/Views/view_helper.php';
        $file = FRONTEND_PATH . '/pages/' . $view . '.php';
        return (static function (string $__file, array $__vars): string {
            extract($__vars);
            ob_start();
            try { require $__file; } catch (\Throwable $e) { ob_end_clean(); throw $e; }
            return (string)ob_get_clean();
        })($file, $vars);
    }

    // Back to a page under BASE_URL, with an optional message.
    protected function to(string $path, string $type = '', string $message = ''): Response
    {
        $res = Response::redirect(Urls::to($path), 302);
        return $type !== '' ? $res->withFlash($type, $message) : $res;
    }

    // Any one of these abilities, or a recorded refusal.
    protected function any(Context $ctx, array $abilities): void
    {
        foreach ($abilities as $a) if ($ctx->can($a)) return;
        throw new Forbidden(implode('|', $abilities));
    }

    protected function notFound(): never
    {
        throw new HttpError(404);
    }

    // A query value as a string; lists and missing values are ''.
    protected function q(Request $req, string $key, string $default = ''): string
    {
        $v = $req->query[$key] ?? $default;
        return is_scalar($v) ? trim((string)$v) : $default;
    }

    // A posted value as a string; lists and missing values are ''.
    protected function p(Request $req, string $key, string $default = ''): string
    {
        $v = $req->post[$key] ?? $default;
        return is_scalar($v) ? trim((string)$v) : $default;
    }

    // The signed-in session the kernel already started.
    protected function session(): Session
    {
        return new Session('IMS_SESSION');
    }

    protected function enterprise(Context $ctx): bool
    {
        return ($ctx->business['tier'] ?? 'smb') === 'enterprise';
    }

    // A message, then back to a page.
    protected function result(bool $ok, string $path, string $success, string $error): Response
    {
        return $this->to($path, $ok ? 'success' : 'error', $ok ? $success : $error);
    }

    // Wants JSON back (fetch with an Accept header).
    protected function wantsJson(Request $req): bool
    {
        return str_contains($req->header('accept'), 'application/json') || $req->header('x-requested-with') === 'XMLHttpRequest';
    }
}
