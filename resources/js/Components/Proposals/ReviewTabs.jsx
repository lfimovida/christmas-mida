import { Link, usePage } from "@inertiajs/react";
import { creditRoute } from "@/lib/creditListScope";

// LF-1403 — «Rever» junta as duas listas de revisão: as propostas e apólices
// de seguros (/proposta/revisao) e os processos de crédito (/processos). Cada
// separador só existe para quem a SUA rota deixa entrar (routeAccess, calculado
// em HandleInertiaRequests pela mesma guarda da rota: ReviewProposalsAccess e
// ProcessManagementAccess). Com um só separador possível não se desenha nada:
// a página fica exatamente como era.
export function reviewTabsAccess(pageProps) {
    const access = pageProps?.routeAccess ?? {};

    return {
        insurance: access.reviewProposals === true,
        credit: access.processes === true,
    };
}

// O separador «Crédito» vai para onde o cartão «Processos de Crédito» levava
// (o quadro, /processos) mas por `creditRoute`: o estreitamento LF-1374 que o
// URL atual traga (consultant_id(s), team_roots, scope, network_role)
// sobrevive ao clique, como em qualquer outra navegação do quadro. Os filtros
// da revisão de seguros (user_id, status_id, datas, search) NÃO passam para o
// crédito nem vice-versa: as duas listas não têm as mesmas chaves nem o mesmo
// significado (user_id = criador da proposta; consultant_id = criador OU
// responsável do processo), e traduzir uma na outra mostraria outro conjunto
// com o mesmo nome. O separador «Seguros» abre a revisão como o cartão abria.
const TABS = [
    { key: "insurance", label: "Seguros", href: () => route("proposal.review") },
    { key: "credit", label: "Crédito", href: () => creditRoute("processes") },
];

export default function ReviewTabs({ current }) {
    const access = reviewTabsAccess(usePage().props);
    if (!access.insurance || !access.credit) {
        return null;
    }

    return (
        <nav aria-label="Rever" className="mb-6 flex gap-6 border-b border-neutral-200">
            {TABS.map((tab) => {
                const active = tab.key === current;

                return (
                    <Link
                        key={tab.key}
                        href={tab.href()}
                        aria-current={active ? "page" : undefined}
                        className={`-mb-px pb-2 text-sm font-bold uppercase border-b-2 transition-colors ${
                            active
                                ? "border-primary text-primary"
                                : "border-transparent text-neutral-600 hover:text-primary"
                        }`}
                    >
                        {tab.label}
                    </Link>
                );
            })}
        </nav>
    );
}
