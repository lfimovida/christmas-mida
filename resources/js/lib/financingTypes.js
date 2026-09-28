/**
 * The financing types, and how they are written on screen.
 *
 * There were four hardcoded copies of this list — the public financing form,
 * the emission wizard, the backoffice "criar processo" form and the funding
 * details card — and they drifted the moment a type needed a label different
 * from its stored value: the dropdowns said "Crédito Pessoal (Novo Banco)"
 * while the process detail showed the bare "Crédito Pessoal" for the very
 * same process.
 *
 * VALUE vs LABEL is the whole point of this module. The value is data: it is
 * what sits in funding_proposals.financing_type, what Rule::in validates, what
 * FundingRequiredDocument::forType() keys the document set on, and what
 * App\Support\BankEligibility reads to decide the process may only reach Novo
 * Banco. It must never change to make a screen read better. The label is only
 * ever presentation.
 */

/** The canonical list, in the order every dropdown should offer it. */
export const FINANCING_TYPES = [
    { value: "Financiamento a 100%", label: "Financiamento a 100%" },
    { value: "Nova Aquisição", label: "Nova Aquisição" },
    { value: "Transferência", label: "Transferência" },
    // Sold through a single lender, so the bank is part of how the option reads
    // — on the public form it is what tells the visitor what they are choosing.
    // LF-1142: é o CRÉDITO PESSOAL que é do Novo Banco. O #209 pôs o rótulo no
    // produto errado; a correção do André (03/09/2026) troca-os.
    { value: "Crédito Pessoal", label: "Crédito Pessoal (Novo Banco)" },
    // Produto empresarial — sem banco exclusivo.
    { value: "Crédito ao Consumo", label: "Crédito ao Consumo (Empresarial)" },
];

/**
 * How to write a stored financing type on screen.
 *
 * Falls back to the raw value on purpose. Processes created before the list was
 * fixed hold free text ("Transferência BBVA", "Aquisição - Financiamento 100%",
 * "Construção - Linha de Crédito"), and those have to keep rendering as they
 * are — a lookup that returned empty would blank the field on a real process.
 *
 * @param {?string} value
 * @returns {string}
 */
export function financingTypeLabel(value) {
    if (!value) {
        return "";
    }

    const known = FINANCING_TYPES.find((t) => t.value === value);

    return known ? known.label : value;
}
