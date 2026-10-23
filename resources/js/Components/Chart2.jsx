import React from "react";
import { Bar } from "react-chartjs-2";
import { Chart as ChartJS, CategoryScale, LinearScale, BarElement, Tooltip, Legend } from "chart.js";
import DateRangePicker from "@/Components/Dashboard/DateRangePicker";
import InfoTip from "@/Components/InfoTip";
import { formatNumberPt } from "@/lib/formatPt";
import "@/lib/chartPt";

// Configuração Chart.js
ChartJS.register(CategoryScale, LinearScale, BarElement, Tooltip, Legend);

/**
 * @param {string}   hint          - What the bars count and over which period,
 *                                   shown in a ⓘ next to the title (LF-1390
 *                                   method). data-dashboard-card marks the
 *                                   chart for the tooltip-coverage test.
 * @param {Function} onRangeSelect - Handler for the date picker. Without one
 *                                   no picker is drawn: it used to be there on
 *                                   every chart with nothing wired to it, a
 *                                   control that silently did nothing.
 */
const Chart2 = ({ title, labels, data, labelColors = { barColor: '#00A4DF', }, type = 'bar', hint = null, note = null, onRangeSelect = null }) => {

    return (
        <div className="w-full" data-dashboard-card={title}>
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                <span className="flex items-center gap-1.5">
                    <span style={{ color: labelColors.titleColor }} className="font-black text-lg sm:text-xl">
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
                {onRangeSelect && <DateRangePicker onRangeSelect={onRangeSelect} />}
            </div>
            {/* An empty chart that is empty for a REASON says the reason;
                otherwise a row of zeros reads as a measured result. */}
            {note && (
                <p className="-mt-2 mb-3 text-xs leading-relaxed text-neutral-600">{note}</p>
            )}
            {type === 'bar' && (
                <>
                    <Bar
                        data={{
                            labels,
                            datasets: [
                                {
                                    data: data,
                                    backgroundColor: labelColors.barColor,
                                    borderColor: labelColors.barColor,
                                    // borderWidth: 1,
                                    borderRadius: 50, // Arredonda os cantos das colunas
                                    barPercentage: 0.4, // Ajusta a largura das colunas
                                    categoryPercentage: 0.9, // Espaçamento entre as barras
                                },
                            ],
                        }}
                        options={{
                            plugins: {
                                legend: { display: false },
                            },
                            scales: {
                                x: {
                                    ticks: {
                                        display: true, // Show only the labels (values)
                                    },
                                    border: {
                                        display: false, // Completely remove the X-axis line
                                    },
                                    grid: {
                                        drawOnChartArea: false, // Remove the vertical grid lines on the chart area
                                        drawBorder: false, // Remove the line at the x-axis border
                                        lineWidth: 0, // Completely remove x-axis line
                                    },
                                },
                                y: {
                                    beginAtZero: true,
                                    // No fixed maximum: it was pinned at 30, and
                                    // a month with 36 cancellations (Feb 2026
                                    // on dev) drew as a bar cut off at 30.
                                    ticks: {
                                        display: true, // Show only the labels (values)
                                        precision: 0,
                                        callback: (value) => formatNumberPt(value),
                                    },
                                    border: {
                                        display: false, // Completely remove the X-axis line
                                    },
                                    grid: {
                                        drawOnChartArea: false, // Remove the vertical grid lines on the chart area
                                        drawBorder: false, // Remove the line at the x-axis border
                                        lineWidth: 0, // Completely remove x-axis line
                                    },
                                },
                            },
                        }}
                    />
                </>
            )}
        </div>
    );
};

export default Chart2;
