<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

use DateTimeImmutable;

// The one source of time for app code.
interface Clock
{
    public function now(): DateTimeImmutable;
}
