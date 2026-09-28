// LF-100369 F6 — paginação no cliente para listas que já chegam inteiras nas
// props (ex.: a Equipa, onde o StaffController manda todos os utilizadores de
// uma vez e o ecrã media 22 659 px com um cartão por pessoa).
//
// A página vive na query da URL (`?pagina=N`), escrita com replaceState: o
// recarregar e o «voltar» de um ecrã seguinte devolvem a mesma página, sem
// encher o histórico com uma entrada por clique.
//
// Funções puras, sem React nem window, para se poderem testar em node:test.

export const DEFAULT_PAGE_SIZE = 24;
export const PAGE_PARAM = "pagina";

// Número de páginas de uma lista com `total` itens (nunca menos de 1: uma lista
// vazia ainda tem «Página 1 de 1»).
export function pageCountFor(total, pageSize = DEFAULT_PAGE_SIZE) {
    const size = Number(pageSize) > 0 ? Math.floor(Number(pageSize)) : DEFAULT_PAGE_SIZE;
    const n = Number(total) > 0 ? Math.floor(Number(total)) : 0;
    return Math.max(1, Math.ceil(n / size));
}

// Página válida entre 1 e pageCount. Lixo (NaN, texto, negativos) → 1; acima
// do fim → última página (a lista encolheu desde que a URL foi escrita).
export function clampPage(page, pageCount) {
    const p = Math.floor(Number(page));
    const last = Math.max(1, Math.floor(Number(pageCount)) || 1);
    if (!Number.isFinite(p) || p < 1) return 1;
    return Math.min(p, last);
}

// A fatia de `items` que a página mostra, já com a página corrigida.
export function paginate(items, page, pageSize = DEFAULT_PAGE_SIZE) {
    const list = Array.isArray(items) ? items : [];
    const size = Number(pageSize) > 0 ? Math.floor(Number(pageSize)) : DEFAULT_PAGE_SIZE;
    const pageCount = pageCountFor(list.length, size);
    const current = clampPage(page, pageCount);
    const start = (current - 1) * size;
    return {
        items: list.slice(start, start + size),
        page: current,
        pageCount,
        total: list.length,
        from: list.length === 0 ? 0 : start + 1,
        to: Math.min(start + size, list.length),
    };
}

// Lê a página de uma query string («?pagina=3&x=y»). Sem parâmetro → 1.
export function readPageParam(search, key = PAGE_PARAM) {
    try {
        const value = new URLSearchParams(search ?? "").get(key);
        return clampPage(value, Number.MAX_SAFE_INTEGER);
    } catch {
        return 1;
    }
}

// Devolve `href` com a página escrita (a página 1 tira o parâmetro, para a URL
// base ficar limpa). Os outros parâmetros e o fragmento ficam como estavam.
export function withPageParam(href, page, key = PAGE_PARAM) {
    const url = new URL(href, "http://x.invalid");
    if (clampPage(page, Number.MAX_SAFE_INTEGER) <= 1) url.searchParams.delete(key);
    else url.searchParams.set(key, String(clampPage(page, Number.MAX_SAFE_INTEGER)));
    const absolute = /^[a-z][a-z0-9+.-]*:/i.test(href);
    return absolute ? url.toString() : url.pathname + url.search + url.hash;
}

// Números a desenhar na navegação: primeira, última e as vizinhas da atual,
// com `null` onde há um salto («…»). Ex.: (6, 12) → [1, null, 5, 6, 7, null, 12].
export function pageWindow(page, pageCount, radius = 1) {
    const last = Math.max(1, Math.floor(Number(pageCount)) || 1);
    const current = clampPage(page, last);
    const out = [];
    for (let p = 1; p <= last; p++) {
        if (p === 1 || p === last || Math.abs(p - current) <= radius) {
            if (out.length && out[out.length - 1] !== null && p - out[out.length - 1] > 1) out.push(null);
            out.push(p);
        }
    }
    return out;
}
