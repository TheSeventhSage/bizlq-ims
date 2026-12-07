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

    public function forBusiness(int $businessId): Settings
    {
        return new Settings(SettingsRegistry::schema(), $this->store->load($businessId));
    }

    // One setting, for code that has no request context.
    public static function valueOf(int $businessId, string $key): mixed
    {
        $raw = Database::fetchValue('SELECT `value` FROM tenant_settings WHERE tenant_id = ? AND `key` = ?', [$businessId, $key]);
        return (new Settings(SettingsRegistry::schema(), $raw === null || $raw === false ? [] : [$key => json_decode((string)$raw, true)]))->get($key);
    }

    // A system write with no user, such as the upgrade wizard.
    public static function put(int $businessId, string $key, mixed $value): void
    {
        [$ok, $clean] = SettingsRegistry::schema()->validate($key, $value);
        if (!$ok) throw new \InvalidArgumentException("{$key}: {$clean}");
        (new DbSettingsStore('tenant_settings'))->save($businessId, $key, $clean, null);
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
