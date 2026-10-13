export function costLabel(status) {
    return { estimated: "Custo estimado", partial: "Estimativa parcial", reconciled: "Custo reconciliado" }[status] || "Custo desconhecido";
}

export function costRows(finance) {
    const label = (measurement = {}) => [measurement.provider, measurement.service, measurement.model, measurement.component || measurement.operation, measurement.unit].filter(Boolean).join(" · ") || "Consumo sem identificação";
    return [
        ...(finance.lines || []).map((line, i) => ({
            key: `line-${i}`,
            label: label(line.measurement),
            value: `${line.amount} ${line.currency} (${costLabel(line.cost_status)})`,
        })),
        ...(finance.unknown || []).map((item, i) => ({
            key: `unknown-${i}`,
            label: label(item.measurement),
            value: "Desconhecido",
        })),
    ];
}
