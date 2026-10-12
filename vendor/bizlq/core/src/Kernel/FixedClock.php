<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

use DateTimeImmutable;
use DateTimeZone;

// Frozen time for tests; advance it explicitly.
final class FixedClock implements Clock
{
    private DateTimeImmutable $now;

    public function __construct(string $at = '2026-01-15 10:00:00')
    {
        $this->now = new DateTimeImmutable($at, new DateTimeZone('Africa/Lagos'));
    }

    public function now(): DateTimeImmutable { return $this->now; }

    public function advance(string $modifier): void { $this->now = $this->now->modify($modifier); }
}
