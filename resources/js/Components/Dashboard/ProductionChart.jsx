import React, { useEffect, useState } from "react";
import { router } from "@inertiajs/react";
import Chart from "../Chart";
import YearSelector from "./YearSelector";

export default function ProductionChart({
    inputData = [],
    selectedYear,
    unit = "API",
    title = "Produção Pessoal",
    // Who the line is about, when that is not obvious from the title. Kept on a
    // line of its own so a long name cannot push the plot down: the two charts
    // sit side by side and any difference in header height leaves them at
    // different baselines.
    subtitle = null,
    // Which query parameter this chart owns. Two charts on the same page must
    // NOT share one: they sat side by side writing to `production_yearly_year`,
    // so changing the year on one silently re-fetched the other's data while
    // its own selector still showed the old year.
    yearParam = "production_yearly_year",
}) {
    const currentYear = new Date().getFullYear();
    const [year, setYear] = useState(selectedYear || currentYear);

    // Reloads use preserveState, so the selector would keep showing a stale year
    // after the URL moved on (back/forward, or a reset elsewhere on the page).
    useEffect(() => {
        setYear(selectedYear || currentYear);
    }, [selectedYear]);
    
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
        params.set(yearParam, newYear);
        // Reload the page we are actually on. This chart is shared by the
        // Pessoal, Equipa, Todos and Produção tabs; a hard-coded
        // route('dashboard') fetched the PERSONAL payload and swapped it into
        // whichever tab was open, so changing the year on the Equipa tab
        // emptied the team carousel and replaced the counters.
        // Don't affect monthly chart parameters
        router.get(window.location.pathname, Object.fromEntries(params), {
            preserveState: true,
            preserveScroll: true,
            only: ['resultados']
        });
    };

    return (
        <div className="bg-secondary rounded-3xl p-3 sm:p-4">
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-3 sm:mb-5">
                <div className="min-w-0">
                    {/* Truncation only kicks in from sm up, where the two charts
                        sit side by side and a wrapped header would drop one plot
                        below the other. Stacked on a phone, wrapping is fine. */}
                    <div className="text-base sm:text-lg md:text-xl font-black text-primary sm:truncate" title={title}>
                        {title}
                    </div>
                    {subtitle && (
                        <div className="text-xs text-neutral-500 sm:truncate" title={subtitle}>
                            {subtitle}
                        </div>
                    )}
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
