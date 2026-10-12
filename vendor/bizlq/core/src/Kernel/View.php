<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

// PHP templates with a layout and named sections; escape by default.
final class View
{
    /** @var array<string,string> */
    private array $sections = [];
    private ?string $layout = null;
    /** @var list<string> */
    private array $open = [];

    /** @param list<string> $dirs template folders, searched in order */
    public function __construct(private array $dirs, private array $shared = []) {}

    public function render(string $template, array $data = []): string
    {
        $this->layout = null;
        $content = $this->capture($template, $data);
        while ($this->layout !== null) {
            $layout = $this->layout;
            $this->layout = null;
            $this->sections['content'] = $content;
            $content = $this->capture($layout, $data);
        }
        $this->sections = [];
        if ($this->open) {
            while ($this->open) { array_pop($this->open); ob_end_clean(); }
            throw new \LogicException('A template called start() without stop().');
        }
        return $content;
    }

    public function page(string $template, array $data = [], int $status = 200): Response
    {
        return Response::html($this->render($template, $data), $status);
    }

    // Called inside a template to wrap it in a layout.
    public function layout(string $name): void { $this->layout = $name; }

    public function start(string $name): void { $this->open[] = $name; ob_start(); }

    public function stop(): void
    {
        $name = array_pop($this->open) ?? throw new \LogicException('stop() without start().');
        $this->sections[$name] = (string)ob_get_clean();
    }

    public function section(string $name, string $default = ''): string { return $this->sections[$name] ?? $default; }

    public function e(mixed $v): string
    {
        return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public function insert(string $template, array $data = []): string { return $this->capture($template, $data); }

    private function capture(string $template, array $data): string
    {
        $file = $this->find($template);
        $v = $this;
        $vars = $this->shared + $data;
        $level = ob_get_level();
        ob_start();
        try {
            (static function (string $__file, array $__vars, View $v): void {
                extract($__vars, EXTR_SKIP);
                require $__file;
            })($file, $vars, $v);
            return (string)ob_get_clean();
        } catch (\Throwable $e) {
            while (ob_get_level() > $level) ob_end_clean();
            throw $e;
        }
    }

    private function find(string $template): string
    {
        if (str_contains($template, '..')) throw new \InvalidArgumentException('Bad template name.');
        foreach ($this->dirs as $d) {
            $f = rtrim($d, '/\\') . '/' . $template . '.php';
            if (is_file($f)) return $f;
        }
        throw new \RuntimeException("Template '{$template}' not found.");
    }
}
