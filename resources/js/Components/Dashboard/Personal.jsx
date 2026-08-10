import { useState } from "react";
import { router } from "@inertiajs/react";
import DateRangePicker from "@/Components/Dashboard/DateRangePicker";
import ProductionChart from "@/Components/Dashboard/ProductionChart";
// Kept: the "Produção Pessoal Mensal" charts are hidden further down, ready to
// be switched back on.
import MonthlyProductionChart from "@/Components/Dashboard/MonthlyProductionChard";
import TopWorkers from "@/Components/Dashboard/TopWorkers";
import NavigatePerObjective from "@/Components/Dashboard/NavigatePerObjective";
import PoliciesStatusCounter from "@/Components/Dashboard/PoliciesStatusCounter";
import PolicyStatusCounter from "./PolicyStatusCounter";
import SegmentedToggle, { PERIOD_OPTIONS } from "@/Components/Dashboard/SegmentedToggle";
import { IoIosCheckmarkCircle } from "react-icons/io";
import { MdCancel } from "react-icons/md";
import { TbClockHour9Filled } from "react-icons/tb";
import { FaShieldAlt, FaEuroSign } from "react-icons/fa";
import CardObjective from "./CardObjective";
import { format, startOfMonth, endOfMonth } from "date-fns";
import FilterBadge from "@/Components/Dashboard/FilterBadge";

/**
 * Which business the tab is showing. The two used to sit side by side in a
 * two-column grid; the revised design shows one at a time so each gets the
 * full width. Same switch component as the period, so the two read as the
 * same kind of control.
 *
 * The values are the BusinessSector slugs the backend already uses, so the URL
 * does not invent a third name for the same two things.
 */
const SECTOR_PARAM = "sector";
const SECTOR_INSURANCES = "insurances";
const SECTOR_FUNDINGS = "fundings";

const SECTOR_OPTIONS = [
    { value: SECTOR_INSURANCES, label: "Seguros", Icon: FaShieldAlt, title: "Apólices, propostas e produção de seguros" },
    { value: SECTOR_FUNDINGS, label: "Financiamentos", Icon: FaEuroSign, title: "Escrituras, intermediação e produção de financiamentos" },
];

/**
 * One row of the tab: two blocks side by side, with a real gutter between them.
 *
 * They used to be `lg:grid-cols-2 lg:gap-x-5`, which left exactly 20px between
 * the columns — the same 20px that separates two counters INSIDE a block.
 * Measured on screen: four counters, four identical 265px boxes, three
 * identical 20px gaps, so nothing said that "Ativas"/"Canceladas" belong to
 * Apólices and "Recusadas"/"Pendentes" to Propostas. Financiamentos was worse:
 * Escrituras' three and Intermediação's first three made one uniform strip of
 * six, and the block boundary fell in the middle of it.
 *
 * So the gutter is now several times the gap inside a block, which lets
 * proximity group the counters correctly on its own, and a hairline states the
 * break instead of leaving it implied. The rule is its own grid track rather
 * than a border on the second block: that keeps both blocks exactly the same
 * width, which a border-left plus padding would not.
 */
function TwoColumns({ children, rule = true }) {
    const [left, right] = children;

    return (
        <div className="flex flex-col gap-8 sm:gap-10 lg:grid lg:grid-cols-[minmax(0,1fr)_1px_minmax(0,1fr)] lg:gap-x-8 xl:gap-x-10 lg:gap-y-0 lg:items-start">
            {left}
            {/* Decorative: the grouping it marks is already carried by the two
                headings, so it stays out of the accessibility tree. */}
            <div
                className={`hidden lg:block self-stretch w-px ${rule ? "bg-gray-200" : ""}`}
                aria-hidden="true"
            />
            {right}
        </div>
    );
}

