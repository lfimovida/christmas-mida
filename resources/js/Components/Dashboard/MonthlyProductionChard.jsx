import React from "react";
import Chart from "../Chart";

export default function MonthlyProductionChart({
    inputData = [],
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
