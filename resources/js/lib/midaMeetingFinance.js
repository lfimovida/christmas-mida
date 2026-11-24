export function costLabel(status) {
    return { estimated: "Custo estimado", partial: "Estimativa parcial", reconciled: "Custo reconciliado" }[status] || "Custo desconhecido";
}

export function monthStatus(finance = {}) {
    if (!Object.keys(finance.totals || {}).length) return "unknown";
    return finance.cost_status === "unknown" || finance.cost_status === "partial" || finance.incomplete || (finance.unknown || []).length ? "partial" : "complete";
}

export function monthStatusLabel(status) {
    return { complete: "Estimativa completa", partial: "Estimativa parcial", unknown: "Estimativa desconhecida" }[status] || "Estimativa desconhecida";
}

export function formatDecimal(value, suffix = "", decimals = null) {
    if (value === null || value === undefined || value === "") return "Desconhecido";
    const match = /^(-?)(\d+)(?:\.(\d+))?$/.exec(String(value).trim());
    if (!match) return "Desconhecido";
    let [, sign, integer, fraction = ""] = match;
    if (decimals !== null) {
        const padded = fraction.padEnd(decimals + 1, "0");
        let scaled = BigInt(integer + padded.slice(0, decimals));
        if (padded[decimals] >= "5") scaled += 1n;
        const rounded = scaled.toString().padStart(decimals + 1, "0");
        integer = decimals ? rounded.slice(0, -decimals) : rounded;
        fraction = decimals ? rounded.slice(-decimals) : "";
        if (scaled === 0n) sign = "";
    } else fraction = fraction.replace(/0+$/, "");
    const grouped = integer.replace(/^0+(?=\d)/, "").replace(/\B(?=(\d{3})+(?!\d))/g, " ");
    return `${sign}${grouped}${fraction ? `,${fraction}` : ""}${suffix}`;
}

export function formatMoney(value, currency) {
    if (value === null || value === undefined || value === "") return "Desconhecido";
    const supported = Intl.supportedValuesOf?.("currency") || ["EUR", "USD", "GBP", "JPY", "KWD"];
    const precision = supported.includes(currency) ? new Intl.NumberFormat("pt-PT", { style: "currency", currency }).resolvedOptions().maximumFractionDigits : null;
    const formatted = formatDecimal(value, "", precision);
    return formatted === "Desconhecido" ? formatted : `${formatted} ${currency === "EUR" ? "€" : (currency || "")}`.trim();
}

const labels = { recall: "Recall", azure_openai: "Azure OpenAI", azure_speech: "Azure Speech", bot: "Bot de reunião", chat: "Modelo de linguagem", tts: "Texto falado", stt: "Áudio transcrito", llm: "Modelo de linguagem", input_token: "Tokens de entrada", input_tokens: "Tokens de entrada", output_token: "Tokens de saída", output_tokens: "Tokens de saída", total_tokens: "Total de tokens", tts_chars: "Texto falado", recall_seconds: "Duração do bot", stt_seconds: "Áudio transcrito", seconds: "Duração", chars: "Texto falado", character: "caracteres", second: "segundos", minute: "minutos", hour: "horas", token: "tokens", web_gpu: "Avatar 3D", web_4_core: "Avatar 2D", streaming: "Transcrição em tempo real", embeddings: "Pesquisa documental" };
export function humanLabel(value) { return labels[value] || value || "Desconhecido"; }

