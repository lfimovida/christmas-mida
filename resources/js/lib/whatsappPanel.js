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

// LF-1772 — the 24 h window decides the composer's starting point: open = free
// text, closed = the first template (free text is refused then). Used on mount
// and whenever the window opens or closes while the page is open.
export function defaultTemplateKey(windowOpen, templates) {
    return windowOpen || !templates?.length ? '' : templates[0].key;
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

// ---- LF-1477 (ronda 2): a conversa dentro da caixa «Comunicação do processo» ----
//
// Na timeline única as mensagens de WhatsApp vêm misturadas com notas e emails,
// do mais recente para o mais antigo. Mensagens de WhatsApp CONSECUTIVAS formam
// um bloco recolhível; uma nota ou um email pelo meio parte o bloco em dois (a
// ordem cronológica nunca muda: o que está entre duas conversas fica no sítio).
// Uma mensagem sozinha não é «conversa»: fica como entrada normal.
export function groupRuns(items) {
    const blocks = [];
    let run = [];
    let runs = 0;
    const flush = () => {
        // Chave pela ordem do bloco na lista: nem «Mais antigos» (acrescenta no
        // fim) nem uma mensagem nova (entra no topo) a mudam, por isso o bloco não
        // remonta, não se volta a recolher e não perde o selo. (Pela mensagem mais
        // recente, a chegada de uma mensagem remontava-o e marcava-a como vista.)
        if (run.length > 1) blocks.push({ kind: 'run', key: `wa-run-${runs++}`, items: run });
        else run.forEach((item) => blocks.push({ kind: 'entry', key: item.key, item }));
        run = [];
    };
    for (const item of items || []) {
        if (item.source === 'whatsapp') { run.push(item); continue; }
        flush();
        blocks.push({ kind: 'entry', key: item.key, item });
    }
    flush();
    return blocks;
}

// Os blocos por dia (o dia do bloco é o da sua mensagem mais recente).
export function groupBlocksByDay(blocks) {
    const groups = [];
    let current = null;
    for (const b of blocks) {
        const first = b.kind === 'run' ? b.items[0] : b.item;
        const day = first.day || '';
        if (!current || current.day !== day) { current = { day, blocks: [] }; groups.push(current); }
        current.blocks.push(b);
    }
    return groups;
}

// Recebidas mais recentes do que a mais recente que o utilizador já tinha visto
// (a lista é do mais recente para o mais antigo). «Mais antigos» não acende o selo.
// Mensagens já vistas, por chave de mensagem, durante a vida da página (não por bloco).
export const seenMessageKeys = new Set();
export function markSeen(items, set = seenMessageKeys) {
    for (const i of items || []) set.add(i.key);
}

export function unseenRunInbound(items, seenKeys) {
    let n = 0;
    for (const item of items || []) {
        if (seenKeys.has(item.key)) break;
        if (item.direction === 'in') n++;
    }
    return n;
}
