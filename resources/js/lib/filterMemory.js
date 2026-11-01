/**
 * LF-279 — os filtros mantêm-se ao mudar de página e voltar, até o utilizador
 * os alterar; só ao fechar o browser voltam ao estado base.
 *
 * Guardado em sessionStorage (morre com o separador/browser; cada separador
 * tem o seu). Dois tipos de filtro na plataforma:
 *
 *  1. Filtros no URL (a maioria das listas: `router.get(rota, filtros,
 *     { preserveState })`). `installFilterMemory` (app.jsx) ouve o Inertia:
 *       - um GET para o MESMO caminho da página actual é uma mudança de
 *         filtro: guarda-se a query (sem a paginação); sem query = filtros
 *         limpos, apaga-se;
 *       - um GET que CHEGA a outro caminho sem query nenhuma leva a query
 *         guardada desse caminho (reescreve o URL da visita: um só pedido);
 *       - uma página que abre sem query (carregamento completo, Voltar do
 *         browser, redirect depois de um POST) e tem query guardada é
 *         substituída pela versão filtrada (`replace`, sem preservar o
 *         estado: a página monta de novo e as caixas mostram os filtros);
 *       - se o servidor não devolver a query restaurada (422, redirect que a
 *         tira), esquece-se: não custa um pedido a mais para sempre.
 *     Um URL que já traz query (um link com filtros, de um cartão do
 *     dashboard) ganha sempre: mostra-se o que o link pede.
 *  2. Filtros só no React (useState). `useSessionFilter(nome, inicial)` é um
 *     useState que se lembra do valor por caminho + nome.
 *
 * Nunca passa de uma pessoa para outra no mesmo browser: tudo fica guardado
 * com o `authUserId` de quem filtrou (prop partilhada, vem da sessão do
 * servidor); outro id, ou nenhum, lê vazio. E apaga-se ao terminar sessão
 * (lib/logout.js) e ao chegar a uma página sem sessão (login).
 *
 * Sem sessionStorage (modo privado estrito, bloqueado) tudo isto é um no-op:
 * a página funciona como antes, só não se lembra. Todo o acesso está em
 * try/catch — o próprio getter `window.sessionStorage` pode lançar.
 */

export const STORAGE_KEY = 'lf.filters.v1';

/** Parâmetros de paginação: não são filtro (e uma página 7 velha dá uma lista vazia). */
const PAGINATION_PARAMS = ['page', 'pagina'];

/** Caminhos onde a query não é filtro: a emissão de propostas é um assistente. */
const EXCLUDED_PREFIXES = ['/proposta/'];

export function isExcludedPath(pathname) {
    return EXCLUDED_PREFIXES.some((p) => String(pathname ?? '').startsWith(p));
}

function storage(win) {
    try {
        return (win ?? globalThis.window)?.sessionStorage ?? null;
    } catch {
        return null;
    }
}

const idOf = (userId) => (userId === undefined || userId === null || userId === '' ? null : String(userId));

/** O que está guardado para ESTE utilizador (vazio se for de outro, ou ilegível). */
function readStore(userId, win) {
    const empty = { u: idOf(userId), q: {}, v: {} };
    if (empty.u === null) return empty;
    const s = storage(win);
    if (!s) return empty;
    try {
        const parsed = JSON.parse(s.getItem(STORAGE_KEY) ?? 'null');
        if (!parsed || typeof parsed !== 'object' || parsed.u !== empty.u) return empty;
        return {
            u: empty.u,
            q: parsed.q && typeof parsed.q === 'object' ? parsed.q : {},
            v: parsed.v && typeof parsed.v === 'object' ? parsed.v : {},
        };
    } catch {
        return empty;
    }
}

function writeStore(store, win) {
    const s = storage(win);
    if (!s || store.u === null) return;
    try {
        s.setItem(STORAGE_KEY, JSON.stringify(store));
    } catch {
        // quota / bloqueado: não se lembra, a página continua.
    }
}

/** Apaga tudo (terminar sessão, página sem sessão). */
export function clearFilterMemory(win) {
    const s = storage(win);
    if (!s) return;
    try {
        s.removeItem(STORAGE_KEY);
    } catch {
        // nada a fazer
    }
}

/** A query sem a paginação, normalizada ('' se não sobrar nada). */
export function filterQuery(search) {
    const params = new URLSearchParams(String(search ?? '').replace(/^\?/, ''));
    PAGINATION_PARAMS.forEach((p) => params.delete(p));
    return params.toString();
}

