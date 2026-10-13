import { usePage } from "@inertiajs/react";
import { isCompanyFinancingType } from "@/lib/financingTypes";

/**
 * How the screen names the people of a credit process (LF-1494).
 *
 * A company process («Crédito Empresarial (Hipotecário)») has managing
 * partners, a private-person process has holders. The server labels each
 * person («Sócio-gerente N», «1.º titular»); this is for the surrounding copy
 * («este titular», «Titular do documento») so a company process never reads
 * «titular». The legal text of the consent proof keeps «titular dos dados»,
 * which is the GDPR term for the person the data belongs to.
 */
const PRIVATE = {
    one: "titular",
    One: "Titular",
    many: "titulares",
    first: "1.º titular",
    second: "2.º titular",
};

const COMPANY = {
    one: "sócio-gerente",
    One: "Sócio-gerente",
    many: "sócios-gerentes",
    first: "1.º sócio-gerente",
    second: "2.º sócio-gerente",
};

export function holderNounsFor(financingType) {
    return isCompanyFinancingType(financingType) ? COMPANY : PRIVATE;
}

/**
 * The nouns for the credit process the current page shows. Outside a process
 * page (no `proposal.fundingProposal` prop) it is always the private wording.
 */
export function useHolderNouns() {
    const props = usePage().props;

    return holderNounsFor(props?.proposal?.fundingProposal?.financing_type);
}
