import React from "react";
import { Line } from "react-chartjs-2";
import {
    Chart as ChartJS,
    LineElement,
    PointElement,
    CategoryScale,
    LinearScale,
    Tooltip,
} from "chart.js";

// Register the required chart components
ChartJS.register(
    LineElement,
    PointElement,
    CategoryScale,
    LinearScale,
    Tooltip
);

// Renders only the line itself — the surrounding card (background, title and
// period selector) belongs to the parent, so the chart is never boxed twice.
export default function Chart({ dataLabels, inputData = [], unit = "API" }) {
    // Values are plotted in thousands to keep the y-axis readable; the tooltip
    // scales them back up.
    const processedData = inputData.map((value) => value / 1000);

    const data = {
        labels: dataLabels,
        datasets: [
            {
                data: processedData,
                borderColor: "#EAB849", // accent
                backgroundColor: "transparent",
                pointBackgroundColor: "#EAB849",
                pointBorderColor: "#fff",
                pointRadius: 6, // Size of the point dots
                fill: false, // No fill under the line
                tension: 0.3, // Curved line (tension)
            },
        ],
    };

    const options = {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            tooltip: {
                backgroundColor: "rgba(255, 255, 255, 0.9)", // Tooltip background
                bodyColor: "#333333", // primary
                borderColor: "#ccc",
                borderWidth: 1,
                padding: 8,
                displayColors: false, // No color box next to the label
                callbacks: {
                    label: function (tooltipItem) {
                        const value = tooltipItem.raw * 1000;
                        return `${value.toLocaleString("de-DE")} ${unit}`;
                    },
                    title: function () {
                        // Return an empty string to remove the x-axis label (e.g., month)
                        return "";
                    },
                },
            },
            legend: { display: false },
        },
        scales: {
            x: {
                ticks: {
                    color: "#333333", // primary
                    font: {
                        size: 14,
                        weight: "bold",
                    },
                    maxRotation: 0, // Prevent rotation of labels
                    minRotation: 0, // Ensure no rotation
                },
                grid: {
                    drawOnChartArea: false, // Remove the vertical grid lines on the chart area
                    drawBorder: false, // Remove the line at the x-axis border
                    lineWidth: 0, // Completely remove x-axis line
                },
            },
            y: {
                ticks: {
                    color: "#333333", // primary
                    stepSize: 10,
                    font: {
                        size: 14,
                        weight: "bold",
                    },
                },
                border: {
                    display: false,
                },
                beginAtZero: true,
                grid: {
                    color: "#D4D4D4", // neutral-200
                },
            },
        },
    };

    return (
        <div className="h-full w-full">
            <Line data={data} options={options} />
        </div>
    );
}
