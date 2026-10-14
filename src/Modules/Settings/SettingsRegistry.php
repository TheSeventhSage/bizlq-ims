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
    ];

    private static ?SettingsSchema $schema = null;

    public static function schema(): SettingsSchema
    {
        return self::$schema ??= (new SettingsSchema())
            ->define('security.require_2fa', 'bool', false, 'Security', 'Require two-step sign-in for everyone',
                'settings.manage', null, 'Every user must set up an authenticator app before using the system.')
            ->define('cash.variance_threshold', 'money', 0, 'Cash-up', 'Cash difference that needs approval',
                'settings.manage', null, 'A counted drawer that differs from expected by more than this needs a manager to approve it. 0 means every difference needs approval.', 0, 100_000_000_00)
            ->define('day.mode', 'enum', 'daily', 'Business day', 'Day mode',
                'settings.manage', ['daily', 'continuous'], 'daily opens and closes a business day; continuous never blocks sales and uses a period lock instead (Enterprise only).')
            ->define('returns.later_day', 'bool', true, 'Returns', 'Refunds on a later day',
                'settings.manage', null, 'Lets a small shop refund a sale from an earlier day. Enterprise businesses always can.')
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
