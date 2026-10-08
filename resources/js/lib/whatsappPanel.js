// LF-1477 — o painel «Conversa WhatsApp» do detalhe do processo pode minimizar-se.
//
// Uma preferência por utilizador, igual para todos os processos (pedido do
// Francisco B.: «para conseguir chegar a tudo não tem fim»). Sem preferência
// gravada, a conversa começa recolhida quando tem mais de 10 mensagens e
// expandida até 10. Só um clique do utilizador grava; o valor por omissão nunca
// é gravado, para que uma conversa curta não fique «recolhida para sempre».
export const WHATSAPP_COLLAPSE_THRESHOLD = 10;

export const whatsappPanelKey = (userId) => `lf:ui:whatsapp-panel:v1:u${userId ?? 'anon'}`;

export const defaultCollapsed = (count) => Number(count) > WHATSAPP_COLLAPSE_THRESHOLD;

// Defensivo como o collapseMemory: localStorage falha em modo privado ou com
// valor antigo; nesse caso vale o valor por omissão.
export function loadCollapsed(storage, userId, count) {
    try {
        const raw = storage?.getItem(whatsappPanelKey(userId));
        if (raw === 'collapsed') return true;
        if (raw === 'expanded') return false;
    } catch { /* sem memória */ }
    return defaultCollapsed(count);
}

export function saveCollapsed(storage, userId, collapsed) {
    try {
        storage?.setItem(whatsappPanelKey(userId), collapsed ? 'collapsed' : 'expanded');
    } catch { /* sem persistência */ }
}

// Mensagens recebidas que o utilizador ainda não viu (não estavam na conversa
// quando o painel foi aberto/montado). Nunca expande sozinho: só alimenta o selo.
export function unseenInbound(logs, seenIds) {
    return (logs || []).filter((l) => l.direction === 'inbound' && !seenIds.has(l.id)).length;
}
