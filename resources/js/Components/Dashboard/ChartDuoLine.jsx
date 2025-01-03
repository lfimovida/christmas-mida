import { FC } from 'react';
import React from 'react';
import { Line } from 'react-chartjs-2';
import {
    Chart as ChartJS,
    CategoryScale,
    LinearScale,
    PointElement,
    LineElement,
} from 'chart.js';

ChartJS.register(
    CategoryScale,
    LinearScale,
    PointElement,
    LineElement,
);

export const ChartDuoLine = ({ name }) => {

    const chartData = {
        labels: ["JAN", "FEV", "MAR", "ABR", "MAI", "JUN", "JUL", "AGO", "SET", "OUT", "NOV", "DEZ"],
        datasets: [
            {
                label: 'Entradas',
                data: [1000, 1200, 1300, 1500, 2000, 2300, 1300, 1500, 2000, 1000, 3000, 2000],
                fill: true,
                borderColor: 'rgb(0 164 223)',
                tension: .1,
            },
            {
                label: 'Despesas',
                data: [200, 800, 1000, 500, 1500, 400, 700, 500, 800, 500, 2000, 1000],
                fill: true,
                borderColor: 'rgb(254 105 10)',
                tension: .1,
            }
        ],
    };

    const options = {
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
    };

    return (
        <Line data={chartData} options={options} />
    );
};