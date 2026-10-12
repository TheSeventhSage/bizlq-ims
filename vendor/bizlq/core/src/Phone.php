<?php
declare(strict_types=1);

namespace Bizlq\Core;

/**
 * Phone - Nigerian mobile number normalisation. One function, one set of test vectors
 * (vectors/phone.json), used by every app, so all of them agree on what a customer's identity is.
 *
 * normalize() returns "+234" followed by 10 digits, or null if the input is not a valid Nigerian mobile.
 */
final class Phone
{
    public static function normalize(string $raw): ?string
    {
        // 1. Remove spaces, hyphens, dots and brackets.
        $s = preg_replace('/[\s\-\.\(\)\[\]]+/', '', $raw) ?? '';
        if ($s === '') return null;

        if (str_starts_with($s, '+234')) {                           // 2.
            $digits = substr($s, 4);
        } elseif (str_starts_with($s, '234') && (strlen($s) === 13 || strlen($s) === 14)) { // 3.
            $digits = substr($s, 3);
        } elseif (str_starts_with($s, '0') && strlen($s) === 11) {   // 4.
            $digits = substr($s, -10);
        } elseif (strlen($s) === 10) {                               // 5.
            $digits = $s;
        } else {
            return null;
        }
        // A trunk 0 kept after +234 is a common slip.
        if (strlen($digits) === 11 && $digits[0] === '0') $digits = substr($digits, 1);

        // 6. Mobile ranges only: 070x, 080x, 081x, 090x, 091x; 0700, 0800, 0900 are not mobile.
        if (!preg_match('/^(70[1-9]|80[1-9]|81[0-9]|90[1-9]|91[0-9])[0-9]{7}$/', $digits)) return null;
        return '+234' . $digits;
    }

    // A stored +234 number that today's rule still accepts.
    public static function stillValid(string $stored): bool
    {
        return self::normalize($stored) === $stored;
    }

    /** Local display format: 0803 123 4567. Returns the input unchanged if it is not normalised. */
    public static function local(string $normalized): string
    {
        if (!preg_match('/^\+234([789][0-9]{9})$/', $normalized, $m)) return $normalized;
        $d = '0' . $m[1];
        return substr($d, 0, 4) . ' ' . substr($d, 4, 3) . ' ' . substr($d, 7);
    }

    /** Compact local format for CSV exports: 08031234567 (never starts with "+"). */
    public static function localCompact(string $normalized): string
    {
        return str_replace(' ', '', self::local($normalized));
    }

    /** wa.me wants digits only, with country code and no plus: 2348031234567. */
    public static function whatsappDigits(string $normalized): string
    {
        return ltrim($normalized, '+');
    }

    /** Does free text look like someone typing a phone number (digits and phone punctuation only)? */
    public static function looksLikePhone(string $q): bool
    {
        $q = trim($q);
        return $q !== '' && preg_match('/^\+?[0-9\s\-\.\(\)]+$/', $q) === 1
            && strlen(preg_replace('/\D/', '', $q)) >= 3;
    }
}
