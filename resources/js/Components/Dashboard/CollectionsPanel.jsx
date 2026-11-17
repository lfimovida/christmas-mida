import React from "react";
import { Link } from "@inertiajs/react";
import { FaExclamationTriangle, FaTimes, FaSyncAlt } from "react-icons/fa";
import InfoTip from "@/Components/InfoTip";
import { formatMoneyPt, formatCountPt, pluralise } from "@/lib/formatPt";

/**
 * "Cobranças" tab for commercial roles (Consultant / DE / DDJ) — XD screen 39.
 *
 * Every figure comes from the Real Vida snapshot through AtRiskPolicyService,
 * with the same scope as the Apólices em Risco page; every click lands on that
 * page, opened on the matching card. The section designs are borrowed from the
 * credit-processes page (Pages/ProcessManagement/Index.jsx) so the two screens
 * read as one family: priority funnel cards, stage circles, completed cards.
 */

// Same order and wording as the Real Vida dashboard / Apólices em Risco page.
const SUMMARY_ORDER = ["in_collection", "overdue", "pending_cancellation", "paid", "cancelled"];

/** Short pill titles (the RVS labels are sentence-long; the XD uses these). */
const SUMMARY_TITLES = {
    in_collection: "Em cobrança",
    overdue: "Atraso de Pagamento",
    pending_cancellation: "Processo de Anulação",
    paid: "Cobrados",
    cancelled: "Anulados",
};

// The collection journey, in lifecycle order (XD wording — "Aviso de Anulação"
// is the same report the summary calls "Processo de Anulação"). The last step
// is "Cobrados" where the XD drew "Recuperada": a recovery cannot be derived
// from the snapshot (each sync replaces it whole, keeping no history), so the
// journey ends on the outcome the data does know — the receipts collected.
const STAGES = [
    { card: "in_collection", label: "Em cobrança" },
    { card: "overdue", label: "Atraso de Pagamento" },
    { card: "pending_cancellation", label: "Aviso de Anulação" },
    { card: "cancelled", label: "Apólice Cancelada" },
    { card: "paid", label: "Cobrados" },
];

// Priority buckets over days_overdue (worst receipt per policy), 30-day steps.
// Colours from the XD; the funnel icon fades from the top as urgency drops,
// like the priority icons on the processes page.
const PRIORITIES = [
    { key: "very_high", label: "Muito Alta", bg: "bg-red-500", faded: 0 },
    { key: "high", label: "Alta", bg: "bg-orange-500", faded: 1 },
    { key: "medium", label: "Média", bg: "bg-amber-400", faded: 2 },
    { key: "low", label: "Baixa", bg: "bg-green-600", faded: 3 },
];

// The ⓘ texts of this tab (LF-1390). Every figure is a slice of the same
// Real Vida snapshot, so the common ground is stated once and each card adds
// only what makes it different.
//
// LF-1391 — the scope is NOT the same for everyone. This one component serves
// the consultant, the Diretor de Equipa, o DDJ, a Gestora de Crédito and the
// company-wide roles, and AtRiskPolicyService::scopeFor gives each of them a
// different book: a consultant only their own, a director their whole
// structure (on dev: 150 apólices over 8 books for a DE, 146 over 10 for o
// DDJ), o CEO / Financeira everything. The sentence used to be hard-coded to
// the consultant's case, so on a director's screen sixteen tooltips made a
// claim the number underneath them did not honour. It now comes from the
// server (`resultados.scope_label`), which words it from the very ids the
// counters were built with.
const DEFAULT_SCOPE_LABEL = "só das apólices de que és consultor";

const snapshotNote = (whose) =>
    `Dados do último sincronismo da carteira Real Vida (não da plataforma), ${whose}. Sem período: cada sincronismo substitui os dados anteriores, por isso é sempre a posição atual.`;

const ROWS_NOTE =
    "Apólices = apólices distintas com recibos neste relatório; Recibos = número de recibos; Valor = soma do prémio total desses recibos.";

