<?php
declare(strict_types=1);

namespace Ims\Modules\Settings;

use Bizlq\Core\Kernel\SettingsSchema;

// Every live setting, declared by the module that reads it.
final class SettingsRegistry
{
    // Old tenant columns old pages read, kept until Phase 5.
    public const LEGACY_COLUMNS = [
        'security.require_2fa'        => 'require_2fa',
        'cash.variance_threshold'     => 'cash_variance_threshold',
        'day.mode'                    => 'operating_mode',
        'tax.vat_inclusive'      => 'vat_inclusive',
    ];

    private static ?SettingsSchema $schema = null;

    public static function schema(): SettingsSchema
    {
        return self::$schema ??= (new SettingsSchema())
            ->define('security.require_2fa', 'bool', false, 'Security', 'Require two-step sign-in for everyone',
                'settings.manage', null, 'Every user must set up an authenticator app before using the system.')
            ->define('cash.variance_threshold', 'money', 0, 'Cash-up', 'Cash difference that needs approval',
                'settings.manage', null, 'A counted drawer that differs from expected by more than this needs a manager to approve it. 0 means every difference needs approval.', 0, 100_000_000_00)
            ->define('day.mode', 'enum', 'auto', 'Business day', 'Day mode',
                'settings.manage', ['auto', 'daily', 'continuous'], 'auto closes each day at midnight and opens the next by itself; daily means you open and close each day; continuous never blocks sales and uses a period lock instead (Enterprise only).')
            ->define('returns.later_day', 'bool', true, 'Returns', 'Refunds on a later day',
                'settings.manage', null, 'Lets a small shop refund a sale from an earlier day. Enterprise businesses always can.')
            ->define('tax.vat_inclusive', 'bool', false, 'Tax', 'Prices include VAT',
                'settings.manage', null, 'On: the shelf price is what the customer pays and VAT is worked out inside it. Off: VAT is added on top.')
            ->define('customers.enforce_credit_limit', 'bool', true, 'Customers', 'Enforce credit limits',
                'settings.manage', null, 'A credit sale that takes a customer over their limit is refused unless the seller may override.')
            ->define('cash.opening_float', 'money', 0, 'Cash-up', 'Opening float in each drawer',
                'settings.manage', null, 'Cash left in the drawer at the start of the day; it is part of the expected cash.', 0, 100_000_000_00)
            ->define('stock.costing', 'enum', 'simple', 'Stock', 'Costing method',
                'settings.manage', ['simple', 'fifo', 'average'], 'simple uses the cost price on each product; fifo costs the oldest stock first; average uses the weighted average. Change it only with no business day open.');
    }

    /** @return array<string,mixed> current value of each legacy column */
    public static function legacyValues(int $businessId): array
    {
        $cols = implode(', ', array_map(fn($c) => "`{$c}`", self::LEGACY_COLUMNS));
        $row = \Bizlq\Core\Database::fetchOne("SELECT {$cols} FROM tenants WHERE id = ?", [$businessId]) ?? [];
        $out = [];
        foreach (self::LEGACY_COLUMNS as $key => $col) {
            if (!array_key_exists($col, $row) || $row[$col] === null) continue;
            $type = self::schema()->def($key)['type'];
            $out[$key] = match ($type) { 'bool' => (bool)(int)$row[$col], 'int', 'money' => (int)$row[$col], default => (string)$row[$col] };
        }
        return $out;
    }
}
