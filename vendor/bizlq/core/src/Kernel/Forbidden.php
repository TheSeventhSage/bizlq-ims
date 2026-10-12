<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

// A refused ability; the kernel answers 403 and audits it.
final class Forbidden extends HttpError
{
    public function __construct(?string $ability = null, string $message = 'You do not have permission to do that.')
    {
        parent::__construct(403, $message, $ability);
    }
}
