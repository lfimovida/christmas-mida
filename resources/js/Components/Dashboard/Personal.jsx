import { router, usePage } from "@inertiajs/react";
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
import {
    SECTOR_INSURANCES,
    SECTOR_OPTIONS,
    TwoColumns,
    useSector,
} from "@/Components/Dashboard/sectorLayout";
import { IoIosCheckmarkCircle } from "react-icons/io";
import { MdCancel } from "react-icons/md";
import { TbClockHour9Filled } from "react-icons/tb";
import { format, parseISO, startOfMonth, endOfMonth } from "date-fns";
import { formatDatePt } from "@/lib/formatPtDate";
import FilterBadge from "@/Components/Dashboard/FilterBadge";
import InfoTip from "@/Components/InfoTip";

// The ⓘ texts of this tab, in one place so the reference table in
// docs/dashboards/consultor.md and the screen cannot drift apart (LF-1390).
// Each one says WHAT is counted, WHOSE it is, and over WHICH period.
const PERIOD_NOTE = "Por defeito conta o mês atual; «Desde sempre» retira o limite de datas e o seletor do bloco permite escolher outro período.";

const HINTS = {
    wallet:
        "Soma da API (base + complementar) de todas as tuas apólices sem data de cancelamento, desde a data de início da tua carteira, sem limite de período. O valor à direita é o limiar de desbloqueio da carteira pessoal (20 000 API por defeito; pode ter um valor individual). O desbloqueio propriamente dito é calculado na geração de comissões sobre os 12 meses a partir dessa data — por isso a barra pode encher antes de a carteira desbloquear.",
    // Names the first day of the window when the server sends it (LF-1390:
    // 12 meses móveis, decided by André on 21/09/2026).
    fundingTarget: (from) =>
        `Soma do valor das escrituras registadas pela Direção Financeira em teu nome nos últimos 12 meses (12 meses móveis${from ? `, desde ${formatDatePt(parseISO(from))}` : ""}), comparada com a meta de financiamentos da L&F para 12 meses (375 000 € por defeito). Cada escritura conta durante um ano a partir da sua data, por isso a barra não volta a zero em janeiro. Escrituras feitas mas ainda por registar não entram.`,
    activePolicies:
        `Apólices tuas no estado «Ativa» e sem data de cancelamento. Período pela data de início da apólice. ${PERIOD_NOTE}`,
    cancelledPolicies:
        `Apólices tuas com data de cancelamento — é esse o campo que a Real Vida atualiza todos os meses e que as comissões usam; o estado «Cancelada» sozinho não chega. Período pela data de cancelamento. ${PERIOD_NOTE}`,
    refusedProposals:
        `Propostas de seguro submetidas por ti no estado «Recusada». Período pela data de submissão. ${PERIOD_NOTE}`,
    pendingProposals:
        `Propostas de seguro submetidas por ti num dos seis estados pendentes: validação, aceitação, pagamento, elementos, motivos médicos ou motivos genéricos. Período pela data de submissão — para veres todas as que continuam abertas, escolhe «Desde sempre».`,
    deedsDone:
        `Escrituras já realizadas E registadas pela Direção Financeira em teu nome — são estas que contam para a produção e para a meta. Período pela data da escritura. ${PERIOD_NOTE}`,
    deedsAwaitingRegistration:
        "Processos de crédito de que és responsável (ou que submeteste sem responsável atribuído) na fase «Escriturado» mas ainda sem escritura registada pela Direção Financeira. Contam em «Escriturados» na Intermediação, mas ainda não em «Efetuadas» nem na produção, porque o valor da escritura só entra no sistema com o registo. Período pela data em que o processo passou a «Escriturado».",
    deedsScheduled:
        "Processos de crédito de que és responsável (ou que submeteste sem responsável atribuído) na fase «Escrituras Agendada» — escritura marcada, ainda por realizar. Período pela data de submissão. Também contam em «Pendentes» na Intermediação.",
    deeded:
        `Processos de crédito de que és responsável (ou que submeteste sem responsável atribuído) na fase «Escriturado», com ou sem escritura registada. Período pela data de submissão da proposta. ${PERIOD_NOTE}`,
    discontinued:
        `Processos de crédito de que és responsável (ou que submeteste sem responsável atribuído) na fase «Descontinuado». Período pela data de submissão da proposta. ${PERIOD_NOTE}`,
    cancelledProcesses:
        `Processos de crédito de que és responsável (ou que submeteste sem responsável atribuído) na fase «Cancelado». Período pela data de submissão da proposta. ${PERIOD_NOTE}`,
    rgpdRefused:
        `Processos de crédito de que és responsável (ou que submeteste sem responsável atribuído) na fase «Recusado RGPD» — o cliente não aceitou o consentimento. Período pela data de submissão da proposta. ${PERIOD_NOTE}`,
    pendingProcesses:
        "Processos de crédito de que és responsável (ou que submeteste sem responsável atribuído) que ainda estão em curso — tudo o que não está em «Escriturado», «Descontinuado», «Cancelado» nem «Recusado RGPD»: RGPD, documentos, simulações, crédito aprovado e escritura agendada. Período pela data de submissão da proposta — para veres todos os que continuam em curso, escolhe «Desde sempre».",
    insuranceChart:
        "API (base + complementar) das tuas apólices no estado «Ativa» e sem data de cancelamento, somada por mês da data de início, no ano escolhido. Uma apólice cancelada deixa de contar no mês em que começou — é produção líquida de cancelamentos, a mesma regra das comissões.",
    fundingChart:
        "Valor das escrituras registadas pela Direção Financeira em teu nome, somado por mês da data da escritura, no ano escolhido. Escrituras por registar não entram.",
};

