export function costLabel(status) {
    return { estimated: "Custo estimado", partial: "Estimativa parcial", reconciled: "Custo reconciliado" }[status] || "Custo desconhecido";
}

export function costRows(finance) {
    const label = (measurement = {}) => [measurement.provider, measurement.service, measurement.model, measurement.component || measurement.operation, measurement.unit].filter(Boolean).join(" · ") || "Consumo sem identificação";
    return [
        ...(finance.lines || []).map((line, i) => {
            const quantity = line.measurement?.quantity ?? line.quantity;
            return {
                key: `line-${i}`,
                label: label(line.measurement),
                value: `${line.amount} ${line.currency} (${costLabel(line.cost_status)})`
                    + (quantity == null ? "" : ` · Consumo: ${quantity} ${line.measurement?.unit || ""}`),
            };
        }),
        ...(finance.unknown || []).map((item, i) => ({
            key: `unknown-${i}`,
            label: label(item.measurement),
            value: "Desconhecido",
        })),
    ];
}
