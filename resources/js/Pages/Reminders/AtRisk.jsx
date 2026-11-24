import GenericResponsibilityLayout from "@/Layouts/GenericResponsibilityLayout";
import React, { useEffect, useMemo, useRef, useState } from "react";
import { Link, router } from "@inertiajs/react";
import { FaExclamationTriangle, FaSyncAlt } from "react-icons/fa";
import { BiChevronDown } from "react-icons/bi";
import InfoTip from "@/Components/InfoTip";
import SearchableUserSelect from "@/Components/SearchableUserSelect";
import { formatPhone } from "@/Components/Homepage/PopupClientDetails";
import MbReference from "@/Components/MbReference";

// "Recibos cobrados" (paid) leads: it is the healthy, already-collected figure
// the client wants read first; the remaining cards keep their Real Vida
// dashboard order after it, so the risk buckets still read in the same sequence.
const CARD_ORDER = ["paid", "in_collection", "overdue", "pending_cancellation", "cancelled"];

const CARD_STYLES = {
    in_collection: { bg: "bg-neutral-50", badge: "bg-neutral-100 text-neutral-900" },
    overdue: { bg: "bg-amber-50", badge: "bg-amber-100 text-amber-800" },
    pending_cancellation: { bg: "bg-orange-50", badge: "bg-orange-100 text-orange-800" },
    paid: { bg: "bg-emerald-50", badge: "bg-emerald-100 text-emerald-800" },
    cancelled: { bg: "bg-rose-50", badge: "bg-rose-100 text-rose-800" },
};

// LF-100324 — o que os Coordenadores (ClientContactVisibility::NEVER_ROLES)
// veem no lugar do cliente. O rótulo do nome é o mesmo da lista de propostas.
export const ANONYMOUS_CLIENT = "Cliente (Anónimo)";
export const ROLE_HIDES_CLIENT = "O seu cargo não vê dados do cliente";
const ROLE_HIDES_CLIENT_TITLE =
    "O seu cargo acompanha a produção da rede, mas não tem acesso ao nome, NIF nem contacto do cliente.";

// LF-100353 — um Coordenador dono da apólice vê o nome do SEU cliente, mas o
// contacto continua fora do cargo. Frase própria para essa linha: a de cima
// diria que o nome também lhe está vedado.
export const ROLE_HIDES_CONTACT = "O seu cargo não vê o contacto do cliente";
const ROLE_HIDES_CONTACT_TITLE =
    "Vê o nome dos clientes da sua própria carteira, mas o seu cargo não tem acesso ao contacto do cliente.";

// LF-100353 — o servidor decide linha a linha (pelo dono da apólice) e diz-o em
// client_identity_hidden; sem o campo, vale o do cargo.
export function rowHidesClient(row, clientDataHidden) {
    return typeof row?.client_identity_hidden === "boolean" ? row.client_identity_hidden : Boolean(clientDataHidden);
}

// The server only searches what the role can see: no consultant for whoever
// only sees their own book; client name/NIF only inside the viewer's own book
// when the role hides other people's clients (LF-100353, review of #651: the
// old text said "Apólice ou consultor..." to a coordinator whose own clients
// the search already matched by name and NIF).
export function searchPlaceholder(showOwner, clientDataHidden) {
    if (clientDataHidden) {
        return showOwner
            ? "Apólice, consultor ou cliente/NIF da sua carteira..."
            : "Apólice ou cliente/NIF da sua carteira...";
    }
    return showOwner ? "Apólice, cliente, NIF ou consultor..." : "Apólice, cliente ou NIF...";
}

// Labels for the ?priority= filter (the "Por Prioridade" cards on the
// Cobranças dashboard tab). Buckets defined by AtRiskPolicyService::priorityBucket.
const PRIORITY_META = {
    very_high: { label: "Muito Alta", range: "mais de 90 dias" },
    high: { label: "Alta", range: "61–90 dias" },
    medium: { label: "Média", range: "31–60 dias" },
    low: { label: "Baixa", range: "1–30 dias" },
};

