import { format } from "date-fns";
import { pt } from "date-fns/locale";

// LF-100391 — o aspeto de cada estado de um ticket. As chaves são os estados
// do SupportTicket (PHP); o rótulo vem sempre do servidor.
export const TICKET_STATUS_STYLES = {
    aberto: "bg-blue-100 text-blue-800",
    em_analise: "bg-amber-100 text-amber-800",
    resolvido: "bg-green-100 text-green-800",
    fechado: "bg-neutral-100 text-neutral-800",
};

export function ticketStatusClass(status) {
    return TICKET_STATUS_STYLES[status] || "bg-neutral-50 text-neutral-800";
}

export function formatTicketDate(value) {
    if (!value) return "—";
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return "—";
    return format(date, "d MMM yyyy, HH:mm", { locale: pt });
}

// Tamanho de um anexo em KB/MB, com a vírgula decimal do pt-PT.
export function formatTicketFileSize(bytes) {
    const n = Number(bytes);
    if (!Number.isFinite(n) || n <= 0) return "";
    if (n < 1024 * 1024) return `${Math.max(1, Math.round(n / 1024))} KB`;
    return `${(n / (1024 * 1024)).toFixed(1).replace(".", ",")} MB`;
}
