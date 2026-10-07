<?php
/**
 * Totp - time-based one-time passwords (RFC 6238, HMAC-SHA1, 6 digits, 30 second step) for two-factor
 * sign-in (FR-RBAC-03, NFR-SEC-09). No dependency: base32 and HOTP are a few lines each.
 *
 * A user's secret is stored encrypted (AES-256-GCM) with a key derived from APP_KEY in config.php, so a
 * leaked database dump alone cannot be used to mint codes. A code is accepted for the current step and
 * one step either side (clock drift), and a step can be used only once (replay guard kept by the caller).
 */
class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    public const STEP = 30;
    public const DIGITS = 6;

    /** A new random 160-bit secret, base32 encoded (what the authenticator app stores). */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function base32Encode(string $bin): string
    {
        $bits = '';
        foreach (str_split($bin) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        $out = '';
        foreach (str_split($bits, 5) as $chunk) $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        return $out;
    }

    public static function base32Decode(string $b32): string
    {
        $b32 = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $b32));
        $bits = '';
        foreach (str_split($b32) as $c) $bits .= str_pad(decbin(strpos(self::ALPHABET, $c)), 5, '0', STR_PAD_LEFT);
        $out = '';
        foreach (str_split($bits, 8) as $byte) if (strlen($byte) === 8) $out .= chr(bindec($byte));
        return $out;
    }

    /** The code for a given time step. */
    public static function codeAt(string $secretB32, int $step, int $digits = self::DIGITS): string
    {
        $hash = hash_hmac('sha1', pack('N*', 0, $step), self::base32Decode($secretB32), true);
        $o = ord($hash[19]) & 0x0F;
        $n = ((ord($hash[$o]) & 0x7F) << 24) | (ord($hash[$o + 1]) << 16) | (ord($hash[$o + 2]) << 8) | ord($hash[$o + 3]);
        return str_pad((string)($n % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    public static function stepNow(?int $time = null): int
    {
        return intdiv($time ?? time(), self::STEP);
    }

    /**
     * Check a submitted code. Returns the matched step (so the caller can store it and refuse reuse), or
     * null. A step at or before `$lastUsedStep` is refused (a code works once).
     */
    public static function verify(string $secretB32, string $code, ?int $lastUsedStep = null, ?int $time = null, int $window = 1): ?int
    {
        $code = preg_replace('/\s+/', '', $code);
        if (!preg_match('/^\d{6}$/', $code)) return null;
        $now = self::stepNow($time);
        for ($i = -$window; $i <= $window; $i++) {
            $step = $now + $i;
            if ($lastUsedStep !== null && $step <= $lastUsedStep) continue;
            if (hash_equals(self::codeAt($secretB32, $step), $code)) return $step;
        }
        return null;
    }

    /** otpauth:// URI that authenticator apps understand (for a QR code or manual entry). */
    public static function uri(string $secretB32, string $account, string $issuer = 'BIZLQ'): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account)
             . '?secret=' . $secretB32 . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=6&period=30';
    }

    /** Eight single-use recovery codes like "k3f9-a2x7". Returns [plain codes]. */
    public static function newRecoveryCodes(int $n = 8): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $h = bin2hex(random_bytes(4));
            $out[] = substr($h, 0, 4) . '-' . substr($h, 4, 4);
        }
        return $out;
    }

    public static function hashRecovery(string $code): string
    {
        return hash('sha256', strtolower(preg_replace('/[^a-z0-9]/i', '', $code)));
    }

    // ── Secret at rest ───────────────────────────────────────────────────────────────

    private static function key(): string
    {
        // APP_KEY is set in config.php. The fallback keeps older installs working but is derived from
        // values already in the config file, so set a real APP_KEY (32+ random characters) in production.
        $base = defined('APP_KEY') && APP_KEY !== '' ? APP_KEY : (DB_NAME . '|' . DB_PASS . '|ims-totp');
        return hash('sha256', $base, true);
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        return base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(string $blob): ?string
    {
        $raw = base64_decode($blob, true);
        if ($raw === false || strlen($raw) < 29) return null;
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $plain === false ? null : $plain;
    }
}
