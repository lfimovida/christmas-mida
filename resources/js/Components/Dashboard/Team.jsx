import { router } from "@inertiajs/react";
import DateRangePicker from "@/Components/Dashboard/DateRangePicker";
import ProductionChart from "@/Components/Dashboard/ProductionChart";
import NavigatePerObjective from "@/Components/Dashboard/NavigatePerObjective";
import PolicyStatusCounter from "@/Components/Dashboard/PolicyStatusCounter";
import TopWorkers from "@/Components/Dashboard/TopWorkers";
import TeamMemberCarousel from "@/Components/Dashboard/TeamMemberCarousel";
import FilterBadge from "@/Components/Dashboard/FilterBadge";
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

    const members = resultados?.team?.members ?? [];
    const selectedMember = resultados?.team?.selected ?? null;
    const copy = pickerCopy(members);

    // The charts belong to whoever the carousel is pointing at, so they say so —
    // "Produção Pessoal" was left over from the personal tab and was wrong here
    // in both readings.
    const selectedName = members.find((member) => member.id === selectedMember)?.name;
    const productionSubject = selectedName ? `de ${selectedName}` : "da Equipa";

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

    // Every destination list keeps its own date filter, defaulting to the
    // current month, so the tab's period has to travel with the link — otherwise
    // a counter of 80 opens a list showing none of them. The wide lower bound
    // mirrors the list's own "Mostrar todas" button.
    const periodParams = (prefix) => {
        const start = urlParams.get(`${prefix}_start_date`);
        const end = urlParams.get(`${prefix}_end_date`);

        if (start && end) return { start_date: start, end_date: end };
        if (allTime) return { start_date: '2000-01-01', end_date: format(new Date(), 'yyyy-MM-dd') };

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

    // With someone picked in the carousel the list can be narrowed to them too.
    // On "Todos" it cannot: the list takes a single user_id and would otherwise
    // show the director's own production alongside the team's.
    const memberParam = selectedMember ? { user_id: selectedMember } : {};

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

    // Same narrowing as the counters, so a count of 6 opens a list of 6. On
    // "Todos" the person is left off: the list takes a single consultant and the
    // team has several.
    //
    // Every destination is a state the process area already has, and each end
    // state now has its own counter, so a count and its list always agree.
    // "Pendentes" is the exception: it spans every open stage and no single page
    // shows that, so it opens the process index.
    const creditLink = (routeName, params, prefix) => route(routeName, {
        ...params,
        ...(selectedMember ? { consultant_id: selectedMember } : {}),
        ...periodParams(prefix),
    });

    // Header for a counter block: title, "Filtrado" badge and its own picker.
    //
    // A plain function, not a component: declared inside the render it would be
    // a new component type on every pass, so React would unmount and remount the
    // DateRangePicker underneath it and throw away its open/selected state.
    const blockHeader = (title, type) => {
        const prefix = DATE_FILTERS[type];
        return (
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 pt-4 sm:pt-6">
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
            />

            {/* Page-level period scope for every counter below. Same segmented
                control as the Pessoal tab, so it reads as a known pattern. */}
            <div className="mt-6 sm:mt-8 md:mt-10 flex flex-col sm:flex-row sm:items-center sm:justify-end gap-2">
                <span className="text-xs text-gray-500 sm:mr-1">Estatísticas de</span>
                <div className="inline-flex rounded-lg bg-secondary p-1 self-start">
                    <button
                        type="button"
                        onClick={() => setScope('month')}
                        aria-pressed={!allTime}
                        className={`px-4 py-1.5 rounded-md text-sm font-medium transition-colors ${
                            !allTime ? "bg-white text-primary shadow-sm" : "text-gray-600 hover:text-primary"
                        }`}
                    >
                        Mês atual
                    </button>
                    <button
                        type="button"
                        onClick={() => setScope('all')}
                        aria-pressed={allTime}
                        className={`px-4 py-1.5 rounded-md text-sm font-medium transition-colors ${
                            allTime ? "bg-white text-primary shadow-sm" : "text-gray-600 hover:text-primary"
                        }`}
                    >
                        Desde sempre
                    </button>
                </div>
            </div>

            {/* Same two-column split as the Pessoal tab: each sector owns its
                counters and its own production chart, so a column reads
                top-to-bottom as one story. Stacks below lg.

                From lg up the two columns are SUBGRIDS of one five-row grid —
                pill, first block, second block, top 3, chart. Sharing the rows
                is what keeps "Propostas" and "Intermediação" (and every rule
                under them) on the same line no matter how tall the block above
                gets: the note about deeds awaiting registration used to push the
                whole right-hand column down on its own. */}
            <div className="mt-4 sm:mt-5 flex flex-col gap-6 sm:gap-8 lg:grid lg:grid-cols-2 lg:grid-rows-[auto_auto_auto_auto_1fr] lg:gap-x-5 lg:gap-y-0">
                <div className="flex flex-col min-w-0 lg:grid lg:grid-rows-subgrid lg:row-span-5">
                    <div>
                        <span className="py-2 px-6 sm:px-8 rounded-tl-2xl rounded-tr-2xl bg-accent text-white font-bold text-base sm:text-lg tracking-wide">SEGUROS</span>
                    </div>

                    <div>
                    {blockHeader("Apólices", "policies")}
                    <div className="mt-5 grid grid-cols-2 gap-3 sm:gap-x-5">
                        <PolicyStatusCounter
                            status="Aprovadas"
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

                    <div>
                    {blockHeader("Propostas", "insurance_proposals")}
                    <div className="mt-5 grid grid-cols-2 gap-3 sm:gap-x-5 mb-6 sm:mb-8">
                        <PolicyStatusCounter
                            status="Negadas"
                            hint="Propostas de seguro da equipa recusadas. Período pela data de submissão."
                            numberOfPolicies={resultados?.proposals_insurance?.negadas ?? 0}
plusHyperLinkRoute={proposalsLink(resultados?.proposals_insurance?.refused_status_id)}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            hint="Propostas de seguro da equipa em qualquer fase pendente: validação, aceitação, elementos, informação médica ou pagamento. Período pela data de submissão."
                            numberOfPolicies={resultados?.proposals_insurance?.pendentes ?? 0}
                            plusHyperLinkRoute={proposalsLink()}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    </div>

                    <div>{showPodiums && <TopWorkers type="Seguros" resultados={resultados} />}</div>

                    {/* Row 5 is the 1fr row, so both charts sit on the same line
                        whatever the podium above them takes. */}
                    <div className="flex flex-col justify-end pt-6 sm:pt-8 md:pt-10">
                        <ProductionChart
                            title={`Produção ${productionSubject}`}
                            inputData={resultados?.production?.insurance?.yearly || resultados?.production?.yearly || []}
                            selectedYear={urlParams.get('production_yearly_year') ? parseInt(urlParams.get('production_yearly_year')) : null}
                        />
                    </div>
                </div>

                <div className="flex flex-col min-w-0 lg:grid lg:grid-rows-subgrid lg:row-span-5">
                    <div>
                        <span className="py-2 px-6 sm:px-8 rounded-tl-2xl rounded-tr-2xl bg-accent text-white font-bold text-base sm:text-lg tracking-wide">FINANCIAMENTOS</span>
                    </div>

                    <div>
                    {blockHeader("Escrituras", "fundings")}
                    <div className="mt-5 grid grid-cols-2 gap-3 sm:gap-x-5">
                        <PolicyStatusCounter
                            status="Efetuadas"
                            hint="Escrituras da equipa já realizadas. Período pela data da escritura."
                            numberOfPolicies={resultados?.fundings?.efetuadas ?? 0}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Agendadas"
                            hint="Processos da equipa na fase «Escrituras Agendada» — escritura marcada, ainda por realizar."
                            numberOfPolicies={resultados?.fundings?.agendadas ?? 0}
                            plusHyperLinkRoute={creditLink("process.stage", { stage: "Escrituras Agendada" }, "team_fundings")}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    {(resultados?.fundings?.aguardam_registo ?? 0) > 0 && (
                        // Explains an empty "Efetuadas" / production chart sitting
                        // next to a non-zero "Escriturados": the deed is done, the
                        // registration that carries its amount is not.
                        <p className="mt-3 text-xs text-neutral-500">
                            {resultados.fundings.aguardam_registo === 1
                                ? "1 processo escriturado aguarda o registo da escritura pela Direção Financeira, por isso ainda não conta aqui nem na produção."
                                : `${resultados.fundings.aguardam_registo} processos escriturados aguardam o registo da escritura pela Direção Financeira, por isso ainda não contam aqui nem na produção.`}
                        </p>
                    )}
                    </div>

                    <div>
                    {blockHeader("Intermediação", "funding_proposals")}
                    <div className="mt-5 grid grid-cols-2 md:grid-cols-3 gap-3 sm:gap-x-5 gap-y-4 mb-6 sm:mb-8">
                        <PolicyStatusCounter
                            status="Escriturados"
                            hint="Processos da equipa na fase «Escriturado». Período pela data de submissão da proposta."
                            numberOfPolicies={resultados?.proposals_funding?.escriturados ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "escriturados" }, "team_funding_proposals")}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Descontinuados"
                            hint="Processos da equipa na fase «Descontinuado». Período pela data de submissão da proposta."
                            numberOfPolicies={resultados?.proposals_funding?.descontinuados ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "descontinuados" }, "team_funding_proposals")}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Cancelados"
                            hint="Processos da equipa na fase «Cancelado». Período pela data de submissão da proposta."
                            numberOfPolicies={resultados?.proposals_funding?.cancelados ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "cancelados" }, "team_funding_proposals")}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Recusados RGPD"
                            hint="Processos da equipa recusados no consentimento RGPD. Período pela data de submissão da proposta."
                            numberOfPolicies={resultados?.proposals_funding?.recusados_rgpd ?? 0}
                            plusHyperLinkRoute={creditLink("process.completed", { status: "recusados-rgpd" }, "team_funding_proposals")}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            hint="Processos da equipa ainda em curso — tudo o que não está escriturado nem encerrado (RGPD, documentos, simulações, crédito aprovado, escritura agendada)."
                            numberOfPolicies={resultados?.proposals_funding?.pendentes ?? 0}
                            plusHyperLinkRoute={route("processes")}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    </div>

                    <div>{showPodiums && <TopWorkers type="Financiamentos" resultados={resultados} />}</div>

                    <div className="flex flex-col justify-end pt-6 sm:pt-8 md:pt-10">
                        <ProductionChart
                            title={`Produção ${productionSubject}`}
                            inputData={resultados?.production?.funding?.yearly || []}
                            yearParam="production_funding_yearly_year"
                            selectedYear={urlParams.get('production_funding_yearly_year') ? parseInt(urlParams.get('production_funding_yearly_year')) : null}
                            unit="€"
                        />
                    </div>
                </div>
            </div>

            {/* Navigation sits on its own row now that the ranking list is
                gone: per-person detail comes from picking someone in the
                carousel, which the list only duplicated.

                Held to one column's width — the cards stretch to fill whatever
                they are given, so across the full page they drift apart and
                stop reading as a group. */}
            <div className="mt-8 sm:mt-10 md:mt-12 w-full lg:w-1/2">
                <NavigatePerObjective />
            </div>
        </div>
    );
}
