<?php
declare(strict_types=1);

namespace Ims\Modules\Platform\Events;

// A sale was saved or changed (voided, linked); the feed must know.
final class SaleRecorded
{
    public function __construct(public readonly int $businessId, public readonly int $saleId) {}
}
