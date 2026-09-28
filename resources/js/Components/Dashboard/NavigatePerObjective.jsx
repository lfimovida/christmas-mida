import { usePage } from "@inertiajs/react";
import CardObjective from "./CardObjective";

// Frontend half of the feature catalog: key → how to draw the card. The keys
// must match app/Services/FeatureUsage/FeatureCatalog.php, which holds the
// backend half (key → route name, for counting visits). A key returned by the
// server but missing here is skipped, so the two sides may drift one release
// apart without breaking cards.
const CATALOG = {
    simulate: { title: "Simular", href: () => route("simulate") },
    simulations: { title: "Ver Simulações", href: () => route("simulations.index") },
    "proposal-review": { title: "Propostas", href: () => route("proposal.review") },
    processes: { title: "Processos de Crédito", href: () => route("processes") },
    "real-estate-processes": { title: "Processos de Imobiliário", href: () => route("real-estate.processes") },
    leads: { title: "Estatísticas de leads", href: () => route("dashboard.leads") },
    "leads-crm": { title: "Centro de Leads", href: () => route("leads.index") },
    charges: { title: "Cobranças", href: () => route("dashboard.charges") },
    "at-risk": { title: "Apólices em Risco", href: () => route("reminders.at-risk") },
    anniversaries: { title: "Aniversários", href: () => route("reminders.anniversaries") },
    // LF-100369 G7 — «Calendário» saiu: a página só diz «em breve».
    documents: { title: "Documentos", href: () => route("documents") },
    ranking: { title: "Ranking Nacional", href: () => route("ranking.index") },
    staff: { title: "Equipa", href: () => route("staff") },
    performance: { title: "Avaliação de Performance", href: () => route("performance.analysis.personal") },
    commissions: { title: "Comissões", href: () => route("comissoes") },
    "internal-payments": { title: "Pagamentos Internos", href: () => route("payments.internal") },
    wallets: { title: "Carteiras", href: () => route("dashboard.wallets") },
};

// Catalog keys whose page some viewers may not open, and the routeAccess entry
// that says so. A card is skipped only on an explicit false from the server
// (e.g. the Coordenador Nacional — NationalCoordinatorBlockedRoutes).
const ACCESS_KEY = {
    "proposal-review": "reviewProposals",
    calendar: "calendar",
    documents: "documents",
    ranking: "ranking",
    leads: "dashboardLeads",
    // LF-100197 — só a audiência do `role:` de payments.internal abre a página.
    "internal-payments": "paymentsInternal",
};

// Catalog keys whose audience is narrower than the route (a product decision,
// not authorization), and the homepageNavigation entry that holds it. «Leads
// (CRM)» follows the «Centro de Leads» card: the 17/09/2026 decision takes it
// away from the credit, marketing and academy profiles (LF-100271).
const AUDIENCE_KEY = {
    "leads-crm": "leadCentre",
};

/** Total card slots per section: fixed ones + earned-by-use ones. */
const SLOTS = 6;

/**
 * "Navegar por objetivo" — client request (11 Aug): the cards should be the
 * features the user actually uses. Composition of the 6 slots:
 *
 *   fixed     — pinned by the section, never move (its 2–3 core actions);
 *   earned    — the user's most-visited features (objectiveShortcuts shared
 *               prop: 90-day window, frozen per day, same list on every tab
 *               because they are a property of the PERSON, not the section);
 *   defaults  — fill whatever the history can't yet, so day one looks exactly
 *               like the hand-written list this replaced.
 *
 * Fixed slots always come first and the order within each group is stable —
 * only the composition changes (at most once a day), never the arrangement,
 * so muscle memory survives.
 */
export default function NavigatePerObjective({ fixed = [], defaults = [], centerTitle = false }) {
    const { objectiveShortcuts: shortcuts, routeAccess, homepageNavigation } = usePage().props;
    const available = (key) => CATALOG[key]
        && routeAccess?.[ACCESS_KEY[key]] !== false
        && homepageNavigation?.[AUDIENCE_KEY[key]] !== false;

    const chosen = fixed.filter(available);
    for (const key of [...(shortcuts ?? []), ...defaults]) {
        if (chosen.length >= SLOTS) break;
        if (!chosen.includes(key) && available(key)) chosen.push(key);
    }

    const cards = chosen.map((key) => ({ key, title: CATALOG[key].title, route: CATALOG[key].href() }));

    return (
        <div className="flex flex-col gap-y-3 sm:gap-y-5">
            {/* centerTitle keeps the Pessoal tab looking exactly as validated;
                the half-width placements (Equipa, Marketing) stay left-aligned. */}
            <span className={`text-primary font-black text-lg sm:text-xl${centerTitle ? " text-center" : ""}`}>
                Navegar por objetivo
            </span>

            <div className="bg-primary-light rounded-2xl w-full p-3 sm:p-5">
                {/* Mobile: Grid layout (columns) */}
                <div className="grid grid-cols-2 sm:hidden gap-2">
                    {cards.map((card) => (
                        <CardObjective key={card.key} title={card.title} route={card.route} />
                    ))}
                </div>

                {/* Desktop: one row. The old "<< Mais" label is gone — the
                    section is capped at SLOTS cards, so there was never more
                    to scroll to. justify-between spreads the fixed-width cards
                    evenly across the full row (no dead space trailing the last
                    card); when the row is too narrow it overflows into a
                    scroll, where gap-2 becomes the minimum spacing. */}
                <div className="hidden sm:flex items-center justify-between gap-2 overflow-x-auto h-28">
                    {cards.map((card) => (
                        <CardObjective key={card.key} title={card.title} route={card.route} />
                    ))}
                </div>
            </div>
        </div>
    );
}
