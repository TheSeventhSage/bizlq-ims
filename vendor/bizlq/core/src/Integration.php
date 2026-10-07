<?php
declare(strict_types=1);

namespace Bizlq\Core;

use InvalidArgumentException;

/**
 * Integration - signed server-to-server requests between BIZLQ apps (docs: CRM-INTEGRATION-PLAN Sec. 7.1).
 *
 * Headers on every signed request, either direction:
 *
 *   X-Bizlq-Client:    ims | crm
 *   X-Bizlq-Key:       k1                       key id, so secrets can be rotated without downtime
 *   X-Bizlq-Timestamp: <unix seconds>
 *   X-Bizlq-Nonce:     <16 random bytes, hex>   a request id that may be seen only once
 *   X-Bizlq-Signature: <base64 HMAC-SHA256>
 *
 * Signed string, newline separated so no field can bleed into another:
 *
 *   v1 \n <timestamp> \n <nonce> \n <METHOD> \n <path with query, no host> \n <sha256 hex of the raw body>
 *
 * The receiver rejects an unknown client or key, a timestamp more than 300 s from its clock, a signature
 * that does not match (constant-time compare), and a nonce it has already seen. Checks run cheapest first
 * and an unsigned request never reaches the nonce store.
 */
final class Integration
{
    public const VERSION           = 'v1';
    public const MAX_SKEW_SECONDS  = 300;
    public const MIN_SECRET_LENGTH = 32;
    public const NONCE_TTL_SECONDS = 600;

    /** Error code => HTTP status, for building the JSON error response. */
    public const ERROR_STATUS = [
        'unknown_client'  => 401, 'unknown_key' => 401, 'bad_timestamp' => 401, 'stale_timestamp' => 401,
        'bad_signature'   => 401, 'replayed'    => 401,
    ];

    /** Base64 HMAC-SHA256 over the canonical string. */
    public static function sign(string $secret, int $timestamp, string $nonce, string $method, string $pathWithQuery, string $body = ''): string
    {
        self::assertSecret($secret);
        $canonical = implode("\n", [
            self::VERSION, (string)$timestamp, $nonce, strtoupper($method), $pathWithQuery, hash('sha256', $body),
        ]);
        return base64_encode(hash_hmac('sha256', $canonical, $secret, true));
    }

    /** Headers for an outbound signed request. $now and $nonce are injectable for tests. */
    public static function headers(string $keyId, string $secret, string $client, string $method, string $pathWithQuery,
                                   string $body = '', ?int $now = null, ?string $nonce = null): array
    {
        $ts    = $now ?? time();
        $nonce = $nonce ?? bin2hex(random_bytes(16));
        return [
            'X-Bizlq-Client: ' . $client,
            'X-Bizlq-Key: ' . $keyId,
            'X-Bizlq-Timestamp: ' . $ts,
            'X-Bizlq-Nonce: ' . $nonce,
            'X-Bizlq-Signature: ' . self::sign($secret, $ts, $nonce, $method, $pathWithQuery, $body),
        ];
    }

    /**
     * Verify an inbound request. Returns null when valid, otherwise a machine reason (see ERROR_STATUS).
     *
     * @param array<string,string> $keys         key id => secret (several during a rotation)
     * @param array<string,string> $headers      header name (any case) => value
     * @param string[]             $knownClients clients this receiver accepts
     */
    public static function verify(array $keys, array $headers, string $method, string $pathWithQuery, string $body,
                                  array $knownClients, ?NonceStore $nonces = null, ?int $now = null): ?string
    {
        $h = array_change_key_case($headers, CASE_LOWER);
        $client = (string)($h['x-bizlq-client'] ?? '');
        if (!in_array($client, $knownClients, true)) return 'unknown_client';

        $keyId = (string)($h['x-bizlq-key'] ?? '');
        if (!isset($keys[$keyId])) return 'unknown_key';

        $tsRaw = (string)($h['x-bizlq-timestamp'] ?? '');
        if (!ctype_digit($tsRaw)) return 'bad_timestamp';
        if (abs(($now ?? time()) - (int)$tsRaw) > self::MAX_SKEW_SECONDS) return 'stale_timestamp';

        $nonce = (string)($h['x-bizlq-nonce'] ?? '');
        if (!preg_match('/^[0-9a-f]{16,64}$/', $nonce)) return 'bad_signature';

        $given    = (string)($h['x-bizlq-signature'] ?? '');
        $expected = self::sign($keys[$keyId], (int)$tsRaw, $nonce, $method, $pathWithQuery, $body);
        if (!hash_equals($expected, $given)) return 'bad_signature';

        // Only a correctly signed request is allowed to cost a nonce-store write.
        if ($nonces !== null && $nonces->seen($client, $nonce, self::NONCE_TTL_SECONDS)) return 'replayed';
        return null;
    }

    /** Collect X-Bizlq-* request headers from $_SERVER (Apache, FPM and the CLI server). */
    public static function headersFromServer(array $server): array
    {
        $out = [];
        foreach (['Client', 'Key', 'Timestamp', 'Nonce', 'Signature'] as $n) {
            $k = 'HTTP_X_BIZLQ_' . strtoupper($n);
            if (isset($server[$k])) $out['X-Bizlq-' . $n] = (string)$server[$k];
        }
        return $out;
    }

    /** Standard JSON error body for any internal endpoint. */
    public static function errorBody(string $code, string $message, array $extra = []): array
    {
        return ['ok' => false, 'error' => ['code' => $code, 'message' => $message]] + $extra;
    }

    private static function assertSecret(string $secret): void
    {
        if (strlen($secret) < self::MIN_SECRET_LENGTH) {
            throw new InvalidArgumentException('An integration secret must be at least ' . self::MIN_SECRET_LENGTH . ' characters.');
        }
    }
}
