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
import DateRangePicker from "./Dashboard/DateRangePicker";

// Register the required chart components
ChartJS.register(
    LineElement,
    PointElement,
    CategoryScale,
    LinearScale,
    Tooltip
);

export default function Chart({ title, dataLabels, inputData = [] }) {
    const processedData = inputData.map((value) => value / 1000);

    // Data points as shown in the image
    const data = {
        labels: dataLabels,
        datasets: [
            {
                data: processedData, // Sample data points
                borderColor: "#ff6600", // Line color
                backgroundColor: "transparent",
                pointBackgroundColor: "#ff6600",
                pointBorderColor: "#fff",
                pointRadius: 6, // Size of the point dots
                fill: false, // No fill under the line
                tension: 0.3, // Curved line (tension)
            },
        ],
    };
    // Chart options for styling
    const options = {
        responsive: true,
        maintainAspectRatio: false,
        plugins: {
            tooltip: {
                backgroundColor: "rgba(255, 255, 255, 0.9)", // Tooltip background
                bodyColor: "#00ADEF", // Tooltip text color
                borderColor: "#ccc",
                borderWidth: 1,
                padding: 8,
                displayColors: false, // No color box next to the label
                callbacks: {
                    label: function (tooltipItem) {
                        return `${tooltipItem.raw * 1000} API`; // Custom tooltip label (e.g., "10 000 API")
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
                    color: "#00ADEF", // Custom label color for the x-axis
                    font: {
                        size: 14, // Font size for y-axis labels
                        weight: "bold", // Font weight for y-axis labels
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
                    color: "#00ADEF",
                    stepSize: 10, // Step size for y-axis values
                    font: {
                        size: 14, // Font size for y-axis labels
                        weight: "bold", // Font weight for y-axis labels
                    },
                },
                border: {
                    display: false,
                },
                beginAtZero: true,
                grid: {
                    color: "#00ADEF", // Custom grid color for y-axis
                },
            },
        },
    };

    return (
        <div className="bg-lf-light-blue rounded-3xl p-4 h-64">
            <div className="flex flex-col gap-5 h-40">
                <div className="flex justify-between items-center">
                    <div className="text-xl font-black text-lf-orange">
                        {title}
                    </div>
                    <DateRangePicker onRangeSelect />
                </div>
                <Line data={data} options={options} />
            </div>
        </div>
    );
}
