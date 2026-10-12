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

    // During the bridge the old column is the truth for keys old pages still write.
    public function forBusiness(int $businessId): Settings
    {
        return new Settings(SettingsRegistry::schema(), SettingsRegistry::legacyValues($businessId) + $this->store->load($businessId));
    }

    /**
     * @param array<string,mixed> $input key => submitted value
     * @return array{0:bool,1:array<string,string>} saved, or false and errors per key
     */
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
            if (!$ok) { $errors[$key] = $def['label'] . ' ' . $v . '.'; continue; }
            if ($v !== $current->get($key)) $clean[$key] = $v;
        }
        if ($errors) return [false, $errors];
        if (!$clean) return [true, []];
        Database::transaction(function () use ($ctx, $clean, $current, $ip) {
            foreach ($clean as $key => $v) {
                $this->store->save($ctx->requireBusiness(), $key, $v, $ctx->userId);
                if (isset(SettingsRegistry::LEGACY_COLUMNS[$key])) {
                    $col = SettingsRegistry::LEGACY_COLUMNS[$key];
                    Database::query("UPDATE tenants SET `{$col}` = ? WHERE id = ?", [is_bool($v) ? (int)$v : $v, $ctx->requireBusiness()]);
                }
                Audit::record($ctx, 'setting.change', 'setting', null, ['key' => $key, 'value' => $current->get($key)], ['key' => $key, 'value' => $v], $ip);
            }
        }, retry: true);
        return [true, []];
    }
}
