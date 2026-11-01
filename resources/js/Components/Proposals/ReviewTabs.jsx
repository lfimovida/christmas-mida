import { Link, usePage } from "@inertiajs/react";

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

const TABS = [
    { key: "insurance", label: "Seguros", routeName: "proposal.review" },
    { key: "credit", label: "Crédito", routeName: "processes" },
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
                        href={route(tab.routeName)}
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
