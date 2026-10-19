<?php
/**
 * Paystack - thin wrapper over the Paystack REST API.
 *
 * Card data never touches this server: initialize() returns a hosted checkout URL
 * the browser is redirected to (FR-PAY-02). Plan activation happens only via the
 * signature-verified webhook (FR-PAY-04/05), never here.
 */
class Paystack
{
    private const BASE = 'https://api.paystack.co';

    public static function initialize(string $email, int $amountKobo, string $reference): array
    {
        return self::request('POST', '/transaction/initialize', [
            'email'        => $email,
            'amount'       => $amountKobo,
            'reference'    => $reference,
            'callback_url' => BASE_URL . '/payments/callback.php',
        ]);
    }

    public static function verify(string $reference): array
    {
        return self::request('GET', '/transaction/verify/' . urlencode($reference));
    }

    private static function request(string $method, string $path, array $body = []): array
    {
        if (defined('IMS_TESTING')) throw new RuntimeException('Paystack is not reachable from tests.');
        $ch = curl_init(self::BASE . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . PAYSTACK_SECRET_KEY,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => $method === 'POST' ? json_encode($body) : null,
        ]);
        $response = curl_exec($ch);
        $err      = curl_error($ch);
        curl_close($ch);
        if ($err) {
            Logger::error('Paystack request failed: ' . $err);
            throw new RuntimeException('Payment gateway error.');
        }
        return json_decode($response, true) ?? [];
    }

    /** Verify webhook signature per Paystack docs (HMAC-SHA512 of the raw body). */
    public static function verifySignature(string $payload, string $signature): bool
    {
        if ($signature === '') return false;
        $computed = hash_hmac('sha512', $payload, PAYSTACK_SECRET_KEY);
        return hash_equals($computed, $signature);
    }
}
