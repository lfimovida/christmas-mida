import { router } from "@inertiajs/react";
import DateRangePicker from "@/Components/Dashboard/DateRangePicker";
import ProductionChart from "@/Components/Dashboard/ProductionChart";
import MonthlyProductionChart from "@/Components/Dashboard/MonthlyProductionChard";
import TopWorkers from "@/Components/Dashboard/TopWorkers";
import NavigatePerObjective from "@/Components/Dashboard/NavigatePerObjective";
import PoliciesStatusCounter from "@/Components/Dashboard/PoliciesStatusCounter";
import RankingTeam from "./RankingTeam";
import { format } from "date-fns";

export default function TeamDashboard({ resultados }) {
    const urlParams = new URLSearchParams(window.location.search);
    
    const handleDateRangeChange = (type, range) => {
        const params = new URLSearchParams(window.location.search);
        
        if (range && range.startDate && range.endDate) {
            const startDate = format(range.startDate, 'yyyy-MM-dd');
            const endDate = format(range.endDate, 'yyyy-MM-dd');
            
            // Set the appropriate parameter based on the type
            switch(type) {
                case 'policies':
                    params.set('team_policies_start_date', startDate);
                    params.set('team_policies_end_date', endDate);
                    break;
                case 'ranking':
                    params.set('team_ranking_start_date', startDate);
                    params.set('team_ranking_end_date', endDate);
                    break;
            }
        } else {
            // Remove parameters if range is cleared
            switch(type) {
                case 'policies':
                    params.delete('team_policies_start_date');
                    params.delete('team_policies_end_date');
                    break;
                case 'ranking':
                    params.delete('team_ranking_start_date');
                    params.delete('team_ranking_end_date');
                    break;
            }
        }
        
        // Reload the dashboard with new parameters
        router.get(route('dashboard.team'), Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ['resultados']
        });
    };

    const currentValueAPI = resultados?.api?.current ?? 0;
    const maxValueAPI = resultados?.api?.max ?? 55000;
    const percentageAPI = Math.min(maxValueAPI > 0 ? (currentValueAPI / maxValueAPI) * 100 : 0, 100);
    const teamWalletUnlocked = resultados?.api?.team_wallet_unlocked ?? false;

    const currentValueFunding = resultados?.funding?.current ?? 0;
    const maxValueFunding = resultados?.funding?.max ?? 375000;
    const percentageFunding = Math.min(maxValueFunding > 0 ? (currentValueFunding / maxValueFunding) * 100 : 0, 100);

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col">
            <div className="w-full flex flex-col items-center">
                {teamWalletUnlocked ? (
                    <span className="text-center text-xs text-green-600 font-bold">✓ Carteira de Equipa Desbloqueada</span>
                ) : (
                    <span className="text-center text-xs">
                        Quanto falta para o desbloqueio da tua carteira?
                    </span>
                )}
                <div className="mt-5 relative w-full max-w-full h-8 sm:h-10 rounded-full bg-lf-light-blue overflow-hidden">
                    <div
                        className="absolute top-0 left-0 h-full"
                        style={{ width: `${Math.min(percentageAPI, 100)}%` }}
                    >
                        <div className="w-full h-full bg-lf-blue opacity-50 rounded-full" />
                        <div className="text-center absolute inset-0 flex justify-center items-center px-2 text-white text-xs sm:text-sm font-bold">
                            <span className="truncate">
                                {currentValueAPI.toLocaleString("de-DE")} API
                            </span>
                        </div>
                    </div>

                    {/* Text inside the progress bar */}
                    <div className="text-center absolute inset-0 flex justify-end items-center px-2 text-primary text-xs sm:text-sm font-bold">
                        <span className="truncate">
                            {maxValueAPI.toLocaleString("de-DE")} API
                        </span>
                    </div>
                </div>
            </div>

            <div className="mt-6 sm:mt-8 md:mt-10 w-full flex flex-col items-center">
                <span className="text-center text-xs">Financiamentos</span>
                <div className="mt-5 relative w-full max-w-full h-8 sm:h-10 rounded-full bg-lf-light-blue overflow-hidden">
                    <div
                        className="absolute top-0 left-0 h-full"
                        style={{ width: `${Math.min(percentageFunding, 100)}%` }}
                    >
                        <div className="w-full h-full bg-lf-blue opacity-50 rounded-full" />
                        <div className="text-center absolute inset-0 flex justify-center items-center px-2 text-white text-xs sm:text-sm font-bold">
                            <span className="truncate">
                                {currentValueFunding.toLocaleString("de-DE")} API
                            </span>
                        </div>
                    </div>

                    {/* Text inside the progress bar */}
                    <div className="text-center absolute inset-0 flex justify-end items-center px-2 text-primary text-xs sm:text-sm font-bold">
                        <span className="truncate">
                            {maxValueFunding.toLocaleString("de-DE")} API
                        </span>
                    </div>
                </div>
            </div>

            <div className="mt-6 sm:mt-8 md:mt-10 flex flex-col lg:flex-row gap-6 sm:gap-8 lg:gap-x-20">
                <div className="flex flex-col w-full lg:w-3/5 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                        <span className="text-primary font-black text-lg sm:text-xl">
                            Apólices
                        </span>
                        <DateRangePicker 
                            onRangeSelect={(range) => handleDateRangeChange('policies', range)}
                            initialStartDate={urlParams.get('team_policies_start_date')}
                            initialEndDate={urlParams.get('team_policies_end_date')}
                        />
                    </div>
                    <div className="mt-5">
                        <PoliciesStatusCounter resultados={resultados} />
                    </div>

                    <div className="mt-6 sm:mt-8 md:mt-10">
                        <ProductionChart inputData={resultados?.production?.insurance?.yearly || resultados?.production?.yearly || []} />
                    </div>

                    <div className="mt-6 sm:mt-8 md:mt-10">
                        <MonthlyProductionChart inputData={resultados?.production?.insurance?.monthly || resultados?.production?.monthly || []} />
                    </div>
                </div>

                <div className="flex flex-col gap-y-6 sm:gap-y-8 md:gap-y-10 w-full lg:w-2/5 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0">
                        <span className="text-primary font-black text-lg sm:text-xl">
                            Ranking das equipes
                        </span>
                        <DateRangePicker 
                            onRangeSelect={(range) => handleDateRangeChange('ranking', range)}
                            initialStartDate={urlParams.get('team_ranking_start_date')}
                            initialEndDate={urlParams.get('team_ranking_end_date')}
                        />
                    </div>
                    <RankingTeam itens={resultados?.team?.ranking || []} />
                    <NavigatePerObjective />
                </div>
            </div>
        </div>
    );
}
