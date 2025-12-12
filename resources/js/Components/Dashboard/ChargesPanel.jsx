import React from "react";
import { router } from "@inertiajs/react";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardSingle from "./CardSingle";

export default function ChargesPanel({ resultados }) {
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
        
        router.get(route('dashboard.charges'), Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ['resultados']
        });
    };

    const apolices_recibo_cobranca = resultados?.apolices_recibo_cobranca || [];
    const apolices_anulacao = resultados?.apolices_anulacao || [];
    const recibos_cobrados = resultados?.recibos_cobrados || [];
    const recibos_anulados = resultados?.recibos_anulados || [];

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8 md:space-y-10">
            {/* Apólices com recibos em cobranças e Apólices em processo de anulação */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-primary">
                            Apólices com recibos em cobranças
                        </span>
                        <MonthSelect onRangeSelect={(month) => handleMonthSelect('charges_apolices_cobranca', month)} />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                        {apolices_recibo_cobranca.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.label}
                                value={item.value}
                            />
                        ))}
                    </div>
                </div>
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-primary">
                            Apólices em processo de anulação
                        </span>
                        <MonthSelect onRangeSelect={(month) => handleMonthSelect('charges_apolices_anulacao', month)} />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                        {apolices_anulacao.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.label}
                                value={item.value}
                            />
                        ))}
                    </div>
                </div>
            </div>

            {/* Recibos cobrados e Recibos Anulados */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-accent">
                            Recibos cobrados
                        </span>
                        <MonthSelect onRangeSelect={(month) => handleMonthSelect('charges_recibos_cobrados', month)} />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                        {recibos_cobrados.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.label}
                                value={item.value}
                                backgroundColor={"bg-accent-light"}
                                textColor={"text-accent"}
                            />
                        ))}
                    </div>
                </div>

                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-accent">
                            Recibos Anulados
                        </span>
                        <MonthSelect onRangeSelect={(month) => handleMonthSelect('charges_recibos_anulados', month)} />
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3 sm:gap-4">
                        {recibos_anulados.map((item, index) => (
                            <CardSingle
                                key={index}
                                title={item.label}
                                value={item.value}
                                backgroundColor={"bg-accent-light"}
                                textColor={"text-accent"}
                            />
                        ))}
                    </div>
                </div>
            </div>
        </div>
    );
}