export function costRows(finance) {
    const label = (measurement = {}) => [...new Set([measurement.provider && humanLabel(measurement.provider), measurement.service && humanLabel(measurement.service), measurement.component && humanLabel(measurement.component), measurement.unit && humanLabel(measurement.unit)].filter(Boolean))].join(" — ") || "Consumo sem identificação";
    return [
        ...(finance.lines || []).map((line, i) => {
            const quantity = line.measurement?.quantity ?? line.quantity;
            return {
                key: `line-${i}`,
                label: label(line.measurement),
                value: `${formatMoney(line.amount, line.currency)} (${costLabel(line.cost_status)})`
                    + (quantity == null ? "" : ` · Consumo: ${formatQuantity(quantity, line.measurement?.unit)}`),
            };
        }),
        ...(finance.unknown || []).map((item, i) => ({
            key: `unknown-${i}`,
            label: label(item.measurement),
            value: `Desconhecido${item.reason ? ` — ${reasonLabel(item.reason)}` : ""}`,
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
    return { overlapping_usage_reports: "Relatórios de utilização sobrepostos", unknown_period: "Período de utilização desconhecido", missing_tariff: "Preço em falta", no_measurements: "Sem dados de consumo", missing_quote: "Estimativa em falta", incomplete_measurement: "Medição incompleta", ambiguous_tariff: "Preço ambíguo", unsegmented_tariff_change: "Alteração de preço sem repartição temporal" }[reason] || reasonLabels[reason] || "Motivo por confirmar";
}

export function monthLabel(from) {
    if (!/^\d{4}-\d{2}/.test(from || "")) return "Mês desconhecido";
    return new Date(`${from.slice(0, 7)}-01T00:00:00Z`).toLocaleDateString("pt-PT", { month: "long", year: "numeric", timeZone: "UTC" });
}

export function financeDate(value, dateOnly = false) {
    if (!value) return "Por confirmar";
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? "Por confirmar" : date.toLocaleString("pt-PT", { timeZone: "Europe/Lisbon", day: "2-digit", month: "2-digit", year: "numeric", ...(dateOnly ? {} : { hour: "2-digit", minute: "2-digit" }) });
}

export function formatQuantity(value, unit) {
    const decimal = formatDecimal(value);
    if (decimal === "Desconhecido") return decimal;
    if (unit === "second") {
        const seconds = Number(value);
        if (Number.isSafeInteger(Math.round(seconds))) {
            const rounded = Math.max(0, Math.round(seconds));
            if (seconds < 60) return `${decimal} s`;
            const hours = Math.floor(rounded / 3600), minutes = Math.floor((rounded % 3600) / 60), rest = rounded % 60;
            return hours ? `${hours} h ${minutes} min${rest ? ` ${rest} s` : ""}` : `${minutes} min${rest ? ` ${rest} s` : ""}`;
        }
    }
    if (unit === "hour") {
        const rounded = formatDecimal(value, "", 3);
        if (/^0,000$/.test(rounded) && /[1-9]/.test(String(value))) return "<0,001 horas";
        return `${rounded.replace(/(,\d*?)0+$/, "$1").replace(/,$/, "")} horas`;
    }
    return `${decimal}${unit ? ` ${humanLabel(unit)}` : ""}`;
}

export function reconciliationRows(finance) {
    return (finance?.reconciliation?.rows || []).map((row, i) => ({
        key: `reconciliation-${i}`,
        period: row.from && row.until ? `${financeDate(row.from, true)} a ${financeDate(row.until, true)} (fim exclusivo)` : "Período desconhecido",
        currency: row.currency,
        label: [row.provider, row.service].filter(Boolean).map(humanLabel).join(" — ") || "Serviço desconhecido",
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
            unit: humanLabel(report.unit),
            observed: formatQuantity(report.observed, report.unit),
            estimated: formatQuantity(report.estimated, report.unit),
            billable: formatQuantity(report.billable, report.unit),
            billed: formatQuantity(report.billed, report.unit),
            complete: report.complete,
        })),
    }));
}

export function reconciliationTotals(finance) {
    return Object.entries(finance?.reconciliation?.totals || {}).map(([currency, values]) => ({ currency, ...values }));
}

export function creditRows(finance) {
    return (finance?.reconciliation?.credits || []).map((credit, i) => ({ ...credit, key: `credit-${i}`, balanceLabel: credit.balance_status === "synthetic_confirmed" ? "Confirmado sintético" : credit.balance_status === "confirmed" ? "Confirmado" : "Indisponível" }));
}

export function limitRows(finance) {
    return (finance?.reconciliation?.limits || []).map((limit, i) => ({
        key: `limit-${i}`,
        currency: limit.currency,
        label: `${limit.basis === "invoiced" ? "Faturado" : "Estimado"} (${limit.currency || "moeda desconhecida"})`,
        value: limit.amount ?? "Desconhecido",
        threshold: limit.threshold ?? "Desconhecido",
        status: limit.status === "below" ? "Abaixo" : limit.status === "near" ? "Perto (80%)" : limit.status === "reached" ? "Atingido" : limit.status === "exceeded" ? "Ultrapassado" : "Indeterminado",
    }));
}

/** LF-1922: pill text, tone and bar for the screen's monthly limit (an evaluation from reconciliation.limits). */
export function limitState(limit) {
    if (!limit) return { status: "none", text: "Sem limite definido", tone: "neutral", percent: null, width: "0%" };
    const amount = limit.amount === null || limit.amount === undefined ? null : Number(limit.amount);
    const threshold = Number(limit.threshold);
    const ratio = amount === null || !(threshold > 0) ? null : amount / threshold;
    const text = {
        below: "Abaixo do limite", near: "Perto do limite (80%)", reached: "Limite atingido", exceeded: "Limite ultrapassado",
    }[limit.status] || (limit.basis === "invoiced" && amount === null ? "Indeterminado: sem fatura" : "Indeterminado");
    const tone = { near: "warning", reached: "warning", exceeded: "danger" }[limit.status] || "neutral";
    return { status: limit.status, text, tone, percent: ratio === null ? null : Math.round(ratio * 100), width: `${ratio === null ? 0 : Math.min(100, Math.round(ratio * 100))}%` };
}

export function limitAlertLabel(status) {
    return { near: "a 80%", reached: "atingido", exceeded: "ultrapassado" }[status] || status;
}