const PRIORITY_HINT =
    "Prioridade pelo recibo mais atrasado de cada apólice. Baixa: 1–30 dias · Média: 31–60 · Alta: 61–90 · Muito Alta: mais de 90.";

/**
 * Same pill-and-chevron dress as SearchableUserSelect (the CONSULTOR filter
 * beside it), minus the search box — five fixed options have nothing to
 * search. Kept in this file because no other page picks a priority.
 */
function PrioritySelect({ value, onChange }) {
    const [isOpen, setIsOpen] = useState(false);
    const dropdownRef = useRef(null);

    useEffect(() => {
        const handleClickOutside = (event) => {
            if (dropdownRef.current && !dropdownRef.current.contains(event.target)) {
                setIsOpen(false);
            }
        };
        document.addEventListener("mousedown", handleClickOutside);
        return () => document.removeEventListener("mousedown", handleClickOutside);
    }, []);

    const options = [
        { id: "", name: "Todas" },
        ...Object.entries(PRIORITY_META).map(([key, meta]) => ({
            id: key,
            name: `${meta.label} (${meta.range})`,
        })),
    ];
    const selected = options.find((opt) => opt.id === value);

    return (
        <div className="flex flex-col" ref={dropdownRef}>
            <div className="inline-flex items-center gap-1.5">
                <span className="text-primary uppercase font-bold">Prioridade</span>
                <InfoTip label="Como é definida a prioridade">{PRIORITY_HINT}</InfoTip>
            </div>

            <div className="relative mt-2">
                <button
                    type="button"
                    onClick={() => setIsOpen(!isOpen)}
                    className="w-full rounded-full bg-primary-light text-black border-none focus:border-none focus:ring-0 px-4 py-2 text-left flex items-center justify-between"
                >
                    <span className={selected?.id ? "text-black" : "text-neutral-600"}>
                        {selected ? selected.name : "Todas"}
                    </span>
                    <BiChevronDown
                        className={`text-accent-ink transition-transform ${isOpen ? "transform rotate-180" : ""}`}
                        size="20"
                    />
                </button>

                {isOpen && (
                    <div className="absolute z-50 w-full mt-1 bg-white border border-neutral-200 rounded-lg shadow-lg overflow-hidden">
                        {options.map((option) => (
                            <button
                                key={option.id}
                                type="button"
                                onClick={() => {
                                    onChange(option.id);
                                    setIsOpen(false);
                                }}
                                className={`w-full text-left px-4 py-2 hover:bg-primary-light transition-colors ${
                                    value === option.id ? "bg-primary-light font-semibold" : ""
                                }`}
                            >
                                {option.name}
                            </button>
                        ))}
                    </div>
                )}
            </div>
        </div>
    );
}

const fmtDate = (d) => {
    if (!d) return "—";
    try {
        return new Date(d).toLocaleDateString("pt-PT", { day: "2-digit", month: "2-digit", year: "numeric" });
    } catch {
        return d;
    }
};

const fmtDateTime = (d) => {
    if (!d) return "—";
    try {
        return new Date(d).toLocaleString("pt-PT", {
            day: "2-digit",
            month: "2-digit",
            year: "numeric",
            hour: "2-digit",
            minute: "2-digit",
        });
    } catch {
        return d;
    }
};

// useGrouping "always": pt-PT only groups thousands from 5 digits up ("3020,67 €"),
// while Real Vida always writes "3 020,67 €". Forced so the two screens line up
// visually.
const fmtMoney = (v) =>
    new Intl.NumberFormat("pt-PT", {
        style: "currency",
        currency: "EUR",
        useGrouping: "always",
    }).format(Number(v) || 0);

const fmtNumber = (v) => new Intl.NumberFormat("pt-PT").format(Number(v) || 0);

/** "1 apólice" / "2 apólices" — "(s)" reads as sloppy in a manager-facing panel. */
const plural = (n, singular, plural_) => `${fmtNumber(n)} ${n === 1 ? singular : plural_}`;

