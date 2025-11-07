import React from "react";
import { Bar } from "react-chartjs-2";
import { Chart as ChartJS, CategoryScale, LinearScale, BarElement, Tooltip, Legend } from "chart.js";
import DateRangePicker from "@/Components/Dashboard/DateRangePicker";

// Configuração Chart.js
ChartJS.register(CategoryScale, LinearScale, BarElement, Tooltip, Legend);

const Chart2 = ({ title, labels, data, labelColors = { barColor: '#00A4DF', }, type = 'bar' }) => {

    return (
        <div className="w-full">
            <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 sm:gap-0 mb-4">
                <span style={{ color: labelColors.titleColor }} className="font-black text-lg sm:text-xl">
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
                                    max: 30,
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
                            },
                        }}
                    />
                </>
            )}
        </div>
    );
};

export default Chart2;
