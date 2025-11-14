import React from "react";
import Chart from "../Chart";

export default function ProductionChart({ inputData = [] }) {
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
