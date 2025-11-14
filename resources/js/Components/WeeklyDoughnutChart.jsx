import React from "react";
import { Doughnut } from "react-chartjs-2";
import { Chart as ChartJS, ArcElement, Tooltip, Legend } from "chart.js";
import DateRangePicker from "./Dashboard/DateRangePicker";
import MonthSelect from "./Dashboard/MonthSelect";

// Configuração do Chart.js
ChartJS.register(ArcElement, Tooltip, Legend);

const WeeklyDoughnutChart = ({ title, weeks, data, colors }) => {
    return (
        <div className="w-full">
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                <span style={{ color: colors.titleColor }} className="font-black text-lg sm:text-xl">
                    {title}
                </span>
                <MonthSelect />
            </div>
            <div className="flex flex-wrap justify-center sm:justify-between gap-3 sm:gap-4 overflow-x-auto pb-2">
                {data.map((value, index) => (
                    <div key={index} className="text-center flex-shrink-0 min-w-[70px] sm:min-w-[80px] max-w-[90px] sm:max-w-[100px]">
                        <p className="mb-2 text-xs whitespace-nowrap">{weeks[index]}</p>
                        <div className="relative w-full aspect-square max-w-[80px] sm:max-w-[90px] mx-auto">
                            <Doughnut
                                data={{
                                    datasets: [
                                        {
                                            data: [value, 10 - value], // Totaliza 10 para facilitar o visual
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
