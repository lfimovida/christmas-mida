import axios from "axios";

export const requestEmailSummary = (payload) => axios.post(route("process-email.ai-summary"), payload);
export const getEmailSummary = (id) => axios.get(route("process-email.ai-summary-status", { summaryId: id }));

export const staticSummaryError = (error) => {
    const status = error?.response?.status;
    if (status === 403 || status === 404) return "Não tens acesso a este resumo.";
    return "Não foi possível gerar o resumo agora. Tenta novamente.";
};
