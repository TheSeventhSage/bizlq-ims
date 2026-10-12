<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

use Bizlq\Core\Database;

// Fixed-window counter in a table: bucket, attempts, window_start.
final class RateLimiter
{
    public function __construct(private string $table = 'rate_limits', private ?Clock $clock = null)
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $table)) throw new \InvalidArgumentException('Bad table name.');
    }

    // Records a hit; true while the bucket is within its budget.
    public function hit(string $bucket, int $max, int $seconds): bool
    {
        $now = ($this->clock ?? new SystemClock())->now()->format('Y-m-d H:i:s');
        $bucket = substr($bucket, 0, 190);
        Database::query("INSERT INTO `{$this->table}` (bucket, attempts, window_start) VALUES (?, 1, ?)
                         ON DUPLICATE KEY UPDATE
                           attempts = IF(window_start <= ? - INTERVAL ? SECOND, 1, attempts + 1),
                           window_start = IF(window_start <= ? - INTERVAL ? SECOND, VALUES(window_start), window_start)",
            [$bucket, $now, $now, $seconds, $now, $seconds]);
        return (int)Database::fetchValue("SELECT attempts FROM `{$this->table}` WHERE bucket = ?", [$bucket]) <= $max;
    }
}
