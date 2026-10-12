<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

// Where per-business setting values live.
interface SettingsStore
{
    /** @return array<string,mixed> key => stored value */
    public function load(int $businessId): array;

    public function save(int $businessId, string $key, mixed $value, ?int $userId): void;
}
