<?php
declare(strict_types=1);

namespace Ims\Modules\Platform\Events;

// A sale was saved, voided or linked; feed records it.
final class SaleRecorded
{
    public function __construct(public readonly int $businessId, public readonly int $saleId) {}
}
