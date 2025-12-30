import React, { useEffect } from "react";
import { router } from "@inertiajs/react";
import ProductionChart from "@/Components/Dashboard/ProductionChart";
import MonthlyProductionChart from "@/Components/Dashboard/MonthlyProductionChard";
import { IoCaretUpOutline } from "react-icons/io5";

export default function ProductionDashboard({ resultados }) {
    const selectedUser = resultados?.selected_user;
    const selectedUserId = resultados?.selected_user_id;
    const isAnonymized = resultados?.is_anonymized || false;
    const urlParams = new URLSearchParams(window.location.search);
    
    const handleYearChange = (newYear) => {
        const params = new URLSearchParams(window.location.search);
        params.set('production_yearly_year', newYear);
        // Preserve user_id if it exists
        if (selectedUserId) {
            params.set('user_id', selectedUserId);
        }
        router.get(route('dashboard.production'), Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ['resultados']
        });
    };

    const handleMonthChange = (month, year) => {
        const params = new URLSearchParams(window.location.search);
        params.set('production_monthly_month', month);
        params.set('production_monthly_year', year);
        // Preserve user_id if it exists
        if (selectedUserId) {
            params.set('user_id', selectedUserId);
        }
        router.get(route('dashboard.production'), Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ['resultados']
        });
    };

    const handleBackToAll = () => {
        router.get(route('dashboard.production'), {}, {
            preserveState: false,
            preserveScroll: false
        });
    };

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8 md:space-y-10">
            {selectedUser && (
                <div className="mb-4">
                    <button
                        onClick={handleBackToAll}
                        className="mb-4 text-primary hover:text-accent flex items-center gap-2"
                    >
                        <IoCaretUpOutline className="rotate-[-90deg]" /> Voltar para Produção Global
                    </button>
                    <h2 className="text-2xl sm:text-3xl font-black text-primary mb-2">
                        Produção: {selectedUser.name}
                    </h2>
                    {selectedUser.email && !isAnonymized && (
                        <p className="text-sm text-gray-600">{selectedUser.email}</p>
                    )}
                    {isAnonymized && (
                        <p className="text-sm text-gray-500 italic">Dados anonimizados</p>
                    )}
                </div>
            )}
            <div className="w-full">
                <div>
                    <span className="p-2 pl-4 sm:pl-6 pr-4 sm:pr-6 rounded-tl-2xl rounded-tr-2xl bg-primary-light text-primary font-bold text-sm sm:text-base">
                        {selectedUser ? `SEGUROS - ${selectedUser.name.toUpperCase()}` : 'SEGUROS'}
                    </span>
                </div>
                <div className="mt-6 sm:mt-8 md:mt-10">
                    <ProductionChart 
                        inputData={resultados?.production?.insurance?.yearly || resultados?.production?.yearly || []} 
                        selectedYear={urlParams.get('production_yearly_year') ? parseInt(urlParams.get('production_yearly_year')) : null}
                    />
                </div>
                <div className="mt-6 sm:mt-8 md:mt-10">
                    <MonthlyProductionChart 
                        inputData={resultados?.production?.insurance?.monthly || resultados?.production?.monthly || []} 
                        selectedMonth={urlParams.get('production_monthly_month') ? parseInt(urlParams.get('production_monthly_month')) : null}
                        selectedYear={urlParams.get('production_monthly_year') ? parseInt(urlParams.get('production_monthly_year')) : null}
                    />
                </div>
            </div>
            <div className="w-full">
                <div>
                    <span className="p-2 pl-4 sm:pl-6 pr-4 sm:pr-6 rounded-tl-2xl rounded-tr-2xl bg-primary-light text-primary font-bold text-sm sm:text-base">
                        {selectedUser ? `FINANCIAMENTOS - ${selectedUser.name.toUpperCase()}` : 'FINANCIAMENTOS'}
                    </span>
                </div>
                <div className="mt-6 sm:mt-8 md:mt-10">
                    <ProductionChart 
                        inputData={resultados?.production?.funding?.yearly || []} 
                        selectedYear={urlParams.get('production_yearly_year') ? parseInt(urlParams.get('production_yearly_year')) : null}
                    />
                </div>
                <div className="mt-6 sm:mt-8 md:mt-10">
                    <MonthlyProductionChart 
                        inputData={resultados?.production?.funding?.monthly || []} 
                        selectedMonth={urlParams.get('production_monthly_month') ? parseInt(urlParams.get('production_monthly_month')) : null}
                        selectedYear={urlParams.get('production_monthly_year') ? parseInt(urlParams.get('production_monthly_year')) : null}
                    />
                </div>
            </div>
        </div>
    );
}

