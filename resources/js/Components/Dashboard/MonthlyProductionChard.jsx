import React, { useState } from "react";
import { router } from "@inertiajs/react";
import Chart from "../Chart";
import MonthYearSelector from "./MonthYearSelector";

export default function MonthlyProductionChart({
    inputData = [],
    selectedMonth,
    selectedYear,
    unit = "API",
    title = "Produção Pessoal Mensal",
}) {
    const currentDate = new Date();
    const [month, setMonth] = useState(selectedMonth || currentDate.getMonth() + 1);
    const [year, setYear] = useState(selectedYear || currentDate.getFullYear());
    
    // Get number of days in selected month
    const daysInMonth = new Date(year, month, 0).getDate();
    const labels = Array.from({ length: daysInMonth }, (_, i) => i + 1);

    const handleMonthYearChange = (newMonth, newYear) => {
        setMonth(newMonth);
        setYear(newYear);
        const params = new URLSearchParams(window.location.search);
        params.set('production_monthly_month', newMonth);
        params.set('production_monthly_year', newYear);
        // Reload the page we are actually on — see ProductionChart for why a
        // hard-coded route('dashboard') breaks every tab but Pessoal.
        // Don't affect yearly chart parameters
        router.get(window.location.pathname, Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ['resultados']
        });
    };

    return (
        <div className="bg-secondary rounded-3xl p-3 sm:p-4">
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-3 sm:mb-5">
                <div className="text-base sm:text-lg md:text-xl font-black text-primary">
                    {title}
                </div>
                <MonthYearSelector
                    onMonthYearSelect={handleMonthYearChange}
                    initialMonth={month}
                    initialYear={year}
                />
            </div>
            <div className="h-64">
                <Chart
                    dataLabels={labels}
                    inputData={inputData}
                    unit={unit}
                />
            </div>
        </div>
    );
}
