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

const reconciliationLabels = {
    pending: "Pendente",
    matched: "Reconciliado",
    difference: "Com diferenças",
    partial: "Parcial",
    unknown: "Desconhecido",
    unreconciled: "Não reconciliado",
};

export function reconciliationLabel(status) {
    return reconciliationLabels[status] || "Desconhecido";
}
const reasonLabels = { period_mismatch: "Período divergente", account_scope_unmapped: "Conta sem correspondência", incomplete_invoice: "Fatura incompleta", incomplete_local_cost: "Custo local incompleto", missing_local_estimate: "Estimativa local em falta", missing_invoice: "Fatura em falta", incomplete_provider_usage: "Utilização do fornecedor incompleta", incompatible_usage_units: "Unidades incompatíveis", missing_local_usage: "Utilização local em falta", usage_difference: "Diferença de utilização", ambiguous_usage_currency: "Moeda de utilização ambígua", tax: "Imposto", rounding: "Arredondamento", provider_adjustment: "Ajuste do fornecedor", credit: "Crédito", late_usage: "Utilização tardia" };
export function reasonLabel(reason) {
    return reason === "overlapping_usage_reports" ? "Relatórios de utilização sobrepostos" : reasonLabels[reason] || "Motivo por confirmar";
}

export function reconciliationRows(finance) {
    return (finance?.reconciliation?.rows || []).map((row, i) => ({
        key: `reconciliation-${i}`,
        period: row.from && row.until ? `${row.from.slice(0, 10)} a ${row.until.slice(0, 10)}` : "Período desconhecido",
        label: [row.provider, row.service, row.currency].filter(Boolean).join(" · ") || "Serviço desconhecido",
        estimated: row.estimated ?? "Desconhecido",
        invoiced: row.invoiced ?? "Desconhecido",
        difference: row.difference ?? "Desconhecido",
        unallocated: row.unallocated ?? "Desconhecido",
        status: reconciliationLabel(row.status),
        incomplete: row.status === "partial" || row.status === "unknown" || row.status === "unreconciled" || (row.reasons || []).some((reason) => ["period_mismatch", "account_scope_unmapped", "incomplete_invoice", "incomplete_local_cost", "missing_local_estimate", "missing_invoice", "incomplete_provider_usage", "incompatible_usage_units", "missing_local_usage", "usage_difference"].includes(reason)),
        reasons: (row.reasons || []).map(reasonLabel),
        periodMismatch: (row.reasons || []).includes("period_mismatch"),
        usage: (row.usage_reports || []).map((report) => ({
            scope: report.scope === "bot_session" ? "Sessão de bot" : "Agregado",
            unit: report.unit,
            observed: report.observed ?? "Desconhecido",
            estimated: report.estimated ?? "Desconhecido",
            billable: report.billable ?? "Desconhecido",
            billed: report.billed ?? "Desconhecido",
            complete: report.complete,
        })),
    }));
}

export function reconciliationTotals(finance) {
    return Object.entries(finance?.reconciliation?.totals || {}).map(([currency, values]) => ({ currency, ...values }));
}

export function creditRows(finance) {
    return (finance?.reconciliation?.credits || []).map((credit, i) => ({ ...credit, key: `credit-${i}`, balanceLabel: credit.balance_status === "synthetic_confirmed" ? "Confirmado sintético" : "Indisponível" }));
}

export function limitRows(finance) {
    return (finance?.reconciliation?.limits || []).map((limit, i) => ({
        key: `limit-${i}`,
        label: `${limit.basis === "invoiced" ? "Faturado" : "Estimado"} (${limit.currency || "moeda desconhecida"})`,
        value: limit.amount ?? "Desconhecido",
        threshold: limit.threshold ?? "Desconhecido",
        status: limit.status === "below" ? "Abaixo" : limit.status === "reached" ? "Atingido" : limit.status === "exceeded" ? "Ultrapassado" : "Indeterminado",
    }));
}
