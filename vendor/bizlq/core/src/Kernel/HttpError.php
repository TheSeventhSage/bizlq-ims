<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

// Thrown by services; the kernel turns it into a response.
class HttpError extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message = '', public readonly ?string $ability = null)
    {
        parent::__construct($message, $status);
    }
}
