import React from "react";
import { router } from "@inertiajs/react";
import Chart2 from "@/Components/Chart2";
import WeeklyDoughnutChart from "@/Components/WeeklyDoughnutChart";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardObjective from "@/Components/Dashboard/CardObjective";
import CardBigNumbers from "@/Components/Dashboard/Card";

export default function AnalyseDashboard({ resultados }) {
    const urlParams = new URLSearchParams(window.location.search);
    
    // Map month labels to numbers
    const monthMap = {
        'JAN': 1, 'FEV': 2, 'MAR': 3, 'ABR': 4,
        'MAI': 5, 'JUN': 6, 'JUL': 7, 'AGO': 8,
        'SET': 9, 'OUT': 10, 'NOV': 11, 'DEZ': 12
    };
    
    const handleMonthSelect = (monthLabel) => {
        const params = new URLSearchParams(window.location.search);
        const monthNumber = monthMap[monthLabel];
        const currentYear = new Date().getFullYear();
        
        if (monthNumber) {
            params.set('analyse_month', monthNumber);
            params.set('analyse_year', currentYear);
        } else {
            params.delete('analyse_month');
            params.delete('analyse_year');
        }
        
        router.get(route('dashboard.analyse'), Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ['resultados']
        });
    };

    const canceladosData = resultados?.dash?.cancelados || [];
    const recuperadosData = resultados?.dash?.recuperados || [];
    const labels = resultados?.dash?.labels || [];

    const weeks = resultados?.weeks?.week || [];
    const canceladosDataWeek = resultados?.weeks?.cancelados || [];
    const recuperadosDataWeek = resultados?.weeks?.recuperados || [];
    const bigNumbers = resultados?.bignumbers || [];

    return (
        <div className="py-6 sm:py-8 md:py-12 px-4 sm:px-6 md:px-12 lg:px-20 bg-white rounded-3xl rounded-tr-none flex flex-col space-y-6 sm:space-y-8 md:space-y-10">
            {/* Gráficos de Cancelados e Recuperados */}
            <div className="flex flex-col xl:flex-row justify-center items-stretch gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    <Chart2
                        title="Cancelados"
                        data={canceladosData}
                        labels={labels}
                        labelColors={{ titleColor: "#FF6600", barColor: "#FF6600" }}
                    />
                </div>
                <div className="w-full xl:w-1/2 min-w-0">
                    <Chart2
                        title="Recuperados"
                        data={recuperadosData}
                        labels={labels}
                        labelColors={{ titleColor: "#009FE3", barColor: "#009FE3" }}
                    />
                </div>
            </div>

            {/* Gráficos Semanais */}
            <div className="flex flex-col xl:flex-row justify-center items-start gap-6 sm:gap-8">
                <div className="w-full xl:w-1/2 min-w-0">
                    <WeeklyDoughnutChart
                        title="Cancelados do Mês"
                        weeks={weeks}
                        data={canceladosDataWeek}
                        colors={{ titleColor: "#FF6600", primary: "#FF6600", secondary: "#FFCCB3" }}
                    />
                </div>
                <div className="w-full xl:w-1/2 min-w-0">
                    <WeeklyDoughnutChart
                        title="Recuperados do Mês"
                        weeks={weeks}
                        data={recuperadosDataWeek}
                        colors={{ titleColor: "#009FE3", primary: "#009FE3", secondary: "#C2E7FF" }}
                    />
                </div>
            </div>

            {/* Emissões na Real Vida Seguros e Navegar por Objetivo */}
            <div className="flex flex-col xl:flex-row justify-between gap-6 sm:gap-8">
                {/* Emissões na Real Vida Seguros */}
                <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-primary">Emissões na Real Vida Seguros</span>
                        <MonthSelect onRangeSelect={handleMonthSelect} />
                    </div>
                    <div className="flex flex-col sm:flex-row items-stretch w-full gap-3 sm:gap-4">
                        {bigNumbers.map((item, index) => (
                            <div key={index} className="flex-1 min-w-0">
                                <CardBigNumbers title={item.label} value={item.value} />
                            </div>
                        ))}
                    </div>
                </div>

                {/* Navegar por Objetivo */}
                {/* TODO: Commented out for now - will be re-enabled in the future */}
                {/* <div className="w-full xl:w-1/2 min-w-0">
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                        <span className="font-black text-lg sm:text-xl text-primary">Navegar por objetivo</span>
                    </div>
                    <div className="bg-primary-light rounded-3xl p-3 sm:p-5">
                        <div className="grid grid-cols-2 sm:hidden gap-2">
                            <CardObjective title="Propostas" route={route("processes")} />
                            <CardObjective title="Apoio ao Cliente" route={`${route("coming-soon")}?feature=${encodeURIComponent("Apoio ao Cliente")}`} />
                            <CardObjective title="Produção" route={route("dashboard.team")} />
                            <CardObjective backgroundColor="bg-primary" title="Pagamentos em Atraso" route={`${route("coming-soon")}?feature=${encodeURIComponent("Pagamentos em Atraso")}`} />
                        </div>

                        <div className="hidden sm:flex items-center min-h-[7rem]">
                            <span className="text-xs sm:text-sm text-primary whitespace-nowrap flex-shrink-0 mr-4">{`<< Mais`}</span>
                            <div className="flex space-x-2 overflow-x-auto flex-1">
                                <CardObjective title="Propostas" route={route("processes")} />
                                <CardObjective title="Apoio ao Cliente" route={`${route("coming-soon")}?feature=${encodeURIComponent("Apoio ao Cliente")}`} />
                                <CardObjective title="Produção" route={route("dashboard.team")} />
                                <CardObjective backgroundColor="bg-primary" title="Pagamentos em Atraso" route={`${route("coming-soon")}?feature=${encodeURIComponent("Pagamentos em Atraso")}`} />
                            </div>
                        </div>
                    </div>
                </div> */}
            </div>
        </div>
    );
}
