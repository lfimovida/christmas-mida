<?php

namespace App\Support;

/**
 * The credit-intermediary legal disclosure, read from one place.
 *
 * The sentence naming the mutuantes L&F holds a contrato de vinculação with —
 * and the registration fields that identify the intermediary — used to be typed
 * by hand in three unrelated files: the public footer, the numbered "Informação
 * ao Consumidor" box, and the email footer included by all 63 branded
 * templates. Nothing compared them, so the only way to notice a divergence was
 * to read three files side by side, which nobody does. It diverged twice.
 *
 * ONE place on purpose, for the same reason as BankEligibility: a statement
 * that has to be identical on three surfaces and is maintained in three
 * surfaces will be updated in two of them.
 *
 * The content itself is in config/credit_intermediary.php. This class exists so
 * the surfaces share the *composition* too — a second implode() somewhere else
 * is how "; " becomes ", " on one surface only.
 *
 * @see \App\Support\BankNameMatcher  the same-bank-by-any-spelling comparison
 * @see \Tests\Feature\CreditIntermediaryDisclosureTest  what keeps this honest
 */
class CreditIntermediary
{
    /**
     * The disclosure as the front end consumes it.
     *
     * camelCase keys because this crosses into JSX as the shared Inertia prop
     * `creditIntermediary` (HandleInertiaRequests::share) and is read there as
     * plain object properties.
     *
     * @return array<string, string|array<int, string>>
     */
    public static function all(): array
    {
        return [
            'entity' => (string) config('credit_intermediary.entity'),
            'nif' => (string) config('credit_intermediary.nif'),
            'group' => (string) config('credit_intermediary.group'),
            'bdpRegistrationNumber' => (string) config('credit_intermediary.bdp_registration_number'),
            'address' => (string) config('credit_intermediary.address'),
            'addressFull' => (string) config('credit_intermediary.address_full'),
            'lenders' => self::lenders(),
            // Pre-joined so the three surfaces cannot disagree on the separator.
            'lendersSentence' => self::lendersSentence(),
        ];
    }

    /** @return array<int, string> the registered legal name of each mutuante */
    public static function lenders(): array
    {
        return array_values((array) config('credit_intermediary.lenders', []));
    }

    /**
     * The lenders as one run of text, exactly as every surface has always shown
     * them: "A, S.A.; B, S.A.; C, S.A." — semicolon and single space, no
     * trailing punctuation (each surface supplies its own sentence end).
     */
    public static function lendersSentence(): string
    {
        return implode('; ', self::lenders());
    }

    /**
     * Each lender reduced to its canonical bank code.
     *
     * Only the reconciliation test uses this — never a rendering surface, which
     * must always show the registered legal name. Comparison against the
     * operational registry has to go through BankNameMatcher: the disclosure
     * says "Caixa Central – Caixa Central de Crédito Agrícola Mútuo, C.R.L.",
     * bank_contacts says "CA", and string equality would call them different
     * banks.
     *
     * @return array<int, string>
     */
    public static function canonicalLenderCodes(): array
    {
        return array_map(
            fn (string $lender) => BankNameMatcher::canonical($lender),
            self::lenders()
        );
    }
}
