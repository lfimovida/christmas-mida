import React from "react";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardObjective from "@/Components/Dashboard/CardObjective";
import CardSingle from "@/Components/Dashboard/CardSingle";
import Maps from "./Maps";

export default function LeadsDashboard({ resultados }) {

    const data = resultados || [];

    const maps1 = {
        regiao1: '10% de adesão',
        regiao2: '30% de adesão',
        regiao3: '40% de adesão',
        regiao4: '50% de adesão',
        regiao5: '70% de adesão'
    }
    const maps2 = {
        regiao1: '30% de adesão',
        regiao2: '20% de adesão',
        regiao3: '10% de adesão',
        regiao4: '40% de adesão',
        regiao5: '60% de adesão'
    }

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8 md:space-y-10">
            {/* Leads - Recrutamento e Produto */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    {/* Leads - Recrutamento */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <h2 className="text-lf-blue font-bold text-lg sm:text-xl md:text-2xl">Leads - Recrutamento</h2>
                        <MonthSelect />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4 mb-6 sm:mb-8">
                        {data.recrutamento?.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.title}
                                value={item.value}
                                backgroundColor="bg-blue-50"
                                textColor="text-lf-blue"
                            />
                        ))}
                    </div>
                    <p className="text-lf-orange text-right text-xs sm:text-sm cursor-pointer">Ver mais &gt;&gt;</p>
                </div>

                {/* Leads - Produto */}
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <h2 className="text-lf-orange font-bold text-lg sm:text-xl md:text-2xl">Leads - Produto</h2>
                        <MonthSelect />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4 mb-6 sm:mb-8">
                        {data.produto?.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.title}
                                value={item.value}
                                backgroundColor="bg-orange-100"
                                textColor="text-lf-orange"
                            />
                        ))}
                    </div>
                    <p className="text-lf-orange text-right text-xs sm:text-sm cursor-pointer">Ver mais &gt;&gt;</p>
                </div>
            </div>

            {/* Percentagem de Adesão */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <h2 className="text-lf-blue font-bold text-lg sm:text-xl md:text-2xl">Percentagem de Adesão - Recrutamento</h2>
                        <MonthSelect />
                    </div>
                    <div className="w-full overflow-x-auto">
                    <Maps params={maps1}></Maps>
                    </div>
                </div>
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <h2 className="text-lf-orange font-bold text-lg sm:text-xl md:text-2xl">Percentagem de Adesão - Produto</h2>
                        <MonthSelect />
                    </div>
                    <div className="w-full overflow-x-auto">
                    <Maps params={maps2}></Maps>
                    </div>
                </div>
            </div>

                {/* Navegar por Objetivo */}
                <div className="w-full">
                <div className="flex flex-col sm:flex-row justify-center items-center gap-2 sm:gap-0 mb-4">
                    <span className="font-black text-lg sm:text-xl text-lf-blue">Navegar por objetivo</span>
                </div>
                <div className="bg-lf-light-blue rounded-3xl p-3 sm:p-5">
                    {/* Mobile: Grid layout */}
                    <div className="grid grid-cols-2 sm:hidden gap-2">
                        <CardObjective title="Apoio ao Cliente" route={`${route("coming-soon")}?feature=${encodeURIComponent("Apoio ao Cliente")}`} />
                        <CardObjective title="Propostas" route={`${route("coming-soon")}?feature=${encodeURIComponent("Propostas")}`} />
                        <CardObjective title="Produção" route={`${route("coming-soon")}?feature=${encodeURIComponent("Produção")}`} />
                        <CardObjective title="Criar User" route={`${route("coming-soon")}?feature=${encodeURIComponent("Criar User")}`} />
                        <CardObjective title="Homepage" route={`${route("coming-soon")}?feature=${encodeURIComponent("Homepage")}`} />
                        <CardObjective title="Pagamentos em Atraso" route={`${route("coming-soon")}?feature=${encodeURIComponent("Pagamentos em Atraso")}`} />
                        <CardObjective title="Emitir Proposta" route={`${route("coming-soon")}?feature=${encodeURIComponent("Emitir Proposta")}`} />
                        <CardObjective backgroundColor="bg-lf-blue" title="Leads" route={route("dashboard.leads")} />
                    </div>

                    {/* Desktop: Horizontal scroll layout */}
                    <div className="hidden sm:flex items-center min-h-[7rem]">
                        <span className="text-xs sm:text-sm text-lf-blue whitespace-nowrap flex-shrink-0 mr-4 cursor-pointer hover:text-lf-orange">{`<< Mais`}</span>
                        <div className="flex space-x-2 overflow-x-auto flex-1">
                            <CardObjective title="Apoio ao Cliente" route={`${route("coming-soon")}?feature=${encodeURIComponent("Apoio ao Cliente")}`} />
                            <CardObjective title="Propostas" route={`${route("coming-soon")}?feature=${encodeURIComponent("Propostas")}`} />
                            <CardObjective title="Produção" route={`${route("coming-soon")}?feature=${encodeURIComponent("Produção")}`} />
                            <CardObjective title="Criar User" route={`${route("coming-soon")}?feature=${encodeURIComponent("Criar User")}`} />
                            <CardObjective title="Homepage" route={`${route("coming-soon")}?feature=${encodeURIComponent("Homepage")}`} />
                            <CardObjective title="Pagamentos em Atraso" route={`${route("coming-soon")}?feature=${encodeURIComponent("Pagamentos em Atraso")}`} />
                            <CardObjective title="Emitir Proposta" route={`${route("coming-soon")}?feature=${encodeURIComponent("Emitir Proposta")}`} />
                            <CardObjective backgroundColor="bg-lf-blue" title="Leads" route={route("dashboard.leads")} />
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
