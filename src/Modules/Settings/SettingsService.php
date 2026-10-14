<?php
declare(strict_types=1);

namespace Ims\Modules\Settings;

use Bizlq\Core\Database;
use Bizlq\Core\Kernel\{Context, DbSettingsStore, Settings};
use Ims\Modules\Platform\Audit;

// Reads and changes one business's settings, audited.
final class SettingsService
{
    public function __construct(private DbSettingsStore $store = new DbSettingsStore('tenant_settings')) {}

    // During the bridge, old columns win where old pages write.
    public function forBusiness(int $businessId): Settings
    {
        return new Settings(SettingsRegistry::schema(), SettingsRegistry::legacyValues($businessId) + $this->store->load($businessId));
    }

    /** @return array{0:bool,1:array<string,string>} saved, or errors per key */
    public function save(Context $ctx, array $input, string $ip = ''): array
    {
        $schema = SettingsRegistry::schema();
        $current = $this->forBusiness($ctx->requireBusiness());
        $clean = []; $errors = [];
        foreach ($input as $key => $value) {
            if (!$schema->has($key)) continue;
            $def = $schema->def($key);
            $ctx->authorize($def['ability']);
            [$ok, $v] = $schema->validate($key, $value);
            if (!$ok && $def['type'] === 'money') $v = preg_replace_callback('/-?\d+/', fn($m) => '₦' . number_format((int)$m[0] / 100, 2), $v);
            if (!$ok) { $errors[$key] = $def['label'] . ' ' . $v . '.'; continue; }
            if ($key === 'day.mode' && $v === 'continuous' && !$ctx->feature('locations')) { $errors[$key] = 'Continuous mode is an Enterprise feature.'; continue; }
            if ($v !== $current->get($key)) $clean[$key] = $v;
        }
        if ($errors) return [false, $errors];
        if (!$clean) return [true, []];
        try {
        Database::transaction(function () use ($ctx, $clean, $ip) {
            // Re-read under the business lock, so audit "before" is true.
            Database::fetchValue('SELECT id FROM tenants WHERE id = ? FOR UPDATE', [$ctx->requireBusiness()]);
            $current = $this->forBusiness($ctx->requireBusiness());
            foreach ($clean as $key => $v) {
                if ($v === $current->get($key)) continue;
                $this->store->save($ctx->requireBusiness(), $key, $v, $ctx->userId);
                if (isset(SettingsRegistry::LEGACY_COLUMNS[$key])) {
                    $col = SettingsRegistry::LEGACY_COLUMNS[$key];
                    Database::query("UPDATE tenants SET `{$col}` = ? WHERE id = ?", [is_bool($v) ? (int)$v : $v, $ctx->requireBusiness()]);
                }
                Audit::record($ctx, 'setting.change', 'setting', null, ['key' => $key, 'value' => $current->get($key)], ['key' => $key, 'value' => $v], $ip);
                if ($key === 'stock.costing') {
                    $moved = \Ims\Modules\Stock\Costing::switchTo($ctx->requireBusiness(), (string)$current->get($key), (string)$v);
                    Audit::record($ctx, 'costing.switch', 'setting', null, ['method' => $current->get($key)], ['method' => $v] + $moved, $ip);
                }
            }
        }, retry: true);
        } catch (\RuntimeException $e) {
            return [false, ['stock.costing' => $e->getMessage()]];
        }
        return [true, []];
    }
}
