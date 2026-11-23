// LF-100389 (fase 2) — o detalhe da proposta de seguro e o da apólice em
// separadores, como o crédito (lib/processDetailTabs) e o imobiliário
// (lib/realEstateDetailTabs, LF-1771). Decidido pelo Ricardo a 23/11/2026.
//
// Lógica pura, testável sem React:
// • quais separadores existem para esta página e este perfil (um separador
//   sem conteúdo esconde-se, como nos outros dois);
// • o separador inicial: o alias do hash (#comunicacoes, #autorizacao-contacto,
//   #rgpd) e depois `?tab=` — reaproveitados do crédito, que já os tem testados;
// • o número de «Comunicações»: as mensagens do cliente por responder
//   (calculado no servidor), nunca um total.

import { tabFromSearch } from "./processDetailTabs.js";

export { tabFromSearch, effectiveTab, urlWithTab, DETAIL_TAB_PARAM } from "./processDetailTabs.js";

export const PROPOSAL_TABS = [
    { id: "resumo", label: "Resumo" },
    { id: "pessoas", label: "Pessoas e RGPD" },
    { id: "documentos", label: "Documentos" },
    { id: "estado", label: "Estado e notas" },
    { id: "comunicacoes", label: "Comunicações" },
];

export const POLICY_TABS = [
    { id: "resumo", label: "Resumo" },
    { id: "recibos", label: "Recibos" },
    { id: "comunicacoes", label: "Comunicações" },
    { id: "historico", label: "Histórico" },
];

// Resumo e Estado existem sempre. «Pessoas e RGPD» com o RGPD dos seguros
// ligado (o servidor manda `insuranceRgpd`); «Documentos» nunca para um
// coordenador (como os cartões de cidadão); «Comunicações» quando o servidor
// manda a autorização de contacto ou a conversa.
export function availableProposalTabs({ rgpd = false, documents = true, communications = false } = {}) {
    const on = { resumo: true, pessoas: !!rgpd, documentos: !!documents, estado: true, comunicacoes: !!communications };
    return PROPOSAL_TABS.filter((t) => on[t.id]).map((t) => t.id);
}

// «Recibos» só quando há recibos por pagar.
export function availablePolicyTabs({ receipts = false, communications = false } = {}) {
    const on = { resumo: true, recibos: !!receipts, comunicacoes: !!communications, historico: true };
    return POLICY_TABS.filter((t) => on[t.id]).map((t) => t.id);
}

// Ligações antigas e de avisos por âncora.
const HASH_TABS = {
    comunicacoes: "comunicacoes",
    "autorizacao-contacto": "comunicacoes",
    rgpd: "pessoas",
};

export function insuranceTabFromHash(hash, available) {
    const tab = HASH_TABS[String(hash || "").replace(/^#/, "")];
    return tab && available.includes(tab) ? tab : null;
}

// O hash ganha ao `?tab=` (é o mais específico); sem nenhum, o primeiro.
export function initialInsuranceTab(search, hash, available) {
    return insuranceTabFromHash(hash, available) ?? tabFromSearch(search, available);
}

const count = (n) => (Number.isFinite(Number(n)) && Number(n) > 0 ? Number(n) : 0);

// O número ao lado de «Comunicações»: as mensagens do cliente por responder.
export function insuranceTabBadges(teamWhatsApp) {
    return { comunicacoes: count(teamWhatsApp?.awaiting_reply) };
}
