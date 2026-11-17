import axios from "axios";

export const EMAIL_SUMMARY_NOTICE = "Gerado por IA — não validado. Confirmar no email original.";

// #787 review MED-4 — the caps the server applies, stated where they apply:
// EmailSummarySources::MAX_PER_REQUEST and MAX_BODY, ProcessEmailSummarizer::MAX_PER_DAY,
// MAX_EMAILS (the batch, and the old per-day limit) and MAX_CHARS_PER_EMAIL.
export const EMAIL_SUMMARY_LIMITS = { perPeriod: 1000, perDay: 200, perBatch: 20, bodyChars: 2000 };
export const ptShortDate = (value) => value && Number.isFinite(new Date(value).getTime()) ? new Intl.DateTimeFormat("pt-PT", { day: "2-digit", month: "2-digit", year: "numeric" }).format(new Date(value)) : "";

export const requestEmailSummary = (payload) => axios.post(route("process-email.ai-summary"), payload);
export const emailSummaryId = (value) => {
    if (typeof value !== "number" && !(typeof value === "string" && /^\d+$/.test(value))) return null;
    const id = Number(value);
    return Number.isSafeInteger(id) && id > 0 ? id : null;
};
export const getEmailSummary = async (value) => {
    const id = emailSummaryId(value);
    if (id === null) throw new TypeError("Invalid email summary ID.");
    return axios.get(route("process-email.ai-summary-status", { summaryId: id }));
};

export const staticSummaryError = (error) => {
    const status = error?.response?.status;
    if (status === 403 || status === 404) return "Não tens acesso a este resumo.";
    // Only known date validation messages may replace the static error; never
    // surface raw provider exceptions or arbitrary response text.
    const dates = [
        "A data de fim não pode ser posterior à data atual.",
        "O início tem de ser anterior ao fim.",
        "Indica as datas com o respetivo fuso horário.",
        "Escolhe limites fora da hora repetida da mudança de horário.",
        // LF-1550 — o teto de emails por resumo (EmailSummarySources::CEILING_MESSAGE).
        "Este período tem mais de 1000 emails: escolhe um período mais curto.",
    ];
    const messages = error?.response?.data?.errors?.summary;
    if (status === 422 && Array.isArray(messages)) {
        const message = messages.find(value => dates.includes(value));
        if (message) return message;
    }
    return "Não foi possível gerar o resumo agora. Tenta novamente.";
};

export const emailSummaryPeriodError = (from, to, now = Date.now()) => {
    if (!from || !to) return null;
    const start = new Date(from).getTime();
    const end = new Date(to).getTime();
    if (!Number.isFinite(start) || !Number.isFinite(end)) return "Indica datas válidas para o resumo.";
    if (start >= end) return "A data inicial tem de ser anterior à data final.";
    // Match the existing HTTP contract, including its one-minute clock tolerance.
    if (end > now + 60000) return "A data de fim não pode ser posterior à data atual.";
    return null;
};