const summaryHints = (snapshot) => ({
    in_collection: `Relatório RVS «Apólices com recibos em cobrança» — recibos emitidos e ainda por cobrar, dentro do prazo. ${ROWS_NOTE} ${snapshot}`,
    overdue: `Relatório RVS «Apólices com atraso de pagamento» — recibos vencidos e não pagos. ${ROWS_NOTE} ${snapshot}`,
    pending_cancellation: `Relatório RVS «Apólices em processo de anulação» — recibos cujo atraso já desencadeou o aviso de anulação. ${ROWS_NOTE} ${snapshot}`,
    paid: `Relatório RVS «Recibos cobrados». ${ROWS_NOTE} ${snapshot}`,
    cancelled: `Relatório RVS «Recibos anulados». ${ROWS_NOTE} ${snapshot}`,
});

const sectionHints = (snapshot) => ({
    resumo: `Os cinco relatórios da carteira Real Vida, um quadro por relatório. ${ROWS_NOTE} ${snapshot}`,
    prioridade:
        `Apólices do relatório «Atraso de pagamento», classificadas pelo recibo mais atrasado de cada uma. Baixa: 1–30 dias · Média: 31–60 · Alta: 61–90 · Muito Alta: mais de 90. Só este relatório tem dias de atraso; os outros não entram. ${snapshot}`,
    etapa:
        `O número de apólices de cada quadro do Resumo, pela ordem do ciclo de cobrança. Não é um funil: a mesma apólice pode estar em mais do que uma etapa e não há histórico entre sincronismos — «Recuperadas» não existe nos dados por isso. ${snapshot}`,
    concluidas:
        "Atalhos para as listas «Atraso de pagamento» e «Recibos anulados» da página Apólices em Risco — não mostram número; os valores estão no Resumo.",
});

const stageHints = (snapshot) => ({
    in_collection: `Apólices com recibos em cobrança (o mesmo número do Resumo). ${snapshot}`,
    overdue: `Apólices com recibos vencidos e não pagos (o mesmo número do Resumo). ${snapshot}`,
    pending_cancellation: `Apólices com aviso de anulação por falta de pagamento (o mesmo número do Resumo, onde se chama «Processo de Anulação»). ${snapshot}`,
    cancelled: `Apólices com recibos anulados (o mesmo número do Resumo). ${snapshot}`,
    paid: `Apólices com recibos cobrados (o mesmo número do Resumo). Fecha o ciclo no lugar de «Recuperadas», que os dados não permitem calcular. ${snapshot}`,
});

const PRIORITY_RANGES = {
    very_high: "mais de 90 dias de atraso",
    high: "61 a 90 dias de atraso",
    medium: "31 a 60 dias de atraso",
    low: "1 a 30 dias de atraso",
};

const priorityHints = (snapshot) =>
    Object.fromEntries(Object.entries(PRIORITY_RANGES).map(([key, range]) => [
        key,
        `Apólices do relatório «Atraso de pagamento» cujo recibo mais atrasado tem ${range}. Cada apólice conta numa só prioridade. ${snapshot}`,
    ]));

const CONCLUDED_HINTS = {
    overdue: "Abre a lista «Atraso de pagamento» da página Apólices em Risco. O número está no quadro «Atraso de Pagamento» do Resumo.",
    cancelled: "Abre a lista «Recibos anulados» da página Apólices em Risco. O número está no quadro «Anulados» do Resumo.",
};

/** The ⓘ every card of this tab carries, next to its label. */
function CardTip({ name, children }) {
    return (
        <InfoTip
            label={`O que conta em "${name}"`}
            className="text-neutral-600 hover:text-accent-ink transition-colors flex-shrink-0"
            contentClassName="text-left font-normal normal-case"
        >
            {children}
        </InfoTip>
    );
}

const fmtMoney = (v) => formatMoneyPt(Number(v) || 0);

const fmtNumber = (v) => formatCountPt(Number(v) || 0);

const fmtDateTime = (d) => {
    if (!d) return null;
    try {
        return new Date(d).toLocaleString("pt-PT", {
            day: "2-digit", month: "2-digit", year: "numeric", hour: "2-digit", minute: "2-digit",
        });
    } catch {
        return d;
    }
};

