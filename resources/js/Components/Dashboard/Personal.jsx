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
import CardObjective from "./CardObjective";
import { format, startOfMonth, endOfMonth } from "date-fns";
import FilterBadge from "@/Components/Dashboard/FilterBadge";

export default function PersonalDashboard({ resultados }) {
    const urlParams = new URLSearchParams(window.location.search);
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

    // "Pendentes" spans several statuses and the list filters by a single one,
    // so it passes none and shows every proposal in the period.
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

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col">
            <div className="w-full h-full flex flex-col items-center">
                {walletUnlocked ? (
                    <span className="text-center text-xs text-green-600 font-bold">✓ Carteira Pessoal Desbloqueada</span>
                ) : (
                    <span className="text-center text-xs">
                        Quanto falta para o desbloqueio da tua carteira?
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
                <span className="text-center text-xs">Financiamentos</span>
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
            {/* Page-level period scope for every counter below. Same segmented
                control as the ranking page, so it reads as a known pattern. */}
            <div className="mt-6 sm:mt-8 md:mt-10 flex flex-col sm:flex-row sm:items-center sm:justify-end gap-2">
                <SegmentedToggle
                    label="Estatísticas de"
                    value={allTime ? 'all' : 'month'}
                    onChange={setScope}
                    options={PERIOD_OPTIONS}
                />
            </div>

            {/* From lg up the two columns are SUBGRIDS of one five-row grid —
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
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 pt-4 sm:pt-6">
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

                    <div>
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 pt-4 sm:pt-6">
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
                    <div className="mt-5 grid grid-cols-2 gap-3 sm:gap-x-5 mb-6 sm:mb-8">
                        <PolicyStatusCounter
                            status="Recusadas"
                            hint="Propostas de seguro recusadas. Período pela data de submissão."
                            numberOfPolicies={resultados?.proposals_insurance?.negadas ?? 0}
plusHyperLinkRoute={proposalsLink(resultados?.proposals_insurance?.refused_status_id)}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            hint="Propostas de seguro em qualquer fase pendente: validação, aceitação, elementos, informação médica ou pagamento. Não depende do período: são as que estão pendentes neste momento."
                            numberOfPolicies={resultados?.proposals_insurance?.pendentes ?? 0}
                            plusHyperLinkRoute={proposalsLink()}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    </div>

                    <div><TopWorkers type="Seguros" resultados={resultados} /></div>

                    {/* Row 5 is the 1fr row, so both charts sit on the same line
                        whatever the podium above them takes. */}
                    <div className="flex flex-col justify-end pt-6 sm:pt-8 md:pt-10">
                        {/* The two columns end in a chart each, one in API and the
                            other in €. Without the qualifier both read "Produção
                            Pessoal" and nothing on screen tells them apart. The
                            sector stays in the title and the subject moves below
                            it, so the two headers are always the same height and
                            the plots stay on the same baseline. */}
                        <ProductionChart
                            title="Produção · Seguros"
                            subtitle="Pessoal"
                            inputData={resultados?.production?.insurance?.yearly || resultados?.production?.yearly || []}
                            selectedYear={urlParams.get('production_yearly_year') ? parseInt(urlParams.get('production_yearly_year')) : null}
                        />
                    </div>

                    {/* "Produção Pessoal Mensal" (insurances) — hidden: the design
                        only has one chart per column. The backend still sends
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
                </div>
                <div className="flex flex-col min-w-0 lg:grid lg:grid-rows-subgrid lg:row-span-5">
                    <div>
                        <span className="py-2 px-6 sm:px-8 rounded-tl-2xl rounded-tr-2xl bg-accent text-white font-bold text-base sm:text-lg tracking-wide">FINANCIAMENTOS</span>
                    </div>
                    <div>
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 pt-4 sm:pt-6">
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
                    <div className="mt-5 grid grid-cols-2 gap-3 sm:gap-x-5">
                        <PolicyStatusCounter
                            status="Efetuadas"
                            hint="Escrituras já realizadas. Período pela data da escritura."
                            numberOfPolicies={resultados?.fundings?.efetuadas ?? 0}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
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
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 pt-4 sm:pt-6">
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
                    <div className="mt-5 grid grid-cols-2 md:grid-cols-3 gap-3 sm:gap-x-5 gap-y-4 mb-6 sm:mb-8">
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
                            hint="Processos em curso — os que ainda não foram escriturados, descontinuados, cancelados nem recusados por RGPD. Abrange as fases de RGPD, documentos, simulações, crédito aprovado e escritura agendada. Não depende do período: são os que estão em curso neste momento."
                            numberOfPolicies={resultados?.proposals_funding?.pendentes ?? 0}
                            plusHyperLinkRoute={route("processes")}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    </div>

                    <div><TopWorkers type="Financiamentos" resultados={resultados} /></div>

                    <div className="flex flex-col justify-end pt-6 sm:pt-8 md:pt-10">
                        <ProductionChart
                            title="Produção · Financiamentos"
                            subtitle="Pessoal"
                            inputData={resultados?.production?.funding?.yearly || []}
                            yearParam="production_funding_yearly_year"
                            selectedYear={urlParams.get('production_funding_yearly_year') ? parseInt(urlParams.get('production_funding_yearly_year')) : null}
                            unit="€"
                        />
                    </div>

                    {/* "Produção Pessoal Mensal" (fundings) — hidden, see the note
                        in the insurances column.
                    <div className="mt-6 sm:mt-8 md:mt-10">
                        <MonthlyProductionChart
                            inputData={resultados?.production?.funding?.monthly || []}
                            selectedMonth={urlParams.get('production_monthly_month') ? parseInt(urlParams.get('production_monthly_month')) : null}
                            selectedYear={urlParams.get('production_monthly_year') ? parseInt(urlParams.get('production_monthly_year')) : null}
                            unit="€"
                        />
                    </div>
                    */}
                </div>
            </div>
            <div className="w-full pt-6 sm:pt-8 md:pt-12 h-full flex flex-col items-center">
                <span className="text-primary pb-3 sm:pb-4 font-black text-lg sm:text-xl">
                    Navegar por objetivo
                </span>
                <div className="bg-primary-light rounded-3xl w-full p-3 sm:p-5">
                    {/* Mobile: Grid layout (columns) */}
                    <div className="grid grid-cols-2 sm:hidden gap-2">
                        <CardObjective
                            title="Apoio ao Cliente"
                            route={`${route("coming-soon")}?feature=${encodeURIComponent("Apoio ao Cliente")}`}
                        />
                        <CardObjective
                            title="Propostas"
                            route={route("processes")}
                        />
                        <CardObjective
                            title="Simular"
                            route={route("simulate")}
                        />
                        <CardObjective
                            title="Cancelados"
                            route={`${route("coming-soon")}?feature=${encodeURIComponent("Cancelados")}`}
                        />
                        <CardObjective
                            title="Pagamento em Atraso"
                            route={`${route("coming-soon")}?feature=${encodeURIComponent("Pagamento em Atraso")}`}
                        />
                        <CardObjective title="Submeter" route={`${route("coming-soon")}?feature=${encodeURIComponent("Submeter")}`} />
                    </div>

                    {/* Desktop: Horizontal scroll layout */}
                    <div className="hidden sm:flex items-center h-28">
                        {/* Mais Button */}
                        <span className="text-xs sm:text-sm text-primary whitespace-nowrap flex-shrink-0 mr-4">{`<< Mais`}</span>

                        {/* Cards Container */}
                        <div className="flex space-x-2 overflow-x-auto flex-1">
                            <CardObjective
                                title="Apoio ao Cliente"
                                route={`${route("coming-soon")}?feature=${encodeURIComponent("Apoio ao Cliente")}`}
                            />
                            <CardObjective
                                title="Propostas"
                                route={route("processes")}
                            />
                            <CardObjective
                                title="Simular"
                                route={route("simulate")}
                            />
                            <CardObjective
                                title="Cancelados"
                                route={`${route("coming-soon")}?feature=${encodeURIComponent("Cancelados")}`}
                            />
                            <CardObjective
                                title="Pagamento em Atraso"
                                route={`${route("coming-soon")}?feature=${encodeURIComponent("Pagamento em Atraso")}`}
                            />
                            <CardObjective title="Submeter" route={`${route("coming-soon")}?feature=${encodeURIComponent("Submeter")}`} />
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
