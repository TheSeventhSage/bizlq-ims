<?php
/**
 * The IMS side of the two storage interfaces the shared core leaves to each app (docs/CRM-INTEGRATION-PLAN.md Sec. 8.1):
 * the replay-protection nonce table and the circuit breaker state. Both live in this app's own database, because
 * shared hosting gives no cache guarantee.
 */
// Loaded in file order, before core_aliases.php: the interfaces below need the core autoloader first.
require_once __DIR__ . '/../../vendor/bizlq/core/autoload.php';

/** Nonces seen in the last ten minutes; a unique key on (client, nonce) makes "seen before" atomic. */
final class DbNonceStore implements \Bizlq\Core\NonceStore
{
    public function seen(string $client, string $nonce, int $ttlSeconds): bool
    {
        $ins = Database::query('INSERT IGNORE INTO integration_nonces (client, nonce) VALUES (?, ?)', [$client, $nonce]);
        if ($ins->rowCount() === 1) return false;                       // first time this request id is seen
        // Already stored. Past the window it no longer counts as a replay (the signed timestamp would be stale anyway).
        $renew = Database::query(
            'UPDATE integration_nonces SET seen_at = NOW() WHERE client = ? AND nonce = ? AND seen_at < (NOW() - INTERVAL ? SECOND)',
            [$client, $nonce, $ttlSeconds]
        );
        return $renew->rowCount() === 0;
    }

    /** Forget nonces older than the window. Called by the job runner. */
    public static function purge(int $ttlSeconds = \Bizlq\Core\Integration::NONCE_TTL_SECONDS): int
    {
        return Database::query('DELETE FROM integration_nonces WHERE seen_at < (NOW() - INTERVAL ? SECOND)', [$ttlSeconds * 2])->rowCount();
    }
}

/** Circuit breaker state as rows of integration_state. */
final class DbCircuitStore implements \Bizlq\Core\CircuitStore
{
    public function get(string $name): ?string
    {
        $v = Database::fetchValue('SELECT value FROM integration_state WHERE name = ?', ['circuit:' . $name]);
        return $v === false ? null : (string)$v;
    }

    public function set(string $name, string $value): void
    {
        Database::query(
            'INSERT INTO integration_state (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            ['circuit:' . $name, $value]
        );
    }
}