const atRiskUrl = (card) => route("reminders.at-risk", { card });

function SectionTitle({ children, hint }) {
    return (
        <span className="text-accent-ink text-base lg:text-2xl font-bold uppercase text-center inline-flex items-center gap-2">
            {children}
            {hint && (
                <InfoTip
                    label={`Como funciona "${children}"`}
                    size={14}
                    className="text-neutral-600 hover:text-accent-ink transition-colors flex-shrink-0"
                    contentClassName="normal-case font-normal text-left"
                >
                    {hint}
                </InfoTip>
            )}
        </span>
    );
}

/** One RESUMO quadro: gold pill title + Apólices / Recibos / Valor rows. */
function SummaryCard({ card, data, hint }) {
    const name = `Resumo · ${SUMMARY_TITLES[card]}`;

    // The ⓘ sits BESIDE the link, not inside it: a button nested in an anchor
    // is invalid HTML and a tap on it would navigate. Two links to the same
    // list; the second is taken out of the tab order so the card is one stop.
    return (
        <div className="flex flex-col items-center gap-3 w-full max-w-[220px] group" data-dashboard-card={name}>
            <span className="inline-flex items-center gap-1.5">
                <Link
                    href={atRiskUrl(card)}
                    className="bg-accent text-accent-foreground text-sm font-bold rounded-full px-5 py-2 text-center whitespace-nowrap group-hover:shadow-lg transition-shadow"
                    aria-label={`${SUMMARY_TITLES[card]} — abrir a lista`}
                >
                    {SUMMARY_TITLES[card]}
                </Link>
                <CardTip name={name}>{hint}</CardTip>
            </span>
            <Link href={atRiskUrl(card)} tabIndex={-1} aria-hidden="true" className="w-full">
            <dl className="w-full flex flex-col gap-2 text-sm">
                {[
                    ["Apólices", fmtNumber(data?.policies ?? 0)],
                    ["Recibos", fmtNumber(data?.receipts ?? 0)],
                    ["Valor", fmtMoney(data?.amount ?? 0)],
                ].map(([label, value]) => (
                    <div key={label} className="flex items-center justify-between gap-3">
                        <dt className="text-neutral-700">{label}</dt>
                        <dd className="bg-neutral-50 rounded-full px-3 py-0.5 font-semibold text-black min-w-[72px] text-center">
                            {value}
                        </dd>
                    </div>
                ))}
            </dl>
            </Link>
        </div>
    );
}

/** Funnel icon: 4 tapering bars, the top `faded` ones at half opacity. */
function PriorityFunnel({ faded }) {
    const widths = ["w-16", "w-14", "w-12", "w-10"];
    return (
        <div className="flex flex-col items-center justify-center space-y-1.5">
            {widths.map((width, i) => (
                <div key={i} className={`${width} h-3 rounded-lg ${i < faded ? "bg-white/50" : "bg-white"}`}></div>
            ))}
        </div>
    );
}

/** Coloured priority card — the processes PriorityCard with the XD palette. */
function PriorityCard({ priorityKey, label, bg, faded, count, hint }) {
    const name = `Prioridade ${label}`;

    return (
        <div className="flex flex-col items-center w-full" data-dashboard-card={name}>
            <Link
                href={route("reminders.at-risk", { card: "overdue", priority: priorityKey })}
                className={`${bg} rounded-2xl sm:rounded-2xl shadow-sm w-full aspect-square max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px] flex flex-col items-center justify-center cursor-pointer hover:shadow-lg transition-shadow`}
                aria-label={`Prioridade ${label}: ${pluralise(count, "apólice", "apólices", { format: fmtNumber })} em atraso`}
            >
                <PriorityFunnel faded={faded} />
            </Link>
            <span className="mt-3 sm:mt-4 inline-flex items-center gap-1 text-black font-normal text-center text-xs sm:text-sm">
                {label}
                <CardTip name={name}>{hint}</CardTip>
            </span>
            <span className="text-neutral-700 text-center text-xs">{pluralise(count, "apólice", "apólices", { format: fmtNumber })}</span>
        </div>
    );
}

