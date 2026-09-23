import React, { useEffect, useState } from "react";
import { router } from "@inertiajs/react";
import { IoPerson, IoPeople } from "react-icons/io5";
import Chart from "../Chart";
import YearSelector from "./YearSelector";
import InfoTip from "@/Components/InfoTip";

export default function ProductionChart({
    inputData = [],
    selectedYear,
    unit = "API",
    title = "Produção Pessoal",
    // WHO the line is about — a name or a group, never how it is counted. Kept
    // on a line of its own so a long name cannot push the plot down: the two
    // charts sit side by side and any difference in header height leaves them
    // at different baselines.
    subtitle = null,
    // HOW it is counted: "personal" | "team", the same axis the Equipa tab's
    // switch and production list use, in the same words and with the same icon.
    //
    // The subtitle used to carry both: "A equipa" / "Toda a estrutura", plus a
    // third form ("Sandra Vilela e equipa") once someone was picked in the
    // carousel. Three vocabularies for one axis, and the worst of them put the
    // word "equipa" on screen in the mode where teams are NOT counted. Null on
    // the Pessoal tab, where there is no such choice.
    scope = null,
    // Which query parameter this chart owns. Two charts on the same page must
    // NOT share one: they sat side by side writing to `production_yearly_year`,
    // so changing the year on one silently re-fetched the other's data while
    // its own selector still showed the old year.
    yearParam = "production_yearly_year",
    // WHAT is summed and by which date — the ⓘ next to the title (LF-1390).
    hint = null,
}) {
    const currentYear = new Date().getFullYear();
    const [year, setYear] = useState(selectedYear || currentYear);
    const ScopeIcon = scope === "team" ? IoPeople : IoPerson;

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
        <div className="bg-secondary rounded-3xl p-3 sm:p-4" data-dashboard-card={title}>
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-3 sm:mb-5">
                <div className="min-w-0">
                    {/* Truncation only kicks in from sm up, where the two charts
                        sit side by side and a wrapped header would drop one plot
                        below the other. Stacked on a phone, wrapping is fine.
                        The ⓘ sits outside the truncating span so it can never
                        be the part that gets clipped. */}
                    <div className="flex items-center gap-1.5 min-w-0">
                        <span className="text-base sm:text-lg md:text-xl font-black text-primary sm:truncate" title={title}>
                            {title}
                        </span>
                        {hint && (
                            <InfoTip
                                label={`O que conta em "${title}"`}
                                className="text-gray-400 hover:text-accent transition-colors flex-shrink-0"
                            >
                                {hint}
                            </InfoTip>
                        )}
                    </div>
                    {(subtitle || scope) && (
                        <div className="flex items-center gap-1.5 text-xs text-neutral-500 min-w-0">
                            {subtitle && (
                                <span className="sm:truncate" title={subtitle}>
                                    {subtitle}
                                </span>
                            )}
                            {scope && (
                                <span className="inline-flex items-center gap-1 shrink-0 font-medium text-primary">
                                    {subtitle && <span className="text-neutral-400">·</span>}
                                    <ScopeIcon size={10} className="text-accent" />
                                    {scope === "team" ? "Com equipa" : "Individual"}
                                </span>
                            )}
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
