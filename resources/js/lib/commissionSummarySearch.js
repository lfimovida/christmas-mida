// LF-100369 D3 — a caixa de pesquisa das Comissões (Consultor) não filtrava
// nada: o texto só chegava a listas que nunca eram desenhadas, e com
// «zzzzqqq» os meses continuavam todos à vista. A lista desenhada são os
// resumos MENSAIS, por isso é isso que se filtra: pelo mês (nome ou número),
// pelo ano e pelo estado, sem distinguir maiúsculas nem acentos.
//
// Função pura (sem JSX): testada em tests/js/commissionSummarySearch.test.mjs.

export const MONTH_NAMES = [
    "Janeiro", "Fevereiro", "Março", "Abril", "Maio", "Junho",
    "Julho", "Agosto", "Setembro", "Outubro", "Novembro", "Dezembro",
];

export const STATUS_LABELS = {
    "pending-receipt": "Pendente de Recibo",
    "pending-payment": "Pendente de Pagamento",
    paid: "Pago",
};

const fold = (s) =>
    String(s ?? "")
        .normalize("NFD")
        .replace(/[̀-ͯ]/g, "")
        .toLowerCase()
        .trim();

function haystack(summary) {
    const month = Number(summary?.month);
    const name = MONTH_NAMES[month - 1] ?? "";
    const mm = String(month).padStart(2, "0");
    return fold([
        name,
        `${name} ${summary?.year}`,
        `${name} / ${summary?.year}`,
        `${month}/${summary?.year}`,
        `${mm}/${summary?.year}`,
        STATUS_LABELS[summary?.status] ?? summary?.status,
    ].join(" | "));
}

/** Resumos cujo mês, ano ou estado contêm TODAS as palavras da pesquisa. */
export function filterMonthlySummaries(summaries, query) {
    const list = Array.isArray(summaries) ? summaries : [];
    const words = fold(query).split(/\s+/).filter(Boolean);
    if (words.length === 0) return list;
    return list.filter((s) => {
        const h = haystack(s);
        return words.every((w) => h.includes(w));
    });
}
