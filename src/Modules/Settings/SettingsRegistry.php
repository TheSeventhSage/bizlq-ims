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
                'settings.manage', null, 'Every user sets up an authenticator app first.')
            ->define('cash.variance_threshold', 'money', 0, 'Cash-up', 'Cash difference that needs approval',
                'settings.manage', null, 'Bigger gaps need a manager. 0 means every gap does.', 0, 100_000_000_00)
            ->define('day.mode', 'enum', 'auto', 'Business day', 'Day mode',
                'settings.manage', ['auto', 'daily', 'continuous'], 'How each business day opens and closes.')
            ->define('returns.later_day', 'bool', true, 'Returns', 'Refunds on a later day',
                'settings.manage', null, 'Refund a sale from an earlier day.')
            ->define('tax.vat_inclusive', 'bool', false, 'Tax', 'Prices include VAT',
                'settings.manage', null, 'On: VAT is inside the shelf price. Off: added on top.')
            ->define('customers.enforce_credit_limit', 'bool', true, 'Customers', 'Enforce credit limits',
                'settings.manage', null, 'Refuse credit sales over a customer\'s limit.')
            ->define('customers.credit_days', 'int', 30, 'Customers', 'Days to pay on credit',
                'settings.manage', null, 'Credit sales fall due this many days later. 0 means the same day.', 0, 365)
            ->define('orders.cashier_confirm', 'bool', true, 'Online orders', 'Cashiers may confirm online orders',
                'settings.manage', null, 'Off: only people who manage the order page can confirm.')
            ->define('cash.opening_float', 'money', 0, 'Cash-up', 'Opening float in each drawer',
                'settings.manage', null, 'Cash left in the drawer each morning.', 0, 100_000_000_00)
            ->define('cash.blind_count', 'bool', false, 'Cash-up', 'Blind count',
                'settings.manage', null, 'Staff count the drawer without seeing the expected amount.')
            ->define('stock.costing', 'enum', 'simple', 'Stock', 'Costing method',
                'settings.manage', ['simple', 'fifo', 'average'], 'Change it only when no day is open.');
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
