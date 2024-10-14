import React from "react";
import Chart from "../Chart";

export default function ProductionChart({ inputData = [1000, 12000,15000, 15000,5000, 10000, 1200, 12000, 16000, 13000,30000] }) {
    const labels = [
        "jan",
        "fev",
        "mar",
        "abr",
        "mai",
        "jun",
        "jul",
        "ago",
        "set",
        "out",
        "nov",
        "dez",
    ];
    return (
        <Chart
            title="Produção Pessoal"
            dataLabels={labels}
            inputData={inputData}
        />
    );
}
