<?php
/**
 * InternalApi - the front door of every server-to-server endpoint under public/api/internal/v1/ (plan Sec. 6.1, 7).
 *
 * Order, cheapest first: integration off => plain 404 before the database is touched; method; per-IP throttle on bad
 * signatures; signature, timestamp and replay check (shared core); per-endpoint rate limit. Every answer is JSON with
 * X-Bizlq-Contract: 1 and the standard error body.
 */
class InternalApi
{
    public const CONTRACT = '1';
    private const MAX_BODY = 1048576;

    /** Send a JSON answer and stop. */
    public static function respond(int $status, array $body): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Bizlq-Contract: ' . self::CONTRACT);
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        exit;
    }

    public static function error(int $status, string $code, string $message, array $extra = []): never
    {
        self::respond($status, \Bizlq\Core\Integration::errorBody($code, $message, $extra));
    }

    /**
     * Authenticate the request. Returns the raw body and the calling client on success; otherwise answers and exits.
     *
     * @param string[] $methods allowed methods
     * @param array    $rate    [bucket name, max, window seconds] or [] for none
     * @return array{body:string, client:string}
     */
    public static function begin(array $methods, array $rate = []): array
    {
        if (!Crm::enabled()) Crm::notFound();                       // before anything touches the database

        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (!in_array($method, $methods, true)) {
            header('Allow: ' . implode(', ', $methods));
            self::error(405, 'invalid_request', 'Method not allowed.');
        }

        try {
            $ip = RateLimiter::clientIp();
            if (RateLimiter::exceeded('internal-badsig:' . $ip, 10, 60)) {
                self::error(429, 'rate_limited', 'Too many failed requests. Wait a minute.');
            }

            $raw = (string)file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
            if (strlen($raw) > self::MAX_BODY) self::error(400, 'invalid_request', 'Request body too large.');

            $headers = \Bizlq\Core\Integration::headersFromServer($_SERVER);
            $reason  = \Bizlq\Core\Integration::verify(
                Crm::keys(), $headers, $method, (string)($_SERVER['REQUEST_URI'] ?? '/'), $raw, [Crm::PEER], new DbNonceStore()
            );
            if ($reason !== null) {
                RateLimiter::check('internal-badsig:' . $ip, 10, 60);   // count the failure
                $status = \Bizlq\Core\Integration::ERROR_STATUS[$reason] ?? 401;
                $extra  = $reason === 'stale_timestamp' ? ['server_time' => time()] : [];
                $msg = match ($reason) {
                    'stale_timestamp' => 'Request timestamp is outside the allowed window.',
                    'replayed'        => 'This request was already seen.',
                    'unknown_client'  => 'Unknown client.',
                    'unknown_key'     => 'Unknown key id.',
                    default           => 'The signature is not valid.',
                };
                Logger::warning("Internal API refused ({$reason}) from {$ip} for " . ($_SERVER['REQUEST_URI'] ?? ''));
                self::error($status, $reason, $msg, $extra);
            }

            if ($rate && !RateLimiter::check('internal:' . $rate[0], (int)$rate[1], (int)$rate[2])) {
                self::error(429, 'rate_limited', 'Too many requests.');
            }
            return ['body' => $raw, 'client' => Crm::PEER];
        } catch (Throwable $e) {
            Logger::error('Internal API failed: ' . $e->getMessage());
            self::error(500, 'server_error', 'The server could not complete the request.');
        }
    }

    /** The decoded JSON body of a POST, or a 400. */
    public static function json(string $raw): array
    {
        $data = json_decode($raw, true);
        if (!is_array($data)) self::error(400, 'invalid_request', 'The request body must be a JSON object.');
        return $data;
    }
}
