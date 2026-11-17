// LF-100369 F6 — as comissões da Directora Financeira passam a vir recolhidas:
// cada comissão mostra uma linha (nome, período, líquido, estado) e abre com um
// botão. O ecrã media 8 419 px com todos os cartões abertos.
//
// Regra de abertura automática (o que abre sem clique):
//   • um único resultado na página — não há lista para percorrer;
//   • uma pesquisa por texto com poucos resultados (≤ AUTO_OPEN_SEARCH_MAX) —
//     quem pesquisa procura aquela comissão.
// O que a pessoa abrir ou fechar à mão (ou com «Expandir tudo / Recolher tudo»)
// ganha sempre à regra.
//
// Funções puras, testadas em tests/js/commissionCollapse.test.mjs.

export const AUTO_OPEN_SEARCH_MAX = 3;

// Ids que abrem sozinhos nesta página.
export function autoOpenIds(commissions, { search = "" } = {}) {
    const list = Array.isArray(commissions) ? commissions : [];
    const ids = list.map((c) => c?.id).filter((id) => id !== undefined && id !== null);
    if (ids.length === 1) return new Set(ids);
    const searching = String(search ?? "").trim() !== "";
    if (searching && ids.length > 0 && ids.length <= AUTO_OPEN_SEARCH_MAX) return new Set(ids);
    return new Set();
}

// Aberta? A escolha manual (overrides[id] = true/false) ganha à regra.
export function isCommissionOpen(id, overrides, autoOpen) {
    if (overrides && Object.prototype.hasOwnProperty.call(overrides, id)) return overrides[id] === true;
    return autoOpen instanceof Set ? autoOpen.has(id) : false;
}

// «Expandir tudo» (true) / «Recolher tudo» (false) sobre os ids da página,
// mantendo as escolhas feitas noutras páginas.
export function setAllOverrides(overrides, ids, open) {
    const next = { ...(overrides || {}) };
    for (const id of Array.isArray(ids) ? ids : []) next[id] = open === true;
    return next;
}

// O botão de cada comissão: inverte o que se vê AGORA (regra incluída) e
// guarda-o como escolha manual.
export function toggleOverride(overrides, id, autoOpen) {
    return { ...(overrides || {}), [id]: !isCommissionOpen(id, overrides, autoOpen) };
}
