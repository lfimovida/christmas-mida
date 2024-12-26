import React from "react";
import Chart2 from "@/Components/Chart2";
import WeeklyDoughnutChart from "@/Components/WeeklyDoughnutChart";
import MonthSelect from "@/Components/Dashboard/MonthSelect";
import CardObjective from "@/Components/Dashboard/CardObjective";
import CardBigNumbers from "@/Components/Dashboard/Card";
import { IoCaretUpOutline } from "react-icons/io5";
import { Bar } from "react-chartjs-2";

export default function TotalDashboard({ resultados }) {

    const labelColors = { titleColor: "#FF6600", barColor: "#FF6600" }

    const labels = ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"]
    const data = [20, 22, 21, 21, 22, 23, 24, 22, 10, 8, 8, 5]

    return (
        <section>
            <div className="py-4 px-10 pt-10 mb-4 bg-white rounded-3xl rounded-tr-none space-y-8">
                <div className="flex">
                    <div className="w-3/4">
                        <div className="p-2">
                            <p className="font-black text-xl pb-2 text-lf-blue">Total de Gastos em Internos</p>
                            <Bar
                                data={{
                                    labels: labels,
                                    datasets: [
                                        {
                                            data,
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
                        </div>
                    </div>
                    <div className="w-2/6 pt-14 text-center">
                        <div className="p-2">
                            <p className="font-black text-xl pb-2 text-lf-blue">Entradas Neste Mês</p>
                            <p className="font-black text-4xl pb-2 text-lf-orange">11 568€</p>
                            <p className="text-green-600 pb-2 text-xs flex justify-center"><IoCaretUpOutline /> 30% vs mês passado</p>
                        </div>
                        <div className="p-2">
                            <p className="font-black text-xl pb-2 text-lf-blue">Gastos Neste Mês</p>
                            <p className="font-black text-4xl pb-2 text-lf-orange">11 568€</p>
                            <p className="text-green-600 pb-2 text-xs flex justify-center"><IoCaretUpOutline /> 30% vs mês passado</p>
                        </div>
                    </div>
                </div>
            </div>
            <div className="py-4 px-10 pt-10 mb-4 bg-white rounded-3xl space-y-8">
                <div className="flex">
                    <div className="w-3/4">
                        <div className="p-2">
                            <p className="font-black text-xl pb-2 text-lf-blue">Total de Gastos em Comissões</p>
                            <Bar
                                data={{
                                    labels: labels,
                                    datasets: [
                                        {
                                            data,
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
                        </div>
                    </div>
                    <div className="w-2/6 pt-14 text-center">
                        <div className="p-2">
                            <p className="font-black text-xl pb-2 text-lf-blue">Entradas Neste Mês</p>
                            <p className="font-black text-4xl pb-2 text-lf-orange">11 568€</p>
                            <p className="text-green-600 pb-2 text-xs flex justify-center"><IoCaretUpOutline /> 30% vs mês passado</p>
                        </div>
                        <div className="p-2">
                            <p className="font-black text-xl pb-2 text-lf-blue">Gastos Neste Mês</p>
                            <p className="font-black text-4xl pb-2 text-lf-orange">11 568€</p>
                            <p className="text-green-600 pb-2 text-xs flex justify-center"><IoCaretUpOutline /> 30% vs mês passado</p>
                        </div>
                    </div>
                </div>
            </div>
            <div className="py-4 px-10 pt-10 mb-4 bg-white rounded-3xl space-y-8">
                <div className="flex">
                    <div className="w-3/4">
                        <div className="p-2">
                            <p className="font-black text-xl pb-2 text-lf-blue">Total de Gastos em Despesas</p>
                            <Bar
                                data={{
                                    labels: labels,
                                    datasets: [
                                        {
                                            data,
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
                        </div>
                    </div>
                    <div className="w-2/6 pt-14 text-center">
                        <div className="p-2">
                            <p className="font-black text-xl pb-2 text-lf-blue">Entradas Neste Mês</p>
                            <p className="font-black text-4xl pb-2 text-lf-orange">11 568€</p>
                            <p className="text-green-600 pb-2 text-xs flex justify-center"><IoCaretUpOutline /> 30% vs mês passado</p>
                        </div>
                        <div className="p-2">
                            <p className="font-black text-xl pb-2 text-lf-blue">Gastos Neste Mês</p>
                            <p className="font-black text-4xl pb-2 text-lf-orange">11 568€</p>
                            <p className="text-green-600 pb-2 text-xs flex justify-center"><IoCaretUpOutline /> 30% vs mês passado</p>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    );
}
