<?php
declare(strict_types=1);

namespace Bizlq\Core;

/** Tiny key/value storage each app provides for the circuit breaker (see CircuitBreaker). */
interface CircuitStore
{
    public function get(string $name): ?string;

    public function set(string $name, string $value): void;
}