/** A mesma query de filtros, qualquer que seja a ordem ou a codificação. */
export function sameQuery(a, b) {
    const norm = (q) => {
        const params = new URLSearchParams(filterQuery(q));
        params.sort();
        return params.toString();
    };
    return norm(a) === norm(b);
}

export function rememberQuery(pathname, search, userId, win) {
    if (idOf(userId) === null || isExcludedPath(pathname)) return;
    const store = readStore(userId, win);
    const q = filterQuery(search);
    if (q) store.q[pathname] = q;
    else delete store.q[pathname];
    writeStore(store, win);
}

export function recalledQuery(pathname, userId, win) {
    if (isExcludedPath(pathname)) return '';
    const q = readStore(userId, win).q[pathname];
    return typeof q === 'string' ? q : '';
}

export function rememberValue(pathname, name, value, userId, win) {
    if (idOf(userId) === null) return;
    const store = readStore(userId, win);
    store.v[pathname] = { ...(store.v[pathname] ?? {}), [name]: value };
    writeStore(store, win);
}

/** O valor guardado, ou `undefined` se não há. */
export function recalledValue(pathname, name, userId, win) {
    const bucket = readStore(userId, win).v[pathname];
    return bucket && Object.prototype.hasOwnProperty.call(bucket, name) ? bucket[name] : undefined;
}

/**
 * Liga a memória dos filtros no URL ao router do Inertia.
 * @param {object} deps
 * @param {{on: Function, visit: Function}} deps.router
 * @param {() => object} deps.getProps  os props da página actual (livePageProps)
 * @param {Window} [deps.win]
 */
export function installFilterMemory({ router, getProps, win = globalThis.window }) {
    // O restauro em curso: { pathname, query, target }. Se o servidor não
    // devolver a página com essa query (422 → redirect para trás, um redirect
    // que a tira, uma resposta que não é Inertia), o filtro guardado é
    // esquecido — senão custava um pedido a mais em cada visita, para sempre.
    let pending = null;
    const targetOf = (pathname, search) => pathname + search;

    const offBefore = router.on('before', (event) => {
        const visit = event?.detail?.visit;
        if (!visit || String(visit.method ?? 'get').toLowerCase() !== 'get') return;
        if (visit.only?.length || visit.except?.length) return; // recarga parcial, não é filtro
        const url = visit.url;
        if (!url || typeof url.pathname !== 'string' || url.origin !== win.location.origin) return;
        const userId = getProps()?.authUserId;
        if (idOf(userId) === null || isExcludedPath(url.pathname)) return;

        if (url.pathname === win.location.pathname) {
            rememberQuery(url.pathname, url.search, userId, win);
            return;
        }
        if (url.search === '') {
            const saved = recalledQuery(url.pathname, userId, win);
            if (saved) {
                url.search = '?' + saved;
                pending = { pathname: url.pathname, query: saved, target: targetOf(url.pathname, url.search), userId };
            }
        }
    });

    const offFinish = router.on('finish', (event) => {
        const visit = event?.detail?.visit;
        if (!pending || !visit?.url || targetOf(visit.url.pathname, visit.url.search) !== pending.target) return;
        const restore = pending;
        pending = null;
        if (!visit.completed) return; // cancelada / interrompida: não diz nada
        const arrived = win.location.pathname === restore.pathname
            && sameQuery(win.location.search, restore.query);
        if (!arrived) rememberQuery(restore.pathname, '', restore.userId, win);
    });

    const offNavigate = router.on('navigate', (event) => {
        const page = event?.detail?.page;
        if (!page) return;
        const userId = page.props?.authUserId;
        if (idOf(userId) === null) {
            clearFilterMemory(win);
            return;
        }
        let url;
        try {
            url = new URL(page.url, win.location.origin);
        } catch {
            return;
        }
        if (url.search !== '' || isExcludedPath(url.pathname)) return;
        const saved = recalledQuery(url.pathname, userId, win);
        if (!saved) return;
        pending = { pathname: url.pathname, query: saved, target: targetOf(url.pathname, '?' + saved), userId };
        // preserveState: false — a página volta a montar com os props filtrados.
        // Com true o componente ficava montado e as caixas dos filtros (estado
        // inicial lido dos props) mostravam «Todos» sobre uma lista filtrada.
        router.visit(url.pathname + '?' + saved + url.hash, { replace: true, preserveScroll: true, preserveState: false });
    });

    return () => {
        offBefore?.();
        offFinish?.();
        offNavigate?.();
    };
}
