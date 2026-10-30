// LF-1558 — utilitários da página Marketing → Estúdio (sem React, para
// poderem ser testados em tests/js/marketingStudioPage.test.mjs).

/** Primeira pergunta pelo estado; cada pergunta seguinte espera 1,5x mais, até POLL_MAX_MS. */
export const POLL_MS = 4000;
export const POLL_MAX_MS = 15000;
/** Desiste de um pedido ao fim disto (o servidor dá-o como falhado aos 15 min). */
export const POLL_GIVE_UP_MS = 20 * 60 * 1000;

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
 * Pergunta pelo estado dos pedidos pendentes até cada um terminar (revisão do
 * #795: antes parava ao 1.º «pending» e a uma falha de rede).
 *
 * - `track(ids)` junta pedidos a seguir (ids já apagados ou terminados não voltam);
 * - cada volta pergunta por todos; um pedido sai quando deixa de estar
 *   pendente, quando o servidor diz 404/410 (apagado: `onGone`), ou ao fim de
 *   POLL_GIVE_UP_MS desde que entrou;
 * - uma falha de rede mantém-no e tenta na volta seguinte;
 * - entre voltas o intervalo cresce 1,5x até POLL_MAX_MS e volta a POLL_MS
 *   quando entra um pedido novo;
 * - `forget(id)` (apagado na página) ignora qualquer resposta que ainda chegue;
 * - `stop()` (desmontar) cancela o temporizador e ignora o que estiver no ar.
 */
export function createStudioPoller({ fetchItem, onItem, onGone = () => {}, now = () => Date.now() }) {
    const tracked = new Map(); // id → quando entrou
    const done = new Set(); // terminados ou apagados: não voltam a entrar
    let timer = null;
    let running = false;
    let stopped = false;
    let wait = POLL_MS;

    const schedule = () => {
        if (stopped || running || timer !== null || tracked.size === 0) return;
        timer = setTimeout(tick, wait);
    };

    const tick = async () => {
        timer = null;
        running = true;
        for (const [id, since] of [...tracked]) {
            if (stopped) break;
            if (now() - since > POLL_GIVE_UP_MS) {
                tracked.delete(id);
                continue;
            }
            try {
                const item = await fetchItem(id);
                if (stopped || !tracked.has(id)) continue;
                if (item?.status !== "pending") {
                    tracked.delete(id);
                    done.add(id);
                }
                onItem(item);
            } catch (error) {
                const status = error?.response?.status;
                if ((status === 404 || status === 410) && tracked.has(id)) {
                    tracked.delete(id);
                    done.add(id);
                    if (!stopped) onGone(id);
                }
                // Outra falha (rede, 5xx): fica e tenta-se na volta seguinte.
            }
        }
        running = false;
        wait = Math.min(POLL_MAX_MS, Math.round(wait * 1.5));
        schedule();
    };

    return {
        track(ids) {
            let added = false;
            for (const id of ids ?? []) {
                if (!tracked.has(id) && !done.has(id)) {
                    tracked.set(id, now());
                    added = true;
                }
            }
            if (added && !running) {
                wait = POLL_MS;
                if (timer !== null) {
                    clearTimeout(timer);
                    timer = null;
                }
            }
            schedule();
        },
        forget(id) {
            tracked.delete(id);
            done.add(id);
        },
        stop() {
            stopped = true;
            if (timer !== null) clearTimeout(timer);
            timer = null;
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
