<?php

namespace App\Support;

/**
 * Phone-number normalisation for the WhatsApp channel (LF-152).
 *
 * Wizard-collected phones are free-text today ("912 345 678", "+351 912...",
 * "00351 91...", "(351) 91..."). The Meta Cloud API needs E.164. This helper
 * turns plausible PT free-text into +351 E.164 and preserves already-qualified
 * foreign numbers, returning null when it can't build a plausible number.
 */
class PhoneNumber
{
    /** Default country calling code (Portugal). */
    public const DEFAULT_CC = '351';

    /** National significant number length for PT (mobile + landline are 9). */
    private const PT_NSN_LENGTH = 9;

    /**
     * Normalise a free-text phone to E.164 (e.g. "+351912345678").
     *
     * Returns null when the input is empty or cannot be turned into a plausible
     * E.164 number (8–15 digits after the country code).
     */
    public static function toE164(?string $raw, string $defaultCc = self::DEFAULT_CC): ?string
    {
        if ($raw === null) {
            return null;
        }

        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        // A leading "+" means the country code is already present.
        $hasPlus = str_starts_with($raw, '+');

        // Keep digits only.
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return null;
        }

        // "00" is the international access prefix — same meaning as "+".
        if (! $hasPlus && str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            $hasPlus = true;
        }

        if ($hasPlus) {
            // Already country-code-qualified; just sanity-check the length.
            return self::isPlausibleE164($digits) ? '+' . $digits : null;
        }

        // No country code given. Two accepted shapes for PT free-text:
        //   1) 351 + 9 national digits (12 total)
        //   2) 9 national digits
        if (str_starts_with($digits, $defaultCc)
            && strlen($digits) === strlen($defaultCc) + self::PT_NSN_LENGTH) {
            return self::isPlausibleE164($digits) ? '+' . $digits : null;
        }

        if (strlen($digits) === self::PT_NSN_LENGTH) {
            return '+' . $defaultCc . $digits;
        }

        // Anything else (too short, or an un-prefixed foreign-length number we
        // can't safely attribute a country to) is rejected rather than guessed.
        return null;
    }

    /** E.164 allows up to 15 digits; require at least 8 to reject junk. */
    private static function isPlausibleE164(string $digits): bool
    {
        $len = strlen($digits);

        return $len >= 8 && $len <= 15;
    }
}
