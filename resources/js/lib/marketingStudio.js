// LF-1558 — utilitários da página Marketing → Estúdio (sem React, para
// poderem ser testados em tests/js/marketingStudioPage.test.mjs).

/** Primeira pergunta pelo estado; cada pergunta seguinte espera 1,5x mais, até POLL_MAX_MS. */
export const POLL_MS = 4000;
export const POLL_MAX_MS = 15000;
/** Desiste de um pedido ao fim disto (o servidor dá-o como falhado aos 15 min). */
export const POLL_GIVE_UP_MS = 20 * 60 * 1000;
/** Prazo de cada pergunta: um GET pendurado é abortado e repete-se. */
export const POLL_REQUEST_TIMEOUT_MS = 20000;

const STATUS = {
    pending: { label: "A gerar…", className: "bg-amber-100 text-amber-800" },
    completed: { label: "Concluído", className: "bg-green-100 text-green-800" },
    failed: { label: "Falhou", className: "bg-red-100 text-red-700" },
    // Só na página: o poller desistiu sem saber o fim (rede em baixo).
    unconfirmed: { label: "Por confirmar", className: "bg-neutral-100 text-neutral-700" },
};

export function statusInfo(status) {
    return STATUS[status] ?? STATUS.pending;
}

/** Os pedidos que ainda estão a gerar (a página pergunta por eles). */
export function pendingIds(history) {
    return (history ?? []).filter((item) => item?.status === "pending").map((item) => item.id);
}

/**
 * Substitui um pedido do histórico pela versão nova (ou põe-no à frente). Um
 * id em `deleted` (apagado nesta página) nunca volta: uma resposta atrasada
 * não o ressuscita.
 */
export function upsert(history, item, deleted) {
    const list = history ?? [];
    if (!item || deleted?.has(item.id)) return list;
    const at = list.findIndex((h) => h.id === item.id);
    if (at === -1) return [item, ...list];
    const next = list.slice();
    next[at] = item;
    return next;
}

/**
 * Quantas imagens da quota um pedido terminado devolve ao contador da página:
 * um falhado todas, um concluído as que pediu e não vieram (o servidor conta
 * só as guardadas).
 */
export function quotaRefund(item) {
    const asked = item?.variations ?? 0;
    if (item?.status === "failed") return asked;
    if (item?.status === "completed") return Math.max(0, asked - (item.images?.length ?? 0));
    return 0;
}

/**
 * Pergunta pelo estado dos pedidos pendentes até cada um terminar (revisões
 * do #795).
 *
 * - cada pedido tem o SEU ciclo: temporizador, recuo e pergunta em curso. Um
 *   GET pendurado num não atrasa os outros;
 * - cada pergunta tem um prazo (POLL_REQUEST_TIMEOUT_MS): ao fim dele é
 *   abortada (AbortController) e conta como uma falha de rede, mesmo que o
 *   `fetchItem` ignore o sinal;
 * - `track(ids)` junta pedidos a seguir (ids já apagados ou terminados não voltam);
 * - um pedido sai quando deixa de estar pendente (`onItem`), quando o
 *   servidor diz 404/410 (apagado: `onGone`), ou ao fim de POLL_GIVE_UP_MS
 *   desde que entrou (`onGiveUp`: a página mostra «Não foi possível
 *   confirmar…» com «Recarregar», nunca fica em «A gerar…»);
 * - uma falha de rede ou 5xx mantém-no e tenta de novo, com recuo 1,5x até
 *   POLL_MAX_MS;
 * - `forget(id)` (apagado na página) aborta a pergunta e ignora o que chegar;
 * - `stop()` (desmontar) cancela tudo.
 */
export function createStudioPoller({ fetchItem, onItem, onGone = () => {}, onGiveUp = () => {}, now = () => Date.now() }) {
    const tracked = new Map(); // id → { since, wait, timer, controller }
    const done = new Set(); // terminados, apagados ou desistidos: não voltam a entrar
    let stopped = false;

    const finish = (id) => {
        const entry = tracked.get(id);
        if (entry) {
            if (entry.timer !== null) clearTimeout(entry.timer);
            entry.controller?.abort();
        }
        tracked.delete(id);
        done.add(id);
    };

    const schedule = (id) => {
        const entry = tracked.get(id);
        if (stopped || !entry) return;
        entry.timer = setTimeout(() => poll(id), entry.wait);
    };

    const ask = (id, controller) =>
        new Promise((resolve, reject) => {
            const deadline = setTimeout(() => {
                controller.abort();
                reject(Object.assign(new Error("timeout"), { code: "ECONNABORTED" }));
            }, POLL_REQUEST_TIMEOUT_MS);
            Promise.resolve()
                .then(() => fetchItem(id, { signal: controller.signal }))
                .then(resolve, reject)
                .finally(() => clearTimeout(deadline));
        });

    const poll = async (id) => {
        const entry = tracked.get(id);
        if (stopped || !entry) return;
        entry.timer = null;
        if (now() - entry.since > POLL_GIVE_UP_MS) {
            finish(id);
            onGiveUp(id);
            return;
        }

        const controller = new AbortController();
        entry.controller = controller;
        try {
            const item = await ask(id, controller);
            if (stopped || tracked.get(id) !== entry) return;
            entry.controller = null;
            if (item?.status !== "pending") finish(id);
            onItem(item);
            if (item?.status !== "pending") return;
        } catch (error) {
            if (stopped || tracked.get(id) !== entry) return;
            entry.controller = null;
            const status = error?.response?.status;
            if (status === 404 || status === 410) {
                finish(id);
                onGone(id);
                return;
            }
            // Outra falha (rede, prazo, 5xx): tenta-se de novo.
        }
        entry.wait = Math.min(POLL_MAX_MS, Math.round(entry.wait * 1.5));
        schedule(id);
    };

    return {
        track(ids) {
            for (const id of ids ?? []) {
                if (stopped || tracked.has(id) || done.has(id)) continue;
                tracked.set(id, { since: now(), wait: POLL_MS, timer: null, controller: null });
                schedule(id);
            }
        },
        forget(id) {
            finish(id);
        },
        stop() {
            stopped = true;
            for (const id of [...tracked.keys()]) finish(id);
        },
    };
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
