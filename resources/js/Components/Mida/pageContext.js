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
    const form = currentOpenForm();
    return form ? { path, record, open_form: form } : { path, record };
}
