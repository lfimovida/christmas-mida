import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router, usePage } from "@inertiajs/react";
import { useState } from "react";
import Modal from "@/Components/Modal";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/Components/ui/tabs";
import RankingList from "@/Components/Ranking/RankingList";
import UserAvatar from "@/Components/UserAvatar";
import SegmentedToggle from "@/Components/Dashboard/SegmentedToggle";
import { IoShieldCheckmark, IoCard, IoPeople, IoPerson } from "react-icons/io5";

// Same icons the Leads tab uses for the same two sectors.
const SECTORS = [
    { value: "insurances", label: "Seguros", unit: "API", Icon: IoShieldCheckmark },
    { value: "fundings", label: "Crédito", unit: "€", Icon: IoCard },
];

const MONTHS = [
    "Janeiro", "Fevereiro", "Março", "Abril", "Maio", "Junho",
    "Julho", "Agosto", "Setembro", "Outubro", "Novembro", "Dezembro",
];

const TABS = [
    { value: "ddj", label: "DDJ", hint: "Diretores de Distrito Júnior" },
    { value: "de", label: "DE", hint: "Diretores de Equipa" },
    { value: "consultores", label: "Consultores", hint: "Consultores" },
];

// Which production a director is ranked on. Consultores are never rolled up, so
// for them the two are the same list and the control is not offered.
//
// Same words and same icons as the Equipa tab's switch on the dashboard. This
// used to read "Estrutura / Individual" — the same axis under a second name, on
// the page the dashboard's Top 3 links straight into, so following that link
// changed half the vocabulary mid-journey. The URL values are unchanged: they
// are a backend contract and appear in links already in the wild.
//
// "Com equipa" SOMA a produção do próprio à da estrutura — subtreeSum() arranca
// a travessia na própria raiz. Dizer só "a produção de toda a sua estrutura"
// deixava passar que o número do diretor está lá dentro: quem visse 914,34 em
// Individual e 3.306,52 em Com equipa podia concluir que o segundo era só a
// equipa (2.392,18). A dashboard já dizia "inclui TAMBÉM"; isto alinha o ranking.
const BASES = [
    { value: "estrutura", label: "Com equipa", Icon: IoPeople, title: "A produção do diretor mais a de toda a estrutura abaixo dele" },
    { value: "individual", label: "Individual", Icon: IoPerson, title: "Só o que o diretor vendeu ele próprio" },
];

