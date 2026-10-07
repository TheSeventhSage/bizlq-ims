<?php
declare(strict_types=1);

namespace Bizlq\Core;

/**
 * CircuitBreaker - stops an app from waiting on a peer that keeps failing (docs: Sec. 5). After
 * `$threshold` consecutive failures the circuit is open for `$openSeconds`: allow() says no, so callers skip
 * the call at once. After that one trial request is allowed; a success closes it, a failure re-opens it.
 *
 * State lives in a small key/value store each app provides (a table, since shared hosting has no APCu
 * guarantee): get(name) returns a string or null, set(name, value).
 */
final class CircuitBreaker
{
    public function __construct(
        private CircuitStore $store,
        private string $name,
        private int $threshold = 3,
        private int $openSeconds = 60,
    ) {}

    /** May a call be made now? */
    public function allow(?int $now = null): bool
    {
        $s = $this->state();
        if ($s['failures'] < $this->threshold) return true;
        return ($now ?? time()) >= $s['open_until'];
    }

    public function success(): void
    {
        $s = $this->state();
        if ($s['failures'] !== 0 || $s['open_until'] !== 0) $this->store->set($this->name, '0:0');
    }

    public function failure(?int $now = null): void
    {
        $s = $this->state();
        $failures = $s['failures'] + 1;
        $openUntil = $failures >= $this->threshold ? ($now ?? time()) + $this->openSeconds : 0;
        $this->store->set($this->name, $failures . ':' . $openUntil);
    }

    /** Is the circuit open right now (calls are being skipped)? */
    public function isOpen(?int $now = null): bool
    {
        return !$this->allow($now);
    }

    /** @return array{failures:int, open_until:int} */
    private function state(): array
    {
        [$f, $o] = array_pad(explode(':', (string)($this->store->get($this->name) ?? '0:0')), 2, '0');
        return ['failures' => (int)$f, 'open_until' => (int)$o];
    }
}
