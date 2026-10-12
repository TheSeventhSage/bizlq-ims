<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

use DateTimeImmutable;

// Who is acting, for which business, with what rules and time.
final class Context
{
    public const ACCESS = ['active', 'trial', 'read_only', 'expired'];

    /**
     * @param array<string,mixed> $business the business row the app loaded
     * @param array<string,mixed> $user the user row the app loaded
     * @param array<string,bool> $features feature key => on
     * @param \Closure(Context):string|null $businessDate app rule for the trading date
     */
    public function __construct(
        public readonly ?int $businessId,
        public readonly ?int $userId,
        public readonly Abilities $abilities,
        public readonly Settings $settings,
        public readonly Clock $clock,
        public readonly string $access = 'active',
        public readonly array $business = [],
        public readonly array $user = [],
        public readonly array $features = [],
        public readonly string $requestId = '',
        public readonly string $cspNonce = '',
        private readonly ?\Closure $businessDate = null,
        public readonly ?string $tokenScope = null,
    ) {
        if (!in_array($access, self::ACCESS, true)) throw new \InvalidArgumentException("Unknown access state '{$access}'.");
        Reset::run();
    }

    // Jobs and the CLI: no user; null business for cross-business jobs.
    public static function system(?int $businessId, Clock $clock, ?Settings $settings = null, array $features = [], array $business = []): self
    {
        return new self($businessId, null, new Abilities([], [], true), $settings ?? Settings::empty(), $clock,
            'active', $business, [], $features, bin2hex(random_bytes(8)));
    }

    public function can(string $ability): bool { return $this->abilities->has($ability); }

    public function authorize(string $ability): void
    {
        if (!$this->can($ability)) throw new Forbidden($ability);
    }

    public function limit(string $ability): mixed { return $this->abilities->limit($ability); }

    public function feature(string $key): bool { return $this->features[$key] ?? false; }

    public function setting(string $key): mixed { return $this->settings->get($key); }

    public function now(): DateTimeImmutable { return $this->clock->now(); }

    public function today(): string { return $this->clock->now()->format('Y-m-d'); }

    // The trading date; apps with business days supply the rule.
    public function businessDate(): string
    {
        return $this->businessDate !== null ? ($this->businessDate)($this) : $this->today();
    }

    public function isSystem(): bool { return $this->userId === null && $this->abilities->isAll(); }

    public function requireBusiness(): int
    {
        return $this->businessId ?? throw new \LogicException('This action needs a business context.');
    }
}