const formatValue = (value, unit) => {
    const n = Number(value || 0).toLocaleString("de-DE", {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
    return unit === "€" ? `${n} €` : `${n} ${unit}`;
};

// Native <select> with an explicit chevron (see original for rationale).
const SELECT_CLASS =
    "appearance-none rounded-lg border border-neutral-200 bg-white text-sm pl-3 pr-8 py-1.5 bg-no-repeat focus:outline-none focus:ring-2 focus:ring-accent";
const SELECT_STYLE = {
    backgroundImage:
        "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='m6 8 4 4 4-4'/%3E%3C/svg%3E\")",
    backgroundPosition: "right 0.5rem center",
    backgroundSize: "1rem",
};

const RANK_BADGE = {
    1: "bg-amber-400 text-white",
    2: "bg-neutral-200 text-neutral-900",
    3: "bg-orange-300 text-white",
};

export default function RankingIndex({ general = {}, history = null, allowedTabs = ["ddj", "de", "consultores"], viewer = {}, filters = {}, years = [] }) {
    const { auth } = usePage().props;
    // Cada viewer só vê os tabs do seu nível de cargo e abaixo (ex.: um DE não vê
    // o tab DDJ). O backend já só envia os dados dos tabs permitidos.
    const visibleTabs = TABS.filter((t) => allowedTabs.includes(t.value));
    // filters.tab is set when arriving from the dashboard Top 3, so the ranking
    // opens on the same role tab the viewer was just looking at.
    const [activeTab, setActiveTab] = useState(
        filters.tab
            ?? (allowedTabs.includes("consultores") ? "consultores" : (visibleTabs[0]?.value ?? "consultores"))
    );
    // Which production directors are ranked on. Server-side, so it round-trips
    // rather than living in local state — and it arrives set to "individual"
    // when the link came from the dashboard's Pessoal Top 3, which ranks the
    // viewer on their own sales. Only offered when a director tab is visible.
    const basis = filters.basis === "individual" ? "individual" : "estrutura";
    const canChooseBasis = !!filters.basisAvailable;
    // ...and hidden on the Consultores tab: consultants are never rolled up, so
    // there the control would sit next to a list it cannot reorder.
    const showBasis = canChooseBasis && activeTab !== "consultores";
    const [loading, setLoading] = useState(false);
    const [historyOpen, setHistoryOpen] = useState(false);
    const [historyLoading, setHistoryLoading] = useState(false);

    const sector = filters.sector ?? "insurances";
    const year = filters.year ?? new Date().getFullYear();
    const month = filters.month ?? "";
    const hideValues = !!filters.hideValues;

    const unit = SECTORS.find((s) => s.value === sector)?.unit ?? "€";
    const sectorLabel = sector === "fundings" ? "crédito" : "seguros";

    const rankings = general;

    // null when the viewer produced nothing in the period — buildRanking() drops
    // everyone at zero, so there is no row and no position to show.
    const viewerRank = viewer?.row?.rank ?? null;

    const reload = (next) => {
        router.get(
            route("ranking.index"),
            { sector, year, month: month === null ? "" : month, basis, ...next },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: ["general", "viewer", "filters"],
                onStart: () => setLoading(true),
                onFinish: () => setLoading(false),
            }
        );
    };

    const openHistory = () => {
        setHistoryOpen(true);
        router.get(
            route("ranking.index"),
            { sector, year, month: month === null ? "" : month, basis, history: 1 },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: ["history"],
                onStart: () => setHistoryLoading(true),
                onFinish: () => setHistoryLoading(false),
            }
        );
    };

    const periodLabel = month ? `${MONTHS[Number(month) - 1]} ${year}` : `Ano de ${year}`;
    const tabLabel = TABS.find((t) => t.value === activeTab)?.label ?? "";
    // Taken from BASES so the pill, the history modal and any future reader of
    // the basis cannot drift into different words for the same state.
    const basisOption = BASES.find((b) => b.value === basis) ?? BASES[0];
    const basisLabel = basisOption.label;
    const BasisIcon = basisOption.Icon;

    return (
        <AuthenticatedLayout user={auth?.user}>
            <Head title="Ranking Nacional" />

            <div className="max-w-5xl mx-auto px-3 sm:px-6 py-6">
                {/* Header. The title is fixed again: it used to swing between
                    "Ranking Nacional" and "A minha equipa" because a filter
                    underneath changed what the page was. A filter that forces the
                    title to change is not a filter — that mode is gone. */}
                <div className="mb-6 flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                    <div className="min-w-0">
                        <h1 className="text-2xl sm:text-3xl font-black text-primary">Ranking Nacional</h1>
                        <p className="text-sm text-neutral-600 mt-1">
                            Produção de {sectorLabel} · {periodLabel} · Top 3
                        </p>
                    </div>

                    {/* Not a tab. It opens the last 12 months in a dialog, and
                        sitting in the tab row it read as another peer to switch
                        to. */}
                    <button
                        onClick={openHistory}
                        className="text-sm font-medium text-accent-ink hover:underline whitespace-nowrap shrink-0"
                    >
                        Meses anteriores »
                    </button>
                </div>

                {/* Filters: sector + period. Two controls, and the same two for
                    every role — what used to grow with the hierarchy now hangs
                    off the list instead (see the basis control below). */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-4">
                    {/* Sector toggle */}
                    <SegmentedToggle
                        options={SECTORS}
                        value={sector}
                        onChange={(v) => reload({ sector: v })}
                        keepLabels
                    />

                    {/* One period control, not two. Month and year were separate
                        dropdowns for a single idea, and "Ano inteiro" was hidden
                        inside the month one — a mode you could only find by
                        opening a list of months. */}
                    <select
                        value={month === null || month === "" ? `y-${year}` : `m-${year}-${month}`}
                        onChange={(e) => {
                            const [kind, y, m] = e.target.value.split("-");
                            reload({ year: y, month: kind === "y" ? "" : m });
                        }}
                        className={SELECT_CLASS}
                        style={SELECT_STYLE}
                        aria-label="Período"
                    >
                        {years.map((y) => (
                            <optgroup key={y} label={String(y)}>
                                <option value={`y-${y}`}>Ano inteiro de {y}</option>
                                {MONTHS.map((m, i) => (
                                    <option key={`${y}-${i + 1}`} value={`m-${y}-${i + 1}`}>
                                        {m} {y}
                                    </option>
                                ))}
                            </optgroup>
                        ))}
                    </select>
                </div>

                {/* The role tabs ARE the page's navigation, so they come first and
                    look like tabs. Beside them, the one filter that applies to
                    every tab alike. */}
                <Tabs value={activeTab} onValueChange={setActiveTab}>
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <TabsList className="w-full sm:w-auto flex flex-wrap sm:inline-flex">
                            {visibleTabs.map((t) => (
                                <TabsTrigger key={t.value} value={t.value} title={t.hint}>
                                    {t.label}
                                </TabsTrigger>
                            ))}
                        </TabsList>
                    </div>

                    {visibleTabs.map((t) => (
                        <TabsContent key={t.value} value={t.value} className="mt-4">
                            {/* Belongs to the list, not to the page: it reorders
                                what is on screen and nothing else. Up in the filter
                                bar it appeared on the director tabs and vanished on
                                Consultores, so the bar changed shape as you moved
                                between tabs — and it grew the bar for exactly the
                                senior roles who already had the most controls. */}
                            {showBasis && (
                                <div className="mb-3 flex flex-wrap items-center gap-x-3 gap-y-1">
                                    <SegmentedToggle
                                        label="Ordenar por"
                                        options={BASES}
                                        value={basis}
                                        onChange={(v) => reload({ basis: v })}
                                        hintLabel="Como os diretores são ordenados"
                                        hint="Individual — conta só o que o diretor vendeu. Com equipa — soma a isso a produção de toda a estrutura abaixo dele. Os consultores contam sempre só a própria."
                                        keepLabels
                                    />
                                    {/* "Com equipa" is the default and the ⓘ covers
                                        it. "Individual" is worth a line: it is the
                                        state a dashboard link puts the page in, so
                                        the reader did not choose it. */}
                                    {basis === "individual" && (
                                        <span className="text-xs text-neutral-600">
                                            A mesma base do Top 3 da tua dashboard.
                                        </span>
                                    )}
                                </div>
                            )}
                            <div className={loading ? "opacity-50 transition-opacity pointer-events-none" : "transition-opacity"}>
                                <RankingList
                                    key={`${sector}-${year}-${month}`}
                                    items={rankings[t.value] || []}
                                    unit={unit}
                                    hideValues={hideValues}
                                    viewerId={auth?.user?.id}
                                />

                                {/* "Where am I" — the question most people open a
                                    ranking for, and the one this page could not
                                    answer: it is capped at three and so is the
                                    history. Only on the viewer's own role tab;
                                    they appear in no other.

                                    Skipped entirely when the list is empty: the
                                    list's own "Sem produção registada neste
                                    período" already covers it, and saying it
                                    twice in two wordings reads as two different
                                    facts. */}
                                {viewer?.tab === t.value && (rankings[t.value] || []).length > 0 && (
                                    viewerRank === null ? (
                                        <p className="mt-4 text-sm text-neutral-600">
                                            Ainda não tens produção registada neste período.
                                        </p>
                                    ) : viewerRank > 3 ? (
                                        <div className="mt-4 pt-4 border-t border-dashed border-neutral-200">
                                            <RankingList
                                                items={[viewer.row]}
                                                unit={unit}
                                                hideValues={hideValues}
                                                viewerId={auth?.user?.id}
                                            />
                                        </div>
                                    ) : null
                                )}
                            </div>
                        </TabsContent>
                    ))}
                </Tabs>
            </div>

            {/* History modal (Top 3 of the previous 12 months) */}
            {/* Modal partilhado (LF-100369 B4) */}
            <Modal
                show={historyOpen}
                onClose={() => setHistoryOpen(false)}
                maxWidth="2xl"
                labelledBy="ranking-history-title"
                panelClassName="mb-0"
            >
                        <div className="flex items-center justify-between border-b border-neutral-200 px-5 py-4">
                            <div>
                                <h2 id="ranking-history-title" className="text-lg font-black text-primary">Histórico de Rankings</h2>
                                <p className="text-xs text-neutral-600 mt-0.5">
                                    Top 3 · {tabLabel} · {sectorLabel} · últimos 12 meses
                                </p>
                                {/* buildHistory() is given the basis and ranks all
                                    twelve months on it, so the same modal shows
                                    different people depending on a control the
                                    modal covers up: in June the DE list is three
                                    names on "Com equipa" and one on "Individual".
                                    Only on the director tabs — Consultores are
                                    never rolled up, so there it changes nothing. */}
                                {showBasis && (
                                    <p className="text-xs font-medium text-primary mt-1 inline-flex items-center gap-1">
                                        <BasisIcon size={10} className="text-accent-ink" />
                                        {basisLabel}
                                    </p>
                                )}
                            </div>
                            <button
                                type="button"
                                onClick={() => setHistoryOpen(false)}
                                className="rounded-full px-2 text-neutral-600 hover:text-neutral-800 text-2xl leading-none focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-neutral-800"
                                aria-label="Fechar"
                            >
                                ×
                            </button>
                        </div>

                        <div className="px-5 py-4 max-h-[70vh] overflow-y-auto">
                            {historyLoading || history === null ? (
                                <div className="py-12 text-center text-sm text-neutral-600">A carregar histórico…</div>
                            ) : history.length === 0 ? (
                                <div className="py-12 text-center text-sm text-neutral-600">Sem histórico disponível.</div>
                            ) : (
                                <div className="flex flex-col gap-5">
                                    {history.map((m) => {
                                        const top3 = m[activeTab] || [];
                                        return (
                                            <div key={`${m.year}-${m.month}`}>
                                                <h3 className="text-sm font-bold text-primary mb-2">{m.label}</h3>
                                                {top3.length === 0 ? (
                                                    <p className="text-xs text-neutral-600 pl-1">Sem produção registada.</p>
                                                ) : (
                                                    <div className="flex flex-col gap-1.5">
                                                        {top3.map((item) => (
                                                            <div
                                                                key={item.id}
                                                                className="flex items-center gap-3 rounded-lg border border-neutral-100 bg-neutral-50 px-3 py-2"
                                                            >
                                                                <div className={`flex-shrink-0 flex items-center justify-center w-7 h-7 rounded-full text-xs font-bold ${RANK_BADGE[item.rank] || "bg-primary text-white"}`}>
                                                                    {item.rank}
                                                                </div>
                                                                <UserAvatar photo={item.avatar} name={item.name} size="w-10 h-10" textClass="text-xs" />
                                                                <div className="flex-1 min-w-0">
                                                                    <div className="text-primary text-xs font-bold truncate">{item.name}</div>
                                                                    {item.email && (
                                                                        <div className="text-neutral-600 text-xs truncate">{item.email}</div>
                                                                    )}
                                                                </div>
                                                                {!hideValues && (
                                                                    <div className="flex-shrink-0 text-primary text-xs font-bold whitespace-nowrap">
                                                                        {formatValue(item.value, unit)}
                                                                    </div>
                                                                )}
                                                            </div>
                                                        ))}
                                                    </div>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            )}
                        </div>
            </Modal>
        </AuthenticatedLayout>
    );
}