export default function PersonalDashboard({ resultados }) {
    const urlParams = new URLSearchParams(window.location.search);
    // Read from the URL so a reload, a bookmark, or Back from one of the
    // "Mais >>" lists returns to the sector you were on. Anything unrecognised
    // falls back to seguros rather than rendering an empty tab.
    const [sector, setSector] = useState(() =>
        urlParams.get(SECTOR_PARAM) === SECTOR_FUNDINGS ? SECTOR_FUNDINGS : SECTOR_INSURANCES
    );

    // Written straight into the address bar instead of through a visit: both
    // sectors already travel inside `resultados`, so a round trip would buy
    // nothing and cost a flicker on every click. replaceState and not
    // pushState because Back should leave the dashboard, not walk backwards
    // through toggle clicks. Absent means seguros, mirroring how `period` is
    // only in the URL when it is not the default.
    //
    // `router.page.url` has to move with it. Inertia re-writes the address bar
    // from its own copy of the URL on every scroll — handleScrollEvent →
    // saveScrollPositions → replaceState(page) — so touching only
    // window.history left the parameter to be wiped a second later, and Back
    // restored the sector-less URL. Undocumented property, but it is the same
    // bookkeeping Inertia does to itself; guarded so a future rename degrades
    // to "the toggle stops surviving reloads" rather than to a crash.
    const changeSector = (value) => {
        setSector(value);

        const params = new URLSearchParams(window.location.search);
        if (value === SECTOR_FUNDINGS) {
            params.set(SECTOR_PARAM, value);
        } else {
            params.delete(SECTOR_PARAM);
        }

        const query = params.toString();
        const url = query ? `${window.location.pathname}?${query}` : window.location.pathname;

        if (router.page) {
            router.page.url = url;
        }
        window.history.replaceState({ ...window.history.state, url }, '', url);
    };
    const handleDateRangeChange = (type, range) => {
        const params = new URLSearchParams(window.location.search);
        
        if (range && range.startDate && range.endDate) {
            const startDate = format(range.startDate, 'yyyy-MM-dd');
            const endDate = format(range.endDate, 'yyyy-MM-dd');
            
            // Set the appropriate parameter based on the type
            switch(type) {
                case 'policies':
                    params.set('policies_start_date', startDate);
                    params.set('policies_end_date', endDate);
                    break;
                case 'insurance_proposals':
                    params.set('insurance_proposals_start_date', startDate);
                    params.set('insurance_proposals_end_date', endDate);
                    break;
                case 'fundings':
                    params.set('fundings_start_date', startDate);
                    params.set('fundings_end_date', endDate);
                    break;
                case 'funding_proposals':
                    params.set('funding_proposals_start_date', startDate);
                    params.set('funding_proposals_end_date', endDate);
                    break;
            }
        } else {
            // Remove parameters if range is cleared
            switch(type) {
                case 'policies':
                    params.delete('policies_start_date');
                    params.delete('policies_end_date');
                    break;
                case 'insurance_proposals':
                    params.delete('insurance_proposals_start_date');
                    params.delete('insurance_proposals_end_date');
                    break;
                case 'fundings':
                    params.delete('fundings_start_date');
                    params.delete('fundings_end_date');
                    break;
                case 'funding_proposals':
                    params.delete('funding_proposals_start_date');
                    params.delete('funding_proposals_end_date');
                    break;
            }
        }
        
        // Reload the dashboard with new parameters
        router.get(route('dashboard'), Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ['resultados']
        });
    };
    // Page-level scope. Default (no param) is the current month; "all" drops the
    // date bounds on every block that has no range of its own.
    const allTime = urlParams.get('period') === 'all';

    const setScope = (scope) => {
        const params = new URLSearchParams(window.location.search);

        // Switching scope resets the per-block ranges, otherwise a block left on
        // a custom period would silently ignore the choice just made.
        ['policies', 'insurance_proposals', 'fundings', 'funding_proposals'].forEach((p) => {
            params.delete(`${p}_start_date`);
            params.delete(`${p}_end_date`);
        });

        if (scope === 'all') {
            params.set('period', 'all');
        } else {
            params.delete('period');
        }

        router.get(route('dashboard'), Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ['resultados'],
        });
    };

    // Every destination list keeps its own date filter, defaulting to the
    // current month, so the dashboard's period has to travel with the link —
    // otherwise a counter of 96 opens a list showing none of them. The wide
    // lower bound mirrors the list's own "Mostrar todas" button.
    const periodParams = (prefix) => {
        const start = urlParams.get(`${prefix}_start_date`);
        const end = urlParams.get(`${prefix}_end_date`);

        if (start && end) return { start_date: start, end_date: end };
        // "Desde sempre" drops the bounds on the counter entirely, so the link
        // must not cap at today: a policy can start next month, and closing the
        // range on the current date made a counter of 6 open a list of 4.
        if (allTime) return { start_date: '2000-01-01', end_date: '2100-12-31' };

        // The default is the current month and the counters DO apply it, so the
        // link has to say so out loud. Sending nothing worked by luck on the
        // insurance lists, which default to this month too, but the credit lists
        // have no date default — a counter of 0 opened a list of everything.
        const today = new Date();
        return {
            start_date: format(startOfMonth(today), 'yyyy-MM-dd'),
            end_date: format(endOfMonth(today), 'yyyy-MM-dd'),
        };
    };

    // user_id keeps the list on the person the counter is about: for a director
    // it defaults to the whole team, so a personal count of 5 opened a list of 6.
    // The status id pre-selects the list's own status filter, so "Canceladas"
    // lands on cancelled policies rather than on everything.
    const policiesLink = (policyStatusId = null) => route('proposal.review', {
        view: 'policies',
        user_id: resultados?.viewer_id,
        ...(policyStatusId ? { policy_status_id: policyStatusId } : {}),
        ...periodParams('policies'),
    });

    // The status id pre-selects the list's own filter. "pending" is a group of
    // six statuses rather than one, so it travels as a sentinel the backend
    // expands — see ProposalStatus::PENDING_FILTER_VALUE. Like every other
    // counter here it carries the period, which periodParams() renders as the
    // month or as the unbounded range the picker labels "Desde sempre".
    const proposalsLink = (statusId = null) => route('proposal.review', {
        user_id: resultados?.viewer_id,
        ...(statusId ? { status_id: statusId } : {}),
        ...periodParams('insurance_proposals'),
    });


    // The credit lists take the same narrowing the counters use — one person —
    // but deliberately NO period. The process pages date-filter on created_at
    // while grouping the cards by the deed date, so a link carrying the
    // counter's month put a chip reading "01 ago - 31 ago 2026" above a folder
    // headed "Outubro 2026": two different dates on one screen, which reads as
    // a bug. Decided 5 Aug — the period stays on the counter, the process list
    // shows every process in that state. The trade-off is accepted: a
    // month-bound counter can open a longer list.
    //
    // Every destination is a state the process area already has, and each end
    // state has its own counter. "Pendentes" is the exception: it spans every
    // open stage and no single page shows that, so it opens the process index.
    const creditLink = (routeName, params) => route(routeName, {
        ...params,
        consultant_id: resultados?.viewer_id,
    });

    // SUM() comes back as a string from the driver — coerce before formatting.
    const currentValueAPI = Number(resultados?.api?.current ?? 0);
    const maxValueAPI = Number(resultados?.api?.max ?? 20000);
    const percentageAPI = Math.min(maxValueAPI > 0 ? (currentValueAPI / maxValueAPI) * 100 : 0, 100);
    const walletUnlocked = resultados?.api?.wallet_unlocked ?? false;

    const currentValueFunding = Number(resultados?.funding?.current ?? 0);
    const maxValueFunding = Number(resultados?.funding?.max ?? 375000);
    const percentageFunding = Math.min(maxValueFunding > 0 ? (currentValueFunding / maxValueFunding) * 100 : 0, 100);

    // One list feeding both the mobile grid and the desktop rail — they were
    // two hand-kept copies of the same cards. Order and contents follow the
    // revised design; "Apoio ao Cliente" and "Submeter" came out of it (both
    // pointed at the placeholder page, so nothing was lost). "Propostas" is
    // the insurance review list and "Processos de Crédito" the credit one —
    // they used to share /processos, which made one of them redundant.
    const comingSoon = (feature) => `${route("coming-soon")}?feature=${encodeURIComponent(feature)}`;
    const objectiveCards = [
        { title: "Simular", route: route("simulate") },
        { title: "Propostas", route: route("proposal.review") },
        { title: "Processos de Crédito", route: route("processes") },
        { title: "Leads", route: route("dashboard.leads") },
        { title: "Cancelados", route: comingSoon("Cancelados") },
        { title: "Pagamentos em Atraso", route: comingSoon("Pagamentos em Atraso") },
        { title: "Calendário", route: route("calendar") },
    ];

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col">
            <div className="w-full h-full flex flex-col items-center">
                {/* Both states are STATEMENTS, deliberately — not the question
                    this used to ask ("Quanto falta para o desbloqueio da tua
                    carteira?"). That question can sit on top of a FULL bar,
                    because the two sides measure different things: the bar is
                    `visiblePolicies()->whereNull('cancel_date')->sum(...)`, all
                    time, while the unlock reads users.wallet_unlocked, written
                    only during commission generation over the 12 months from
                    unlock_start_date. Reproduced with 42.924,82 API against a
                    20.000 threshold — bar at 100%, asking how much was missing,
                    and never answering.
                    The "Quanto te falta para…" wording (the shape used on the
                    fundings bar below) can only come back once the sum is
                    scoped to that same 12-month window. */}
                {walletUnlocked ? (
                    <span className="text-center text-xs text-green-600 font-bold">✓ Carteira pessoal desbloqueada</span>
                ) : (
                    <span className="text-center text-xs">
                        Carteira pessoal por desbloquear
                    </span>
                )}
                <div className="mt-5 relative w-full h-8 sm:h-10 rounded-full bg-secondary">
                    <div
                        className="absolute top-0 left-0 h-full"
                        style={{ width: `${percentageAPI}%` }}
                    >
                        <div className="w-full h-full bg-accent rounded-full" />
                        {/* Whoever is starting out has a sliver of a bar, and the
                            figure printed inside it came out as "8…". Below a
                            quarter it moves outside, in dark text. */}
                        {percentageAPI >= 25 && (
                            <div className="text-center absolute inset-0 flex justify-center items-center px-2 sm:px-4 text-white text-sm sm:text-lg md:text-xl font-bold">
                                <span className="truncate">
                                    {currentValueAPI.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })} API
                                </span>
                            </div>
                        )}
                    </div>

                    {percentageAPI < 25 && (
                        <div
                            className="absolute inset-y-0 flex items-center pointer-events-none"
                            style={{ left: `calc(${percentageAPI}% + 0.75rem)` }}
                        >
                            <span className="text-primary font-bold text-sm sm:text-lg md:text-xl whitespace-nowrap">
                                {currentValueAPI.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })} API
                            </span>
                        </div>
                    )}

                    {/* Text inside the progress bar */}
                    <div className="text-center absolute inset-0 flex justify-end items-center px-2 sm:px-4 text-white font-bold text-sm sm:text-lg md:text-xl">
                        <span className="text-primary truncate">
                            {maxValueAPI.toLocaleString("de-DE")} API
                        </span>
                    </div>
                </div>
            </div>

            <div className="mt-6 sm:mt-8 md:mt-10 w-full h-full flex flex-col items-center">
                {/* Deliberately NOT "meta anual", though the setting behind the
                    375.000 is called annual_amount and resolved by
                    getFundingAnnualTarget(): the value on the left is
                    `$user->fundings()->sum('deed_amount')` with NO date filter,
                    so it is every deed ever, not this year's. The two agree only
                    because the database has no deeds before 2026 — from January
                    2027 the bar starts adding last year's production to a
                    one-year target. Say "anual" only after the sum is scoped to
                    the year. */}
                <span className="text-center text-xs">Quanto te falta para atingir a meta da L&amp;F de financiamentos</span>
                <div className="mt-5 relative w-full h-8 sm:h-10 rounded-full bg-secondary">
                    <div
                        className="absolute top-0 left-0 h-full"
                        style={{ width: `${percentageFunding}%` }}
                    >
                        <div className="w-full h-full bg-accent rounded-full" />
                        {/* Same reason as the wallet bar above. */}
                        {percentageFunding >= 25 && (
                            <div className="text-center absolute inset-0 flex justify-center items-center px-2 sm:px-4 text-white text-sm sm:text-lg md:text-xl font-bold">
                                <span className="truncate">
                                    {currentValueFunding.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })} €
                                </span>
                            </div>
                        )}
                    </div>

                    {percentageFunding < 25 && (
                        <div
                            className="absolute inset-y-0 flex items-center pointer-events-none"
                            style={{ left: `calc(${percentageFunding}% + 0.75rem)` }}
                        >
                            <span className="text-primary font-bold text-sm sm:text-lg md:text-xl whitespace-nowrap">
                                {currentValueFunding.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })} €
                            </span>
                        </div>
                    )}

                    {/* Text inside the progress bar */}
                    <div className="text-center absolute inset-0 flex justify-end items-center px-2 sm:px-4 text-white font-bold text-sm sm:text-lg md:text-xl">
                        <span className="text-primary truncate">
                            {maxValueFunding.toLocaleString("de-DE")} €
                        </span>
                    </div>
                </div>
            </div>
            {/* Sector switch on the left, page-level period scope on the right.
                The same segmented control for both, so they read as the same
                kind of thing. The sector keeps its words on small screens: a
                shield and a euro sign are a guess on their own. */}
            <div className="mt-6 sm:mt-8 md:mt-10 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <SegmentedToggle
                    value={sector}
                    onChange={changeSector}
                    options={SECTOR_OPTIONS}
                    hintLabel="Que negócio mostrar"
                    keepLabels
                />
                <SegmentedToggle
                    label="Estatísticas de"
                    value={allTime ? 'all' : 'month'}
                    onChange={setScope}
                    options={PERIOD_OPTIONS}
                />
            </div>

            {/* One sector at a time — the switch above replaces the SEGUROS /
                FINANCIAMENTOS pills that used to head two side-by-side columns.
                Each sector lays out as two blocks of counters on one row and
                chart + podium on the next. The old version needed a subgrid to
                keep the two sectors' rows aligned; with a single sector on
                screen there is nothing left to align. */}
            <div className="mt-5 sm:mt-6 flex flex-col gap-8 sm:gap-12">
                {sector === SECTOR_INSURANCES ? (
                <>
                <TwoColumns>
                    <div className="min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                        <span className="flex items-center gap-2 flex-wrap">
                            <span className="text-primary font-black text-xl sm:text-2xl">Apólices</span>
                            <FilterBadge
                                startDate={urlParams.get('policies_start_date')}
                                endDate={urlParams.get('policies_end_date')}
                                onClear={() => handleDateRangeChange('policies', null)}
                            />
                        </span>
                        <DateRangePicker 
                            onRangeSelect={(range) => handleDateRangeChange('policies', range)}
                            initialStartDate={urlParams.get('policies_start_date')}
                            initialEndDate={urlParams.get('policies_end_date')}
                            overrideLabel={allTime ? "Desde sempre" : null}
                        />
                    </div>
                    <div className="mt-5 grid grid-cols-2 gap-3 sm:gap-x-5">
                        <PolicyStatusCounter
                            status="Ativas"
                            hint="Apólices ativas e não canceladas. Período pela data de início da apólice."
                            numberOfPolicies={resultados?.policies?.aprovadas ?? 0}
                            plusHyperLinkRoute={policiesLink(resultados?.policies?.active_status_id)}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Canceladas"
                            hint="Apólices com data de cancelamento — é esse o campo que a Real Vida atualiza todos os meses e que as comissões usam. Período pela data de cancelamento."
                            numberOfPolicies={resultados?.policies?.canceladas ?? 0}
                            plusHyperLinkRoute={policiesLink(resultados?.policies?.cancelled_status_id)}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                    </div>
                    </div>

                    <div className="min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                        <span className="flex items-center gap-2 flex-wrap">
                            <span className="text-primary font-black text-xl sm:text-2xl">Propostas</span>
                            <FilterBadge
                                startDate={urlParams.get('insurance_proposals_start_date')}
                                endDate={urlParams.get('insurance_proposals_end_date')}
                                onClear={() => handleDateRangeChange('insurance_proposals', null)}
                            />
                        </span>
                        <DateRangePicker 
                            onRangeSelect={(range) => handleDateRangeChange('insurance_proposals', range)}
                            initialStartDate={urlParams.get('insurance_proposals_start_date')}
                            initialEndDate={urlParams.get('insurance_proposals_end_date')}
                            overrideLabel={allTime ? "Desde sempre" : null}
                        />
                    </div>
                    <div className="mt-5 grid grid-cols-2 gap-3 sm:gap-x-5">
                        <PolicyStatusCounter
                            status="Recusadas"
                            hint="Propostas de seguro recusadas. Período pela data de submissão."
                            numberOfPolicies={resultados?.proposals_insurance?.negadas ?? 0}
plusHyperLinkRoute={proposalsLink(resultados?.proposals_insurance?.refused_status_id)}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            hint="Propostas de seguro que estão neste momento em alguma fase pendente: validação, aceitação, elementos, informação médica ou pagamento. Período pela data de submissão — para veres todas as que continuam abertas, escolhe «Desde sempre»."
                            numberOfPolicies={resultados?.proposals_insurance?.pendentes ?? 0}
                            plusHyperLinkRoute={proposalsLink('pending')}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    </div>
                </TwoColumns>

                {/* Chart on the left, podium on the right — the sector is
                    already named by the switch above, but the title stays
                    because the two charts differ in unit (API vs €). No rule
                    down the middle here — the chart is already a card, so its
                    own edge marks the boundary that the counters above had
                    nothing to mark theirs with. The gutter is still the same
                    width, so the two rows line up down the page. */}
                <TwoColumns rule={false}>
                    <div className="min-w-0">
                        <ProductionChart
                            title="Produção · Seguros"
                            subtitle="Pessoal"
                            inputData={resultados?.production?.insurance?.yearly || resultados?.production?.yearly || []}
                            selectedYear={urlParams.get('production_yearly_year') ? parseInt(urlParams.get('production_yearly_year')) : null}
                        />
                    </div>
                    <div className="min-w-0"><TopWorkers type="Seguros" resultados={resultados} /></div>
                </TwoColumns>

                {/* "Produção Pessoal Mensal" (insurances) — hidden: the design
                    only has one chart per sector. The backend still sends
                    production.insurance.monthly, so re-enabling this block is
                    all it takes to bring it back.
                <div className="mt-6 sm:mt-8 md:mt-10">
                    <MonthlyProductionChart
                        inputData={resultados?.production?.insurance?.monthly || resultados?.production?.monthly || []}
                        selectedMonth={urlParams.get('production_monthly_month') ? parseInt(urlParams.get('production_monthly_month')) : null}
                        selectedYear={urlParams.get('production_monthly_year') ? parseInt(urlParams.get('production_monthly_year')) : null}
                    />
                </div>
                */}
                </>
                ) : (
                <>
                <TwoColumns>
                    <div className="min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                        <span className="flex items-center gap-2 flex-wrap">
                            <span className="text-primary font-black text-xl sm:text-2xl">Escrituras</span>
                            <FilterBadge
                                startDate={urlParams.get('fundings_start_date')}
                                endDate={urlParams.get('fundings_end_date')}
                                onClear={() => handleDateRangeChange('fundings', null)}
                            />
                        </span>
                        <DateRangePicker 
                            onRangeSelect={(range) => handleDateRangeChange('fundings', range)}
                            initialStartDate={urlParams.get('fundings_start_date')}
                            initialEndDate={urlParams.get('fundings_end_date')}
                            overrideLabel={allTime ? "Desde sempre" : null}
                        />
                    </div>
                    {/* Three states, because a deed has three: feita e registada,
                        feita mas por registar, e ainda por fazer. The middle one
                        used to be a grey line of prose under the block; as a
                        counter it also makes the two blocks reconcile on screen —
                        Efetuadas + Por registar equals the "Escriturados" of
                        Intermediação.
                        Ordered by how far along the deed is, which puts the two
                        "already happened" figures side by side and leaves the
                        one that has not happened yet at the end. */}
                    <div className="mt-5 grid grid-cols-2 xl:grid-cols-3 gap-3 sm:gap-x-5 gap-y-6">
                        <PolicyStatusCounter
                            status="Efetuadas"
                            hint="Escrituras já realizadas E registadas pela Direção Financeira — são estas que contam para a produção. Período pela data da escritura."
                            numberOfPolicies={resultados?.fundings?.efetuadas ?? 0}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        {/* Waiting on the Direção Financeira, not a failure. The
                            link only exists for whoever can open that queue. */}
                        <PolicyStatusCounter
                            status="Por registar"
                            hint="Escrituras já feitas mas ainda por registar pela Direção Financeira. Contam em «Escriturados» na Intermediação, mas ainda não em «Efetuadas» nem na produção, porque o valor da escritura só entra no sistema com o registo. Período pela data da escritura."
                            numberOfPolicies={resultados?.fundings?.aguardam_registo ?? 0}
                            plusHyperLinkRoute={resultados?.fundings?.aguardam_registo_route ?? undefined}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                        {/* Scheduled is a waiting state, not a failure — same
                            clock icon as every other "Pendentes" counter. */}
                        <PolicyStatusCounter
                            status="Agendadas"
                            hint="Processos na fase «Escrituras Agendada» — escritura marcada, ainda por realizar."
                            numberOfPolicies={resultados?.fundings?.agendadas ?? 0}
                            plusHyperLinkRoute={creditLink("process.stage", { stage: "Escrituras Agendada" })}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    </div>

                    <div className="min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                        <span className="flex items-center gap-2 flex-wrap">
                            <span className="text-primary font-black text-xl sm:text-2xl">Intermediação</span>
                            <FilterBadge
                                startDate={urlParams.get('funding_proposals_start_date')}
                                endDate={urlParams.get('funding_proposals_end_date')}
                                onClear={() => handleDateRangeChange('funding_proposals', null)}
                            />
                        </span>
                        <DateRangePicker
                            onRangeSelect={(range) => handleDateRangeChange('funding_proposals', range)}
                            initialStartDate={urlParams.get('funding_proposals_start_date')}
                            initialEndDate={urlParams.get('funding_proposals_end_date')}
                            overrideLabel={allTime ? "Desde sempre" : null}
                        />
                    </div>
                    {/* Five counters in half the width now, so the third column
                        only comes in at xl — at lg they were shaving digits. */}
                    <div className="mt-5 grid grid-cols-2 xl:grid-cols-3 gap-3 sm:gap-x-5 gap-y-6">
                        {/* Credit counters link to the process list, not to the
                            insurance policies page. "Descontinuados" and
                            "Pendentes" span several stages, so they open the
                            full list instead of a single-stage view that would
                            show fewer rows than the number above it. */}
                        <PolicyStatusCounter
                            status="Escriturados"
                            hint="Processos na fase «Escriturado». Período pela data de submissão da proposta."
                            numberOfPolicies={resultados?.proposals_funding?.escriturados ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "escriturados" })}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Descontinuados"
                            hint="Processos na fase «Descontinuado». Período pela data de submissão da proposta."
                            numberOfPolicies={resultados?.proposals_funding?.descontinuados ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "descontinuados" })}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Cancelados"
                            hint="Processos na fase «Cancelado». Período pela data de submissão da proposta."
                            numberOfPolicies={resultados?.proposals_funding?.cancelados ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "cancelados" })}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Recusados RGPD"
                            hint="Processos recusados no consentimento RGPD. Período pela data de submissão da proposta."
                            numberOfPolicies={resultados?.proposals_funding?.recusados_rgpd ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "recusados-rgpd" })}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            hint="Processos que estão neste momento em curso — os que ainda não foram escriturados, descontinuados, cancelados nem recusados por RGPD. Abrange as fases de RGPD, documentos, simulações, crédito aprovado e escritura agendada. Período pela data de submissão da proposta — para veres todos os que continuam em curso, escolhe «Desde sempre»."
                            numberOfPolicies={resultados?.proposals_funding?.pendentes ?? 0}
                            plusHyperLinkRoute={route("processes")}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    </div>
                </TwoColumns>

                {/* Same as the seguros chart row — no rule, matching gutter. */}
                <TwoColumns rule={false}>
                    <div className="min-w-0">
                        <ProductionChart
                            title="Produção · Financiamentos"
                            subtitle="Pessoal"
                            inputData={resultados?.production?.funding?.yearly || []}
                            yearParam="production_funding_yearly_year"
                            selectedYear={urlParams.get('production_funding_yearly_year') ? parseInt(urlParams.get('production_funding_yearly_year')) : null}
                            unit="€"
                        />
                    </div>
                    <div className="min-w-0"><TopWorkers type="Financiamentos" resultados={resultados} /></div>
                </TwoColumns>

                {/* "Produção Pessoal Mensal" (fundings) — hidden, see the note
                    in the insurances branch.
                <div className="mt-6 sm:mt-8 md:mt-10">
                    <MonthlyProductionChart
                        inputData={resultados?.production?.funding?.monthly || []}
                        selectedMonth={urlParams.get('production_monthly_month') ? parseInt(urlParams.get('production_monthly_month')) : null}
                        selectedYear={urlParams.get('production_monthly_year') ? parseInt(urlParams.get('production_monthly_year')) : null}
                        unit="€"
                    />
                </div>
                */}
                </>
                )}
            </div>
            <div className="w-full pt-6 sm:pt-8 md:pt-12 h-full flex flex-col items-center">
                <span className="text-primary pb-3 sm:pb-4 font-black text-lg sm:text-xl">
                    Navegar por objetivo
                </span>
                <div className="bg-primary-light rounded-3xl w-full p-3 sm:p-5">
                    {/* Mobile: Grid layout (columns) */}
                    <div className="grid grid-cols-2 sm:hidden gap-2">
                        {objectiveCards.map((card) => (
                            <CardObjective key={card.title} title={card.title} route={card.route} />
                        ))}
                    </div>

                    {/* Desktop: Horizontal scroll layout */}
                    <div className="hidden sm:flex items-center h-28">
                        {/* Mais Button */}
                        <span className="text-xs sm:text-sm text-primary whitespace-nowrap flex-shrink-0 mr-4">{`<< Mais`}</span>

                        {/* Cards Container */}
                        <div className="flex space-x-2 overflow-x-auto flex-1">
                            {objectiveCards.map((card) => (
                                <CardObjective key={card.title} title={card.title} route={card.route} />
                            ))}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
