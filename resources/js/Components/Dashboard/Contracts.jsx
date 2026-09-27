import React from "react";
import { router } from "@inertiajs/react";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardSingle from "./CardSingle";

export default function ContractsDashboard({ resultados }) {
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
        
        router.get(route('dashboard.contracts'), Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ['resultados']
        });
    };

    const porcargo = resultados?.porcargo || [];
    const mediadores = resultados?.mediadores || [];
    const pdeads = resultados?.pdeads || [];

    // The "Mediadores" cards open the per-consultant contract consultation
    // page, pre-filtered to the state the card represents. State is read from
    // the label so the mapping survives copy changes ("Rejeitados/ Cancelados").
    const contractStateFor = (label = '') => {
        const l = label.toLowerCase();
        if (l.includes('finaliz')) return 'finalizado';
        if (l.includes('pend')) return 'pendente';
        if (l.includes('rejeit') || l.includes('cancel')) return 'rejeitado';
        return null;
    };

    const openContractConsultation = (label) => {
        const estado = contractStateFor(label);
        router.get(route('consultant-contracts.index'), estado ? { estado } : {});
    };

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8 md:space-y-10">
            {/* Contratos - Por cargo e Mediadores */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-primary">Contratos - Por cargo</span>
                        <MonthSelect onRangeSelect={(month) => handleMonthSelect('contracts_cargo', month)} />
                    </div>
                    {/* LF-100369 D8 — grelha vazia = «sem dados», não um título sozinho. */}
                    {porcargo.length === 0 && (
                        <p className="text-sm text-neutral-700">Sem dados no período selecionado.</p>
                    )}
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                        {porcargo.map((item, index) => (
                            <CardSingle key={index} title={item.label} value={item.value} />
                        ))}
                    </div>
                </div>
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-primary">Contratos - Mediadores</span>
                        <MonthSelect onRangeSelect={(month) => handleMonthSelect('contracts_mediadores', month)} />
                    </div>
                    {/* LF-100369 D8 — grelha vazia = «sem dados», não um título sozinho. */}
                    {mediadores.length === 0 && (
                        <p className="text-sm text-neutral-700">Sem dados no período selecionado.</p>
                    )}
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                        {mediadores.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.label}
                                value={item.value}
                                onClick={() => openContractConsultation(item.label)}
                            />
                        ))}
                    </div>
                </div>
            </div>

            {/* Emissões na Real Vida Seguros e Navegar por Objetivo */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8 items-stretch">
                <div className="w-full xl:w-1/2 min-w-0 flex flex-col">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-primary">Emissões na Real Vida Seguros</span>
                        <MonthSelect onRangeSelect={(month) => handleMonthSelect('contracts_emissões', month)} />
                    </div>
                    {/* LF-100369 D8 — grelha vazia = «sem dados», não um título sozinho. */}
                    {pdeads.length === 0 && (
                        <p className="text-sm text-neutral-700">Sem dados no período selecionado.</p>
                    )}
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4 flex-1">
                        {pdeads.map((item, index) => (
                            <CardSingle key={index} title={item.label} value={item.value} />
                        ))}
                    </div>
                </div>

                {/* "Navegar por objetivo" was a commented-out copy here (its
                    cards pointed at /em-breve). The section is now the shared
                    <NavigatePerObjective fixed={...} defaults={...} /> — one
                    line to bring back if this dashboard ever wants it. */}
            </div>
        </div>
    );
}
