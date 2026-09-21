import { router } from "@inertiajs/react";
import DateRangePicker from "@/Components/Dashboard/DateRangePicker";
import ProductionChart from "@/Components/Dashboard/ProductionChart";
import NavigatePerObjective from "@/Components/Dashboard/NavigatePerObjective";
import PolicyStatusCounter from "@/Components/Dashboard/PolicyStatusCounter";
import TeamProduction from "@/Components/Dashboard/TeamProduction";
import TeamMemberCarousel from "@/Components/Dashboard/TeamMemberCarousel";
import FilterBadge from "@/Components/Dashboard/FilterBadge";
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
import { format, startOfMonth, endOfMonth } from "date-fns";

/**
 * Wording for the picker, taken from the job title the members share.
 *
 * The same tab is the DE's consultants, the DDJ's directors and the CEO's
 * DE's / DDJ's / C's tabs, so the heading is derived from who is actually on
 * the rail rather than hard-coded per role.
 */
function pickerCopy(members) {
    const roles = new Set(members.map((member) => member.role).filter(Boolean));
    if (roles.size !== 1) {
        return {
            label: "Equipa",
            hint: "Seleciona o membro da equipa que queres analisar",
            searchPlaceholder: "Procura aqui um membro da equipa...",
        };
    }

    const role = [...roles][0];
    const lower = role.toLowerCase();

    return {
        label: "Equipa",
        hint: `Seleciona o ${lower} que queres analisar`,
        searchPlaceholder: `Procura aqui um ${lower}...`,
    };
}

