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
import { IoIosCheckmarkCircle } from "react-icons/io";
import { MdCancel } from "react-icons/md";
import { TbClockHour9Filled } from "react-icons/tb";
import CardObjective from "./CardObjective";
import { format } from "date-fns";
import { IoClose } from "react-icons/io5";

const MONTH_LABELS = [
    "jan", "fev", "mar", "abr", "mai", "jun",
    "jul", "ago", "set", "out", "nov", "dez",
];

const shortDate = (iso) => {
    const [y, m, d] = String(iso).split("-");
    return `${d} ${MONTH_LABELS[Number(m) - 1]} ${y}`;
};

/**
 * Every block defaults to the current month. This badge appears only when the
 * user has picked a DIFFERENT period, so the numbers are never mistaken for the
 * default view. Clicking it goes back to the current month.
 */
function FilterBadge({ startDate, endDate, onClear }) {
    if (!startDate && !endDate) return null;

    const period = startDate && endDate
        ? `${shortDate(startDate)} – ${shortDate(endDate)}`
        : shortDate(startDate || endDate);

    return (
        <button
            type="button"
            onClick={onClear}
            title={`A mostrar ${period}. Clica para voltar ao mês atual.`}
            className="inline-flex items-center gap-1 rounded-full bg-accent text-primary text-[10px] sm:text-[11px] font-bold px-2 py-0.5 hover:bg-accent-hover transition-colors whitespace-nowrap"
        >
            Filtrado
            <IoClose className="size-3" aria-hidden="true" />
            <span className="sr-only">Voltar ao mês atual</span>
        </button>
    );
}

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
                        <div className="text-center absolute inset-0 flex justify-center items-center px-2 sm:px-4 text-white text-sm sm:text-lg md:text-xl font-bold">
                            <span className="truncate">
                                {currentValueAPI.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })} API
                            </span>
                        </div>
                    </div>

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
                        <div className="text-center absolute inset-0 flex justify-center items-center px-2 sm:px-4 text-white text-sm sm:text-lg md:text-xl font-bold">
                            <span className="truncate">
                                {currentValueFunding.toLocaleString("de-DE", { minimumFractionDigits: 2, maximumFractionDigits: 2 })} €
                            </span>
                        </div>
                    </div>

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

            <div className="mt-4 sm:mt-5 flex flex-col lg:flex-row gap-6 sm:gap-8 lg:gap-x-5">
                <div className="flex flex-col w-full lg:w-1/2 min-w-0">
                    <div>
                        <span className="p-2 pl-4 sm:pl-6 pr-4 sm:pr-6 rounded-tl-2xl rounded-tr-2xl bg-secondary text-white font-bold text-sm sm:text-base">SEGUROS</span>
                    </div>
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 pt-4 sm:pt-6">
                        <span className="flex items-center gap-2 flex-wrap">
                            <span className="text-primary font-black text-lg sm:text-xl">Apólices</span>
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
                            status="Aprovadas"
                            hint="Apólices no estado Ativa. Período pela data de início da apólice."
                            numberOfPolicies={resultados?.policies?.aprovadas ?? 0}
                            plusHyperLinkRoute={route('proposal.review', { view: 'policies' })}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Canceladas"
                            hint="Apólices no estado Cancelada. Período pela data de cancelamento."
                            numberOfPolicies={resultados?.policies?.canceladas ?? 0}
                            plusHyperLinkRoute={route('proposal.review', { view: 'policies' })}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                    </div>
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 pt-4 sm:pt-6">
                        <span className="flex items-center gap-2 flex-wrap">
                            <span className="text-primary font-black text-lg sm:text-xl">Propostas</span>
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
                            status="Negadas"
                            hint="Propostas de seguro recusadas. Período pela data de submissão."
                            numberOfPolicies={resultados?.proposals_insurance?.negadas ?? 0}
                            plusHyperLinkRoute={route('proposal.review')}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            hint="Propostas de seguro em qualquer fase pendente: validação, aceitação, elementos, informação médica ou pagamento. Período pela data de submissão."
                            numberOfPolicies={resultados?.proposals_insurance?.pendentes ?? 0}
                            plusHyperLinkRoute={route('proposal.review')}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    <TopWorkers type="Seguros" resultados={resultados} />

                    <div className="mt-6 sm:mt-8 md:mt-10">
                        <ProductionChart 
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
                <div className="flex flex-col w-full lg:w-1/2 min-w-0">
                    <div>
                        <span className="p-2 pl-4 sm:pl-6 pr-4 sm:pr-6 rounded-tl-2xl rounded-tr-2xl bg-secondary text-white font-bold text-sm sm:text-base">FINANCIAMENTOS</span>
                    </div>
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 pt-4 sm:pt-6">
                        <span className="flex items-center gap-2 flex-wrap">
                            <span className="text-primary font-black text-lg sm:text-xl">Escrituras</span>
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
                            plusHyperLinkRoute={route("process.completed", { status: "escriturados" })}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        {/* Scheduled is a waiting state, not a failure — same
                            clock icon as every other "Pendentes" counter. */}
                        <PolicyStatusCounter
                            status="Agendadas"
                            hint="Processos na fase «Escrituras Agendada» — escritura marcada, ainda por realizar."
                            numberOfPolicies={resultados?.fundings?.agendadas ?? 0}
                            plusHyperLinkRoute={route("process.stage", { stage: "Escrituras Agendada" })}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 pt-4 sm:pt-6">
                        <span className="flex items-center gap-2 flex-wrap">
                            <span className="text-primary font-black text-lg sm:text-xl">Intermediação</span>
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
                    <div className="mt-5 grid grid-cols-2 md:grid-cols-3 gap-3 sm:gap-x-5 mb-6 sm:mb-8">
                        {/* Credit counters link to the process list, not to the
                            insurance policies page. "Descontinuados" and
                            "Pendentes" span several stages, so they open the
                            full list instead of a single-stage view that would
                            show fewer rows than the number above it. */}
                        <PolicyStatusCounter
                            status="Escriturados"
                            hint="Processos na fase «Escriturado». Período pela data de submissão da proposta."
                            numberOfPolicies={resultados?.proposals_funding?.escriturados ?? 0}
                            plusHyperLinkRoute={route("process.completed", { status: "escriturados" })}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Descontinuados"
                            hint="Processos que não avançaram: fases «Descontinuado», «Cancelado» e «Recusado RGPD»."
                            numberOfPolicies={resultados?.proposals_funding?.descontinuados ?? 0}
                            plusHyperLinkRoute={route("processes")}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            hint="Processos ainda em curso — tudo o que não está escriturado nem encerrado (RGPD, documentos, simulações, crédito aprovado, escritura agendada)."
                            numberOfPolicies={resultados?.proposals_funding?.pendentes ?? 0}
                            plusHyperLinkRoute={route("processes")}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    <TopWorkers type="Financiamentos" resultados={resultados} />

                    <div className="mt-6 sm:mt-8 md:mt-10">
                        <ProductionChart
                            inputData={resultados?.production?.funding?.yearly || []}
                            selectedYear={urlParams.get('production_yearly_year') ? parseInt(urlParams.get('production_yearly_year')) : null}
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
