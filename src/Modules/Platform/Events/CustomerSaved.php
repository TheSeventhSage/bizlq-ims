<?php
declare(strict_types=1);

namespace Ims\Modules\Platform\Events;

// A customer was created or changed; the feed must know.
final class CustomerSaved
{
    public function __construct(public readonly int $businessId, public readonly int $customerId) {}
}
