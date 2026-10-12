<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

use Bizlq\Core\Database;

// Settings in one table: tenant_id, key, value JSON, updated_by, updated_at.
final class DbSettingsStore implements SettingsStore
{
    public function __construct(private string $table = 'tenant_settings', private ?Clock $clock = null)
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $table)) throw new \InvalidArgumentException('Bad table name.');
    }

    public function load(int $businessId): array
    {
        $out = [];
        foreach (Database::fetchAll("SELECT `key`, `value` FROM `{$this->table}` WHERE tenant_id = ?", [$businessId]) as $r) {
            $out[$r['key']] = json_decode((string)$r['value'], true);
        }
        return $out;
    }

    public function save(int $businessId, string $key, mixed $value, ?int $userId): void
    {
        $at = ($this->clock ?? new SystemClock())->now()->format('Y-m-d H:i:s');
        Database::query("INSERT INTO `{$this->table}` (tenant_id, `key`, `value`, updated_by, updated_at) VALUES (?,?,?,?,?)
                         ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)",
            [$businessId, $key, json_encode($value, JSON_UNESCAPED_UNICODE), $userId, $at]);
    }
}
