/**
 * LF-1553 — as regras do motor das visitas guiadas, sem React, para os testes
 * (tests/js/guidedTour*.test.mjs) as poderem prender uma a uma.
 *
 * A definição das visitas vem do servidor (prop partilhado `guidedTours`, ver
 * App\Support\GuidedTours): o servidor decide que visitas e que passos a pessoa
 * pode receber; aqui decide-se o que só o browser sabe — que âncoras estão
 * mesmo na página, e se há um modal ou o aviso de cookies à frente.
 */

/** O parâmetro do URL que abre uma visita: `/pagina-inicial?visita=pagina-inicial`. */
export const TOUR_PARAM = "visita";

/** A classe que o CookieConsentBanner põe no <html> enquanto o aviso está à vista. */
export const COOKIE_NOTICE_CLASS = "lf-cookie-notice-open";

const ANCHOR_RE = /^[a-z0-9-]{1,64}$/;

/** A visita pertence a esta página Inertia? `page` com «/» no fim é um prefixo (Homepage/<Papel>). */
export function pageMatches(tour, component) {
    if (!tour || typeof tour.page !== "string" || tour.page === "" || typeof component !== "string") return false;
    return tour.page.endsWith("/") ? component.startsWith(tour.page) : component === tour.page;
}

/**
 * A visita de primeiro acesso abre sozinha? Só se for `auto`, e se a pessoa
 * nunca a viu nem saltou — ou se o que viu foi uma versão anterior.
 */
export function shouldAutoStart(tour, progress) {
    if (!tour || !tour.auto) return false;
    if (!progress) return true;
    return Number(progress.version || 0) < Number(tour.version || 1);
}

/** A chave pedida no URL (`?visita=`), ou null. Só chaves com a forma das do servidor. */
export function requestedTourKey(search) {
    try {
        const key = new URLSearchParams(search || "").get(TOUR_PARAM);
        return key && ANCHOR_RE.test(key) ? key : null;
    } catch {
        return null;
    }
}

/**
 * Um link (de uma resposta da Mida, por exemplo) que abre uma visita: devolve
 * o caminho local e a chave SÓ quando é exatamente o `url` de uma das visitas
 * desta pessoa (`tours`, do prop `guidedTours`). Qualquer outro link — mesmo
 * local e com `?visita=` — fica um link normal.
 */
export function tourLink(href, origin, tours) {
    if (typeof href !== "string" || !href.startsWith("/") || href.startsWith("//")) return null;
    if (!tours || typeof tours !== "object") return null;
    try {
        const url = new URL(href, origin);
        if (url.origin !== origin) return null;
        const key = requestedTourKey(url.search);
        const tour = key ? tours[key] : null;
        if (!tour || typeof tour.url !== "string") return null;
        const known = new URL(tour.url, origin);
        const path = url.pathname + url.search;
        return known.origin === origin && known.pathname + known.search === path ? { key, path } : null;
    } catch {
        return null;
    }
}

/**
 * Plano B do progresso, no browser: quando a gravação no servidor falha (rede,
 * uma rota recusada a uma função), a visita de primeiro acesso não pode voltar
 * a abrir a cada página. Fica a versão vista/saltada por pessoa e visita no
 * localStorage. Tudo em try/catch: sem localStorage (modo privado, bloqueado)
 * nada parte, só se perde o plano B.
 */
const LOCAL_PREFIX = "lf-guided-tour";

function localKey(userId, key) {
    return `${LOCAL_PREFIX}:${userId ?? "anon"}:${key}`;
}

export function rememberLocally(userId, key, version) {
    try {
        window.localStorage.setItem(localKey(userId, key), String(Number(version) || 1));
    } catch {
        /* sem localStorage: fica só o servidor */
    }
}

/** A versão desta visita que este browser já viu/saltou por esta pessoa, ou null. */
export function locallyDone(userId, key) {
    try {
        const v = window.localStorage.getItem(localKey(userId, key));
        return v === null ? null : { version: Number(v) || 0, status: "seen" };
    } catch {
        return null;
    }
}

