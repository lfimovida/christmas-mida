import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router, usePage } from "@inertiajs/react";
import { useState } from "react";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/Components/ui/tabs";
import RankingList from "@/Components/Ranking/RankingList";
import UserAvatar from "@/Components/UserAvatar";

const SECTORS = [
    { value: "insurances", label: "Seguros", unit: "API" },
    { value: "fundings", label: "Crédito", unit: "€" },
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

const SCOPES = [
    { value: "geral", label: "Geral" },
    { value: "equipa", label: "Equipa" },
];

// Which production a director is ranked on. Consultores are never rolled up, so
// for them the two are the same list and the control is not offered.
const BASES = [
    { value: "estrutura", label: "Estrutura", hint: "O diretor conta com a produção de toda a sua estrutura" },
    { value: "individual", label: "Individual", hint: "O diretor conta só com o que vendeu ele próprio" },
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
    "appearance-none rounded-lg border border-gray-300 bg-white text-sm pl-3 pr-8 py-1.5 bg-no-repeat focus:outline-none focus:ring-2 focus:ring-accent";
const SELECT_STYLE = {
    backgroundImage:
        "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='m6 8 4 4 4-4'/%3E%3C/svg%3E\")",
    backgroundPosition: "right 0.5rem center",
    backgroundSize: "1rem",
};

const RANK_BADGE = {
    1: "bg-amber-400 text-white",
    2: "bg-gray-300 text-gray-800",
    3: "bg-orange-300 text-white",
};

export default function RankingIndex({ general = {}, team = {}, history = null, allowedTabs = ["ddj", "de", "consultores"], teamSize = 0, filters = {}, years = [] }) {
    // The team scope only makes sense for someone with people below them.
    const canViewTeamScope = teamSize > 0;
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
    // filters.scope is set when arriving from the dashboard Equipa tab. Guarded
    // by canViewTeamScope so a link can never open a scope whose toggle is
    // hidden — that would leave the viewer with no way back to "Geral".
    const [scope, setScope] = useState(
        filters.scope === "equipa" && canViewTeamScope ? "equipa" : "geral"
    );
    // Which production directors are ranked on. Server-side, so it round-trips
    // rather than living in local state — and it arrives set to "individual"
    // when the link came from the dashboard's Pessoal Top 3, which ranks the
    // viewer on their own sales. Only offered when a director tab is visible.
    const basis = filters.basis === "individual" ? "individual" : "estrutura";
    const canChooseBasis = !!filters.basisAvailable;
    const [loading, setLoading] = useState(false);
    const [historyOpen, setHistoryOpen] = useState(false);
    const [historyLoading, setHistoryLoading] = useState(false);

    const sector = filters.sector ?? "insurances";
    const year = filters.year ?? new Date().getFullYear();
    const month = filters.month ?? "";
    const hideValues = !!filters.hideValues;

    const unit = SECTORS.find((s) => s.value === sector)?.unit ?? "€";
    const sectorLabel = sector === "fundings" ? "crédito" : "seguros";

    const rankings = scope === "equipa" ? team : general;

    const reload = (next) => {
        router.get(
            route("ranking.index"),
            { sector, year, month: month === null ? "" : month, basis, ...next },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                only: ["general", "team", "filters"],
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

    return (
        <AuthenticatedLayout user={auth?.user}>
            <Head title="Ranking Nacional" />

            <div className="max-w-5xl mx-auto px-3 sm:px-6 py-6">
                {/* Header */}
                <div className="mb-6">
                    <h1 className="text-2xl sm:text-3xl font-black text-primary">Ranking Nacional</h1>
                    <p className="text-sm text-gray-500 mt-1">
                        Produção de {sectorLabel} · {periodLabel}
                        {scope === "geral" ? " · Top 3" : " · A minha equipa"}
                    </p>
                </div>

                {/* Filters: sector + period */}
                <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-4">
                    {/* Sector toggle */}
                    <div className="inline-flex rounded-lg bg-secondary p-1 self-start">
                        {SECTORS.map((s) => (
                            <button
                                key={s.value}
                                onClick={() => reload({ sector: s.value })}
                                className={`px-4 py-1.5 rounded-md text-sm font-medium transition-colors ${
                                    sector === s.value
                                        ? "bg-white text-primary shadow-sm"
                                        : "text-gray-600 hover:text-primary"
                                }`}
                            >
                                {s.label}
                            </button>
                        ))}
                    </div>

                    {/* Period selectors */}
                    <div className="flex items-center gap-2">
                        <select
                            value={month === null ? "" : month}
                            onChange={(e) => reload({ month: e.target.value })}
                            className={SELECT_CLASS}
                            style={SELECT_STYLE}
                        >
                            <option value="">Ano inteiro</option>
                            {MONTHS.map((m, i) => (
                                <option key={i + 1} value={i + 1}>{m}</option>
                            ))}
                        </select>
                        <select
                            value={year}
                            onChange={(e) => reload({ year: e.target.value })}
                            className={SELECT_CLASS}
                            style={SELECT_STYLE}
                        >
                            {years.map((y) => (
                                <option key={y} value={y}>{y}</option>
                            ))}
                        </select>
                    </div>
                </div>

                {/* Scope toggle (Geral / Equipa) + history. The toggle only shows
                    for someone with people below them — see teamSize. Picking
                    "Equipa" adds a one-liner saying why it is on offer and what
                    it covers. */}
                <div className={`flex items-start gap-3 mb-5 ${canViewTeamScope || canChooseBasis ? "justify-between" : "justify-end"}`}>
                    {(canViewTeamScope || canChooseBasis) && (
                    <div className="flex flex-col gap-1.5">
                        {canViewTeamScope && (
                        <div className="inline-flex rounded-lg bg-secondary p-1 self-start">
                            {SCOPES.map((s) => (
                                <button
                                    key={s.value}
                                    onClick={() => setScope(s.value)}
                                    className={`px-4 py-1.5 rounded-md text-sm font-medium transition-colors ${
                                        scope === s.value
                                            ? "bg-white text-primary shadow-sm"
                                            : "text-gray-600 hover:text-primary"
                                    }`}
                                >
                                    {s.label}
                                </button>
                            ))}
                        </div>
                        )}

                        {/* Which production the director tabs are ranked on. A
                            director has two legitimate figures — what they sold
                            and what their structure sold — and the two orders
                            differ. Naming the basis is what lets the dashboard's
                            Pessoal Top 3 (individual) and this page be the same
                            list instead of two that quietly disagree. */}
                        {canChooseBasis && (
                        <div className="inline-flex rounded-lg bg-secondary p-1 self-start">
                            {BASES.map((b) => (
                                <button
                                    key={b.value}
                                    onClick={() => reload({ basis: b.value })}
                                    title={b.hint}
                                    className={`px-4 py-1.5 rounded-md text-sm font-medium transition-colors ${
                                        basis === b.value
                                            ? "bg-white text-primary shadow-sm"
                                            : "text-gray-600 hover:text-primary"
                                    }`}
                                >
                                    {b.label}
                                </button>
                            ))}
                        </div>
                        )}

                        {canChooseBasis && (
                            <p className="text-xs text-gray-500 max-w-md">
                                {basis === "individual"
                                    ? "Os diretores estão ordenados pelo que venderam eles próprios — a mesma base do Top 3 da tua dashboard."
                                    : "Os diretores estão ordenados pela produção de toda a sua estrutura. Os consultores contam sempre só a própria."}
                            </p>
                        )}

                        {scope === "equipa" && (
                            <p className="text-xs text-gray-500 max-w-md">
                                Vês <strong>Equipa</strong> porque tens{" "}
                                <strong>{teamSize} {teamSize === 1 ? "pessoa" : "pessoas"}</strong> na tua
                                estrutura. Mostra-te a ti e a quem está abaixo de ti, cada um na posição
                                que ocupa no ranking nacional.
                            </p>
                        )}
                    </div>
                    )}

                    <button
                        onClick={openHistory}
                        className="text-sm font-medium text-accent hover:underline whitespace-nowrap"
                    >
                        Ver mais rankings »
                    </button>
                </div>

                {/* Tabs */}
                <Tabs value={activeTab} onValueChange={setActiveTab}>
                    <TabsList className="w-full sm:w-auto flex flex-wrap sm:inline-flex">
                        {visibleTabs.map((t) => (
                            <TabsTrigger key={t.value} value={t.value} title={t.hint}>
                                {t.label}
                            </TabsTrigger>
                        ))}
                    </TabsList>

                    {visibleTabs.map((t) => (
                        <TabsContent key={t.value} value={t.value} className="mt-4">
                            <div className={loading ? "opacity-50 transition-opacity pointer-events-none" : "transition-opacity"}>
                                <RankingList
                                    key={`${scope}-${sector}-${year}-${month}`}
                                    items={rankings[t.value] || []}
                                    unit={unit}
                                    hideValues={hideValues}
                                />
                            </div>
                        </TabsContent>
                    ))}
                </Tabs>
            </div>

            {/* History modal (Top 3 of the previous 12 months) */}
            {historyOpen && (
                <div
                    className="fixed inset-0 z-50 flex items-start justify-center bg-black/50 p-4 overflow-y-auto"
                    onClick={() => setHistoryOpen(false)}
                >
                    <div
                        className="bg-white rounded-2xl shadow-xl w-full max-w-2xl my-8"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="flex items-center justify-between border-b border-gray-200 px-5 py-4">
                            <div>
                                <h2 className="text-lg font-black text-primary">Histórico de Rankings</h2>
                                <p className="text-xs text-gray-500 mt-0.5">
                                    Top 3 · {tabLabel} · {sectorLabel} · últimos 12 meses
                                </p>
                            </div>
                            <button
                                onClick={() => setHistoryOpen(false)}
                                className="text-gray-400 hover:text-gray-700 text-2xl leading-none"
                                aria-label="Fechar"
                            >
                                ×
                            </button>
                        </div>

                        <div className="px-5 py-4 max-h-[70vh] overflow-y-auto">
                            {historyLoading || history === null ? (
                                <div className="py-12 text-center text-sm text-gray-400">A carregar histórico…</div>
                            ) : history.length === 0 ? (
                                <div className="py-12 text-center text-sm text-gray-400">Sem histórico disponível.</div>
                            ) : (
                                <div className="flex flex-col gap-5">
                                    {history.map((m) => {
                                        const top3 = m[activeTab] || [];
                                        return (
                                            <div key={`${m.year}-${m.month}`}>
                                                <h3 className="text-sm font-bold text-primary mb-2">{m.label}</h3>
                                                {top3.length === 0 ? (
                                                    <p className="text-xs text-gray-400 pl-1">Sem produção registada.</p>
                                                ) : (
                                                    <div className="flex flex-col gap-1.5">
                                                        {top3.map((item) => (
                                                            <div
                                                                key={item.id}
                                                                className="flex items-center gap-3 rounded-lg border border-gray-100 bg-gray-50/60 px-3 py-2"
                                                            >
                                                                <div className={`flex-shrink-0 flex items-center justify-center w-7 h-7 rounded-full text-xs font-bold ${RANK_BADGE[item.rank] || "bg-primary text-white"}`}>
                                                                    {item.rank}
                                                                </div>
                                                                <UserAvatar photo={item.avatar} name={item.name} size="w-10 h-10" textClass="text-[11px]" />
                                                                <div className="flex-1 min-w-0">
                                                                    <div className="text-primary text-xs font-bold truncate">{item.name}</div>
                                                                    {item.email && (
                                                                        <div className="text-lf-light-blue text-[10px] truncate">{item.email}</div>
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
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}
