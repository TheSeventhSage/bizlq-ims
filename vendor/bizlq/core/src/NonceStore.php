<?php
declare(strict_types=1);

namespace Bizlq\Core;

/**
 * Where an app remembers the request nonces it has accepted (replay protection). The core defines the
 * contract; each app implements it on its own database (a table with a unique key on (client, nonce) and
 * a created_at column, purged by the job runner).
 */
interface NonceStore
{
    /**
     * Record the nonce. Returns true when it was ALREADY seen within $ttlSeconds (a replay), false when
     * it is new. Must be atomic: two concurrent calls with the same nonce must not both return false.
     */
    public function seen(string $client, string $nonce, int $ttlSeconds): bool;
}
