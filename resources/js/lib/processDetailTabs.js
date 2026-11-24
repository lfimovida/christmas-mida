// LF-100369 F6 — os separadores do detalhe do processo de crédito.
//
// O ecrã tinha 9 086 px de altura com tudo empilhado. Passa a ter separadores,
// e esta é a lógica pura que os governa, isolada para se poder testar sem
// React:
//
// • quais separadores existem para ESTE processo e ESTE utilizador (um
//   separador sem nada dentro não aparece — p. ex. a Coordenadora não vê
//   titulares, e antes de «Documentos Aprovados» não há mapa nem bancos);
// • qual está ativo ao abrir a página (`?tab=` no URL, para o recarregar e o
//   «voltar» o manterem; sem parâmetro, ou com um que não existe aqui, vale o
//   primeiro);
// • para que separador tem de saltar quem aponta para uma secção por id (os
//   avisos do topo fazem scrollIntoView para `holder-<id>`,
//   `docs-request-section` e `assignment-section` — com a secção num separador
//   escondido, o salto não ia a lado nenhum).

export const DETAIL_TABS = [
    { id: 'resumo', label: 'Resumo' },
    { id: 'titulares', label: 'Titulares' },
    { id: 'documentos', label: 'Documentos' },
    { id: 'bancos', label: 'Bancos e simulações' },
    { id: 'notas', label: 'Notas e histórico' },
];

export const DETAIL_TAB_PARAM = 'tab';

// Resumo e Notas existem sempre (as notas continuam abertas mesmo num processo
// recusado); os outros três dependem do que o separador teria para mostrar.
export function availableDetailTabs({ holders = true, documents = false, banks = false } = {}) {
    const on = { resumo: true, titulares: !!holders, documentos: !!documents, bancos: !!banks, notas: true };
    return DETAIL_TABS.filter((t) => on[t.id]).map((t) => t.id);
}

// O separador pedido no URL, se existir para este processo; senão o primeiro.
export function tabFromSearch(search, available) {
    const first = available[0] ?? null;
    let wanted = null;
    try {
        wanted = new URLSearchParams(search || '').get(DETAIL_TAB_PARAM);
    } catch {
        wanted = null;
    }
    return wanted && available.includes(wanted) ? wanted : first;
}

// O separador ativo, já validado contra os disponíveis (a lista muda com o
// live-sync: se o separador ativo deixar de existir, cai no primeiro).
export function effectiveTab(active, available) {
    return available.includes(active) ? active : (available[0] ?? null);
}

const SECTION_TABS = [
    [/^assignment-section$/, 'resumo'],
    [/^holder-\d+$/, 'titulares'],
    [/^docs-request-section$/, 'documentos'],
    [/^property-docs-section$/, 'documentos'],
    // O sino das notificações abre o processo em #conversa-whatsapp (LF-1462).
    [/^conversa-whatsapp$/, 'notas'],
];

// Para onde tem de ir quem quer mostrar a secção `sectionId`. null quando a
// secção não é conhecida ou o separador não existe aqui — nesse caso quem
// chama não muda de separador (o salto já não tinha destino antes).
export function tabForSection(sectionId, available) {
    const hit = SECTION_TABS.find(([re]) => re.test(String(sectionId || '')));
    if (!hit) return null;
    return available.includes(hit[1]) ? hit[1] : null;
}

// O URL com o separador escrito. O primeiro separador é o de omissão e não
// suja o URL; os outros parâmetros (from, filter, …) ficam intactos.
export function urlWithTab(href, tab, available) {
    const url = new URL(href);
    if (!tab || tab === available[0]) {
        url.searchParams.delete(DETAIL_TAB_PARAM);
    } else {
        url.searchParams.set(DETAIL_TAB_PARAM, tab);
    }
    return url.toString();
}

// O separador de uma âncora do endereço (`#conversa-whatsapp`), ou null.
export function tabFromHash(hash, available) {
    const id = String(hash || '').replace(/^#/, '');
    return id ? tabForSection(id, available) : null;
}

// ---- LF-100389 (D3): one tab state for every detail page -------------------
// The credit process, real estate, the insurance proposal and the policy all
// pick their starting tab, and write the active one to the URL, the same way
// (lib/useDetailTab). These are the pure halves, tested here.

/** The starting tab: the page's anchor rule first (if it has one), then ?tab=, then the first. */
export function initialDetailTab(search, hash, available, fromHash = null) {
    return (fromHash ? fromHash(hash, available) : null) ?? tabFromSearch(search, available);
}

/**
 * The URL for the active tab. `dropHash`: the user chose a tab, so an anchor
 * that opened another one no longer applies (UX U17) — without this, a reload
 * went back to the anchor's tab.
 */
export function detailTabHref(href, tab, available, { dropHash = false } = {}) {
    const next = urlWithTab(href, tab, available);
    if (!dropHash) return next;
    const url = new URL(next);
    url.hash = '';
    return url.toString();
}

/**
 * The tab bar's sideways scroll that shows the active tab whole (DetailTabsBar).
 * `fade` is the width of the edge fade (and its arrow): the tab is kept that far
 * from an edge, or the fade would cover it. Near either end the bar goes all
 * the way, so the first and last tabs never sit under a fade that no longer
 * hides anything. Returns the new scrollLeft (unchanged when already in view).
 */
export function tabRevealScrollLeft({ tabLeft, tabWidth, scrollLeft, clientWidth, scrollWidth }, fade = 0) {
    const max = Math.max(0, scrollWidth - clientWidth);
    let next = scrollLeft;
    if (tabLeft - fade < scrollLeft) {
        next = tabLeft - fade;
    } else if (tabLeft + tabWidth + fade > scrollLeft + clientWidth) {
        next = tabLeft + tabWidth + fade - clientWidth;
    }
    return Math.min(max, Math.max(0, next));
}
