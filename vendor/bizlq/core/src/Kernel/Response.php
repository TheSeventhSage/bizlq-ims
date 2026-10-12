<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

use Bizlq\Core\Csv;

// A response value; the kernel sends it, nothing exits.
final class Response
{
    /** @var array<string,string> */
    public array $headers = [];
    /** @var callable|null streams the body when set */
    public $stream = null;
    /** @var array<int,array{string,string}> flash messages to store before sending */
    public array $flash = [];

    public function __construct(public int $status = 200, public string $body = '', array $headers = [])
    {
        $this->headers = $headers;
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($status, $html, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function text(string $text, int $status = 200): self
    {
        return new self($status, $text, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self($status, (string)json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
    }

    // 303 after a form post, 302 otherwise, 308 keeps the method.
    public static function redirect(string $url, int $status = 302): self
    {
        if (!in_array($status, [301, 302, 303, 307, 308], true)) $status = 302;
        return new self($status, '', ['Location' => $url]);
    }

    /**
     * @param iterable<array<int,mixed>> $rows
     * @param array<int,callable> $format column index => formatter applied before the safety rule
     */
    public static function csv(string $filename, array $header, iterable $rows, bool $bom = true, array $format = []): self
    {
        $r = new self(200, '', [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) . '"',
            'Cache-Control' => 'no-store',
        ]);
        $r->stream = static function () use ($header, $rows, $bom, $format): void {
            $out = fopen('php://output', 'w');
            if ($bom) fwrite($out, "\xEF\xBB\xBF");
            fwrite($out, Csv::line($header));
            foreach ($rows as $row) fwrite($out, Csv::line($row, $format));
            fclose($out);
        };
        return $r;
    }

    public static function file(string $path, string $contentType, ?string $downloadName = null): self
    {
        $r = new self(200, '', ['Content-Type' => $contentType, 'Content-Length' => (string)filesize($path)]);
        if ($downloadName !== null) $r->headers['Content-Disposition'] = 'attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName) . '"';
        $r->stream = static function () use ($path): void { readfile($path); };
        return $r;
    }

    public static function status(int $status, string $message = ''): self
    {
        $default = [400 => 'Bad request', 402 => 'Payment required', 403 => 'Not allowed', 404 => 'Not found', 405 => 'Method not allowed', 419 => 'Page expired', 429 => 'Too many requests', 500 => 'Server error'];
        return self::text($message !== '' ? $message : ($default[$status] ?? 'Error'), $status);
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    public function withFlash(string $type, string $message): self
    {
        $this->flash[] = [$type, $message];
        return $this;
    }

    public function isRedirect(): bool
    {
        return isset($this->headers['Location']) && $this->status >= 300 && $this->status < 400;
    }

    // Browsers block off-origin redirects after a form post under form-action 'self'.
    public function forPostOrigin(Request $req): self
    {
        if (!$this->isRedirect() || $req->method !== 'POST') return $this;
        $to = $this->headers['Location'];
        $u = parse_url($to);
        if ($u === false || !isset($u['host'])) return $this;
        // Same origin means same scheme, host and port.
        $scheme = strtolower($u['scheme'] ?? ($req->secure ? 'https' : 'http'));
        $port = (int)($u['port'] ?? ($scheme === 'https' ? 443 : 80));
        [$rh, $rp] = array_pad(explode(':', $req->host, 2), 2, null);
        $reqScheme = $req->secure ? 'https' : 'http';
        $reqPort = (int)($rp ?? ($req->secure ? 443 : 80));
        if ($scheme === $reqScheme && strcasecmp($u['host'], (string)$rh) === 0 && $port === $reqPort) return $this;
        $safe = htmlspecialchars($to, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $page = self::html('<!doctype html><meta charset="utf-8"><meta http-equiv="refresh" content="0;url=' . $safe . '">'
            . '<title>Continuing</title><p><a href="' . $safe . '">Continue</a></p>');
        $page->flash = $this->flash;
        return $page;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $k => $v) header($k . ': ' . $v);
        }
        if ($this->stream !== null) { ($this->stream)(); return; }
        echo $this->body;
    }
}
