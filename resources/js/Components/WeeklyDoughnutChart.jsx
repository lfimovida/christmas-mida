import React from "react";
import { Doughnut } from "react-chartjs-2";
import { Chart as ChartJS, ArcElement, Tooltip, Legend } from "chart.js";
import DateRangePicker from "./Dashboard/DateRangePicker";
import MonthSelect from "./Dashboard/MonthSelect";

// Configuração do Chart.js
ChartJS.register(ArcElement, Tooltip, Legend);

const WeeklyDoughnutChart = ({ title, weeks, data, colors }) => {
    return (
        <div style={{ width: "45%", margin: "1rem" }}>
            <div className="flex justify-between items-center mb-4">
                <span style={{ color: colors.titleColor }} className="font-black text-xl">
                    {title}
                </span>
                <MonthSelect />
            </div>
            <div style={{ display: "flex", justifyContent: "space-around" }}>
                {data.map((value, index) => (
                    <div key={index} style={{ textAlign: "center", width: 80 }}>
                        <p className="mb-2 text-xs">{weeks[index]} </p>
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
                            }}
                        />
                        <div style={{ position: "relative", top: "-55px", fontSize: "1.5rem", fontWeight: "bold", color: colors.primary }}>{value}</div>
                    </div>
                ))}
            </div>
        </div>
    );
};

export default WeeklyDoughnutChart;
