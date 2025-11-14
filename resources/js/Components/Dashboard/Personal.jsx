import DateRangePicker from "@/Components/Dashboard/DateRangePicker";
import ProductionChart from "@/Components/Dashboard/ProductionChart";
import MonthlyProductionChart from "@/Components/Dashboard/MonthlyProductionChard";
import TopWorkers from "@/Components/Dashboard/TopWorkers";
import NavigatePerObjective from "@/Components/Dashboard/NavigatePerObjective";
import PoliciesStatusCounter from "@/Components/Dashboard/PoliciesStatusCounter";
import PolicyStatusCounter from "./PolicyStatusCounter";
import { IoIosCheckmarkCircle } from "react-icons/io";
import { MdCancel } from "react-icons/md";
import { TbClockHour9Filled } from "react-icons/tb";
import CardObjective from "./CardObjective";

export default function PersonalDashboard({ resultados }) {
    const currentValueAPI = resultados?.api?.current ?? 0;
    const maxValueAPI = resultados?.api?.max ?? 20000;
    const percentageAPI = maxValueAPI > 0 ? (currentValueAPI / maxValueAPI) * 100 : 0;

    const currentValueFunding = resultados?.funding?.current ?? 0;
    const maxValueFunding = resultados?.funding?.max ?? 375000;
    const percentageFunding = maxValueFunding > 0 ? (currentValueFunding / maxValueFunding) * 100 : 0;

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col">
            <div className="w-full h-full flex flex-col items-center">
                <span className="text-center text-xs">
                    Quanto falta para o desbloqueio da tua carteira?
                </span>
                <div className="mt-5 relative w-full h-8 sm:h-10 rounded-full bg-lf-light-blue">
                    <div
                        className="absolute top-0 left-0 h-full"
                        style={{ width: `${percentageAPI}%` }}
                    >
                        <div className="w-full h-full bg-lf-blue opacity-50 rounded-full" />
                        <div className="text-center absolute inset-0 flex justify-center items-center px-2 sm:px-4 text-white text-sm sm:text-lg md:text-xl font-bold">
                            <span className="truncate">
                                {currentValueAPI.toLocaleString("de-DE")} API
                            </span>
                        </div>
                    </div>

                    {/* Text inside the progress bar */}
                    <div className="text-center absolute inset-0 flex justify-end items-center px-2 sm:px-4 text-white font-bold text-sm sm:text-lg md:text-xl">
                        <span className="text-lf-blue truncate">
                            {maxValueAPI.toLocaleString("de-DE")} API
                        </span>
                    </div>
                </div>
            </div>

            <div className="mt-6 sm:mt-8 md:mt-10 w-full h-full flex flex-col items-center">
                <span className="text-center text-xs">Financiamentos</span>
                <div className="mt-5 relative w-full h-8 sm:h-10 rounded-full bg-lf-light-blue">
                    <div
                        className="absolute top-0 left-0 h-full"
                        style={{ width: `${percentageFunding}%` }}
                    >
                        <div className="w-full h-full bg-lf-blue opacity-50 rounded-full" />
                        <div className="text-center absolute inset-0 flex justify-center items-center px-2 sm:px-4 text-white text-sm sm:text-lg md:text-xl font-bold">
                            <span className="truncate">
                                {currentValueFunding.toLocaleString("de-DE")} API
                            </span>
                        </div>
                    </div>

                    {/* Text inside the progress bar */}
                    <div className="text-center absolute inset-0 flex justify-end items-center px-2 sm:px-4 text-white font-bold text-sm sm:text-lg md:text-xl">
                        <span className="text-lf-blue truncate">
                            {maxValueFunding.toLocaleString("de-DE")} API
                        </span>
                    </div>
                </div>
            </div>
            <div className="mt-6 sm:mt-8 md:mt-10 flex flex-col lg:flex-row gap-6 sm:gap-8 lg:gap-x-5">
                <div className="flex flex-col w-full lg:w-1/2 min-w-0">
                    <div>
                        <span className="p-2 pl-4 sm:pl-6 pr-4 sm:pr-6 rounded-tl-2xl rounded-tr-2xl bg-lf-light-blue text-lf-blue font-bold text-sm sm:text-base">SEGUROS</span>
                    </div>
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 pt-4 sm:pt-6">
                        <span className="text-lf-blue font-black text-lg sm:text-xl">
                            Apólices
                        </span>
                        <DateRangePicker />
                    </div>
                    <div className="mt-5 grid grid-cols-2 gap-3 sm:gap-x-5">
                        <PolicyStatusCounter
                            status="Aprovadas"
                            numberOfPolicies={resultados?.policies?.aprovadas ?? 0}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Canceladas"
                            numberOfPolicies={resultados?.policies?.canceladas ?? 0}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                    </div>
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 pt-4 sm:pt-6">
                        <span className="text-lf-blue font-black text-lg sm:text-xl">
                            Propostas
                        </span>
                        <DateRangePicker />
                    </div>
                    <div className="mt-5 grid grid-cols-2 gap-3 sm:gap-x-5 mb-6 sm:mb-8">
                        <PolicyStatusCounter
                            status="Negadas"
                            numberOfPolicies={resultados?.proposals_insurance?.negadas ?? 0}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            numberOfPolicies={resultados?.proposals_insurance?.pendentes ?? 0}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    <TopWorkers type="Seguros" resultados={resultados} />

                    <div className="mt-6 sm:mt-8 md:mt-10">
                        <ProductionChart />
                    </div>

                    <div className="mt-6 sm:mt-8 md:mt-10">
                        <MonthlyProductionChart />
                    </div>
                </div>
                <div className="flex flex-col w-full lg:w-1/2 min-w-0">
                    <div>
                        <span className="p-2 pl-4 sm:pl-6 pr-4 sm:pr-6 rounded-tl-2xl rounded-tr-2xl bg-lf-light-blue text-lf-blue font-bold text-sm sm:text-base">FINANCIAMENTOS</span>
                    </div>
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 pt-4 sm:pt-6">
                        <span className="text-lf-blue font-black text-lg sm:text-xl">
                            Escrituras
                        </span>
                        <DateRangePicker />
                    </div>
                    <div className="mt-5 grid grid-cols-2 gap-3 sm:gap-x-5">
                        <PolicyStatusCounter
                            status="Efetuadas"
                            numberOfPolicies={resultados?.fundings?.efetuadas ?? 0}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Agendadas"
                            numberOfPolicies={resultados?.fundings?.agendadas ?? 0}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                    </div>
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 pt-4 sm:pt-6">
                        <span className="text-lf-blue font-black text-lg sm:text-xl">
                            Propostas
                        </span>
                        <DateRangePicker />
                    </div>
                    <div className="mt-5 grid grid-cols-2 md:grid-cols-3 gap-3 sm:gap-x-5 mb-6 sm:mb-8">
                        <PolicyStatusCounter
                            status="Escriturados"
                            numberOfPolicies={resultados?.proposals_funding?.escriturados ?? 0}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<IoIosCheckmarkCircle size="20" color="#39B54A" />}
                        />
                        <PolicyStatusCounter
                            status="Descontinuados"
                            numberOfPolicies={resultados?.proposals_funding?.descontinuados ?? 0}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<MdCancel size="20" color="#FF0000" />}
                        />
                        <PolicyStatusCounter
                            status="Pendentes"
                            numberOfPolicies={resultados?.proposals_funding?.pendentes ?? 0}
                            plusHyperLinkRoute={route("policies")}
                            Icon={<TbClockHour9Filled size="20" color="#FCEE21" />}
                        />
                    </div>
                    <TopWorkers type="Financiamentos" resultados={resultados} />

                    <div className="mt-6 sm:mt-8 md:mt-10">
                        <ProductionChart />
                    </div>

                    <div className="mt-6 sm:mt-8 md:mt-10">
                        <MonthlyProductionChart />
                    </div>
                </div>
            </div>
            <div className="w-full pt-6 sm:pt-8 md:pt-12 h-full flex flex-col items-center">
                <span className="text-lf-blue pb-3 sm:pb-4 font-black text-lg sm:text-xl">
                    Navegar por objectivo
                </span>
                <div className="bg-lf-light-blue rounded-3xl w-full p-3 sm:p-5">
                    {/* Mobile: Grid layout (columns) */}
                    <div className="grid grid-cols-2 sm:hidden gap-2">
                        <CardObjective
                            title="Apoio ao Cliente"
                            route={`${route("coming-soon")}?feature=${encodeURIComponent("Apoio ao Cliente")}`}
                        />
                        <CardObjective
                            title="Propostas"
                            route={`${route("coming-soon")}?feature=${encodeURIComponent("Propostas")}`}
                        />
                        <CardObjective
                            title="Simular"
                            route={`${route("coming-soon")}?feature=${encodeURIComponent("Simular")}`}
                        />
                        <CardObjective
                            title="Criar User"
                            route={`${route("coming-soon")}?feature=${encodeURIComponent("Criar User")}`}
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
                        <span className="text-xs sm:text-sm text-lf-blue whitespace-nowrap flex-shrink-0 mr-4">{`<< Mais`}</span>

                        {/* Cards Container */}
                        <div className="flex space-x-2 overflow-x-auto flex-1">
                            <CardObjective
                                title="Apoio ao Cliente"
                                route={`${route("coming-soon")}?feature=${encodeURIComponent("Apoio ao Cliente")}`}
                            />
                            <CardObjective
                                title="Propostas"
                                route={`${route("coming-soon")}?feature=${encodeURIComponent("Propostas")}`}
                            />
                            <CardObjective
                                title="Simular"
                                route={`${route("coming-soon")}?feature=${encodeURIComponent("Simular")}`}
                            />
                            <CardObjective
                                title="Criar User"
                                route={`${route("coming-soon")}?feature=${encodeURIComponent("Criar User")}`}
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
