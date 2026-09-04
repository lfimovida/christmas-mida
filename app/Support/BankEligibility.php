<?php

namespace App\Support;

/**
 * Which banks a credit process may reach, given its financing type.
 *
 * Some products are sold through a single lender. LF-267 introduced the first:
 * "Crédito Pessoal" is offered exclusively through Novo Banco, and the public
 * financing form says so to the client in writing. Until this class existed that
 * promise was only a label — nothing in the bank flow read financing_type, so the
 * process could be sent to any of the six contacted banks and, because Novo Banco
 * was not a registered bank contact at all, could not be sent to the one bank
 * that actually offers it.
 *
 * LF-1142 — the product this rule hangs off was WRONG when it shipped. #209 put
 * the restriction on "Crédito ao Consumo"; André corrected it on 03/09/2026:
 * «Crédito Pessoal» is the Novo Banco product, «Crédito ao Consumo» is the
 * empresarial one and reaches every bank. Only the key below moved — the whole
 * mechanism was already product-agnostic.
 *
 * ONE place on purpose. The rule has to hold at several unrelated call sites
 * (the send-to-banks endpoint, the scheduled send, the client's bank-choice
 * page), and a rule spread across three controllers is a rule that will be
 * enforced in two of them. Add the next exclusive product to EXCLUSIVE and every
 * call site follows.
 *
 * Comparison goes through BankNameMatcher::canonical(), never through string
 * equality: the same bank is written "Novo Banco" in the contacts registry,
 * "NOVOBANCO" in a simulation-map column and "NB" by a GC in a hurry.
 */
class BankEligibility
{
    /**
     * financing_type => the only bank that product may reach.
     *
     * The value is the name as it should be REGISTERED and displayed; matching
     * is canonical, so the spelling here only has to be the one we want to show.
     */
    public const EXCLUSIVE = [
        // «Crédito Pessoal» é o produto do Novo Banco (LF-1142). O «Crédito ao
        // Consumo» é o produto empresarial e NÃO entra aqui: não tem banco
        // exclusivo, pelo que continua a poder ser enviado a qualquer banco.
        'Crédito Pessoal' => 'Novo Banco',
    ];

    /**
     * The single bank this financing type is restricted to, or null when the
     * product may go to any bank (which is every other product today).
     */
    public static function exclusiveBankFor(?string $financingType): ?string
    {
        if ($financingType === null) {
            return null;
        }

        return self::EXCLUSIVE[trim($financingType)] ?? null;
    }

    /**
     * Whether this financing type may reach this bank.
     *
     * An unrestricted product allows everything — this must never become a
     * whitelist for the other products by accident, or landing a new financing
     * type would silently block its sends.
     */
    public static function allows(?string $financingType, ?string $bankName): bool
    {
        $exclusive = self::exclusiveBankFor($financingType);

        if ($exclusive === null) {
            return true;
        }

        return BankNameMatcher::canonical($bankName) === BankNameMatcher::canonical($exclusive);
    }

    /**
     * The message a user sees when the rule refuses their choice. Kept here so
     * the endpoint and the client-facing page say the same thing.
     */
    public static function refusalMessage(string $financingType): string
    {
        $bank = self::exclusiveBankFor($financingType) ?? '';

        return "O {$financingType} é disponibilizado exclusivamente através do {$bank}. Não é possível avançar com outro banco.";
    }
}
