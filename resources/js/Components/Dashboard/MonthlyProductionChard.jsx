import React from "react";
import Chart from "../Chart";

export default function MonthlyProductionChart({
    inputData = [
        1000, 12000, 15000, 15000, 5000, 10000, 1200, 12000, 16000, 13000,
        30000, 1000, 12000, 15000, 15000, 5000, 10000, 1200, 12000, 16000,
        13000, 30000, 1000, 12000, 15000, 15000, 5000, 10000, 1200, 12000,
        16000, 13000, 30000,
    ],
}) {
    const labels = Array.from({ length: 31 }, (_, i) => i + 1);
    return (
        <Chart
            title="Produção Pessoal Mensal"
            dataLabels={labels}
            inputData={inputData}
        />
    );
}
