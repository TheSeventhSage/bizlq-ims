<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

// One route declared as data.
final class Route
{
    public const AUTH = ['public', 'user', 'ability', 'signed'];

    /** @var array<string,true> */
    public array $flags = [];
    public ?string $name = null;
    public ?string $ability = null;
    public ?string $feature = null;
    public ?bool $csrf = null;
    /** @var array{int,int}|null requests and seconds, or null for the app default */
    public ?array $rate = null;
    public bool $noRateLimit = false;
    public ?string $csp = null;
    /** @var array<string,string> legacy alias parameter map */
    public array $aliasMap = [];
    public ?string $aliasOf = null;

    /** @param callable|array{class-string,string} $handler */
    public function __construct(public readonly string $method, public readonly string $path, public $handler, public string $auth = 'ability')
    {
        if (!in_array($auth, self::AUTH, true)) throw new \InvalidArgumentException("Unknown auth kind '{$auth}'.");
    }

    public function name(string $name): self { $this->name = $name; return $this; }
    public function ability(string $ability): self
    {
        if ($this->auth === 'signed' || $this->auth === 'public') throw new \LogicException("A {$this->auth} route cannot require an ability.");
        $this->ability = $ability; $this->auth = 'ability';
        return $this;
    }
    public function feature(string $feature): self { $this->feature = $feature; return $this; }
    public function csrf(bool $on): self { $this->csrf = $on; return $this; }
    public function flag(string ...$flags): self { foreach ($flags as $f) $this->flags[$f] = true; return $this; }
    public function has(string $flag): bool { return isset($this->flags[$flag]); }
    public function rate(int $max, int $seconds): self { $this->rate = [$max, $seconds]; return $this; }
    public function noRateLimit(): self { $this->noRateLimit = true; return $this; }
    public function csp(string $policy): self { $this->csp = $policy; return $this; }

    // CSRF defaults on for unsafe methods, never for signed routes.
    public function needsCsrf(): bool
    {
        if ($this->auth === 'signed') return false;
        return $this->csrf ?? !in_array($this->method, ['GET', 'HEAD', 'OPTIONS'], true);
    }
}