/** Journey step — the processes Stage circle: count inside, label below. */
function StageCircle({ card, label, count, hint }) {
    const name = `Etapa · ${label}`;

    return (
        <div className="flex flex-col items-center" data-dashboard-card={name}>
            <Link
                href={atRiskUrl(card)}
                className="bg-accent rounded-full w-16 h-16 sm:w-20 sm:h-20 md:w-24 md:h-24 flex items-center justify-center shadow-sm cursor-pointer hover:scale-105 transition-transform flex-shrink-0"
                aria-label={`${label}: ${pluralise(count, "apólice", "apólices", { format: fmtNumber })}`}
            >
                <span className="text-accent-foreground font-bold text-lg sm:text-xl md:text-2xl">{fmtNumber(count)}</span>
            </Link>
            <span className="mt-3 inline-flex items-center justify-center gap-1 text-black font-normal text-center text-xs sm:text-sm max-w-[120px] sm:max-w-[140px] md:max-w-[160px] leading-tight">
                {label}
                <CardTip name={name}>{hint}</CardTip>
            </span>
        </div>
    );
}

/** Concluded-state card — the processes CompletedCard: white square + icon. */
function ConcludedCard({ card, label, Icon, iconClass }) {
    const name = `Concluídas · ${label}`;

    return (
        <div className="flex flex-col items-center w-full" data-dashboard-card={name}>
            <Link
                href={atRiskUrl(card)}
                className="bg-white rounded-2xl sm:rounded-2xl shadow-sm w-full aspect-square max-w-[140px] sm:max-w-[160px] md:max-w-[180px] lg:max-w-[192px] flex flex-col items-center justify-center cursor-pointer hover:shadow-lg transition-shadow"
                aria-label={`${label} — abrir a lista`}
            >
                <Icon className={`w-10 h-10 sm:w-12 sm:h-12 ${iconClass}`} />
            </Link>
            <span className="mt-3 sm:mt-4 inline-flex items-center gap-1 text-black font-normal text-center text-xs sm:text-sm">
                {label}
                <CardTip name={name}>{CONCLUDED_HINTS[card]}</CardTip>
            </span>
        </div>
    );
}

