<?php

namespace App\Support;

/**
 * The financing types, and how they are written on screen — the PHP side.
 *
 * `resources/js/lib/financingTypes.js` already owns this for everything React
 * renders, and it exists because four hardcoded copies of the list had drifted.
 * The server had no equivalent, so every server-rendered surface re-implemented
 * the rule or skipped it: `funding-documents-request.blade.php` hand-writes the
 * one exception in a $byType map, and the WhatsApp snapshot skipped it entirely
 * and printed the raw stored value into a Portuguese sentence.
 *
 * VALUE vs LABEL, same as the JS module. The value is data — it is what sits in
 * funding_proposals.financing_type, what Rule::in validates, what
 * FundingRequiredDocument::forType() keys the document set on and what
 * App\Support\BankEligibility reads. It must never change to make a screen read
 * better. The label is only ever presentation.
 *
 * Kept deliberately in step with the JS module: FinancingTypeParityTest fails
 * when the two lists disagree, so a type added on one side cannot silently stay
 * missing on the other.
 */
class FinancingType
{
    /**
     * stored value => how it is written on screen.
     *
     * Same order and same contents as FINANCING_TYPES in the JS module. Only
     * "Crédito ao Consumo" has a label different from its value: it is sold
     * through a single lender, and the bank is part of how the option reads.
     */
    public const LABELS = [
        'Financiamento a 100%' => 'Financiamento a 100%',
        'Nova Aquisição'       => 'Nova Aquisição',
        'Transferência'        => 'Transferência',
        // LF-1142: it is CRÉDITO PESSOAL that is the Novo Banco product. #209 put
        // the bank on the wrong one; André's correction (03/09/2026) swaps them.
        // resources/js/lib/financingTypes.js holds the same two labels, and
        // test_the_php_and_js_financing_type_lists_agree fails if they drift.
        'Crédito Pessoal'      => 'Crédito Pessoal (Novo Banco)',
        'Crédito ao Consumo'   => 'Crédito ao Consumo (Empresarial)',
        // LF-1494: company credit secured by a mortgage. A different product
        // from «Crédito ao Consumo (Empresarial)», which is unsecured.
        'Crédito Empresarial'  => 'Crédito Empresarial (Hipotecário)',
    ];

    /**
     * Types whose client is a company (LF-1494): the process carries the
     * company's name, NIF and email, and its account holders are the managing
     * partners (sócios-gerentes), as many as the company has. Each partner
     * signs their own RGPD consent, which names the company.
     */
    public const COMPANY = ['Crédito Empresarial'];

    /**
     * Types whose document request is paused (LF-1494): the bank has not sent
     * the list yet, so no document request goes out at all, property documents
     * included. Turning it on is removing the type from here and seeding its
     * FundingRequiredDocument list.
     */
    public const DOCUMENTS_PAUSED = ['Crédito Empresarial'];

    /**
     * Types offered only on the back office, and only to the credit-management
     * roles (LF-1494: there is no agent proposal for it yet). Not on the public
     * financing form, the emission wizard or Mida, which keep their own lists.
     */
    public const BACK_OFFICE_ONLY = ['Crédito Empresarial'];

    /** The roles that may pick a BACK_OFFICE_ONLY type: GC, SGC and CEO. */
    public const BACK_OFFICE_ROLES = ['CreditManager', 'CreditTeamManager', 'CEO'];

    /**
     * How to write a stored financing type on screen.
     *
     * Falls back to the raw value on purpose, exactly as financingTypeLabel()
     * does in JS: processes created before the list was fixed hold free text
     * ("Transferência BBVA", "Construção - Linha de Crédito") and those have to
     * keep rendering as they are.
     */
    public static function label(?string $value): string
    {
        if ($value === null || trim($value) === '') {
            return '';
        }

        return self::LABELS[$value] ?? $value;
    }

    /**
     * The label for a sentence that names the process, e.g.
     * "no seu processo de {X}". Falls back to the generic word when the process
     * has no type on file, so the sentence still reads.
     *
     * Exists because the WhatsApp message is the only surface that puts the type
     * INSIDE a Portuguese sentence rather than rendering it as a standalone
     * label. "do seu Nova Aquisição" and "do seu Transferência" are both wrong
     * in a way no label map can fix — the sentence has to be built so that every
     * value in the list, and every legacy free-text value, agrees with it.
     */
    public static function labelOrGeneric(?string $value, string $fallback = 'financiamento'): string
    {
        $label = self::label($value);

        return $label !== '' ? $label : $fallback;
    }

    /**
     * Tipos sem imóvel a avaliar (LF-1460): crédito pessoal e crédito ao
     * consumo. Escrito pela negativa de propósito — os tipos antigos em texto
     * livre («Transferência BBVA», «Construção - Linha de Crédito») são todos
     * de habitação e têm de continuar a receber o pedido dos documentos do
     * imóvel; um tipo novo sem imóvel tem de ser acrescentado aqui.
     */
    public const WITHOUT_PROPERTY = ['Crédito Pessoal', 'Crédito ao Consumo'];

    /** Este tipo de financiamento tem um imóvel que o banco vai avaliar? */
    public static function involvesProperty(?string $value): bool
    {
        return ! in_array(trim((string) $value), self::WITHOUT_PROPERTY, true);
    }

    /** Is this a company financing type (company data + managing partners)? */
    public static function isCompany(?string $value): bool
    {
        return in_array(trim((string) $value), self::COMPANY, true);
    }

    /** Is the document request paused for this type? */
    public static function documentsPaused(?string $value): bool
    {
        return in_array(trim((string) $value), self::DOCUMENTS_PAUSED, true);
    }

    /** May a user with this role pick this type? */
    public static function offeredToRole(?string $value, ?string $role): bool
    {
        if (! in_array(trim((string) $value), self::BACK_OFFICE_ONLY, true)) {
            return true;
        }

        return in_array($role, self::BACK_OFFICE_ROLES, true);
    }
}
