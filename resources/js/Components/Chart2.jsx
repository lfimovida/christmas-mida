import React from "react";
import { Bar } from "react-chartjs-2";
import { Chart as ChartJS, CategoryScale, LinearScale, BarElement, Tooltip, Legend } from "chart.js";
import DateRangePicker from "@/Components/Dashboard/DateRangePicker";

// Configuração Chart.js
ChartJS.register(CategoryScale, LinearScale, BarElement, Tooltip, Legend);

const Chart2 = ({ title, labels, data, labelColors, type = 'bar' }) => {
    return (
        <div style={{ width: "47%" }}>
            <div className="flex justify-between items-center mb-4">
                <span style={{ color: labelColors.titleColor }} className="font-black text-xl">
                    {title}
                </span>
                <DateRangePicker />
            </div>
            {type = 'bar' && (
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
                                y: {
                                    beginAtZero: true,
                                    max: 30,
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
