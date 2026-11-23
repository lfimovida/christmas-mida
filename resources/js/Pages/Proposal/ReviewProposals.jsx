import React, { useState, useEffect, useRef } from "react";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import { Head, router } from "@inertiajs/react";
import SearchInput from "@/Components/SearchInput";
import EntityDisplay from "@/Components/EntityDisplay";
import SimpleDropdown from "@/Components/SimpleDropdown";
import DateRangePicker from "@/Components/Dashboard/DateRangePicker";
import { Link } from "@inertiajs/react";
import { format, startOfMonth, endOfMonth } from "date-fns";
import ReviewTabs from "@/Components/Proposals/ReviewTabs";

/**
 * "Pendentes" is a group of six statuses rather than one of them, so the
 * filter carries this sentinel and the backend expands it (see
 * ProposalStatus::PENDING_FILTER_VALUE — the two must stay in step).
 */
const PENDING_OPTION = "pending";
import { IoGrid, IoList } from "react-icons/io5";
import { Button } from "@/Components/ui/button";
import { formatEuros } from "@/lib/realEstateProcess";

/** "A, B e C" — and a tail count once the list would run long. */
function formatNameList(names, max = 6) {
    const shown = names.slice(0, max);
    const rest = names.length - shown.length;
    const joined = shown.length > 1
        ? `${shown.slice(0, -1).join(", ")} e ${shown[shown.length - 1]}`
        : shown[0];

    return rest > 0 ? `${shown.join(", ")} e mais ${rest}` : joined;
}

// Tab System Component for Propostas and Apólices
function ViewModeTabs({ currentMode, onModeChange }) {
    return (
        <div className="flex gap-2">
            <button
                onClick={() => onModeChange("proposals")}
                className={`px-4 py-2 rounded-lg font-semibold text-sm uppercase transition-all ${
                    currentMode === "proposals"
                        ? "bg-primary text-white"
                        : "bg-white text-black hover:bg-neutral-50"
                }`}
            >
                Propostas
            </button>
            <button
                onClick={() => onModeChange("policies")}
                className={`px-4 py-2 rounded-lg font-semibold text-sm uppercase transition-all ${
                    currentMode === "policies"
                        ? "bg-primary text-white"
                        : "bg-white text-black hover:bg-neutral-50"
                }`}
            >
                Apólices
            </button>
        </div>
    );
}