/**
 * Pages to show: first, last, and a window around the current one, with an
 * ellipsis marking the gaps. Avoids 24 buttons on the "em cobrança" report.
 */
const pageWindow = (current, last) => {
    if (last <= 7) return Array.from({ length: last }, (_, i) => i + 1);

    const pages = new Set([1, last, current]);
    for (let i = current - 1; i <= current + 1; i++) {
        if (i > 1 && i < last) pages.add(i);
    }

    const sorted = [...pages].sort((a, b) => a - b);
    return sorted.flatMap((page, i) =>
        i > 0 && page - sorted[i - 1] > 1 ? ["…", page] : [page],
    );
};

export default function AtRisk({
    auth,
    policies = { data: [], current_page: 1, last_page: 1, total: 0 },
    cards = {},
    lastSync = null,
    avgDays = null,
    activeCard = "overdue",
    search = "",
    owner = "",
    priority = "",
    consultants = [],
    canSeeAll = false,
    showOwner = false,
    canSync = false,
    clientDataHidden = false,
}) {
    const [query, setQuery] = useState(search);
    const [loadingCard, setLoadingCard] = useState(null);

    const isSearching = search !== "";
    const priorityMeta = PRIORITY_META[priority] ?? null;

    // "consultants" belongs here because its counts are for the active report.
    const ONLY = ["policies", "activeCard", "search", "owner", "priority", "consultants"];

    const visit = (params, options = {}) =>
        router.get(route("reminders.at-risk"), params, {
            only: ONLY,
            preserveState: true,
            preserveScroll: true,
            ...options,
        });

    // Last term we actually asked the server for. The debounce fires against
    // this, NOT against the `search` prop, which only arrives with the response.
    // Without it, clearing the box on a card switch scheduled a second request
    // carrying the OLD card from the closure; that request cancelled the first
    // and undid the user's click whenever the response outlasted the debounce.
    const submittedSearch = useRef(search);
    const debounce = useRef(null);

    // Switching report reloads only the table — the cards all come precomputed.
    // The consultant filter survives (the empty state explains when they have
    // nothing here); the search does not, since it ignores the report by design.
    // The priority filter does not either: it belongs to the dashboard card
    // that opened the page, not to the report being switched to — and clicking
    // the active card again clears it.
    const selectCard = (key) => {
        if (key === activeCard && !isSearching && !priority) return;
        setLoadingCard(key);
        clearTimeout(debounce.current);
        submittedSearch.current = "";
        setQuery("");
        visit({ card: key, owner }, { onFinish: () => setLoadingCard(null) });
    };

    const selectOwner = (id) =>
        visit({ card: activeCard, search, owner: id || "", ...(priority ? { priority } : {}) });

    const clearPriority = () => visit({ card: activeCard, owner });

    const selectPriority = (value) =>
        visit({ card: activeCard, owner, ...(value ? { priority: value } : {}) });

    // Resync the box when the search changes from outside it: browser
    // back/forward, or a card click. Without this the box and the table drift.
    useEffect(() => {
        if (search !== submittedSearch.current) {
            submittedSearch.current = search;
            setQuery(search);
        }
    }, [search]);

    // Search runs server-side because it spans all five reports and only the
    // active one is loaded client-side. Debounced so it does not fire on every
    // keystroke; the input keeps local state so it still responds instantly.
    useEffect(() => {
        const term = query.trim();
        if (term === submittedSearch.current) return;
        clearTimeout(debounce.current);
        debounce.current = setTimeout(() => {
            submittedSearch.current = term;
            visit({ card: activeCard, owner, ...(term ? { search: term } : {}) });
        }, 350);
        return () => clearTimeout(debounce.current);
    }, [query, activeCard, owner]);

    // The list comes from the server and spans all five reports, so it does not
    // change when switching report. During a search the table spans all five, so
    // a per-report count would mislead — names only in that case.
    const consultorOptions = useMemo(
        () => [
            { id: "", name: "Todos os consultores" },
            ...consultants.map((c) => ({
                id: c.id,
                name: isSearching ? c.name : `${c.name} (${fmtNumber(c.policies)})`,
            })),
        ],
        [consultants, isSearching],
    );

    const ownerLabel = useMemo(
        () => consultants.find((c) => c.id === owner)?.name ?? null,
        [consultants, owner],
    );

    // Search, consultant filter and pagination all arrive resolved from the server.
    const rows = policies.data ?? [];
    const total = policies.total ?? rows.length;
    const currentPage = policies.current_page ?? 1;
    const lastPage = policies.last_page ?? 1;

    // Consecutive "Seguinte" clicks land before the props update, so "next page"
    // must count from the last page REQUESTED, not the current one — otherwise
    // four quick clicks advanced a single page.
    const requestedPage = useRef(null);

    const goToPage = (page) => {
        const target = Math.min(Math.max(1, page), lastPage);
        if (target === (requestedPage.current ?? currentPage)) return;
        requestedPage.current = target;
        visit(
            { card: activeCard, search, owner, page: target, ...(priority ? { priority } : {}) },
            {
                // Clear only if this is still the latest request: on rapid clicks
                // Inertia cancels the previous visit but still runs its onFinish,
                // which would otherwise wipe the newer target.
                onFinish: () => {
                    if (requestedPage.current === target) requestedPage.current = null;
                },
            },
        );
    };

    const stepPage = (delta) => goToPage((requestedPage.current ?? currentPage) + delta);

    const activeLabel = cards[activeCard]?.label ?? "";

    // Which reports this viewer gets, in the canonical order. The server decides
    // (RemindersController: the whole company sees five, everyone else the three
    // that are risk) and sends only those, so the page follows what it is given
    // instead of holding a second copy of the rule.
    const visibleCards = useMemo(() => CARD_ORDER.filter((key) => cards[key]), [cards]);
    // "Dias em atraso" e "Posição SDD" não se aplicam a recibos cobrados; numa
    // pesquisa há linhas de todos os relatórios, por isso mostram-se sempre.
    const showOverdueColumns = isSearching || activeCard !== "paid";

    return (
        <GenericResponsibilityLayout auth={auth} headerTitle="Apólices em Risco" title="Apólices em Risco de Cancelamento">
            <div className="mt-10 bg-white rounded-2xl rounded-tr-none p-8">
                <div className="flex flex-wrap items-center justify-between gap-3 mb-6">
                    <div className="flex items-center gap-3">
                        <FaExclamationTriangle className="text-amber-500" size={26} />
                        <p className="text-xs text-neutral-600">
                            Retrato da carteira na Real Vida Seguros, a partir dos relatórios de recibos.
                            {canSeeAll ? " A ver toda a empresa." : showOwner ? " A ver a sua equipa." : " A ver a sua carteira."}
                        </p>
                    </div>
                    <div className="flex items-center gap-3">
                        <p className="text-xs text-neutral-600">
                            Dados atualizados a{" "}
                            <span className="font-semibold text-neutral-800">{fmtDateTime(lastSync)}</span>
                        </p>
                        {/* Only for whoever may open the sync page (rvs.sync is
                            CEO/FinancialDirector) — the escape hatch when the
                            date on the left reads as stale. */}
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
                </div>

                <div className={`grid grid-cols-1 sm:grid-cols-3 gap-4 mb-4 ${visibleCards.length > 3 ? "xl:grid-cols-5" : ""}`}>
                    {visibleCards.map((key) => {
                        const card = cards[key];
                        const style = CARD_STYLES[key] || {};
                        // No card is active during a search: the table spans all
                        // five reports, not the selected one.
                        const isActive = !isSearching && activeCard === key;
                        return (
                            <button
                                key={key}
                                type="button"
                                onClick={() => selectCard(key)}
                                aria-pressed={isActive}
                                aria-busy={loadingCard === key}
                                disabled={loadingCard !== null}
                                // The <dl> below reads as a run of numbers to a
                                // screen reader, so the button states its own name.
                                aria-label={`${card.label}: ${fmtNumber(card.policies)} apólices, ${fmtNumber(card.receipts)} recibos, ${fmtMoney(card.amount)}`}
                                // Review of #651 (F5): LF-100369's palette pass turned
                                // rounded-xl into rounded-full here, which made the five
                                // report cards ovals with their text and badges spilling
                                // past the curve. Cards keep the card radius (rounded-2xl,
                                // the page container and the dashboard cards); pills are
                                // for inputs and badges.
                                className={`text-left p-4 rounded-2xl border transition ${
                                    isActive ? "border-primary ring-2 ring-primary/30" : "border-neutral-100 hover:border-neutral-200"
                                } ${style.bg} ${loadingCard === key ? "opacity-60" : ""}`}
                            >
                                <p className="text-xs font-semibold text-neutral-800 mb-1 leading-tight min-h-[2.5rem]">
                                    {card.label}
                                </p>
                                {/* Per-report date AND origin: the header only shows
                                    the most recent update across all five, so a card
                                    left out of the last upload would otherwise look
                                    fresh — and the figures can now come either from a
                                    sync or from the monthly commission close. */}
                                <p className="text-xs text-neutral-600 mb-2 leading-tight">
                                    {card.synced_at ? (
                                        <>
                                            Atualizado a {fmtDateTime(card.synced_at)}
                                            {card.origin && <> · {card.origin}</>}
                                        </>
                                    ) : (
                                        "Sem dados"
                                    )}
                                </p>
                                <dl className="space-y-1 text-xs text-neutral-700">
                                    <div className="flex items-center justify-between gap-2">
                                        <dt>Apólices</dt>
                                        <dd className={`px-2 py-0.5 rounded-lg font-semibold ${style.badge}`}>
                                            {fmtNumber(card.policies)}
                                        </dd>
                                    </div>
                                    <div className="flex items-center justify-between gap-2">
                                        <dt>Recibos</dt>
                                        <dd className={`px-2 py-0.5 rounded-lg font-semibold ${style.badge}`}>
                                            {fmtNumber(card.receipts)}
                                        </dd>
                                    </div>
                                    <div className="flex items-center justify-between gap-2">
                                        <dt>Valores</dt>
                                        <dd className={`px-2 py-0.5 rounded-lg font-semibold ${style.badge}`}>
                                            {fmtMoney(card.amount)}
                                        </dd>
                                    </div>
                                </dl>
                            </button>
                        );
                    })}
                </div>

                {/* Only where "Recibos cobrados" is on screen: it is the average
                    over that report, and a figure whose base is not shown cannot
                    be checked against anything. */}
                {cards.paid && (
                    <p className="text-xs text-neutral-600 mb-6">
                        {/* Named for what it measures, not for the RVS card: early
                            payments are excluded, so this is the delay among receipts
                            collected on or after the due date. */}
                        <span title="Média de dias entre o vencimento e a cobrança, nos recibos cobrados na data ou depois dela.">
                            Atraso médio na cobrança:{" "}
                            <span className="font-semibold text-neutral-800">
                                {avgDays === null ? "—" : `${fmtNumber(avgDays)} dias`}
                            </span>
                        </span>
                    </p>
                )}

                <div className="flex flex-wrap justify-between items-end gap-3 mb-4">
                    <p className="text-sm text-neutral-700">
                        {isSearching ? (
                            <>
                                A pesquisar <span className="font-semibold">todos os relatórios</span> por “{search}”
                                {ownerLabel && <> em <span className="font-semibold">{ownerLabel}</span></>} —{" "}
                                {plural(total, "linha", "linhas")}
                                {lastPage > 1 && <> (página {currentPage} de {lastPage})</>}. Uma apólice pode
                                aparecer em mais do que um relatório.
                            </>
                        ) : (
                            <>
                                A mostrar <span className="font-semibold">«{activeLabel}»</span>
                                {priorityMeta && (
                                    <>
                                        {" "}com prioridade{" "}
                                        <span className="font-semibold">{priorityMeta.label}</span> ({priorityMeta.range})
                                        <button
                                            type="button"
                                            onClick={clearPriority}
                                            aria-label="Limpar o filtro de prioridade"
                                            title="Limpar o filtro de prioridade"
                                            className="ml-1.5 inline-flex items-center justify-center w-5 h-5 rounded-full bg-neutral-100 text-neutral-700 hover:bg-neutral-200 text-xs font-bold align-middle"
                                        >
                                            ✕
                                        </button>
                                    </>
                                )}
                                {ownerLabel && <> de <span className="font-semibold">{ownerLabel}</span></>} —{" "}
                                {plural(total, "apólice", "apólices")}
                                {lastPage > 1 && <> (página {currentPage} de {lastPage})</>}.
                            </>
                        )}
                    </p>
                    {/* items-start, not items-end: both columns have a label and a
                        field of equal height, so they align at the top — and the
                        consultant hint can grow underneath without pushing the
                        search field out of line. */}
                    <div className="flex flex-wrap items-start gap-3">
                        {/* Priority only exists on the "atraso de pagamento"
                            report (days_overdue is 0 everywhere else) and a
                            search spans all reports, so the control hides in
                            both cases instead of sitting dead on screen. */}
                        {!isSearching && activeCard === "overdue" && (
                            <div className="w-56">
                                <PrioritySelect value={priority} onChange={selectPriority} />
                            </div>
                        )}
                        {showOwner && (
                            <div className="w-64">
                                <SearchableUserSelect
                                    title="Consultor"
                                    optional
                                    placeholder="Todos os consultores"
                                    options={consultorOptions}
                                    value={owner}
                                    onChange={selectOwner}
                                />
                                {/* Kept short on purpose: the report the count refers
                                    to is already named in the sentence on the left. */}
                                {!isSearching && (
                                    <p className="text-xs text-neutral-600 mt-1">
                                        (n.º) = apólices neste relatório
                                    </p>
                                )}
                            </div>
                        )}
                        <div className="flex flex-col w-80">
                            <div className="inline-flex">
                                {/* <label htmlFor>, not <span>: without it a screen
                                    reader announces only the placeholder. */}
                                <label htmlFor="at-risk-search" className="text-primary uppercase font-bold">
                                    Pesquisar
                                </label>
                            </div>
                            {/* The placeholder offers "consultor" only where there is
                                more than one to tell apart: to someone who sees a
                                single book — their own — it names a way to search
                                that answers nothing. It matches what the query
                                actually does, since the server drops the owner-name
                                clause in that same case. */}
                            <div className="relative mt-2">
                                <input
                                    id="at-risk-search"
                                    type="text"
                                    value={query}
                                    onChange={(e) => setQuery(e.target.value)}
                                    placeholder={searchPlaceholder(showOwner, clientDataHidden)}
                                    className="w-full rounded-full bg-primary-light text-black border-none focus:border-none focus:ring-0 px-4 py-2"
                                />
                            </div>
                        </div>
                    </div>
                </div>

                {rows.length === 0 ? (
                    <p className="text-neutral-600 text-sm py-8 text-center">
                        {/* Never just "sem apólices": with a filter active that reads
                            as "there is nothing", when what exists is merely hidden. */}
                        {isSearching
                            ? `Nenhuma apólice encontrada em nenhum dos relatórios para “${search}”${
                                  ownerLabel ? ` em ${ownerLabel}` : ""
                              }.`
                            : ownerLabel
                                ? `${ownerLabel} não tem apólices em «${activeLabel}».`
                                : `Sem apólices em «${activeLabel}».`}
                    </p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm border-collapse">
                            <caption className="sr-only">
                                {isSearching
                                    ? `Resultados da pesquisa por ${search} em todos os relatórios`
                                    : `Apólices do relatório ${activeLabel}`}
                            </caption>
                            <thead>
                                <tr className="bg-neutral-50 text-neutral-800 text-left">
                                    <th scope="col" className="p-2 border">Apólice</th>
                                    {isSearching && <th scope="col" className="p-2 border">Relatório</th>}
                                    <th scope="col" className="p-2 border">Cliente</th>
                                    <th scope="col" className="p-2 border">NIF</th>
                                    {/* Always here, so a cancelled client's phone stays
                                        reachable after its pop-up is closed (LF-100239). */}
                                    <th scope="col" className="p-2 border">Contacto do cliente</th>
                                    <th scope="col" className="p-2 border">Produto</th>
                                    <th scope="col" className="p-2 border text-right">Recibos</th>
                                    <th scope="col" className="p-2 border text-right">Valor</th>
                                    {showOverdueColumns && <th scope="col" className="p-2 border text-right">Dias em atraso</th>}
                                    <th scope="col" className="p-2 border">Vencimento</th>
                                    {/* LF-1140 — the reference the consultant passes to the
                                        client. Not on «Recibos cobrados»: nothing left to pay. */}
                                    {showOverdueColumns && (
                                        <th scope="col" className="p-2 border" title="Entidade e referência Multibanco emitidas pela Real Vida para o recibo">
                                            Referência MB
                                        </th>
                                    )}
                                    {showOverdueColumns && (
                                        <th scope="col" className="p-2 border" title="Estado do débito direto comunicado pela Real Vida">
                                            Posição SDD
                                        </th>
                                    )}
                                    {showOwner && <th scope="col" className="p-2 border">Consultor</th>}
                                    {/* "Contacto" alone read as the CLIENT's phone,
                                        sitting beside their name and NIF. */}
                                    {showOwner && <th scope="col" className="p-2 border">Contacto do consultor</th>}
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((p) => (
                                    <tr key={`${p.report}|${p.policy_number}`} className="odd:bg-white even:bg-neutral-50">
                                        <td className="p-2 border font-mono font-semibold">
                                            {/* Policies RVS reports but the platform does not
                                                know have no record to open — plain text only. */}
                                            {p.policy_id ? (
                                                <Link
                                                    href={route("proposal.review-policy", { id: p.policy_id, tab: "recibos" })}
                                                    className="text-primary hover:underline"
                                                    title="Abrir apólice"
                                                >
                                                    {p.policy_number}
                                                </Link>
                                            ) : (
                                                <span className="text-neutral-600" title="Apólice não encontrada no sistema">
                                                    {p.policy_number}
                                                </span>
                                            )}
                                        </td>
                                        {isSearching && (
                                            <td className="p-2 border">
                                                <span
                                                    className={`text-xs px-2 py-0.5 rounded-full font-medium ${
                                                        CARD_STYLES[p.report]?.badge || "bg-neutral-50 text-neutral-800"
                                                    }`}
                                                >
                                                    {p.report_label}
                                                </span>
                                            </td>
                                        )}
                                        <td className="p-2 border">
                                            {/* Do not invent a name: "Cliente (NIF …)"
                                                in italics passed for a real one. */}
                                            {rowHidesClient(p, clientDataHidden) ? (
                                                // LF-100324 — o nome nem chega ao browser; dizer
                                                // «não disponível» sugeria que faltava na Real Vida.
                                                <span className="text-neutral-600 italic">{ANONYMOUS_CLIENT}</span>
                                            ) : (
                                                p.holder_name || (
                                                    <span className="text-neutral-600 italic">Nome não disponível</span>
                                                )
                                            )}
                                        </td>
                                        <td className="p-2 border font-mono">{p.nif || "—"}</td>
                                        <td className="p-2 border font-mono whitespace-nowrap">
                                            {p.client_phone ? (
                                                <a href={`tel:${String(p.client_phone).replace(/[^\d+]/g, "")}`} className="text-primary hover:underline">
                                                    {formatPhone(p.client_phone)}
                                                </a>
                                            ) : clientDataHidden ? (
                                                // LF-100324 — para os Coordenadores a razão é o
                                                // cargo, não o estado da apólice: «só com atraso»
                                                // numa linha em atraso não fazia sentido.
                                                <span
                                                    className="text-neutral-600 italic font-sans"
                                                    title={rowHidesClient(p, clientDataHidden) ? ROLE_HIDES_CLIENT_TITLE : ROLE_HIDES_CONTACT_TITLE}
                                                >
                                                    {rowHidesClient(p, clientDataHidden) ? ROLE_HIDES_CLIENT : ROLE_HIDES_CONTACT}
                                                </span>
                                            ) : p.client_contact_withheld ? (
                                                // LF-100307 — escondido pela regra: só há contacto
                                                // com atraso, anulação ou recibo anulado.
                                                <span
                                                    className="text-neutral-600 italic font-sans"
                                                    title="O contacto do cliente só aparece em apólices com atraso de pagamento, em anulação ou com recibos anulados."
                                                >
                                                    Só com atraso ou anulação
                                                </span>
                                            ) : (
                                                <span className="text-neutral-600 italic font-sans">Sem contacto registado</span>
                                            )}
                                        </td>
                                        <td className="p-2 border">{p.product || "—"}</td>
                                        <td className="p-2 border text-right">{fmtNumber(p.receipts)}</td>
                                        <td className="p-2 border text-right">{fmtMoney(p.amount)}</td>
                                        {showOverdueColumns && (
                                            <td className="p-2 border text-right">{p.days_overdue > 0 ? p.days_overdue : "—"}</td>
                                        )}
                                        <td className="p-2 border">{fmtDate(p.due_date)}</td>
                                        {showOverdueColumns && (
                                            <td className="p-2 border">
                                                {p.report === "paid" ? "—" : <MbReference entity={p.entity_mb} reference={p.reference_mb} />}
                                            </td>
                                        )}
                                        {showOverdueColumns && <td className="p-2 border">{p.posicao_sdd || "—"}</td>}
                                        {showOwner && <td className="p-2 border">{p.owner_name || "—"}</td>}
                                        {showOwner && <td className="p-2 border font-mono">{p.owner_phone || "—"}</td>}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                {lastPage > 1 && (
                    <nav aria-label="Paginação" className="flex flex-wrap justify-center items-center gap-2 mt-6">
                        <button
                            type="button"
                            onClick={() => stepPage(-1)}
                            disabled={currentPage === 1}
                            className="px-3 py-1 rounded-full bg-neutral-50 text-neutral-800 hover:bg-neutral-100 disabled:bg-neutral-50 disabled:text-neutral-400 disabled:cursor-not-allowed"
                        >
                            Anterior
                        </button>

                        {pageWindow(currentPage, lastPage).map((page, i) =>
                            page === "…" ? (
                                <span key={`gap-${i}`} className="px-2 text-neutral-600">
                                    …
                                </span>
                            ) : (
                                <button
                                    key={page}
                                    type="button"
                                    onClick={() => goToPage(page)}
                                    aria-current={page === currentPage ? "page" : undefined}
                                    aria-label={`Página ${page}`}
                                    className={`px-3 py-1 rounded-full ${
                                        page === currentPage
                                            ? "bg-primary text-white"
                                            : "bg-neutral-50 text-neutral-800 hover:bg-neutral-100"
                                    }`}
                                >
                                    {page}
                                </button>
                            ),
                        )}

                        <button
                            type="button"
                            onClick={() => stepPage(1)}
                            disabled={currentPage === lastPage}
                            className="px-3 py-1 rounded-full bg-neutral-50 text-neutral-800 hover:bg-neutral-100 disabled:bg-neutral-50 disabled:text-neutral-400 disabled:cursor-not-allowed"
                        >
                            Seguinte
                        </button>
                    </nav>
                )}
            </div>
        </GenericResponsibilityLayout>
    );
}
