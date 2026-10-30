// LF-1558 — utilitários da página Marketing → Estúdio (sem React, para
// poderem ser testados em tests/js/marketingStudioPage.test.mjs).

export const POLL_MS = 4000;

const STATUS = {
    pending: { label: "A gerar…", className: "bg-amber-100 text-amber-800" },
    completed: { label: "Concluído", className: "bg-green-100 text-green-800" },
    failed: { label: "Falhou", className: "bg-red-100 text-red-700" },
};

export function statusInfo(status) {
    return STATUS[status] ?? STATUS.pending;
}

/** Os pedidos que ainda estão a gerar (a página pergunta por eles). */
export function pendingIds(history) {
    return (history ?? []).filter((item) => item?.status === "pending").map((item) => item.id);
}

/** Substitui um pedido do histórico pela versão nova (ou põe-no à frente). */
export function upsert(history, item) {
    const list = history ?? [];
    if (!item) return list;
    const at = list.findIndex((h) => h.id === item.id);
    if (at === -1) return [item, ...list];
    const next = list.slice();
    next[at] = item;
    return next;
}

/**
 * A mensagem a mostrar de um erro do axios: a primeira mensagem de validação
 * (quota, teto, casa recusada…), a `message` do servidor, ou uma genérica.
 */
export function errorMessage(error) {
    const data = error?.response?.data;
    const errors = data?.errors;
    if (errors && typeof errors === "object") {
        for (const value of Object.values(errors)) {
            const first = Array.isArray(value) ? value[0] : value;
            if (typeof first === "string" && first) return first;
        }
    }
    if (error?.response?.status === 429) return "Fez demasiados pedidos seguidos. Aguarde um minuto e tente novamente.";
    // A `message` genérica do Laravel («Server Error», «Not Found») não vai ao
    // ecrã: as mensagens do Estúdio chegam sempre em `errors`.
    return "Não foi possível concluir o pedido. Tente novamente.";
}

export function studioDate(iso) {
    if (!iso) return "";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return "";
    return d.toLocaleString("pt-PT", {
        timeZone: "Europe/Lisbon",
        day: "2-digit",
        month: "2-digit",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
    });
}
