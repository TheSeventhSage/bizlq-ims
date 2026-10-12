<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

use DateTimeImmutable;
use DateTimeZone;

// Real time in Africa/Lagos.
final class SystemClock implements Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('Africa/Lagos'));
    }
}
