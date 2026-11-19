// LF-1771 — o detalhe do processo de imobiliário em separadores, como o do
// crédito (lib/processDetailTabs). Antes: 19 cartões empilhados, 10 696 px de
// altura a 1440 e 15 450 px a 390 (DEV, 12/11).
//
// Lógica pura, testável sem React:
// • quais separadores existem para ESTE processo (André 18/11: um separador
//   sem conteúdo ainda ESCONDE-SE, como no crédito — p. ex. «Propostas e CPCV»
//   antes da etapa «Anúncio do Imóvel»);
// • o separador inicial (`?tab=`) e o URL com o separador — reaproveitados do
//   crédito, que já os tem testados;
// • os contadores: só quando há alguma coisa a tratar, nunca «6/6»;
// • «O que falta», no Resumo: cada número leva ao separador certo.

export { tabFromSearch, effectiveTab, urlWithTab, DETAIL_TAB_PARAM } from "./processDetailTabs.js";

export const RE_DETAIL_TABS = [
    { id: "resumo", label: "Resumo" },
    { id: "proprietario", label: "Proprietário" },
    { id: "imovel", label: "Imóvel" },
    { id: "marketing", label: "Marketing" },
    { id: "propostas", label: "Propostas e CPCV" },
    { id: "comunicacoes", label: "Comunicações" },
    { id: "notas", label: "Notas e histórico" },
];

export const MARKETING_STAGE = "Marketing do Imóvel";
// As propostas abrem com o anúncio, não com «Propostas Recebidas»: é a mesma
// regra do servidor (RealEstateProcess::offersBlockReason, ADVERTISING_STAGE).
export const OFFERS_STAGE = "Anúncio do Imóvel";
export const DOCUMENTS_STAGE = "Requisição de Documentos do Imóvel";

// A etapa mais adiantada a que o processo já chegou: a de agora ou uma do
// histórico. Um processo fechado como «Recusado» depois do anúncio continua a
// mostrar o marketing que teve.
export function furthestStageIndex(stage, history = [], stages = []) {
    const seen = [stage, ...(history || []).flatMap((h) => [h?.from, h?.to])];
    return seen.reduce((max, s) => Math.max(max, stages.indexOf(s)), -1);
}

export function reachedStage(process = {}, target, stages = []) {
    const t = stages.indexOf(target);
    return t !== -1 && furthestStageIndex(process.stage, process.stage_history, stages) >= t;
}

// Resumo, Proprietário, Imóvel e Notas existem sempre. Marketing e Propostas
// aparecem com a etapa (ou quando já há dados, p. ex. uma proposta registada
// pelo link antes do tempo). Comunicações quando o WhatsApp da equipa está ligado (o painel é onde se começa a conversa)
// (hoje a do WhatsApp da equipa, LF-100389; o resto chega com o LF-1772).
export function availableReDetailTabs(process = {}, stages = [], { communications = false } = {}) {
    const offers = process.offers?.items || [];
    const on = {
        resumo: true,
        proprietario: true,
        imovel: true,
        marketing: reachedStage(process, MARKETING_STAGE, stages),
        propostas: reachedStage(process, OFFERS_STAGE, stages) || offers.length > 0 || !!process.cpcv?.exists,
        comunicacoes: !!communications,
        notas: true,
    };
    return RE_DETAIL_TABS.filter((t) => on[t.id]).map((t) => t.id);
}

const count = (n) => (Number.isFinite(Number(n)) && Number(n) > 0 ? Number(n) : 0);

// O que há a tratar em cada coisa. Os documentos do imóvel só contam a partir
// da etapa em que são pedidos: antes disso não há nada em falta.
export function pendingCounts(process = {}, stages = []) {
    return {
        missingPropertyDocs: reachedStage(process, DOCUMENTS_STAGE, stages) ? count(process.property_documents_round?.missing_required) : 0,
        contractToValidate: process.contract?.request?.awaiting ? 1 : 0,
        offersToRegister: count(process.offers?.awaiting_registration),
        liveOffers: count(process.offers?.live_count),
    };
}

// O número ao lado do nome do separador: só o que pede uma ação.
export function tabBadges(process = {}, stages = []) {
    const c = pendingCounts(process, stages);
    return {
        proprietario: c.contractToValidate,
        imovel: c.missingPropertyDocs,
        propostas: c.offersToRegister,
    };
}

// «O que falta» no Resumo: quatro números, cada um leva ao seu separador.
// Um destino que não existe aqui (separador escondido) deixa o número sem
// ligação, em vez de um clique que não vai a lado nenhum.
export function summaryTiles(process = {}, stages = [], available = []) {
    const c = pendingCounts(process, stages);
    const tile = (id, label, value, tab) => ({ id, label, value, tab: available.includes(tab) ? tab : null });
    return [
        tile("docs", "Documentos do imóvel em falta", c.missingPropertyDocs, "imovel"),
        tile("contract", "Contrato por validar", c.contractToValidate, "proprietario"),
        tile("register", "Propostas por registar", c.offersToRegister, "propostas"),
        tile("live", "Propostas em aberto", c.liveOffers, "propostas"),
    ];
}

// «Etapa N de 10 · <etapa>» no cabeçalho. Uma etapa terminal (Recusado,
// Expirado, Não Qualificado) não tem número.
export function stageProgress(stage, stages = []) {
    const i = stages.indexOf(stage);
    return i === -1 ? { label: stage || "", step: null, total: stages.length } : { label: stage, step: i + 1, total: stages.length };
}

// As secções do proprietário (a faixa do topo salta para lá).
export function tabForOwnerSection(section, available = []) {
    return ["rgpd", "contract"].includes(section) && available.includes("proprietario") ? "proprietario" : null;
}