export default function PersonalDashboard({ resultados }) {
    const urlParams = new URLSearchParams(window.location.search);
    const [sector, changeSector] = useSector();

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
    // No link where «Rever Propostas» refuses the viewer (the Coordenador
    // Nacional — NationalCoordinatorBlockedRoutes): the counter stays, unlinked.
    const canReview = usePage().props?.routeAccess?.reviewProposals !== false;

    const policiesLink = (policyStatusId = null) => canReview && route('proposal.review', {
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
    const proposalsLink = (statusId = null) => canReview && route('proposal.review', {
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
    //
    // The exception is about the DESTINATION, never about the audience. It sent
    // route("processes") bare, so this tab's counter — the viewer's OWN
    // processes — opened a board scoped by role: invisible to a consultant,
    // whose board is already only theirs, and wrong for anyone with a team. A
    // Diretora de Equipa read 2 and opened 4. It goes through creditLink() like
    // the rest now (LF-1374).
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
    // Compared on the raw values, not on the percentage: that one is capped at
    // 100 by Math.min, so it can only ever say "full", never "past it".
    const fundingReached = maxValueFunding > 0 && currentValueFunding >= maxValueFunding;

    // "Navegar por objetivo" is the shared NavigatePerObjective now — client
    // request of 11 Aug: the cards should follow what the user actually uses.
    // The first three (this tab's core actions) are pinned; the other three
    // are earned by use, and these defaults keep day one identical to the
    // hand-written list this replaced.
    const objectiveFixed = ["simulate", "proposal-review", "processes"];
    const objectiveDefaults = ["leads-crm", "leads", "at-risk", "calendar"];

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-2xl rounded-tr-none flex flex-col">
            <div className="w-full h-full flex flex-col items-center" data-dashboard-card="Carteira pessoal">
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
                {/* Once unlocked the threshold moves OFF the bar and into this
                    sentence. On a full bar it was printed at the right-hand end
                    as a second figure — "42.924,82 API … 20.000 API" — which
                    reads as a target still to be met, and a smaller one than the
                    number beside it. As a fact about the past it is unambiguous,
                    and the bar is left with one number on it.
                    While it is still a target it stays on the bar, because
                    that is the only place it is shown. */}
                <span className="inline-flex items-center gap-1.5">
                    {walletUnlocked ? (
                        <span className="text-center text-xs text-green-700 font-bold">
                            ✓ Carteira pessoal desbloqueada aos {maxValueAPI.toLocaleString("de-DE")} API
                        </span>
                    ) : (
                        <span className="text-center text-xs">
                            Carteira pessoal por desbloquear
                        </span>
                    )}
                    <InfoTip label='O que conta em "Carteira pessoal"' side="bottom">
                        {HINTS.wallet}
                    </InfoTip>
                </span>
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
                            <div className="text-center absolute inset-0 flex justify-center items-center px-2 sm:px-4 text-accent-foreground text-sm sm:text-lg md:text-xl font-bold">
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

                    {/* The threshold, at the right-hand end — only while it is
                        still a threshold. Once unlocked the sentence above says
                        it instead. */}
                    {!walletUnlocked && (
                        <div className="text-center absolute inset-0 flex justify-end items-center px-2 sm:px-4 text-white font-bold text-sm sm:text-lg md:text-xl">
                            <span className="text-primary truncate">
                                {maxValueAPI.toLocaleString("de-DE")} API
                            </span>
                        </div>
                    )}
                </div>
            </div>

            <div className="mt-6 sm:mt-8 md:mt-10 w-full h-full flex flex-col items-center" data-dashboard-card="Meta de financiamentos">
                {/* The value on the left is the deeds of the last 12 rolling
                    months (DashboardController::index, LF-1390 — André's
                    decision of 21/09/2026, replacing the calendar year),
                    measured against the annual_amount setting
                    getFundingAnnualTarget() resolves. The caption says "12
                    meses" rather than "anual" so nobody reads it as
                    January–December. */}
                {/* Same rule as the wallet bar: once the target is met it stops
                    being a target, so it moves off the bar and into the
                    sentence. Left where it was, the question "quanto te falta?"
                    would sit on top of a full bar and never be answered — the
                    exact fault the wallet caption had. */}
                <span className="inline-flex items-center gap-1.5">
                    {fundingReached ? (
                        <span className="text-center text-xs text-green-700 font-bold">
                            ✓ Meta da L&amp;F de financiamentos dos últimos 12 meses atingida — {maxValueFunding.toLocaleString("de-DE")} €
                        </span>
                    ) : (
                        <span className="text-center text-xs">Financiamentos realizados face à meta da L&amp;F de financiamentos dos últimos 12 meses</span>
                    )}
                    <InfoTip label='O que conta em "Meta de financiamentos"' side="bottom">
                        {HINTS.fundingTarget(resultados?.funding?.from)}
                    </InfoTip>
                </span>
                <div className="mt-5 relative w-full h-8 sm:h-10 rounded-full bg-secondary">
                    <div
                        className="absolute top-0 left-0 h-full"
                        style={{ width: `${percentageFunding}%` }}
                    >
                        <div className="w-full h-full bg-accent rounded-full" />
                        {/* Same reason as the wallet bar above. */}
                        {percentageFunding >= 25 && (
                            <div className="text-center absolute inset-0 flex justify-center items-center px-2 sm:px-4 text-accent-foreground text-sm sm:text-lg md:text-xl font-bold">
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

                    {/* The target, at the right-hand end — only while it is still
                        a target. See the wallet bar above. */}
                    {!fundingReached && (
                        <div className="text-center absolute inset-0 flex justify-end items-center px-2 sm:px-4 text-white font-bold text-sm sm:text-lg md:text-xl">
                            <span className="text-primary truncate">
                                {maxValueFunding.toLocaleString("de-DE")} €
                            </span>
                        </div>
                    )}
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
                            hint={HINTS.activePolicies}
                            numberOfPolicies={resultados?.policies?.aprovadas ?? 0}
                            plusHyperLinkRoute={policiesLink(resultados?.policies?.active_status_id)}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Canceladas"
                            hint={HINTS.cancelledPolicies}
                            numberOfPolicies={resultados?.policies?.canceladas ?? 0}
                            plusHyperLinkRoute={policiesLink(resultados?.policies?.cancelled_status_id)}
                            Icon={<MdCancel size="20" color="#B91C1C" />}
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
                            hint={HINTS.refusedProposals}
                            numberOfPolicies={resultados?.proposals_insurance?.negadas ?? 0}
plusHyperLinkRoute={proposalsLink(resultados?.proposals_insurance?.refused_status_id)}
                            Icon={<MdCancel size="20" color="#B91C1C" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            hint={HINTS.pendingProposals}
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
                            hint={HINTS.insuranceChart}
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
                            hint={HINTS.deedsDone}
                            numberOfPolicies={resultados?.fundings?.efetuadas ?? 0}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        {/* Waiting on the Direção Financeira, not a failure. The
                            link only exists for whoever can open that queue. */}
                        <PolicyStatusCounter
                            status="Por registar"
                            hint={HINTS.deedsAwaitingRegistration}
                            numberOfPolicies={resultados?.fundings?.aguardam_registo ?? 0}
                            plusHyperLinkRoute={resultados?.fundings?.aguardam_registo_route ?? undefined}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                        {/* Scheduled is a waiting state, not a failure — same
                            clock icon as every other "Pendentes" counter. */}
                        <PolicyStatusCounter
                            status="Agendadas"
                            hint={HINTS.deedsScheduled}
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
                            hint={HINTS.deeded}
                            numberOfPolicies={resultados?.proposals_funding?.escriturados ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "escriturados" })}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Descontinuados"
                            hint={HINTS.discontinued}
                            numberOfPolicies={resultados?.proposals_funding?.descontinuados ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "descontinuados" })}
                            Icon={<MdCancel size="20" color="#B91C1C" />}
                        />
                        <PolicyStatusCounter
                            status="Cancelados"
                            hint={HINTS.cancelledProcesses}
                            numberOfPolicies={resultados?.proposals_funding?.cancelados ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "cancelados" })}
                            Icon={<MdCancel size="20" color="#B91C1C" />}
                        />
                        {/* "RGPD" leads deliberately. The label truncates in a
                            narrow track, and as "Recusados RGPD" the word that
                            fell off was the only one identifying it —
                            "Recusados …" sits one letter from "Recusadas", the
                            insurance-proposal counter on the other sector.
                            Leading with RGPD makes the identifying word the
                            last to go. */}
                        <PolicyStatusCounter
                            status="RGPD recusado"
                            hint={HINTS.rgpdRefused}
                            numberOfPolicies={resultados?.proposals_funding?.recusados_rgpd ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "recusados-rgpd" })}
                            Icon={<MdCancel size="20" color="#B91C1C" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            hint={HINTS.pendingProcesses}
                            numberOfPolicies={resultados?.proposals_funding?.pendentes ?? 0}
                            plusHyperLinkRoute={creditLink("processes", {})}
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
                            hint={HINTS.fundingChart}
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
            <div className="w-full pt-6 sm:pt-8 md:pt-12">
                <NavigatePerObjective fixed={objectiveFixed} defaults={objectiveDefaults} centerTitle />
            </div>
        </div>
    );
}
