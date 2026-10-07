<?php
declare(strict_types=1);

namespace Bizlq\Core;

/**
 * SignedClient - the one place an app makes an outbound signed request (cURL, hard timeouts, never throws).
 *
 * Every call returns ['status' => int (0 on a transport failure), 'json' => ?array, 'error' => ?string,
 * 'ms' => int]. Callers decide what a failure means; the live phone lookup, for example, treats any
 * failure as "no enrichment" and never lets it reach the sale.
 */
final class SignedClient
{
    public function __construct(
        private string $keyId,
        private string $secret,
        private string $client,
        private float $connectTimeout = 2.0,
        private float $timeout = 5.0,
    ) {}

    public function get(string $url, ?float $timeout = null, ?float $connectTimeout = null): array
    {
        return $this->send('GET', $url, '', $timeout, $connectTimeout);
    }

    public function post(string $url, array $json, ?float $timeout = null, ?float $connectTimeout = null): array
    {
        return $this->send('POST', $url, json_encode($json, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $timeout, $connectTimeout);
    }

    private function send(string $method, string $url, string $body, ?float $timeout, ?float $connectTimeout): array
    {
        $t0    = microtime(true);
        $parts = parse_url($url);
        $path  = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $headers = Integration::headers($this->keyId, $this->secret, $this->client, $method, $path, $body);
        $headers[] = 'Accept: application/json';
        $headers[] = 'X-Bizlq-Contract: ' . substr(Integration::VERSION, 1);
        if ($body !== '') $headers[] = 'Content-Type: application/json';

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST     => $method,
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_HTTPHEADER        => $headers,
            CURLOPT_CONNECTTIMEOUT_MS => (int)(($connectTimeout ?? $this->connectTimeout) * 1000),
            CURLOPT_TIMEOUT_MS        => (int)(($timeout ?? $this->timeout) * 1000),
            CURLOPT_FOLLOWLOCATION    => false,
        ]);
        if ($body !== '') curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $raw    = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err    = $raw === false ? curl_error($ch) : null;
        $ch = null;   // free the handle (curl_close is a no-op since PHP 8)

        $json = null;
        if (is_string($raw) && $raw !== '') {
            $d = json_decode($raw, true);
            if (is_array($d)) $json = $d;
        }
        return ['status' => $status, 'json' => $json, 'error' => $err, 'ms' => (int)round((microtime(true) - $t0) * 1000)];
    }
}
