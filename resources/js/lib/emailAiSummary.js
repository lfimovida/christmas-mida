import axios from "axios";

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
    return "Não foi possível gerar o resumo agora. Tenta novamente.";
};
