<?php
use Bizlq\Core\CircuitBreaker;
use Bizlq\Core\Schema;
use Bizlq\Core\SignedClient;
use Bizlq\Core\Time;

/**
 * LookupModel - the live fill-in when a phone is typed on the sale screen (docs/CRM-INTEGRATION-PLAN.md Sec. 5).
 *
 * Two layers, local first. The LOCAL answer is one indexed query on sales (tenant_id, customer_phone) (and the
 * Enterprise customer list): milliseconds, correct the instant a sale is saved, and it never depends on the CRM. The
 * CRM ENRICHMENT is optional: one signed call with a hard 1.0 s timeout (0.3 s to connect), behind a circuit breaker
 * (three failures in a row stop CRM calls for 60 seconds). If it fails, the screen simply does not upgrade the name:
 * there is no error state to handle, and a sale is never affected.
 */
class LookupModel
{
    public const TIMEOUT_SECONDS = 1.0;
    public const CONNECT_SECONDS = 0.3;

    /** The local answer for a phone (already normalised), scoped to one business. */
    public static function local(int $tenantId, string $phone): array
    {
        $row = Database::fetchOne(
            "SELECT COUNT(*) AS n, MAX(created_at) AS last_at FROM sales WHERE tenant_id = ? AND customer_phone = ? AND status = 'completed'",
            [$tenantId, $phone]
        );
        $n = (int)($row['n'] ?? 0);
        $name = Database::fetchValue(
            "SELECT customer_name FROM sales WHERE tenant_id = ? AND customer_phone = ? AND customer_name IS NOT NULL AND customer_name <> '' ORDER BY id DESC LIMIT 1",
            [$tenantId, $phone]
        );
        $name = $name === false ? null : (string)$name;
        $cust = Database::fetchOne('SELECT id, name FROM customers WHERE tenant_id = ? AND phone_e164 = ? AND is_active = 1 ORDER BY id LIMIT 1', [$tenantId, $phone]);
        if ($cust) $name = (string)$cust['name'];   // the Enterprise record is the authoritative name

        $found = $n > 0 || $cust !== null || $name !== null;
        return [
            'valid' => true, 'phone' => $phone, 'found' => $found, 'name' => $name,
            'purchase_count' => $n, 'last_purchase_at' => Time::toIso($row['last_at'] ?? null),
            'label' => $n > 0 ? 'Returning customer, ' . $n . ' purchase' . ($n === 1 ? '' : 's') : ($found ? 'Known customer, no purchases yet' : 'New customer'),
            'enrich' => Crm::tenantEnabled($tenantId) && Crm::crmUrl() !== null,
        ];
    }

    /**
     * Ask the CRM about this phone. Returns ['checked' => true, 'found' => bool, ...] on an answer, or
     * ['checked' => false] when the breaker is open, the call failed or the answer was not what the contract says.
     * Never throws.
     */
    public static function enrich(int $tenantId, string $phone): array
    {
        $url = Crm::crmUrl();
        $keys = Crm::keys();
        $secret = $keys[Crm::activeKeyId()] ?? null;
        if ($url === null || $secret === null) return ['checked' => false];

        try {
            $breaker = new CircuitBreaker(new DbCircuitStore(), 'crm_lookup', 3, 60);
            if (!$breaker->allow()) return ['checked' => false];

            $client = new SignedClient(Crm::activeKeyId(), $secret, 'ims', self::CONNECT_SECONDS, self::TIMEOUT_SECONDS);
            $res = $client->get($url . '/api/v1/customers/lookup.php?' . http_build_query(['tenant_id' => $tenantId, 'phone' => $phone]), self::TIMEOUT_SECONDS, self::CONNECT_SECONDS);

            $ok = $res['status'] === 200 && is_array($res['json']);
            if ($ok) {
                Schema::setDirectory(dirname(__DIR__, 2) . '/vendor/bizlq/core/contracts/v1');
                $ok = Schema::validate('crm.lookup.response', $res['json']) === [] && ($res['json']['ok'] ?? false) === true;
            }
            if (!$ok) {
                // A 4xx refusal is the CRM saying no, not a sick CRM; only transport faults and 5xx trip the breaker.
                if ($res['status'] === 0 || $res['status'] >= 500 || $res['json'] === null) $breaker->failure();
                return ['checked' => false];
            }
            $breaker->success();
            if (empty($res['json']['found'])) return ['checked' => true, 'found' => false];
            $c = $res['json']['customer'];
            return [
                'checked' => true, 'found' => true, 'name' => (string)$c['name'], 'tags' => array_values((array)($c['tags'] ?? [])),
                'purchase_count' => (int)($c['purchase_count'] ?? 0), 'profile_url' => (string)($c['profile_url'] ?? ''),
            ];
        } catch (Throwable $e) {
            Logger::warning('CRM lookup failed: ' . $e->getMessage());
            return ['checked' => false];
        }
    }
}