/** O progresso que conta: o do servidor, ou o local quando é de uma versão igual ou mais recente. */
export function effectiveProgress(serverProgress, local) {
    if (!local) return serverProgress ?? null;
    if (!serverProgress) return local;
    return Number(local.version) > Number(serverProgress.version || 0) ? local : serverProgress;
}

/** O URL atual sem o `?visita=`, para um recarregar não reabrir a visita. */
export function withoutTourParam(href) {
    try {
        const url = new URL(href);
        url.searchParams.delete(TOUR_PARAM);
        return url.pathname + url.search + url.hash;
    } catch {
        return null;
    }
}

/** Está desenhado e visível (não `display:none`, não dentro de um ramo escondido do telemóvel/desktop)? */
export function isShown(el) {
    if (!el || typeof el.getClientRects !== "function") return false;
    if (el.getClientRects().length === 0) return false;
    const view = el.ownerDocument?.defaultView;
    const style = view?.getComputedStyle ? view.getComputedStyle(el) : null;
    return !style || (style.visibility !== "hidden" && style.display !== "none");
}

/**
 * O primeiro elemento VISÍVEL com esta âncora. O cabeçalho tem os ícones duas
 * vezes (um ramo para o telemóvel, outro para o desktop); só um está à vista.
 */
export function findAnchor(doc, anchor) {
    if (!doc || typeof anchor !== "string" || !ANCHOR_RE.test(anchor)) return null;
    for (const el of doc.querySelectorAll(`[data-tour="${anchor}"]`)) {
        if (isShown(el)) return el;
    }
    return null;
}

/** Os passos cuja âncora está na página. Os outros saltam-se: nunca um destaque sobre o vazio. */
export function presentSteps(steps, doc) {
    return (Array.isArray(steps) ? steps : []).filter((step) => findAnchor(doc, step?.anchor) !== null);
}

/**
 * O índice do próximo passo (no sentido `dir`, +1 ou -1) cuja âncora ainda
 * está na página, a partir de `from` inclusive; -1 se não houver.
 */
export function nextPresentIndex(steps, from, dir, doc) {
    for (let i = from; i >= 0 && i < steps.length; i += dir) {
        if (findAnchor(doc, steps[i]?.anchor)) return i;
    }
    return -1;
}

/**
 * Há alguma coisa à frente da página que a visita não pode tapar? O aviso de
 * cookies, ou um diálogo aberto (o Modal partilhado, os pop-ups da página
 * inicial, a Mida — todos com role="dialog"). A própria visita não conta.
 */
export function blockingOverlay(doc) {
    if (!doc) return false;
    if (doc.documentElement?.classList?.contains(COOKIE_NOTICE_CLASS)) return true;
    for (const el of doc.querySelectorAll('[role="dialog"], [role="alertdialog"], [aria-modal="true"]')) {
        if (el.closest?.("[data-guided-tour]")) continue;
        if (isShown(el)) return true;
    }
    return false;
}

/**
 * Onde pôr o balão: por baixo do destaque se couber, senão por cima, senão
 * preso ao fundo do ecrã (o destaque maior do que o ecrã, num telemóvel).
 * Horizontalmente fica sempre dentro da janela, com 16 px de margem.
 */
export function balloonPosition(rect, balloon, viewport, gap = 12, margin = 16) {
    const width = Math.min(balloon.width, viewport.width - margin * 2);
    const centre = rect.left + rect.width / 2;
    const left = Math.max(margin, Math.min(centre - width / 2, viewport.width - margin - width));
    const below = rect.bottom + gap;
    if (below + balloon.height <= viewport.height - margin) {
        return { top: below, left, width, placement: "bottom" };
    }
    const above = rect.top - gap - balloon.height;
    if (above >= margin) {
        return { top: above, left, width, placement: "top" };
    }
    return { top: Math.max(margin, viewport.height - margin - balloon.height), left, width, placement: "docked" };
}
