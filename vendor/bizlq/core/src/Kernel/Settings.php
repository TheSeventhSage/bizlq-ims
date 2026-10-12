<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

// One business's settings: stored values over declared defaults.
final class Settings
{
    /** @param array<string,mixed> $stored */
    public function __construct(private SettingsSchema $schema, private array $stored = []) {}

    public static function empty(): self { return new self(new SettingsSchema()); }

    public static function load(SettingsSchema $schema, SettingsStore $store, ?int $businessId): self
    {
        return new self($schema, $businessId === null ? [] : $store->load($businessId));
    }

    // Stored values that no longer pass their rule fall back to the default.
    public function get(string $key): mixed
    {
        $def = $this->schema->def($key);
        if (!array_key_exists($key, $this->stored)) return $def['default'];
        [$ok, $clean] = $this->schema->validate($key, $this->stored[$key]);
        return $ok ? $clean : $def['default'];
    }

    public function schema(): SettingsSchema { return $this->schema; }

    /** @return array{0:bool,1:string} saved, or false and the reason */
    public function set(Context $ctx, SettingsStore $store, string $key, mixed $value): array
    {
        $def = $this->schema->def($key);
        $ctx->authorize($def['ability']);
        [$ok, $clean] = $this->schema->validate($key, $value);
        if (!$ok) return [false, $def['label'] . ' ' . $clean . '.'];
        $store->save($ctx->requireBusiness(), $key, $clean, $ctx->userId);
        $this->stored[$key] = $clean;
        return [true, ''];
    }
}
