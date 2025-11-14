import React from "react";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardObjective from "@/Components/Dashboard/CardObjective";
import CardSingle from "./CardSingle";

export default function ContractsDashboard({ resultados }) {
    const porcargo = resultados?.porcargo || [];
    const mediadores = resultados?.mediadores || [];
    const pdeads = resultados?.pdeads || [];

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8 md:space-y-10">
            {/* Contratos - Por cargo e Mediadores */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-lf-blue">Contratos - Por cargo</span>
                        <MonthSelect />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                        {porcargo.map((item, index) => (
                            <CardSingle key={index} title={item.label} value={item.value} />
                        ))}
                    </div>
                </div>
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-lf-blue">Contratos - Mediadores</span>
                        <MonthSelect />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                        {mediadores.map((item, index) => (
                            <CardSingle key={index} title={item.label} value={item.value} />
                        ))}
                    </div>
                </div>
            </div>

            {/* Emissões na Real Vida Seguros e Navegar por Objetivo */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8 items-stretch">
                <div className="w-full xl:w-1/2 min-w-0 flex flex-col">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-lf-blue">Emissões na Real Vida Seguros</span>
                        <MonthSelect />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4 flex-1">
                        {pdeads.map((item, index) => (
                            <CardSingle key={index} title={item.label} value={item.value} />
                        ))}
                    </div>
                </div>

                {/* Navegar por Objetivo */}
                <div className="w-full xl:w-1/2 min-w-0 flex flex-col">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-lf-blue">Navegar por objetivo</span>
                    </div>
                    <div className="bg-lf-light-blue rounded-3xl p-3 sm:p-5 flex-1 flex flex-col min-h-[7rem] sm:min-h-[8rem]">
                        {/* Mobile: Grid layout */}
                        <div className="grid grid-cols-2 sm:hidden gap-2">
                            <CardObjective title="Propostas" route={`${route("coming-soon")}?feature=${encodeURIComponent("Propostas")}`} />
                            <CardObjective title="Apoio ao Cliente" route={`${route("coming-soon")}?feature=${encodeURIComponent("Apoio ao Cliente")}`} />
                            <CardObjective title="Pagamento em Atraso" route={`${route("coming-soon")}?feature=${encodeURIComponent("Pagamento em Atraso")}`} />
                            <CardObjective title="Pagamentos em Atraso" route={`${route("coming-soon")}?feature=${encodeURIComponent("Pagamentos em Atraso")}`} />
                        </div>

                        {/* Desktop: Horizontal scroll layout */}
                        <div className="hidden sm:flex items-stretch h-full">
                            <span className="text-xs sm:text-sm text-lf-blue whitespace-nowrap flex-shrink-0 mr-4 cursor-pointer hover:text-lf-orange self-center">{`<< Mais`}</span>
                            <div className="flex space-x-2 overflow-x-auto flex-1 items-stretch">
                                <CardObjective title="Propostas" route={`${route("coming-soon")}?feature=${encodeURIComponent("Propostas")}`} fullHeight={true} />
                                <CardObjective title="Apoio ao Cliente" route={`${route("coming-soon")}?feature=${encodeURIComponent("Apoio ao Cliente")}`} fullHeight={true} />
                                <CardObjective title="Pagamento em Atraso" route={`${route("coming-soon")}?feature=${encodeURIComponent("Pagamento em Atraso")}`} fullHeight={true} />
                                <CardObjective title="Pagamentos em Atraso" route={`${route("coming-soon")}?feature=${encodeURIComponent("Pagamentos em Atraso")}`} fullHeight={true} />
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
