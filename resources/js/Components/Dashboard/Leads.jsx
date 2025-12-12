import React from "react";
import { router } from "@inertiajs/react";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardObjective from "@/Components/Dashboard/CardObjective";
import CardSingle from "@/Components/Dashboard/CardSingle";
import Maps from "./Maps";

export default function LeadsDashboard({ resultados }) {
    const urlParams = new URLSearchParams(window.location.search);
    
    // Map month labels to numbers
    const monthMap = {
        'JAN': 1, 'FEV': 2, 'MAR': 3, 'ABR': 4,
        'MAI': 5, 'JUN': 6, 'JUL': 7, 'AGO': 8,
        'SET': 9, 'OUT': 10, 'NOV': 11, 'DEZ': 12
    };
    
    const handleMonthSelect = (section, monthLabel) => {
        const params = new URLSearchParams(window.location.search);
        const monthNumber = monthMap[monthLabel];
        const currentYear = new Date().getFullYear();
        
        if (monthNumber) {
            params.set(`${section}_month`, monthNumber);
            params.set(`${section}_year`, currentYear);
        } else {
            params.delete(`${section}_month`);
            params.delete(`${section}_year`);
        }
        
        router.get(route('dashboard.leads'), Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ['resultados']
        });
    };

    const data = resultados || [];

    // Use map data from resultados if available, otherwise use empty defaults
    const maps1 = resultados?.maps?.recrutamento || {}
    const maps2 = resultados?.maps?.produto || {}

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8 md:space-y-10">
            {/* Leads - Recrutamento e Produto */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    {/* Leads - Recrutamento */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <h2 className="text-primary font-bold text-lg sm:text-xl md:text-2xl">Leads - Recrutamento</h2>
                        <MonthSelect onRangeSelect={(month) => handleMonthSelect('leads_recrutamento', month)} />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4 mb-6 sm:mb-8">
                        {data.recrutamento?.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.title}
                                value={item.value}
                                backgroundColor="bg-primary-light"
                                textColor="text-primary"
                            />
                        ))}
                    </div>
                    <a href={`${route("coming-soon")}?feature=${encodeURIComponent("Leads - Recrutamento")}`} className="text-accent text-right text-xs sm:text-sm cursor-pointer hover:text-primary">Ver mais &gt;&gt;</a>
                </div>

                {/* Leads - Produto */}
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <h2 className="text-accent font-bold text-lg sm:text-xl md:text-2xl">Leads - Produto</h2>
                        <MonthSelect onRangeSelect={(month) => handleMonthSelect('leads_produto', month)} />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4 mb-6 sm:mb-8">
                        {data.produto?.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.title}
                                value={item.value}
                                backgroundColor="bg-accent-light"
                                textColor="text-accent"
                            />
                        ))}
                    </div>
                    <a href={`${route("coming-soon")}?feature=${encodeURIComponent("Leads - Produto")}`} className="text-accent text-right text-xs sm:text-sm cursor-pointer hover:text-primary">Ver mais &gt;&gt;</a>
                </div>
            </div>

            {/* Percentagem de Adesão */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <h2 className="text-primary font-bold text-lg sm:text-xl md:text-2xl">Percentagem de Adesão - Recrutamento</h2>
                        <MonthSelect onRangeSelect={(month) => handleMonthSelect('adesao_recrutamento', month)} />
                    </div>
                    <div className="w-full overflow-x-auto">
                    <Maps params={maps1}></Maps>
                    </div>
                </div>
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <h2 className="text-accent font-bold text-lg sm:text-xl md:text-2xl">Percentagem de Adesão - Produto</h2>
                        <MonthSelect onRangeSelect={(month) => handleMonthSelect('adesao_produto', month)} />
                    </div>
                    <div className="w-full overflow-x-auto">
                    <Maps params={maps2}></Maps>
                    </div>
                </div>
            </div>

                {/* Navegar por Objetivo */}
                {/* TODO: Commented out for now - will be re-enabled in the future */}
                {/* <div className="w-full">
                <div className="flex flex-col sm:flex-row justify-center items-center gap-2 sm:gap-0 mb-4">
                    <span className="font-black text-lg sm:text-xl text-primary">Navegar por objetivo</span>
                </div>
                <div className="bg-primary-light rounded-3xl p-3 sm:p-5">
                    <div className="grid grid-cols-2 sm:hidden gap-2">
                        <CardObjective title="Apoio ao Cliente" route={`${route("coming-soon")}?feature=${encodeURIComponent("Apoio ao Cliente")}`} />
                        <CardObjective title="Propostas" route={route("processes")} />
                        <CardObjective title="Produção" route={route("dashboard.team")} />
                        <CardObjective title="Criar User" route={route("staff.create")} />
                        <CardObjective title="Homepage" route={route("homepage")} />
                        <CardObjective title="Pagamentos em Atraso" route={`${route("coming-soon")}?feature=${encodeURIComponent("Pagamentos em Atraso")}`} />
                        <CardObjective title="Emitir Proposta" route={route("proposal.business-sector")} />
                        <CardObjective backgroundColor="bg-lf-blue" title="Leads" route={route("dashboard.leads")} />
                    </div>

                    <div className="hidden sm:flex items-center min-h-[7rem]">
                        <span className="text-xs sm:text-sm text-primary whitespace-nowrap flex-shrink-0 mr-4 cursor-pointer hover:text-accent">{`<< Mais`}</span>
                        <div className="flex space-x-2 overflow-x-auto flex-1">
                            <CardObjective title="Apoio ao Cliente" route={`${route("coming-soon")}?feature=${encodeURIComponent("Apoio ao Cliente")}`} />
                            <CardObjective title="Propostas" route={route("processes")} />
                            <CardObjective title="Produção" route={route("dashboard.team")} />
                            <CardObjective title="Criar User" route={route("staff.create")} />
                            <CardObjective title="Homepage" route={route("homepage")} />
                            <CardObjective title="Pagamentos em Atraso" route={`${route("coming-soon")}?feature=${encodeURIComponent("Pagamentos em Atraso")}`} />
                            <CardObjective title="Emitir Proposta" route={route("proposal.business-sector")} />
                            <CardObjective backgroundColor="bg-lf-blue" title="Leads" route={route("dashboard.leads")} />
                        </div>
                    </div>
                </div>
            </div> */}
        </div>
    );
}