export default function TeamDashboard({ resultados }) {
    const urlParams = new URLSearchParams(window.location.search);
    const [sector, changeSector] = useSector();

    const members = resultados?.team?.members ?? [];
    const selectedMember = resultados?.team?.selected ?? null;
    const copy = pickerCopy(members);

    // The charts belong to whoever the carousel is pointing at, so they say so —
    // "Produção Pessoal" was left over from the personal tab and was wrong here
    // in both readings. It goes on a line of its own under the title rather than
    // inside it: "Produção de Patrícia Lemos e equipa · Financiamentos" wrapped
    // to two lines and left the two charts at different baselines, with the "·"
    // dangling at the end of the first.
    //
    // WHO the charts are about — and only that. How it is counted travels
    // separately, in the one vocabulary the switch and the production list
    // already use ("Individual" / "Com equipa").
    //
    // This line used to carry both and needed three phrasings to do it: "A
    // equipa" / "Toda a estrutura" with nobody picked, and "Sandra Vilela e
    // equipa" once someone was. Worse, the individual mode read "A equipa" —
    // the word "equipa" on screen precisely where teams are NOT counted. And
    // "Toda a estrutura" was only ever true with nobody selected: with one
    // director picked it is that director's structure, not the district's.
    const selectedName = members.find((member) => member.id === selectedMember)?.name;
    const productionSubject = selectedName ?? "A equipa";

    // The podiums are team-wide by nature — a top 3 of one person is not a top.
    // With someone picked, every other block narrows to them, so a team-scoped
    // podium alongside would contradict what is on screen: the funding block
    // read "0 pendentes" next to "há 3 processos em curso", both true but of
    // different groups.
    const showPodiums = selectedMember === null;

    // Every reload stays on the page we are on. This component backs four
    // different tabs (Equipa, DE's, DDJ's, C's) and a hard-coded
    // route('dashboard.team') used to bounce the CEO out of whichever one they
    // had open.
    const reload = (params) => {
        router.get(window.location.pathname, Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ['resultados']
        });
    };


    // One entry per date picker on the tab. Keeping the parameter names in a
    // table means adding a block is a one-line change and the set/delete halves
    // can never fall out of step.
    const DATE_FILTERS = {
        policies: 'team_policies',
        insurance_proposals: 'team_insurance_proposals',
        fundings: 'team_fundings',
        funding_proposals: 'team_funding_proposals',
    };

    const handleDateRangeChange = (type, range) => {
        const params = new URLSearchParams(window.location.search);
        const prefix = DATE_FILTERS[type];
        if (!prefix) return;

        if (range && range.startDate && range.endDate) {
            params.set(`${prefix}_start_date`, format(range.startDate, 'yyyy-MM-dd'));
            params.set(`${prefix}_end_date`, format(range.endDate, 'yyyy-MM-dd'));
        } else {
            params.delete(`${prefix}_start_date`);
            params.delete(`${prefix}_end_date`);
        }

        reload(params);
    };

    const handleMemberSelect = (memberId) => {
        const params = new URLSearchParams(window.location.search);

        if (memberId === null) {
            params.delete('team_member');
        } else {
            params.set('team_member', memberId);
        }

        reload(params);
    };

    // Page-level scope. Default (no param) is the current month; "all" drops the
    // date bounds on every block that has no range of its own. Same control as
    // the Pessoal tab — without it the counters default to the current month
    // with no way to reach the accumulated totals.
    const allTime = urlParams.get('period') === 'all';

    const setScope = (scope) => {
        const params = new URLSearchParams(window.location.search);

        // Switching scope resets the per-block ranges, otherwise a block left on
        // a custom period would silently ignore the choice just made.
        Object.values(DATE_FILTERS).forEach((prefix) => {
            params.delete(`${prefix}_start_date`);
            params.delete(`${prefix}_end_date`);
        });

        if (scope === 'all') {
            params.set('period', 'all');
        } else {
            params.delete('period');
        }

        reload(params);
    };

    // Whether each person in the carousel stands for themselves or for their
    // structure. Only offered when it changes something — see team.scope_available.
    //
    // Unlike setScope above this does NOT clear the per-block ranges: changing
    // WHO is counted does not change WHEN, so a block left on its own period
    // keeps it.
    const teamScope = resultados?.team?.scope === 'team';
    const scopeAvailable = resultados?.team?.scope_available ?? false;

    // The two production charts carry `data-dashboard-card` but had no ⓘ: the
    // only cards on this tab without one (LF-1391 — the counters got theirs in
    // the same pass that gave the Pessoal tab its own). They say WHAT is summed
    // and by which date, and whether the people on the rail are standing for
    // themselves or for their structures, because that is what the figures jump
    // by.
    //
    // SUPERSEDED BY #340 (LF-1374): that PR replaces every hint on this tab
    // with a `hintsFor(whose)` table that covers these two charts AND re-words
    // them for the Coordenador Nacional's network tabs. Take its side in the
    // conflict and let this whole block go. (Do not read this as the merge
    // instruction for the file — it is the block being dropped. The one that
    // matters is on setTeamScope below, which the merge does NOT flag.)
    const chartSubject = teamScope && scopeAvailable
        ? (selectedName ? `${selectedName} e da respetiva equipa` : 'da equipa e das respetivas equipas')
        : (selectedName ? selectedName : 'da equipa');
    const CHART_HINTS = {
        insurance: `API (base + complementar) das apólices ${chartSubject} no estado «Ativa» e sem data de cancelamento, somada por mês da data de início, no ano escolhido. Uma apólice cancelada deixa de contar no mês em que começou — é produção líquida de cancelamentos, a mesma regra das comissões. O ano deste gráfico é independente do período escolhido nos blocos acima.`,
        funding: `Valor das escrituras ${chartSubject} registadas pela Direção Financeira, somado por mês da data da escritura, no ano escolhido. Escrituras feitas mas ainda por registar não entram. O ano deste gráfico é independente do período escolhido nos blocos acima.`,
    };

    // Both sides write the parameter. Turning the switch OFF used to just
    // delete it and let the backend's default decide — which was fine while the
    // default was "Individual" for everybody, and silently broke the switch the
    // moment a role got a different one (LF-1391: the DE's and o DDJ's Equipa
    // tab now opens on "Com equipa", because that tab IS their hierarchy).
    // A deliberate choice has to survive a reload, so it is written down.
    //
    // MERGING THIS FILE: this body does NOT come up as a conflict — it merges
    // in silently — so only a whole-file "take theirs" can lose it, and losing
    // it breaks the switch for the DE and o DDJ without anything looking
    // wrong. Resolve the flagged hunks in favour of #340 and keep this.
    // tests/js/teamDashboardScopeSwitch.test.mjs fails if it goes.
    const setTeamScope = (scope) => {
        const params = new URLSearchParams(window.location.search);

        params.set('team_scope', scope === 'team' ? 'team' : 'personal');

        reload(params);
    };

    // Every destination list keeps its own date filter, defaulting to the
    // current month, so the tab's period has to travel with the link — otherwise
    // a counter of 80 opens a list showing none of them. The wide lower bound
    // mirrors the list's own "Mostrar todas" button.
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

    // With someone picked in the carousel the list is narrowed to them; on
    // "Todos" it carries the whole team instead.
    //
    // A single user_id could not express "these three people", so "Todos" used to
    // send nothing and the list fell back to its own scope — the entire structure
    // below the viewer, plus the viewer. For a DDJ that turned a counter of 6 into
    // a list of 22. The ids are the exact ones the counter was built from, and the
    // backend only ever intersects them with what the role may see.
    // Exactly the ids the counters were built from — including, in "com a
    // equipa", the people below each member. Taking them from the payload
    // instead of rebuilding them here is what guarantees a counter of 6 opens a
    // list of 6 in every combination of scope and selection.
    const scopeIds = resultados?.team?.scope_ids ?? members.map((member) => member.id);
    const rootIds = resultados?.team?.roots ?? [];

    // A single id keeps the old parameter, so the list can name the person; more
    // than one needs the plural form. team_roots only ever words the narrowing.
    const rootsParam = rootIds.length ? { team_roots: rootIds.join(",") } : {};
    const memberParam = scopeIds.length === 1
        ? { user_id: scopeIds[0], ...rootsParam }
        : (scopeIds.length ? { user_ids: scopeIds.join(","), ...rootsParam } : {});

    const policiesLink = (policyStatusId = null) => route('proposal.review', {
        view: 'policies',
        ...memberParam,
        ...(policyStatusId ? { policy_status_id: policyStatusId } : {}),
        ...periodParams('team_policies'),
    });

    // "Pendentes" spans several statuses and the list filters by a single one,
    // so it passes none and shows every proposal in the period.
    const proposalsLink = (statusId = null) => route('proposal.review', {
        ...memberParam,
        ...(statusId ? { status_id: statusId } : {}),
        ...periodParams('team_insurance_proposals'),
    });

    // Same people narrowing as the counters — one consultant when someone is
    // picked, the whole team on "Todos" — but deliberately NO period. The
    // process pages date-filter on created_at while grouping the cards by the
    // deed date, so a link carrying the counter's month put a chip reading
    // "01 ago - 31 ago 2026" above a folder headed "Outubro 2026": two
    // different dates on one screen, which reads as a bug. Decided 5 Aug — the
    // period stays on the counter, the process list shows every process in that
    // state. The trade-off is accepted: a month-bound counter can open a longer
    // list.
    //
    // Every destination is a state the process area already has, and each end
    // state has its own counter. "Pendentes" is the exception: it spans every
    // open stage and no single page shows that, so it opens the process index.
    const creditLink = (routeName, params) => route(routeName, {
        ...params,
        ...(scopeIds.length === 1
            ? { consultant_id: scopeIds[0] }
            : (scopeIds.length ? { consultant_ids: scopeIds.join(",") } : {})),
        ...rootsParam,
    });

    // Header for a counter block: title, "Filtrado" badge and its own picker.
    //
    // A plain function, not a component: declared inside the render it would be
    // a new component type on every pass, so React would unmount and remount the
    // DateRangePicker underneath it and throw away its open/selected state.
    // What a block's picker is currently showing, in the picker's own words.
    // The per-person production list sits beside the chart now, away from the
    // picker that drives it, so it has to be able to say the window out loud.
    const periodLabel = (type) => {
        const prefix = DATE_FILTERS[type];
        const start = urlParams.get(`${prefix}_start_date`);
        const end = urlParams.get(`${prefix}_end_date`);

        // Split rather than parse: 'yyyy-MM-dd' through new Date() is UTC
        // midnight, which lands on the previous day west of Greenwich.
        const pt = (iso) => iso.split('-').reverse().join('/');

        if (start && end) return `${pt(start)} - ${pt(end)}`;
        if (allTime) return "Desde sempre";

        const today = new Date();
        return `${format(startOfMonth(today), 'dd/MM/yyyy')} - ${format(endOfMonth(today), 'dd/MM/yyyy')}`;
    };

    const blockHeader = (title, type) => {
        const prefix = DATE_FILTERS[type];
        return (
            // No top padding: the two blocks of a row sit side by side now, and
            // padding on one of them put the two headings on different lines.
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                <span className="flex items-center gap-2 flex-wrap">
                    <span className="text-primary font-black text-xl sm:text-2xl">{title}</span>
                    <FilterBadge
                        startDate={urlParams.get(`${prefix}_start_date`)}
                        endDate={urlParams.get(`${prefix}_end_date`)}
                        onClear={() => handleDateRangeChange(type, null)}
                    />
                </span>
                <DateRangePicker
                    onRangeSelect={(range) => handleDateRangeChange(type, range)}
                    initialStartDate={urlParams.get(`${prefix}_start_date`)}
                    initialEndDate={urlParams.get(`${prefix}_end_date`)}
                    overrideLabel={allTime ? "Desde sempre" : null}
                />
            </div>
        );
    };

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col">
            <TeamMemberCarousel
                members={members}
                selected={selectedMember}
                onSelect={handleMemberSelect}
                label={copy.label}
                hint={copy.hint}
                searchPlaceholder={copy.searchPlaceholder}
                scope={teamScope ? 'team' : 'personal'}
                scopeAvailable={scopeAvailable}
                drilldownLimited={resultados?.team?.drilldown_limited ?? false}
                onScopeChange={setTeamScope}
            />

            {/* Sector switch on the left, page-level period scope on the right —
                the same pair, in the same place, as the Pessoal tab.

                The switch replaces the gold SEGUROS / FINANCIAMENTOS pills that
                used to head two side-by-side columns. Showing one sector at a
                time is what lets a row's two columns be the two BLOCKS of that
                sector, which in turn is what makes the gutter between them mean
                something — with the sectors side by side, the widest gap on the
                row fell between "Canceladas" and "Efetuadas" at the same 20px as
                every gap inside a block. */}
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

            {/* One sector at a time, and each sector lays out the same way as on
                the Pessoal tab: two blocks of counters on one row, then chart
                and per-person production on the next.

                The subgrid went with the pills. It existed to hold "Propostas"
                and "Intermediação" on the same line while the two SECTORS ran
                down the page in parallel — with one sector on screen, the two
                things sharing a row are already siblings of one grid and line
                up by themselves. */}
            <div className="mt-5 sm:mt-6 flex flex-col gap-8 sm:gap-12">
                {sector === SECTOR_INSURANCES ? (
                <>
                <TwoColumns>
                    <div className="min-w-0">
                    {blockHeader("Apólices", "policies")}
                    <div className="mt-5 grid grid-cols-2 gap-3 sm:gap-x-5">
                        <PolicyStatusCounter
                            status="Ativas"
                            hint="Apólices da equipa ativas e não canceladas. Período pela data de início da apólice."
                            numberOfPolicies={resultados?.policies?.aprovadas ?? 0}
                            plusHyperLinkRoute={policiesLink(resultados?.policies?.active_status_id)}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Canceladas"
                            hint="Apólices da equipa com data de cancelamento — é esse o campo que a Real Vida atualiza todos os meses e que as comissões usam. Período pela data de cancelamento."
                            numberOfPolicies={resultados?.policies?.canceladas ?? 0}
                            plusHyperLinkRoute={policiesLink(resultados?.policies?.cancelled_status_id)}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                    </div>
                    </div>

                    <div className="min-w-0">
                    {blockHeader("Propostas", "insurance_proposals")}
                    <div className="mt-5 grid grid-cols-2 gap-3 sm:gap-x-5">
                        <PolicyStatusCounter
                            status="Recusadas"
                            hint="Propostas de seguro da equipa recusadas. Período pela data de submissão."
                            numberOfPolicies={resultados?.proposals_insurance?.negadas ?? 0}
plusHyperLinkRoute={proposalsLink(resultados?.proposals_insurance?.refused_status_id)}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            hint="Propostas de seguro da equipa que estão neste momento em alguma fase pendente: validação, aceitação, elementos, informação médica ou pagamento. Período pela data de submissão — para veres todas as que continuam abertas, escolhe «Desde sempre»."
                            numberOfPolicies={resultados?.proposals_insurance?.pendentes ?? 0}
                            plusHyperLinkRoute={proposalsLink()}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    </div>

                </TwoColumns>

                {/* Chart on the left, the per-person breakdown on the right. No
                    rule between them — the chart is a card and its own edge
                    marks the boundary. The title keeps its sector because the
                    two charts differ in unit (API vs €) and nothing else on
                    screen would tell them apart. */}
                <TwoColumns rule={false}>
                    <div className="min-w-0">
                        <ProductionChart
                            title="Produção · Seguros"
                            subtitle={productionSubject}
                            hint={CHART_HINTS.insurance}
                            scope={scopeAvailable ? (teamScope ? "team" : "personal") : null}
                            inputData={resultados?.production?.insurance?.yearly || resultados?.production?.yearly || []}
                            selectedYear={urlParams.get('production_yearly_year') ? parseInt(urlParams.get('production_yearly_year')) : null}
                        />
                    </div>
                    <div className="min-w-0">
                        {showPodiums && (
                            <TeamProduction
                                type="Seguros"
                                resultados={resultados}
                                periodLabel={periodLabel('policies')}
                            />
                        )}
                    </div>
                </TwoColumns>
                </>
                ) : (
                <>
                <TwoColumns>
                    <div className="min-w-0">
                    {blockHeader("Escrituras", "fundings")}
                    {/* Three states, same as the Pessoal tab — see the note
                        there. Was a grey line of prose under the list. */}
                    <div className="mt-5 grid grid-cols-2 xl:grid-cols-3 gap-3 sm:gap-x-5 gap-y-6">
                        <PolicyStatusCounter
                            status="Efetuadas"
                            hint="Escrituras da equipa já realizadas E registadas pela Direção Financeira — são estas que contam para a produção. Período pela data da escritura."
                            numberOfPolicies={resultados?.fundings?.efetuadas ?? 0}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Por registar"
                            hint="Escrituras da equipa já feitas mas ainda por registar pela Direção Financeira. Contam em «Escriturados» na Intermediação, mas ainda não em «Efetuadas» nem na produção, porque o valor da escritura só entra no sistema com o registo. Período pela data em que o processo passou a «Escriturado» — não pela data da escritura, que ainda não existe no sistema."
                            numberOfPolicies={resultados?.fundings?.aguardam_registo ?? 0}
                            plusHyperLinkRoute={resultados?.fundings?.aguardam_registo_route ?? undefined}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                        <PolicyStatusCounter
                            status="Agendadas"
                            hint="Processos da equipa na fase «Escrituras Agendada» — escritura marcada, ainda por realizar. Período pela data de submissão da proposta. Também contam em «Pendentes» na Intermediação."
                            numberOfPolicies={resultados?.fundings?.agendadas ?? 0}
                            plusHyperLinkRoute={creditLink("process.stage", { stage: "Escrituras Agendada" })}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    </div>

                    <div className="min-w-0">
                    {blockHeader("Intermediação", "funding_proposals")}
                    {/* Five counters in half the width, so the third column only
                        comes in at xl. At lg they were not merely tight: three
                        across left "Recusados RGPD" running 48px past its box,
                        under its own icon, and three more labels behind it. The
                        Pessoal tab was moved to xl for exactly this and this one
                        was left behind. */}
                    <div className="mt-5 grid grid-cols-2 xl:grid-cols-3 gap-3 sm:gap-x-5 gap-y-6">
                        <PolicyStatusCounter
                            status="Escriturados"
                            hint="Processos da equipa na fase «Escriturado». Período pela data de submissão da proposta."
                            numberOfPolicies={resultados?.proposals_funding?.escriturados ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "escriturados" })}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Descontinuados"
                            hint="Processos da equipa na fase «Descontinuado». Período pela data de submissão da proposta."
                            numberOfPolicies={resultados?.proposals_funding?.descontinuados ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "descontinuados" })}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Cancelados"
                            hint="Processos da equipa na fase «Cancelado». Período pela data de submissão da proposta."
                            numberOfPolicies={resultados?.proposals_funding?.cancelados ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "cancelados" })}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        {/* "RGPD" first, so it is the last word to be truncated
                            — see the note on the Pessoal tab. */}
                        <PolicyStatusCounter
                            status="RGPD recusado"
                            hint="Processos da equipa recusados no consentimento RGPD. Período pela data de submissão da proposta."
                            numberOfPolicies={resultados?.proposals_funding?.recusados_rgpd ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "recusados-rgpd" })}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            hint="Processos da equipa que estão neste momento em curso — os que ainda não foram escriturados, descontinuados, cancelados nem recusados por RGPD. Abrange as fases de RGPD, documentos, simulações, crédito aprovado e escritura agendada. Período pela data de submissão da proposta — para veres todos os que continuam em curso, escolhe «Desde sempre»."
                            numberOfPolicies={resultados?.proposals_funding?.pendentes ?? 0}
                            plusHyperLinkRoute={route("processes")}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    </div>

                </TwoColumns>

                {/* Same pairing as the seguros side. */}
                <TwoColumns rule={false}>
                    <div className="min-w-0">
                        <ProductionChart
                            title="Produção · Financiamentos"
                            subtitle={productionSubject}
                            hint={CHART_HINTS.funding}
                            scope={scopeAvailable ? (teamScope ? "team" : "personal") : null}
                            inputData={resultados?.production?.funding?.yearly || []}
                            yearParam="production_funding_yearly_year"
                            selectedYear={urlParams.get('production_funding_yearly_year') ? parseInt(urlParams.get('production_funding_yearly_year')) : null}
                            unit="€"
                        />
                    </div>
                    <div className="min-w-0">
                        {showPodiums && (
                            <TeamProduction
                                type="Financiamentos"
                                resultados={resultados}
                                periodLabel={periodLabel('fundings')}
                            />
                        )}
                    </div>
                </TwoColumns>
                </>
                )}
            </div>

            {/* Navigation sits on its own row now that the ranking list is
                gone: per-person detail comes from picking someone in the
                carousel, which the list only duplicated.

                Full width, same as the Pessoal tab — with six fixed-width
                cards and justify-between inside the component, half a row
                meant a scrollbar, not a tighter group. */}
            <div className="mt-8 sm:mt-10 md:mt-12 w-full">
                {/* Two pinned cards only: the old third, "Submeter", opened
                    /em-breve — a dead fixed slot — and "Propostas" used to open
                    /processos, the wrong list (fixed on the Pessoal tab by XD
                    point 6; aligned here when the cards went dynamic). The
                    other four slots are earned by use. */}
                <NavigatePerObjective
                    fixed={["proposal-review", "simulate"]}
                    defaults={["processes", "leads", "at-risk", "calendar"]}
                />
            </div>
        </div>
    );
}
