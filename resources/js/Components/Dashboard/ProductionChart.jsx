import React, { useState } from "react";
import { router } from "@inertiajs/react";
import Chart from "../Chart";
import YearSelector from "./YearSelector";

export default function ProductionChart({ inputData = [], selectedYear, unit = "API", title = "Produção Pessoal" }) {
    const currentYear = new Date().getFullYear();
    const [year, setYear] = useState(selectedYear || currentYear);
    
    const labels = [
        "jan",
        "fev",
        "mar",
        "abr",
        "mai",
        "jun",
        "jul",
        "ago",
        "set",
        "out",
        "nov",
        "dez",
    ];

    const handleYearChange = (newYear) => {
        setYear(newYear);
        const params = new URLSearchParams(window.location.search);
        params.set('production_yearly_year', newYear);
        // Don't affect monthly chart parameters
        router.get(route('dashboard'), Object.fromEntries(params), {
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
                <YearSelector
                    onYearSelect={handleYearChange}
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
