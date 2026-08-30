<?php

namespace App\Support;

/**
 * Phone-number normalisation for the WhatsApp channel (LF-152).
 *
 * Wizard-collected phones are free-text today ("912 345 678", "+351 912...",
 * "00351 91...", "(351) 91..."). The Meta Cloud API needs E.164. This helper
 * turns plausible PT free-text into +351 E.164 and preserves already-qualified
 * foreign numbers, returning null when it can't build a plausible number.
 *
 * The country code is only ever INFERRED for a number that actually looks like
 * a Portuguese one. That restraint is the whole point: this value decides who a
 * message is delivered to and, on the inbound side, which client process a
 * stranger's message is attached to — so a number we cannot attribute is left
 * unattributed (null) rather than guessed into +351.
 */
class PhoneNumber
{
    /** Default country calling code (Portugal). */
    public const DEFAULT_CC = '351';

    /** National significant number length for PT (mobile + landline are 9). */
    private const PT_NSN_LENGTH = 9;

    /**
     * The number shapes ANACOM actually assigns inside the PT national plan,
     * by leading digits:
     *   9 + 1/2/3/6 — mobile (the operator pools, plus everything ported)
     *   2           — geographic landline (21 Lisboa, 22 Porto, …)
     *   30 / 31     — nomadic / VoIP landline
     * Anything else that merely happens to be nine digits long is NOT a
     * Portuguese number and must never be handed a silent +351.
     */
    private const PT_NSN_PATTERN = '/^(9[1236]\d{7}|2\d{8}|3[01]\d{7})$/';

    /**
     * Normalise a free-text phone to E.164 (e.g. "+351912345678").
     *
     * Returns null when the input is empty or cannot be turned into a plausible
     * E.164 number (8–15 digits after the country code), and — when no country
     * code was supplied — when the national part does not match the Portuguese
     * numbering plan. A nine-digit foreign number typed without its country
     * code (say "612345678", a Spanish mobile) therefore returns null instead
     * of becoming "+351612345678", which is a real and DIFFERENT subscriber.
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
            // The caller told us the country, so we do not second-guess it.
            return self::isPlausibleE164($digits) ? '+' . $digits : null;
        }

        // No country code given. Two accepted shapes for PT free-text:
        //   1) 351 + 9 national digits (12 total)
        //   2) 9 national digits
        // Both INFER Portugal, so both must look Portuguese before we commit.
        if (str_starts_with($digits, $defaultCc)
            && strlen($digits) === strlen($defaultCc) + self::PT_NSN_LENGTH) {
            $nsn = substr($digits, strlen($defaultCc));

            return self::isPlausibleE164($digits) && self::looksPortuguese($nsn, $defaultCc)
                ? '+' . $digits
                : null;
        }

        if (strlen($digits) === self::PT_NSN_LENGTH && self::looksPortuguese($digits, $defaultCc)) {
            return '+' . $defaultCc . $digits;
        }

        // Anything else (too short, an un-prefixed foreign-length number we
        // can't safely attribute a country to, or nine digits that are not a
        // Portuguese number) is rejected rather than guessed.
        return null;
    }

    /**
     * Normalise a sender identifier that ALREADY carries its country code, the
     * way Meta delivers it on the webhook: bare international digits
     * ("351912345678"), occasionally with a "+" or the "00" access prefix.
     *
     * Deliberately funnels into toE164() rather than doing its own string
     * surgery, so the plausibility rule and the "00" handling have exactly one
     * implementation. The only difference from the holder side is that no
     * default country code is ever applied here — these digits already have
     * one, and prepending "+" to a "00…" number (the shortcut this replaces)
     * produced a number that was silently wrong.
     */
    public static function fromInternationalDigits(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', trim($raw)) ?? '';
        if ($digits === '') {
            return null;
        }

        // "00351…" and "351…" both mean the same subscriber.
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return self::toE164('+' . $digits);
    }

    /**
     * Does this national significant number belong to the default country's
     * numbering plan? Only Portugal has a plan encoded here — for any other
     * default CC we have no table, so we do not pretend to validate.
     */
    private static function looksPortuguese(string $nsn, string $defaultCc): bool
    {
        if ($defaultCc !== self::DEFAULT_CC) {
            return true;
        }

        return (bool) preg_match(self::PT_NSN_PATTERN, $nsn);
    }

    /** E.164 allows up to 15 digits; require at least 8 to reject junk. */
    private static function isPlausibleE164(string $digits): bool
    {
        $len = strlen($digits);

        return $len >= 8 && $len <= 15;
    }
}
