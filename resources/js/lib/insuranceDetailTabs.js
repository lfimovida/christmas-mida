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

import { initialDetailTab } from "./processDetailTabs.js";
import { rgpdPendingActions } from "./insuranceRgpd.js";

export { tabFromSearch, effectiveTab, urlWithTab, DETAIL_TAB_PARAM } from "./processDetailTabs.js";

export const PROPOSAL_TABS = [
    { id: "resumo", label: "Resumo" },
    { id: "pessoas", label: "Pessoas e RGPD" },
    { id: "documentos", label: "Documentos" },
    { id: "comunicacoes", label: "Comunicações" },
];

export const POLICY_TABS = [
    { id: "resumo", label: "Resumo" },
    { id: "recibos", label: "Recibos" },
    { id: "comunicacoes", label: "Comunicações" },
    { id: "historico", label: "Histórico" },
];

// D1 (Ricardo, 23/11): «Estado e notas» saiu — o formulário do estado está no
// Resumo; um ?tab=estado antigo abre o Resumo (o primeiro).
// Resumo existe sempre. «Pessoas e RGPD» com o RGPD dos seguros
// ligado (o servidor manda `insuranceRgpd`); «Documentos» nunca para um
// coordenador (como os cartões de cidadão); «Comunicações» quando o servidor
// manda a autorização de contacto ou a conversa.
export function availableProposalTabs({ rgpd = false, documents = true, communications = false } = {}) {
    const on = { resumo: true, pessoas: !!rgpd, documentos: !!documents, comunicacoes: !!communications };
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
    return initialDetailTab(search, hash, available, insuranceTabFromHash);
}

const count = (n) => (Number.isFinite(Number(n)) && Number(n) > 0 ? Number(n) : 0);

// O número ao lado de «Comunicações»: as mensagens do cliente por responder
// (D2: desde a última resposta escrita pela equipa). Ao lado de «Pessoas e
// RGPD»: os pedidos por enviar e um apagamento por confirmar (U9).
export function insuranceTabBadges(teamWhatsApp, insuranceRgpd = null) {
    return { comunicacoes: count(teamWhatsApp?.awaiting_reply), pessoas: rgpdPendingActions(insuranceRgpd).total };
}

// The accessible text of each tab's number.
export function insuranceBadgeLabel(n, tab) {
    if (tab === "comunicacoes") return `${n} ${n === 1 ? "mensagem" : "mensagens"} do cliente por responder`;
    if (tab === "pessoas") return `${n} ${n === 1 ? "assunto" : "assuntos"} de RGPD por tratar`;
    return `${n} por tratar`;
}

// R1: the bell notifications that open these pages, each on the tab holding
// what it is about (null = Resumo).
const NOTIFICATION_TABS = {
    insurance_rgpd_request_failed: "pessoas",
    // U20: the staff notices about a person's RGPD answer, a contested CC
    // reading and the erasure reminder are on «Pessoas e RGPD»; the client
    // refusing every channel is about «Autorização de contacto».
    insurance_rgpd_consent_rejected: "pessoas",
    insurance_cc_read_contested: "pessoas",
    insurance_rgpd_erasure_reminder: "pessoas",
    insurance_contact_refused_all: "comunicacoes",
};

/** U20: the insurance notices that open the proposal page (each on its tab). */
export const INSURANCE_PROPOSAL_NOTIFICATION_TYPES = Object.keys(NOTIFICATION_TABS);

export function insuranceNotificationTab(type) {
    return NOTIFICATION_TABS[type] ?? null;
}

// The «Apólice em Risco» bell notice opens its policy on «Recibos», where the
// receipts it is about are (AtRiskAlertService::url writes `tab=recibos`).
// Notices stored before the tabs hold the bare policy URL: those get the tab
// here. The «Apólices em Risco» list URL and a URL that already names a tab
// are left as they are; a relative URL stays relative.
const POLICY_PATH = /^\/proposta\/revisao\/apolice\/\d+\/?$/;

export function atRiskNoticeUrl(href) {
    if (!href || typeof href !== "string") return href;
    let url;
    try {
        url = new URL(href, "http://relative.invalid");
    } catch {
        return href;
    }
    if (!POLICY_PATH.test(url.pathname) || url.searchParams.has("tab")) return href;
    url.searchParams.set("tab", "recibos");
    return url.origin === "http://relative.invalid" ? `${url.pathname}${url.search}${url.hash}` : url.toString();
}
