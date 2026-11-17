// LF-1376 — havia aqui um `import { FC } from 'react'` (TypeScript num
// ficheiro .jsx): FC não é um named export do react e não era usado. O
// bundler do browser tolerava-o pelo interop CommonJS, o Node em ESM não,
// e rebentava qualquer teste que renderizasse este gráfico.
import React from 'react';
import { Line } from 'react-chartjs-2';
import {
    Chart as ChartJS,
    CategoryScale,
    LinearScale,
    PointElement,
    LineElement,
} from 'chart.js';
import "@/lib/chartPt";

ChartJS.register(
    CategoryScale,
    LinearScale,
    PointElement,
    LineElement,
);

export const ChartDuoLine = ({ name, resultados }) => {
    const labels = resultados?.dash?.labels || ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"]
    const entradasData = resultados?.dash?.entradas || resultados?.dash?.recuperados || []
    const despesasData = resultados?.dash?.despesas || resultados?.dash?.cancelados || []

    const chartData = {
        labels: labels,
        datasets: [
            {
                label: 'Entradas',
                data: entradasData,
                fill: true,
                borderColor: 'rgb(0 164 223)',
                tension: .1,
            },
            {
                label: 'Despesas',
                data: despesasData,
                fill: true,
                borderColor: 'rgb(254 105 10)',
                tension: .1,
            }
        ],
    };

    const options = {
        responsive: true,
        maintainAspectRatio: true,
        plugins: {
            legend: { display: false },
        },
        scales: {
            x: {
                ticks: {
                    display: true,
                    maxRotation: 45,
                    minRotation: 45,
                },
                border: {
                    display: false,
                },
                grid: {
                    drawOnChartArea: false,
                    drawBorder: false,
                    lineWidth: 0,
                },
            },
            y: {
                beginAtZero: true,
                ticks: {
                    display: true,
                },
                border: {
                    display: false,
                },
                grid: {
                    drawOnChartArea: false,
                    drawBorder: false,
                    lineWidth: 0,
                },
            },
        },
    };

    return (
        <div className="w-full min-w-0 overflow-hidden">
            <Line data={chartData} options={options} />
        </div>
    );
};