export default function CollectionsPanel({ resultados }) {
    const cards = resultados?.cards || {};
    const priorities = resultados?.priorities || {};
    const lastSync = fmtDateTime(resultados?.last_sync);
    const canSync = Boolean(resultados?.can_sync);

    // Whose books these figures cover, in the server's words — it is the only
    // part of the tab that changes with the viewer's role, and every ⓘ on the
    // page has to carry it (LF-1391). Falls back to the consultant's scope,
    // which is what the payload meant before it said so.
    const SNAPSHOT_NOTE = snapshotNote(resultados?.scope_label || DEFAULT_SCOPE_LABEL);
    const SUMMARY_HINTS = summaryHints(SNAPSHOT_NOTE);
    const SECTION_HINTS = sectionHints(SNAPSHOT_NOTE);
    const STAGE_HINTS = stageHints(SNAPSHOT_NOTE);
    const PRIORITY_HINTS = priorityHints(SNAPSHOT_NOTE);

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-2xl rounded-tr-none flex flex-col space-y-10 sm:space-y-12">
            {/* Freshness + sync shortcut, top-right like the Apólices em Risco
                header — it is the first thing whoever doubts the numbers looks
                for. The button only goes to CEO/FinancialDirector (rvs.sync). */}
            {(lastSync || canSync || resultados?.scope_label) && (
                <div className="flex flex-wrap items-center justify-end gap-3 -mb-4 sm:-mb-6">
                    {lastSync && (
                        <p className="text-xs text-neutral-600">
                            Atualizado a <span className="font-semibold text-neutral-800">{lastSync}</span> · dados da carteira Real Vida
                        </p>
                    )}
                    {/* Whose book, on screen and not only in the ⓘ — a Diretor
                        de Equipa reading "Em cobrança 150" over his own 83
                        apólices needs to know the other 67 are his team's
                        before he goes looking for a bug (LF-1391). Omitted for
                        the consultant, where there is only one possible answer
                        and the line would be noise. */}
                    {resultados?.scope_label && resultados.scope_label !== DEFAULT_SCOPE_LABEL && (
                        <p className="text-xs text-neutral-600">
                            · números {resultados.scope_label}
                        </p>
                    )}
                    {canSync && (
                        <Link
                            href={route("rvs.sync")}
                            className="inline-flex items-center gap-2 bg-accent text-accent-foreground px-3 py-1.5 rounded-lg text-xs font-bold hover:bg-accent/90 transition-colors"
                        >
                            <FaSyncAlt className="w-3 h-3" />
                            Sincronizar dados
                        </Link>
                    )}
                </div>
            )}

            {/* RESUMO — the five RVS cards, 3 + 2 like the XD. */}
            <section className="flex flex-col items-center gap-6 sm:gap-8">
                <SectionTitle hint={SECTION_HINTS.resumo}>Resumo</SectionTitle>
                {/* md, not sm: right at 640px three pill titles side by side
                    leave no visible gutter between them — the band up to 768px
                    reads better stacked. */}
                <div className="w-full max-w-3xl grid grid-cols-1 md:grid-cols-3 gap-6 justify-items-center">
                    {SUMMARY_ORDER.slice(0, 3).map((card) => (
                        <SummaryCard key={card} card={card} data={cards[card]} hint={SUMMARY_HINTS[card]} />
                    ))}
                </div>
                <div className="w-full max-w-3xl grid grid-cols-1 md:grid-cols-2 gap-6 justify-items-center md:px-24">
                    {SUMMARY_ORDER.slice(3).map((card) => (
                        <SummaryCard key={card} card={card} data={cards[card]} hint={SUMMARY_HINTS[card]} />
                    ))}
                </div>
            </section>

            {/* POR PRIORIDADE — how late the overdue policies are. */}
            <section className="flex flex-col items-center gap-6 sm:gap-8">
                <SectionTitle hint={SECTION_HINTS.prioridade}>
                    Por Prioridade
                </SectionTitle>
                <div className="w-full max-w-4xl grid grid-cols-2 md:grid-cols-4 gap-3 sm:gap-4 md:gap-6 lg:gap-8 justify-items-center">
                    {PRIORITIES.map(({ key, label, bg, faded }) => (
                        <PriorityCard key={key} priorityKey={key} label={label} bg={bg} faded={faded} count={priorities[key] ?? 0} hint={PRIORITY_HINTS[key]} />
                    ))}
                </div>
            </section>

            {/* POR ETAPA — the collection journey, one circle per report. */}
            <section className="flex flex-col items-center gap-6 sm:gap-8">
                <SectionTitle hint={SECTION_HINTS.etapa}>Por Etapa</SectionTitle>
                <div className="w-full flex flex-wrap justify-between items-start gap-2 sm:gap-4 md:gap-6 px-2 sm:px-4">
                    {STAGES.map(({ card, label }) => (
                        <div key={card} className="flex-1 min-w-[100px] sm:min-w-[120px] md:min-w-[140px] flex justify-center">
                            <StageCircle card={card} label={label} count={cards[card]?.policies ?? 0} hint={STAGE_HINTS[card]} />
                        </div>
                    ))}
                </div>
            </section>

            {/* CONCLUÍDAS — terminal states. "Recuperadas" (XD) is left out on
                purpose: the snapshot is replaced whole on every sync, so
                "was overdue and then paid" does not exist in the data yet. */}
            <section className="flex flex-col items-center gap-6 sm:gap-8">
                <SectionTitle hint={SECTION_HINTS.concluidas}>Concluídas ou em Fase de Conclusão</SectionTitle>
                <div className="w-full max-w-xl grid grid-cols-2 gap-3 sm:gap-4 md:gap-6 justify-items-center">
                    <ConcludedCard card="overdue" label="Em atraso" Icon={FaExclamationTriangle} iconClass="text-warning" />
                    <ConcludedCard card="cancelled" label="Canceladas" Icon={FaTimes} iconClass="text-primary" />
                </div>
            </section>

        </div>
    );
}
