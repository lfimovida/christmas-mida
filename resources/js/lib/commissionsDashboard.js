// LF-1492 — rótulos do painel de comissões.

const MONTHS = ["janeiro", "fevereiro", "março", "abril", "maio", "junho", "julho", "agosto", "setembro", "outubro", "novembro", "dezembro"];

/** «2026-09» → «setembro 2026». */
export function periodLabel(period) {
    const m = /^(\d{4})-(\d{2})$/.exec(String(period ?? ""));
    if (!m) return "—";
    const month = MONTHS[Number(m[2]) - 1];
    return month ? `${month} ${m[1]}` : "—";
}

const STATES = { paid: "Pago", partial: "Pago em parte", unpaid: "Por pagar" };

export const processStateLabel = (state) => STATES[state] ?? "—";
