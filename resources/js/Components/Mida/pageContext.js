/**
 * LF-1559 — o contexto da página que a Mida recebe com cada pergunta: o caminho
 * e o registo aberto (tipo + id), lidos dos props do Inertia.
 *
 * É só uma afirmação do browser. O servidor (MidaPageContext) resolve a rota a
 * partir do caminho e volta a verificar se a pessoa pode ver o registo; um id
 * que ela não vê cai em silêncio. Por isso aqui não há verificação nenhuma —
 * só a leitura, e só de ids inteiros.
 */

import { currentOpenForm } from './prefill.js';

/** Componente Inertia => [tipo de registo, prop que traz o registo]. */
export const RECORD_PAGES = {
    'ProcessManagement/Detail': ['process', 'proposal'],
    'Proposal/ReviewInsuranceProposal': ['insurance_proposal', 'proposal'],
    'Admin/Houses/Edit': ['house', 'house'],
    'Leads/Show': ['lead', 'lead'],
};

// LF-100712 — só os filtros que a navegação da Mida produz (mês/ano dos
// recibos), para o servidor saber se o mesmo mês ainda está no ecrã. Nada mais
// do URL sai (pesquisas e outros filtros ficam no browser).
const QUERY_KEYS = ['month', 'year'];

function queryOf(url) {
    const raw = typeof url === 'string' ? url.split('#')[0].split('?')[1] : null;
    if (!raw) return null;
    const params = new URLSearchParams(raw);
    const out = {};
    for (const key of QUERY_KEYS) {
        const value = params.get(key);
        if (value !== null && /^\d{1,4}$/.test(value)) out[key] = Number(value);
    }
    return Object.keys(out).length > 0 ? out : null;
}

function hasOtherQuery(url) {
    const raw = typeof url === 'string' ? url.split('#')[0].split('?')[1] : null;
    if (!raw) return false;
    return [...new URLSearchParams(raw).keys()].some((key) => !QUERY_KEYS.includes(key));
}

function pathOf(url) {
    if (typeof url !== 'string' || !url.startsWith('/') || url.startsWith('//')) return null;
    const path = url.split(/[?#]/)[0];
    return path.length > 0 && path.length <= 500 ? path : null;
}

/** @param {{component?: string|null, url?: string|null, props?: object}} page */
export function midaPageContext(page) {
    const path = pathOf(page?.url);
    if (!path) return null;
    const mapping = RECORD_PAGES[page?.component];
    let record = null;
    if (mapping) {
        const [type, prop] = mapping;
        const id = page?.props?.[prop]?.id;
        // As propostas de teste do Formando têm ids «mock_proposal_…»: não são registos.
        if (Number.isInteger(id) && id > 0) record = { type, id };
    }
    // LF-100712 — só quando há um formulário aberto (o servidor valida a chave).
    const context = { path, record };
    const query = queryOf(page?.url);
    if (query) context.query = query;
    // Outros filtros (pesquisa, consultor, estado…): só a marca, nunca os valores.
    if (hasOtherQuery(page?.url)) context.other_query = true;
    const form = currentOpenForm();
    if (form) context.open_form = form;
    return context;
}
