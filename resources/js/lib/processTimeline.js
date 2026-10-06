// LF-100452 — a lógica PURA da timeline do processo (sem React, testável em
// node): o estado dos filtros, o pedido que daí sai, a memória por utilizador
// e a fusão de uma página fresca com o que já está no ecrã.

export const SOURCE_KEYS = ["note", "whatsapp", "email", "platform"];

export const DEFAULT_FILTERS = Object.freeze({
    source: "all", // all | note | whatsapp | email | platform
    direction: "", // "" | in | out | internal
    person: "", // id do utilizador, ou ""
    period: "all", // all | today | 7d | 30d | custom
    from: "",
    to: "",
    q: "",
});

const pad = (n) => String(n).padStart(2, "0");
const ymd = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

/** O intervalo [from, to] (Y-m-d) de um período, ou {} para «sempre». */
export function periodRange(filters, now = new Date()) {
    switch (filters.period) {
        case "today":
            return { from: ymd(now), to: ymd(now) };
        case "7d":
        case "30d": {
            const start = new Date(now);
            start.setDate(start.getDate() - (filters.period === "7d" ? 6 : 29));
            return { from: ymd(start), to: ymd(now) };
        }
        case "custom": {
            const range = {};
            if (filters.from) range.from = filters.from;
            if (filters.to) range.to = filters.to;
            return range;
        }
        default:
            return {};
    }
}

/** Os parâmetros do pedido ao servidor; só leva o que está definido. */
export function buildParams(filters, now = new Date()) {
    const f = { ...DEFAULT_FILTERS, ...filters };
    const params = {};
    if (SOURCE_KEYS.includes(f.source)) params.sources = [f.source];
    if (f.direction) params.direction = f.direction;
    if (f.person) params.person = f.person;
    if (f.q && f.q.trim()) params.q = f.q.trim();
    Object.assign(params, periodRange(f, now));
    // Um intervalo invertido daria 422; o servidor já recusa, aqui nem se envia.
    if (params.from && params.to && params.from > params.to) delete params.to;
    return params;
}

/** Quantos filtros além da fonte estão ligados (para «Limpar filtros»). */
export function activeFilterCount(filters) {
    const f = { ...DEFAULT_FILTERS, ...filters };
    return [f.direction, f.person, f.period !== "all" ? f.period : "", f.q.trim()].filter(Boolean).length;
}

export const hasAnyFilter = (filters) => activeFilterCount(filters) > 0 || (filters.source && filters.source !== "all");

const storageKey = (userId) => `lf:ui:timeline:v1:u${userId ?? "anon"}`;

/** Os filtros guardados deste utilizador (por browser, como a memória das caixas). */
export function loadFilters(userId, storage = globalThis.localStorage) {
    try {
        const raw = JSON.parse(storage?.getItem(storageKey(userId)) || "null");
        if (!raw || typeof raw !== "object") return { ...DEFAULT_FILTERS };
        const out = { ...DEFAULT_FILTERS };
        for (const key of Object.keys(DEFAULT_FILTERS)) {
            if (typeof raw[key] === "string") out[key] = raw[key];
        }
        if (out.source !== "all" && !SOURCE_KEYS.includes(out.source)) out.source = "all";
        if (!["", "in", "out", "internal"].includes(out.direction)) out.direction = "";
        if (!["all", "today", "7d", "30d", "custom"].includes(out.period)) out.period = "all";
        // O texto da pesquisa não se guarda: um termo antigo a esconder o
        // processo à próxima visita parece um processo vazio.
        out.q = "";
        // Um id de pessoa só significa algo dentro do seu processo.
        out.person = "";
        return out;
    } catch {
        return { ...DEFAULT_FILTERS };
    }
}

export function saveFilters(userId, filters, storage = globalThis.localStorage) {
    try {
        storage?.setItem(storageKey(userId), JSON.stringify({ ...filters, q: "", person: "" }));
    } catch {
        // sem armazenamento (janela privada): a timeline funciona na mesma
    }
}

/**
 * A primeira página fresca (a sondagem) fundida com o que já se carregou:
 * o que a página fresca cobre é substituído por ela; o que é MAIS ANTIGO do
 * que ela cobre mantém-se (as páginas «mais antigos» já pedidas). Se a página
 * fresca é a única (sem cursor), ela é tudo o que existe.
 */
export function mergeFresh(existing, fresh, freshHasMore) {
    if (!freshHasMore) return fresh;
    const boundary = fresh.length ? Date.parse(fresh[fresh.length - 1].at) : null;
    const freshKeys = new Set(fresh.map((i) => i.key));
    const older = existing.filter((i) => !freshKeys.has(i.key) && boundary !== null && Date.parse(i.at) <= boundary);
    return [...fresh, ...older];
}

/** Anexa a página seguinte sem repetir itens (um evento novo desloca a página). */
export function appendPage(existing, page) {
    const seen = new Set(existing.map((i) => i.key));
    return [...existing, ...page.filter((i) => !seen.has(i.key))];
}

/** A fonte de «Para: …» das notas: quem a nota pretendia alcançar. */
export function noteAudience(assignedTo, authorRole) {
    if (!assignedTo) return null;
    const internal = authorRole === "Consultor" ? "Gestora de Crédito" : "Consultor";
    const labels = { consultor: internal, cliente: "Cliente", parceiro: "Parceiro de Negócio" };
    const tokens = assignedTo === "ambos" ? ["consultor", "cliente"] : String(assignedTo).split(",");
    const names = tokens.map((t) => labels[t.trim()]).filter(Boolean);
    if (names.length <= 1) return names[0] || null;
    return `${names.slice(0, -1).join(", ")} e ${names[names.length - 1]}`;
}

const CHANNELS = { email: "Email", site: "Site", whatsapp: "WhatsApp" };
export const channelsLabel = (list) => (list && list.length ? list.map((c) => CHANNELS[c] || c).join(", ") : null);

/**
 * As âncoras (#hash) com que outras páginas chegam à timeline.
 *  - #email-<id>        → esse email (abre-o, desce até ele);
 *  - #email-do-processo → filtro «Emails» (a âncora do cartão antigo);
 *  - #conversa-whatsapp → filtro «WhatsApp» (a âncora do cartão antigo, que o
 *    sino das respostas do cliente ainda usa).
 * Devolve null para qualquer outro hash.
 */
export function hashAnchor(hash) {
    const h = String(hash || "");
    const m = h.match(/^#email-(\d+)$/);
    if (m) return { key: `email:${m[1]}`, source: "email" };
    if (h === "#email-do-processo") return { key: "", source: "email" };
    if (h === "#conversa-whatsapp") return { key: "", source: "whatsapp" };
    return null;
}

/** Os filtros de uma visita por âncora: limpos, com a fonte do hash se não for um email concreto. */
export function anchorFilters(anchor) {
    return { ...DEFAULT_FILTERS, ...(anchor && !anchor.key ? { source: anchor.source } : {}) };
}

const REACH_CHANNELS = ["email", "whatsapp"];

/** «Nota ao cliente (Email/WhatsApp)» para uma nota que sai ao cliente; null para uma nota interna. */
export function noteClientLabel(item) {
    if (!item || item.source !== "note" || item.direction !== "out") return null;
    const via = (item.meta?.delivery_channels || []).filter((c) => REACH_CHANNELS.includes(c)).map((c) => CHANNELS[c]);
    return via.length ? `Nota ao cliente (${via.join("/")})` : "Nota ao cliente";
}
