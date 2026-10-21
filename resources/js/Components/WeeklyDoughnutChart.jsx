import React from "react";
import { Doughnut } from "react-chartjs-2";
import { Chart as ChartJS, ArcElement, Tooltip, Legend } from "chart.js";
import MonthSelect from "./Dashboard/MonthSelect";
import InfoTip from "@/Components/InfoTip";
import "@/lib/chartPt";

// Configuração do Chart.js
ChartJS.register(ArcElement, Tooltip, Legend);

/**
 * Four rings, one per block of days of the month, each showing that block's
 * count and its share of the month's total.
 *
 * @param {string}   hint          - What is counted and over which period,
 *                                   shown in a ⓘ next to the title (LF-1390
 *                                   method). data-dashboard-card marks the
 *                                   chart for the tooltip-coverage test.
 * @param {Function} onRangeSelect - Handler for the month picker. Without
 *                                   one no picker is drawn: it used to sit
 *                                   there with nothing wired to it.
 */
const WeeklyDoughnutChart = ({ title, weeks, data, colors, hint = null, note = null, onRangeSelect = null }) => {
    // The ring used to be drawn against a fixed 10 ("Totaliza 10 para
    // facilitar o visual"): a week with 12 cancellations got a NEGATIVE rest
    // slice. Against the month's total the ring is always well-defined and
    // means something — the block's share of the month.
    const monthTotal = data.reduce((sum, value) => sum + (Number(value) || 0), 0);

    return (
        <div className="w-full" data-dashboard-card={title}>
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                <span className="flex items-center gap-1.5">
                    <span style={{ color: colors.titleColor }} className="font-black text-lg sm:text-xl">
                        {title}
                    </span>
                    {hint && (
                        <InfoTip
                            label={`O que conta em "${title}"`}
                            className="text-neutral-600 hover:text-accent-ink transition-colors flex-shrink-0"
                            contentClassName="text-left font-normal"
                        >
                            {hint}
                        </InfoTip>
                    )}
                </span>
                {onRangeSelect && <MonthSelect onRangeSelect={onRangeSelect} />}
            </div>
            {/* See Chart2: zeros with a cause say the cause. */}
            {note && (
                <p className="-mt-2 mb-3 text-xs leading-relaxed text-neutral-600">{note}</p>
            )}
            <div className="flex flex-wrap justify-center sm:justify-between gap-3 sm:gap-4 overflow-x-auto pb-2">
                {data.map((value, index) => (
                    <div key={index} className="text-center flex-shrink-0 min-w-[70px] sm:min-w-[80px] max-w-[90px] sm:max-w-[100px]">
                        <p className="mb-2 text-xs whitespace-nowrap">{weeks[index]}</p>
                        <div className="relative w-full aspect-square max-w-[80px] sm:max-w-[90px] mx-auto">
                            <Doughnut
                                data={{
                                    datasets: [
                                        {
                                            // An empty month draws a full
                                            // "rest" ring rather than nothing.
                                            data: monthTotal > 0 ? [value, monthTotal - value] : [0, 1],
                                            backgroundColor: [colors.primary, colors.secondary],
                                            borderWidth: 0,
                                        },
                                    ],
                                }}
                                options={{
                                    cutout: "70%",
                                    plugins: { tooltip: { enabled: false }, legend: { display: false } },
                                    maintainAspectRatio: true,
                                    responsive: true,
                                }}
                            />
                            <div className="absolute inset-0 flex items-center justify-center">
                                <span className="text-lg sm:text-xl font-bold" style={{ color: colors.primary }}>{value}</span>
                            </div>
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
};

export default WeeklyDoughnutChart;
