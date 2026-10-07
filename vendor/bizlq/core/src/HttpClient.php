<?php

namespace Bizlq\Core;

/**
 * HttpClient - a small cURL wrapper with hard timeouts, for server-to-server calls.
 * Shared code: it never throws on a network problem. A failure comes back as status 0 and an
 * error string, so the caller decides whether that is transient.
 */
class HttpClient
{
    /**
     * @param string[] $headers "Name: value" lines
     * @return array{status:int, body:string, error:?string}
     */
    public static function request(string $method, string $url, array $headers = [], ?string $body = null, float $timeout = 10.0, float $connectTimeout = 3.0): array
    {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER     => array_merge(['Accept: application/json'], $headers),
            CURLOPT_TIMEOUT_MS     => (int)round($timeout * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int)round($connectTimeout * 1000),
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];
        if ($body !== null) $opts[CURLOPT_POSTFIELDS] = $body;
        curl_setopt_array($ch, $opts);

        $raw    = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error  = $raw === false ? (curl_error($ch) ?: 'request failed') : null;
        curl_close($ch);

        return ['status' => $error === null ? $status : 0, 'body' => $raw === false ? '' : (string)$raw, 'error' => $error];
    }
}
