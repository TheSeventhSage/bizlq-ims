<?php
declare(strict_types=1);

namespace Ims\Kernel;

use Bizlq\Core\Kernel\Events;
use Ims\Modules\Platform\{FeedRecorder, Events\CustomerSaved, Events\SaleRecorded};

// The app's one event dispatcher, with every module's listeners.
final class Bus
{
    private static ?Events $events = null;

    public static function events(): Events
    {
        if (self::$events !== null) return self::$events;
        $e = new Events();
        $e->listen(SaleRecorded::class, [FeedRecorder::class, 'onSale']);
        $e->listen(CustomerSaved::class, [FeedRecorder::class, 'onCustomer']);
        return self::$events = $e;
    }

    public static function dispatch(object $event): object { return self::events()->dispatch($event); }
}
