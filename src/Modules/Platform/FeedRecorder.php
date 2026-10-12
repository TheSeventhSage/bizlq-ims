<?php
declare(strict_types=1);

namespace Ims\Modules\Platform;

use Ims\Modules\Platform\Events\{CustomerSaved, SaleRecorded};

// Outbox: feed pointers are written in the same transaction as the change.
final class FeedRecorder
{
    public static function onSale(SaleRecorded $e): void { \FeedModel::record($e->businessId, 'sale', $e->saleId); }

    public static function onCustomer(CustomerSaved $e): void { \FeedModel::record($e->businessId, 'customer', $e->customerId); }
}