export default function ReviewProposals({
    auth,
    proposals = [],
    policies = [],
    businessSector,
    statuses = [],
    users = [],
    policyStatuses = [],
    selectedStatusId,
    selectedUserId,
    selectedUserIds = null,
    selectedTeamRoots = null,
    teamFilter = null,
    selectedPolicyStatusId,
    startDate,
    endDate,
    userRole,
    mockModeEnabled = false,
    view,
    policyUsers = [],
    hiddenPoliciesCount = 0,
    searchProposalsInPoliciesCount = 0,
    oldPendingProposalsGroups = [],
    isDefaultDateRange = true,
    isCurrentMonthRange = true,
    policyDateColumn = "start_date",
    search = "",
}) {
    const title = businessSector?.slug === "insurances" ? "Rever" : "Revisão de<br>Financiamentos";

    // Drive viewMode from the URL (via the `view` prop) instead of local state,
    // so the tab visually reflects what the backend is actually filtering on.
    const viewMode = view === 'policies' ? 'policies' : 'proposals';

    // On "Pendentes" over the default range the list is every open proposal,
    // whatever month it was opened in — the range genuinely filters nothing.
    // Leaving the chip reading "01/08/2026 - 31/08/2026" made the page's most
    // visible control contradict the February and June rows below it, and left
    // the banner to explain the contradiction instead of there being none.
    // Same fix, and same word, as the dashboard's "Desde sempre". Declared up
    // here because the date handlers below it change behaviour on this flag.
    const pendingSpansAllMonths =
        viewMode === "proposals" && selectedStatusId === PENDING_OPTION && isDefaultDateRange;
    const [searchQuery, setSearchQuery] = useState(search || "");
    const [currentPage, setCurrentPage] = useState(1);
    const itemsPerPage = 10;
    const [displayMode, setDisplayMode] = useState(() => {
        if (typeof window !== 'undefined') {
            return localStorage.getItem('policyDisplayMode') || 'grid';
        }
        return 'grid';
    }); // "grid", "table"

    const toggleDisplayMode = (mode) => {
        setDisplayMode(mode);
        if (typeof window !== 'undefined') {
            localStorage.setItem('policyDisplayMode', mode);
        }
    };

    const formatDate = (dateStr) => {
        if (!dateStr) return '—';
        try { return new Date(dateStr).toLocaleDateString('pt-PT'); } catch { return dateStr; }
    };

    // LF-1934 (4): «250000.00€» → «250 000,00 €», o formato pt-PT do resto da plataforma.
    const formatCurrency = (val) => formatEuros(val, '—');

    const isAdministrative = ["AdministrativeCoordinator", "CreditManager"].includes(userRole);
    const isTeamRole = ["TeamDirector", "JuniorDistrictDirector"].includes(userRole);
    const isConsultant = userRole === "Consultant";
    // LF-1503 — o Coordenador Nacional lê a rede toda (o ramo do Coordenador
    // em ProposalsController::reviewProposals), por isso filtra por pessoa.
    const isCEOOrCoordinatorOrFinancial = ["CEO", "Coordinator", "NationalCoordinator", "FinancialDirector"].includes(userRole);
    const showUserFilter = isAdministrative || isTeamRole || isCEOOrCoordinatorOrFinancial;

    const getTargetRoute = (sector) => {
        const sectorNum = Number(sector);
        if (!sector || sectorNum === 1) {
            return "proposal.review-insurance-specific";
        }
        return "proposal.review-funding-specific";
    };

    const buildFilterParams = (newFilters) => {
        // A team narrowing arrives from a dashboard counter and has to survive
        // every filter change here — otherwise touching the status dropdown would
        // silently widen the list back to the whole structure. Picking a single
        // consultant replaces it: that call passes user_ids: null on purpose.
        const params = { user_ids: selectedUserIds, team_roots: selectedTeamRoots, ...newFilters };
        
        // Remove empty/null values
        Object.keys(params).forEach((key) => {
            if (!params[key] || params[key] === 0 || params[key] === "0") {
                delete params[key];
            }
        });

        return params;
    };

    // Only forward dates when the user has explicitly chosen a non-default range,
    // otherwise the backend would treat any filter change as a custom range
    // and the "Repor mês atual" affordance would appear unnecessarily.
    const currentDateParams = isDefaultDateRange
        ? {}
        : { start_date: startDate, end_date: endDate };

    // Debounced server-side search. Typing in the search bar queries across ALL
    // months (the backend ignores the date range while a search is active) and
    // matches the client name too — not just the proposal/policy number.
    const didMountSearch = useRef(false);
    // LF-101106 — the debounce still waiting: every control that sends its own visit (tabs,
    // filters, dates, shortcuts, cards, rows) cancels it, or it would fire after that visit with
    // the old values and Inertia would keep it. The filter visits already carry the typed text.
    const pendingSearch = useRef(null);
    const cancelPendingSearch = () => {
        clearTimeout(pendingSearch.current);
        pendingSearch.current = null;
    };
    useEffect(() => {
        if (!didMountSearch.current) {
            didMountSearch.current = true;
            return;
        }
        // Skip the round-trip when nothing changed versus what the server has.
        if ((searchQuery || "") === (search || "")) return;

        const handler = setTimeout(() => {
            pendingSearch.current = null;
            const params = buildFilterParams({
                status_id: selectedStatusId,
                user_id: selectedUserId,
                policy_status_id: selectedPolicyStatusId,
                ...currentDateParams,
                search: searchQuery || null,
                view: viewMode === 'policies' ? 'policies' : null,
            });
            router.get(route("proposal.review"), params, {
                preserveState: true,
                preserveScroll: true,
            });
        }, 350);
        pendingSearch.current = handler;

        return () => clearTimeout(handler);
    }, [searchQuery]);

    const handleStatusFilter = (statusId) => {
        cancelPendingSearch();
        const params = buildFilterParams({
            status_id: statusId && statusId !== 0 ? statusId : null,
            user_id: selectedUserId,
            policy_status_id: selectedPolicyStatusId,
            ...currentDateParams,
            search: searchQuery || null,
            view: viewMode === 'policies' ? 'policies' : null,
        });
        router.get(route("proposal.review"), params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const handleUserFilter = (userId) => {
        // Picking the team entry is picking what is already applied.
        if (userId === TEAM_OPTION) return;
        cancelPendingSearch();

        const params = buildFilterParams({
            status_id: selectedStatusId,
            // Choosing a person replaces the team narrowing rather than stacking
            // with it, so the dropdown always says what the list shows.
            user_ids: null,
            team_roots: null,
            user_id: userId && userId !== 0 ? userId : null,
            policy_status_id: selectedPolicyStatusId,
            ...currentDateParams,
            search: searchQuery || null,
            view: viewMode === 'policies' ? 'policies' : null,
        });
        router.get(route("proposal.review"), params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const handlePolicyStatusFilter = (policyStatusId) => {
        cancelPendingSearch();
        const params = buildFilterParams({
            status_id: selectedStatusId,
            user_id: selectedUserId,
            policy_status_id: policyStatusId && policyStatusId !== 0 ? policyStatusId : null,
            ...currentDateParams,
            search: searchQuery || null,
            view: viewMode === 'policies' ? 'policies' : null,
        });
        router.get(route("proposal.review"), params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const handleDateRangeChange = (range) => {
        cancelPendingSearch();
        const params = buildFilterParams({
            status_id: selectedStatusId,
            user_id: selectedUserId,
            policy_status_id: selectedPolicyStatusId,
            start_date: range?.startDate ? format(range.startDate, "yyyy-MM-dd") : null,
            end_date: range?.endDate ? format(range.endDate, "yyyy-MM-dd") : null,
            search: searchQuery || null,
            view: viewMode === 'policies' ? 'policies' : null,
        });
        router.get(route("proposal.review"), params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    // Switching tabs: preserve filters that make sense in both contexts
    // (Consultor + custom date range) and drop status filters that are
    // scoped to a specific tab (status_id for proposals, policy_status_id for policies).
    const handleTabChange = (mode) => {
        cancelPendingSearch();
        const params = buildFilterParams({
            user_id: selectedUserId,
            ...currentDateParams,
            search: searchQuery || null,
            view: mode === 'policies' ? 'policies' : null,
        });
        router.get(route("proposal.review"), params, {
            preserveState: false,
            preserveScroll: true,
        });
    };

    // LF-1415 — the notice's shortcut. Carries policy_status_id too: the
    // count was computed against the policies that filter selected, so the
    // tab it opens must list those same policies, or notice and tab disagree.
    const handleOpenPoliciesForSearch = () => {
        cancelPendingSearch();
        const params = buildFilterParams({
            user_id: selectedUserId,
            policy_status_id: selectedPolicyStatusId,
            ...currentDateParams,
            search: searchQuery || null,
            view: 'policies',
        });
        router.get(route("proposal.review"), params, {
            preserveState: false,
            preserveScroll: true,
        });
    };

    // Dropping the dates normally IS going back to the current month. On
    // "Pendentes" it is the opposite: no dates is what makes the list span
    // every month, so the current month has to be spelled out or the button
    // would land on the state it was offered from and appear to do nothing.
    const handleResetDateRange = () => {
        cancelPendingSearch();
        const today = new Date();
        const monthParams = pendingSpansAllMonths
            ? {
                  start_date: format(startOfMonth(today), "yyyy-MM-dd"),
                  end_date: format(endOfMonth(today), "yyyy-MM-dd"),
              }
            : {};

        const params = buildFilterParams({
            status_id: selectedStatusId,
            user_id: selectedUserId,
            policy_status_id: selectedPolicyStatusId,
            ...monthParams,
            search: searchQuery || null,
            view: viewMode === 'policies' ? 'policies' : null,
        });
        router.get(route("proposal.review"), params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    // "Mostrar todas" has to mean all of them. Closing the range on today left
    // future-dated policies out — a policy can start next month — so the banner
    // came back saying 2 were still hidden and clicking again changed nothing.
    // Same unbounded range the dashboard links carry; DateRangePicker recognises
    // it and writes "Desde sempre" rather than "01/01/2000 - 31/12/2100".
    const handleShowAllPolicies = () => {
        cancelPendingSearch();
        const params = buildFilterParams({
            status_id: selectedStatusId,
            user_id: selectedUserId,
            policy_status_id: selectedPolicyStatusId,
            start_date: '2000-01-01',
            end_date: '2100-12-31',
            view: 'policies',
        });
        router.get(route("proposal.review"), params, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    // Format options for dropdowns. "Pendentes" sits right below "Todos"
    // because it is the widest real choice, and it is what the dashboard's
    // "Pendentes" counter links to — without it the dropdown would read
    // "Todos" while the list showed only the open ones.
    const statusOptions = [
        { id: 0, name: "Todos" },
        { id: PENDING_OPTION, name: "Pendentes" },
        ...statuses.map((status) => ({
            id: status.id,
            name: status.name,
        })),
    ];

    const activeUsers = viewMode === 'policies' ? policyUsers : users;
    // A narrowing to several people at once (arriving from a team counter) is
    // shown AS the dropdown's selection. Putting it in a chip beside a control
    // still reading "Todos os Consultores" made the page contradict itself.
    const TEAM_OPTION = "__team__";

    const userOptions = [
        { id: 0, name: "Todos os Consultores" },
        ...(teamFilter ? [{ id: TEAM_OPTION, name: teamFilter.label }] : []),
        ...activeUsers.map((user) => ({
            id: user.id,
            name: user.name,
        })),
    ];

    const policyStatusOptions = [
        { id: 0, name: "Todos" },
        ...policyStatuses.map((status) => ({
            id: status.id,
            name: status.name,
        })),
    ];

    // Filter items based on search query.
    // LF-1415 — once the server has run this search (`search` prop equals the
    // box), its rows ARE the answer: the database match is accent-insensitive
    // («joao» finds «João») and a second, stricter pass here emptied the list
    // the notice had just pointed to. The local pass still runs, with the same
    // folding, on the Formando's mock rows (the server never searches those)
    // and on the old rows while the debounced request is in flight.
    const fold = (value) =>
        (value ?? "").toString().normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase();
    const searchAppliedByServer = (searchQuery || "").trim() === (search || "");
    const filteredProposals = proposals.filter((item) => {
        if (!searchQuery || (searchAppliedByServer && !item.is_mock)) return true;
        const query = fold(searchQuery.trim());
        return (
            fold(item.id).includes(query) ||
            fold(item.creator?.name).includes(query) ||
            fold(item.status?.name).includes(query) ||
            fold(item.client_name).includes(query)
        );
    });

    const filteredPolicies = policies.filter((item) => {
        if (!searchQuery || (searchAppliedByServer && !item.is_mock)) return true;
        const query = fold(searchQuery.trim());
        return (
            fold(item.number).includes(query) ||
            fold(item.user?.name).includes(query) ||
            // Serialised as `policy_status` (snake_case) — `policyStatus` was
            // always undefined here, so a status search emptied the tab.
            fold((item.policyStatus || item.policy_status)?.name).includes(query) ||
            fold(item.client_name).includes(query)
        );
    });

    // A policy is cancelled when it carries a cancel_date, whatever policyStatus
    // says. Only the manual cancellation screen writes that status; the monthly
    // Real Vida import writes cancel_date alone, so most cancelled policies still
    // read "Ativa". Same rule as the dashboard counters and the commission engine
    // — without it the "Cancelada" filter listed policies painted green.
    // Shown whenever the period is measuring cancellations, so each row carries
    // the date that put it in the list.
    const showCancelDate = viewMode === "policies" && policyDateColumn === "cancel_date";

    const effectivePolicyStatus = (policy) => {
        if (policy.cancel_date) {
            return { slug: 'cancelled', name: 'Cancelada' };
        }

        const status = policy.policyStatus || policy.policy_status;
        return { slug: status?.slug?.toLowerCase() || '', name: status?.name || '—' };
    };

    // Get color based on status
    const getStatusColor = (item, isPolicy = false) => {
        if (isPolicy) {
            // For policies: green for active, red for cancelled, yellow/orange for others
            const statusSlug = effectivePolicyStatus(item).slug;
            if (statusSlug === 'active') {
                return 'bg-success'; // Green
            } else if (statusSlug === 'cancelled' || statusSlug === 'canceled') {
                return 'bg-error'; // Red
            } else {
                return 'bg-yellow-500'; // Yellow
            }
        } else {
            // For proposals: green for approved, red for refused ONLY, yellow/orange for others (including ALL pending statuses)
            // Get status slug - try multiple possible property paths
            const statusSlug = (
                item.status?.slug?.toLowerCase() || 
                item.proposal_status?.slug?.toLowerCase() ||
                ''
            );
            
            // Explicitly check for approved first (highest priority)
            if (statusSlug && statusSlug.includes('approved')) {
                return 'bg-success'; // Green
            }
            
            // Then check for refused/cancelled (should be red) - ONLY these should be red.
            // Cancelled proposals carry the slug 'insurance-cancelled' (see
            // ProposalStatusSeeder / ProposalsController::cancel), so match on the
            // 'cancel' fragment — an exact 'cancelled' check left them painted yellow.
            if (statusSlug && (statusSlug.includes('refused') || statusSlug.includes('cancel'))) {
                return 'bg-error'; // Red
            }
            
            // Everything else (including ALL pending statuses like insurance-pending-validation) should be yellow
            return 'bg-yellow-500'; // Yellow
        }
    };

    // Determine what to display based on view mode
    const displayItems = () => {
        if (viewMode === "proposals") {
            return { proposals: filteredProposals, policies: [] };
        } else {
            return { proposals: [], policies: filteredPolicies };
        }
    };

    const { proposals: displayProposals, policies: displayPolicies } = displayItems();
    const hasNoItems = displayProposals.length === 0 && displayPolicies.length === 0;

    const totalPages = Math.ceil(filteredPolicies.length / itemsPerPage);
    const paginatedPolicies = filteredPolicies.slice((currentPage - 1) * itemsPerPage, currentPage * itemsPerPage);

    // Combine and sort items for display (for proper chronological ordering in "all" view)
    const allItems = [
        ...displayProposals.map(item => ({ type: 'proposal', data: item, date: item.created_at || item.updated_at })),
        // Ordered by the date the period is measuring, otherwise this client-side
        // sort undoes the ordering the query just applied.
        ...displayPolicies.map(item => ({ type: 'policy', data: item, date: (showCancelDate ? item.cancel_date : item.start_date) || item.created_at || item.updated_at }))
    ].sort((a, b) => {
        // Sort by date descending (newest first)
        const dateA = new Date(a.date);
        const dateB = new Date(b.date);
        return dateB - dateA;
    });

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                    Rever
                </h2>
            }
        >
            <Head
                title={
                    businessSector?.slug === "insurances"
                        ? "Rever"
                        : "Revisão de Financiamentos"
                }
            />

            <div className="pt-12 px-4 md:px-20 lg:px-40">
                {/* Mock Mode Banner */}
                {mockModeEnabled && (
                    <div className="mb-6 bg-orange-100 border-2 border-orange-400 rounded-lg p-4">
                        <div className="flex items-center gap-2 mb-2">
                            <span className="text-2xl">⚠️</span>
                            <h3 className="text-lg font-black text-orange-800 uppercase">
                                Modo de Treino Ativo
                            </h3>
                        </div>
                        <p className="text-sm text-orange-700">
                            <strong>Dados não são reais.</strong> As propostas e apólices marcadas com "MODO DE TREINO" são simuladas e não afetam dados reais.
                        </p>
                    </div>
                )}
                {/* LF-1403 — «Rever»: Seguros | Crédito, só para quem entra nas duas. */}
                <ReviewTabs current="insurance" />
                <section className="mb-6">
                    <div className="w-full">
                        {/* Left-aligned title */}
                        <div className="mb-6">
                            <span
                                dangerouslySetInnerHTML={{ __html: title }}
                                className="uppercase font-black text-3xl md:text-4xl lg:text-5xl text-primary"
                            ></span>
                        </div>
                        {/* Primary row: tabs (navigation) on the left, search (action) on the right */}
                        <div className="flex flex-wrap gap-4 items-center justify-between">
                            <ViewModeTabs
                                currentMode={viewMode}
                                onModeChange={handleTabChange}
                            />
                            <div className="flex-1 max-w-md min-w-[240px]">
                                <SearchInput
                                    onSearch={setSearchQuery}
                                    initialValue={search || ""}
                                    placeholder={
                                        viewMode === "policies"
                                            ? "Pesquisar nº de apólice ou cliente..."
                                            : "Pesquisar nº de proposta ou cliente..."
                                    }
                                />
                            </div>
                        </div>

                        {/* Secondary row: filters */}
                        <div className="mt-3 flex flex-wrap gap-3 items-center">
                            {/* The initial dates are withheld on purpose while
                                "Desde sempre" is showing: DateRangePicker only
                                honours overrideLabel when it has no range of
                                its own. The calendar still opens on the current
                                month, so only the wording changes. */}
                            <DateRangePicker
                                onRangeSelect={handleDateRangeChange}
                                initialStartDate={pendingSpansAllMonths ? null : startDate}
                                initialEndDate={pendingSpansAllMonths ? null : endDate}
                                overrideLabel={pendingSpansAllMonths ? "Desde sempre" : null}
                            />
                            {/* Offered on the range shown, not on how the page was
                                reached. A dashboard counter links here with the
                                current month spelled out, and "Repor mês atual"
                                sitting next to a picker already reading
                                "01/08/2026 - 31/08/2026" said something was
                                narrowed when nothing was. By the same rule it
                                IS offered next to "Desde sempre": the backend
                                still calls that range the current month, but
                                the chip says otherwise and the button follows
                                the chip. */}
                            {(!isCurrentMonthRange || pendingSpansAllMonths) && (
                                <button
                                    type="button"
                                    onClick={handleResetDateRange}
                                    className="text-sm text-accent-ink underline hover:text-primary transition-colors"
                                    title="Voltar ao intervalo predefinido (mês atual)"
                                >
                                    Repor mês atual
                                </button>
                            )}
                            {/* The period changes meaning with the status, so it
                                says which date it is measuring. Same words as the
                                dashboard's ⓘ on the counter that links here. */}
                            {viewMode === "policies" && policyDateColumn === "cancel_date" && (
                                <span className="text-sm text-neutral-600">
                                    Período pela data de cancelamento
                                </span>
                            )}
                            {showUserFilter && (
                                <SimpleDropdown
                                    text="Consultor"
                                    options={userOptions}
                                    optionSelectCallback={handleUserFilter}
                                    selectedValue={teamFilter ? TEAM_OPTION : (selectedUserId || 0)}
                                    searchable
                                    searchPlaceholder="Pesquisar consultor..."
                                    emptyMessage="Nenhum consultor encontrado"
                                />
                            )}
                            {viewMode === "proposals" && (
                                <SimpleDropdown
                                    text="Estado Proposta"
                                    options={statusOptions}
                                    optionSelectCallback={handleStatusFilter}
                                    selectedValue={selectedStatusId || 0}
                                />
                            )}
                            {viewMode === "policies" && (
                                <SimpleDropdown
                                    text="Estado Apólice"
                                    options={policyStatusOptions}
                                    optionSelectCallback={handlePolicyStatusFilter}
                                    selectedValue={selectedPolicyStatusId || 0}
                                />
                            )}
                            {viewMode === "policies" && (
                                <div className="flex bg-white rounded-lg border border-neutral-100">
                                    <button
                                        onClick={() => toggleDisplayMode('grid')}
                                        className={`p-2 rounded-l-lg transition-all ${displayMode === 'grid' ? 'bg-primary text-white' : 'text-neutral-600 hover:bg-neutral-50'}`}
                                        title="Vista em grelha"
                                    >
                                        <IoGrid size={18} />
                                    </button>
                                    <button
                                        onClick={() => toggleDisplayMode('table')}
                                        className={`p-2 rounded-r-lg transition-all ${displayMode === 'table' ? 'bg-primary text-white' : 'text-neutral-600 hover:bg-neutral-50'}`}
                                        title="Vista em tabela"
                                    >
                                        <IoList size={18} />
                                    </button>
                                </div>
                            )}
                        </div>
                    </div>
                </section>

                {/* Arriving from a team counter narrows this list to several people
                    at once. The dropdown above names them as a group so the control
                    row cannot contradict itself; this says who they are and offers
                    the way out, in the same idiom as the banners below. */}
                {teamFilter && (
                    <div className="mt-4 bg-neutral-50 border border-neutral-100 rounded-2xl p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <p className="text-sm text-neutral-800">
                            A mostrar apenas <span className="font-semibold">{teamFilter.label}</span>
                            {teamFilter.names.length > 0 && <> — {formatNameList(teamFilter.names)}</>}.
                            {teamFilter.note && <span className="text-neutral-600"> {teamFilter.note}</span>}
                        </p>
                        {/* "Mostrar todos" read as "mostrar todos os diretores de
                            equipa" — que já estão todos aqui. O botão diz o que faz;
                            o que aparece a seguir depende do que o cargo pode ver.
                            Também evita ficar ao lado do "Mostrar todas" das datas. */}
                        <Button variant="dark" className="whitespace-nowrap self-start sm:self-auto"
                            onClick={() => handleUserFilter(0)}
                            title="Mostra a lista sem esta limitação"
                        >
                            Remover filtro
                        </Button>
                    </div>
                )}

                {/* Old pending proposals banner — only shown on default date
                    range, only on proposals tab, and never while the chip reads
                    "Desde sempre". This banner is corrective: it justifies rows
                    that appear DESPITE a chip naming a single month. Once the
                    chip says the scope is every month there is no exception
                    left to justify, and "estão incluídas automaticamente" reads
                    as an answer to a question nobody asked. */}
                {viewMode === "proposals" && !pendingSpansAllMonths && oldPendingProposalsGroups.length > 0 && (
                    <div className="mt-4 bg-blue-50 border border-blue-200 rounded-2xl p-4 flex items-start gap-3">
                        <span className="text-blue-400 text-xl leading-none mt-0.5">ℹ</span>
                        <div>
                            <p className="text-sm font-semibold text-blue-800 mb-1">
                                Propostas pendentes de meses anteriores
                            </p>
                            <p className="text-sm text-blue-700">
                                {oldPendingProposalsGroups.map((g, i) => (
                                    <span key={i}>
                                        <strong>{g.month} {g.year}</strong>{" "}
                                        ({g.count} {g.count === 1 ? "proposta" : "propostas"})
                                        {i < oldPendingProposalsGroups.length - 1 ? " · " : ""}
                                    </span>
                                ))}
                                {" "}estão incluídas automaticamente por ainda se encontrarem abertas.
                            </p>
                        </div>
                    </div>
                )}

                {/* LF-1415 — a search also finds the policies, and a proposal that
                    already became a policy is listed only there. Without this the
                    Propostas tab read zero for a consultant whose proposals were
                    all converted, with nothing saying where they went. */}
                {viewMode === "proposals" && search && searchProposalsInPoliciesCount > 0 && (
                    <div className="mt-6 bg-blue-50 border border-blue-200 rounded-lg p-4 flex items-center justify-between">
                        <p className="text-sm text-blue-800">
                            <span className="font-semibold">{searchProposalsInPoliciesCount}</span>{" "}
                            {searchProposalsInPoliciesCount === 1
                                ? "proposta desta pesquisa já é apólice."
                                : "propostas desta pesquisa já são apólices."}
                        </p>
                        <button
                            onClick={handleOpenPoliciesForSearch}
                            className="ml-4 px-4 py-2 bg-primary text-white text-sm font-semibold rounded-lg hover:bg-accent transition-colors whitespace-nowrap"
                        >
                            Ver no separador Apólices
                        </button>
                    </div>
                )}

                {/* Hidden policies banner */}
                {viewMode === "policies" && hiddenPoliciesCount > 0 && (
                    <div className="mt-6 bg-amber-50 border border-amber-300 rounded-2xl p-4 flex items-center justify-between">
                        <p className="text-sm text-amber-800">
                            <span className="font-semibold">{hiddenPoliciesCount}</span> {hiddenPoliciesCount === 1 ? 'apólice não está visível' : 'apólices não estão visíveis'} com o intervalo de datas atual.
                        </p>
                        <Button variant="dark" className="whitespace-nowrap ml-4"
                            onClick={handleShowAllPolicies}
                        >
                            Mostrar todas
                        </Button>
                    </div>
                )}

                <section className="mt-10 p-4 md:p-6 lg:p-10 bg-white rounded-2xl">
                    {hasNoItems && (
                        <span className="text-neutral-600">
                            {viewMode === "proposals"
                                ? "Não existem propostas com os filtros selecionados."
                                : "Não existem apólices com os filtros selecionados."}
                        </span>
                    )}

                    {!hasNoItems && viewMode === "policies" && displayMode === "table" ? (
                        <div>
                            <div className="overflow-x-auto">
                                <table className="w-full text-sm">
                                    <thead className="text-xs text-neutral-600 uppercase bg-neutral-50 border-b">
                                        <tr>
                                            <th className="px-4 py-3 text-left">Nº Apólice</th>
                                            <th className="px-4 py-3 text-left">Tipo</th>
                                            <th className="px-4 py-3 text-left">Data Início</th>
                                            {/* Without this the filter says "cancelled
                                                in August" while every row shows a start
                                                date from January, and each line looks
                                                like it does not belong in the list. */}
                                            {showCancelDate && (
                                                <th className="px-4 py-3 text-left">Data Cancelamento</th>
                                            )}
                                            <th className="px-4 py-3 text-left">Estado</th>
                                            <th className="px-4 py-3 text-right">API Base</th>
                                            <th className="px-4 py-3 text-right">API Comp.</th>
                                            <th className="px-4 py-3 text-right">API Total</th>
                                            <th className="px-4 py-3 text-left">Consultor</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-neutral-50">
                                        {paginatedPolicies.map((policy) => {
                                            const pStatus = effectivePolicyStatus(policy);
                                            const statusSlug = pStatus.slug;
                                            const statusName = pStatus.name;
                                            const statusBg = statusSlug === 'active' ? 'bg-green-100 text-green-800' : statusSlug === 'cancelled' ? 'bg-red-100 text-red-800' : 'bg-yellow-100 text-yellow-800';
                                            const totalApi = (parseFloat(policy.base_api) || 0) + (parseFloat(policy.complementary_api) || 0);
                                            return (
                                                <tr key={policy.id} className="hover:bg-neutral-50 cursor-pointer" onClick={() => {
                                                    cancelPendingSearch();
                                                    const href = policy.proposal_id
                                                        ? route("proposal.review-insurance-specific", { id: policy.proposal_id })
                                                        : route("proposal.review-policy", { id: policy.id });
                                                    router.visit(href);
                                                }}>
                                                    <td className="px-4 py-3 font-medium text-neutral-900">{policy.number}</td>
                                                    <td className="px-4 py-3 text-neutral-700">{policy.insuranceType?.acronym || policy.insurance_type?.acronym || '—'}</td>
                                                    <td className="px-4 py-3 text-neutral-700">{formatDate(policy.start_date)}</td>
                                                    {showCancelDate && (
                                                        <td className="px-4 py-3 text-neutral-700">{formatDate(policy.cancel_date)}</td>
                                                    )}
                                                    <td className="px-4 py-3">
                                                        <span className={`px-2 py-1 rounded-full text-xs font-medium ${statusBg}`}>
                                                            {statusName}
                                                        </span>
                                                    </td>
                                                    <td className="px-4 py-3 text-right font-mono text-neutral-800">{formatCurrency(policy.base_api)}</td>
                                                    <td className="px-4 py-3 text-right font-mono text-neutral-800">{formatCurrency(policy.complementary_api)}</td>
                                                    <td className="px-4 py-3 text-right font-mono font-semibold">{formatCurrency(totalApi)}</td>
                                                    <td className="px-4 py-3 text-neutral-700 text-xs">{policy.user?.name || '—'}</td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                            {totalPages > 1 && (
                                <div className="flex items-center justify-between border-t border-neutral-100 px-4 py-3 mt-2">
                                    <p className="text-sm text-neutral-600">
                                        {(currentPage - 1) * itemsPerPage + 1}–{Math.min(currentPage * itemsPerPage, filteredPolicies.length)} de {filteredPolicies.length} apólices
                                    </p>
                                    <div className="flex gap-1">
                                        <button
                                            onClick={() => setCurrentPage(p => Math.max(1, p - 1))}
                                            disabled={currentPage === 1}
                                            className="px-3 py-1 text-sm border rounded-lg disabled:opacity-40 hover:bg-neutral-50"
                                        >
                                            Anterior
                                        </button>
                                        {Array.from({ length: totalPages }, (_, i) => i + 1)
                                            .filter(p => p === 1 || p === totalPages || Math.abs(p - currentPage) <= 1)
                                            .reduce((acc, p, i, arr) => {
                                                if (i > 0 && p - arr[i - 1] > 1) acc.push('...');
                                                acc.push(p);
                                                return acc;
                                            }, [])
                                            .map((p, i) =>
                                                p === '...' ? (
                                                    <span key={`ellipsis-${i}`} className="px-2 py-1 text-sm text-neutral-600">...</span>
                                                ) : (
                                                    <button
                                                        key={p}
                                                        onClick={() => setCurrentPage(p)}
                                                        className={`px-3 py-1 text-sm border rounded-lg ${currentPage === p ? 'bg-primary text-white border-primary' : 'hover:bg-neutral-50'}`}
                                                    >
                                                        {p}
                                                    </button>
                                                )
                                            )}
                                        <button
                                            onClick={() => setCurrentPage(p => Math.min(totalPages, p + 1))}
                                            disabled={currentPage === totalPages}
                                            className="px-3 py-1 text-sm border rounded-lg disabled:opacity-40 hover:bg-neutral-50"
                                        >
                                            Seguinte
                                        </button>
                                    </div>
                                </div>
                            )}
                        </div>
                    ) : !hasNoItems && (
                        <div className="grid grid-cols-2 sm:grid-cols-4 md:grid-cols-6 lg:grid-cols-8 gap-4 md:gap-6">
                            {allItems.map((item) => {
                                if (item.type === 'proposal') {
                                    const proposal = item.data;
                                    const isMock = proposal.is_mock || proposal.id?.toString().startsWith('mock_');
                                    return (
                                        <div key={`proposal-${proposal.id}`} className="relative">
                                            {isMock && (
                                                <div className="absolute -top-2 -right-2 z-10 bg-orange-500 text-white text-xs font-bold px-2 py-1 rounded-full">
                                                    TREINO
                                                </div>
                                            )}
                                            <Link
                                                onClick={cancelPendingSearch}
                                                href={route(getTargetRoute(proposal.business_sector_id), {
                                                    id: proposal.id,
                                                })}
                                            >
                                                <EntityDisplay
                                                    id={proposal.id}
                                                    statusColor={getStatusColor(proposal, false)}
                                                    defaultColor="#333333"
                                                />
                                            </Link>
                                        </div>
                                    );
                                } else {
                                    const policy = item.data;
                                    const isMock = policy.is_mock || policy.id?.toString().startsWith('mock_');
                                    return (
                                        <div key={`policy-${policy.id}`} className="relative">
                                            {isMock && (
                                                <div className="absolute -top-2 -right-2 z-10 bg-orange-500 text-white text-xs font-bold px-2 py-1 rounded-full">
                                                    TREINO
                                                </div>
                                            )}
                                            <Link
                                                onClick={cancelPendingSearch}
                                                href={
                                                    policy.proposal_id
                                                        ? route("proposal.review-insurance-specific", {
                                                              id: policy.proposal_id,
                                                          })
                                                        : route("proposal.review-policy", { id: policy.id })
                                                }
                                            >
                                                <EntityDisplay
                                                    id={policy.number}
                                                    statusColor={getStatusColor(policy, true)}
                                                    defaultColor="#333333"
                                                />
                                            </Link>
                                        </div>
                                    );
                                }
                            })}
                        </div>
                    )}
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
