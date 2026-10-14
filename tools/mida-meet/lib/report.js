// Meeting minutes (ata) in pt-PT from the best transcript available.
import * as store from './store.js';
import { chat as azureChat } from './azure.js';
import { config } from './config.js';

const fmt = (sec) => {
    if (sec == null || Number.isNaN(sec)) return '--:--';
    const s = Math.max(0, Math.round(sec));
    return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
};

function recallFinalLines(sid) {
    const data = store.readJson(sid, 'recall-final.json');
    if (!Array.isArray(data)) return [];
    return data.filter((seg) => String(seg.participant?.name || '').trim().toLowerCase() !== config.botName.toLowerCase()).map((seg) => {
        const words = seg.words || [];
        return {
            rel: words[0]?.start_timestamp?.relative ?? null,
            end: words.at(-1)?.end_timestamp?.relative ?? null,
            speaker: seg.participant?.name || 'Participante',
            text: words.map((w) => w.text).join(' ').replace(/\s+([,.!?;:])/g, '$1').trim(),
        };
    }).filter((l) => l.text);
}

// Provider segmentation varies. Require its intervals (with 30 s tolerance) to cover
// every timed live human phrase, so a large late section cannot hide a missing start/middle.
function coversLive(candidate, live) {
    if (!live.length) return true;
    const ranges = candidate.filter((l) => Number.isFinite(l.rel)).map((l) => [l.rel - 30, Math.max(l.rel, Number.isFinite(l.end) ? l.end : l.rel) + 30]).sort((a, b) => a[0] - b[0]);
    const merged = [];
    for (const range of ranges) {
        const last = merged.at(-1);
        if (last && range[0] <= last[1]) last[1] = Math.max(last[1], range[1]);
        else merged.push(range);
    }
    let i = 0;
    for (const line of [...live].sort((a, b) => a.rel - b.rel)) {
        if (!Number.isFinite(line.rel)) return false;
        while (merged[i] && merged[i][1] < line.rel) i++;
        if (!merged[i] || merged[i][0] > line.rel || merged[i][1] < Math.max(line.rel, Number.isFinite(line.end) ? line.end : line.rel)) return false;
    }
    return true;
}

/**
 * Pick the transcript: Recall's diarised pt transcript (final download, else the realtime copy) when it
 * covers the meeting, otherwise our live Azure transcript. Mida's own lines always come from live.
 */
export function bestTranscript(sid, meta = {}) {
    const live = store.readJsonl(sid, 'live.jsonl');
    const liveHuman = live.filter((l) => !l.mida);
    const mida = live.filter((l) => l.mida);
    const final = recallFinalLines(sid);
    const rt = store.readJsonl(sid, 'recall.jsonl');
    const humanWords = (ls) => ls.reduce((n, l) => n + l.text.split(/\s+/).length, 0);
    const liveWords = humanWords(liveHuman);
    let base = liveHuman, source = 'live (Azure STT)';
    if (final.length && humanWords(final) >= 0.6 * liveWords && coversLive(final, liveHuman)) { base = final; source = 'Recall (final)'; }
    else if (rt.length && humanWords(rt) >= 0.8 * liveWords && coversLive(rt, liveHuman)) { base = rt; source = 'Recall (tempo real)'; }
    const lines = [...base, ...mida].sort((a, b) => (a.rel ?? 0) - (b.rel ?? 0));
    return { lines, source, counts: { live: liveHuman.length, recallRealtime: rt.length, recallFinal: final.length, mida: mida.length } };
}

const meetingDate = (meta) => new Date([meta.liveAt, meta.joinAt, meta.createdAt].find((value) => value && Number.isFinite(Date.parse(value))) || Date.now())
    .toLocaleDateString('pt-PT', { timeZone: 'Europe/Lisbon', weekday: 'long', day: '2-digit', month: '2-digit', year: 'numeric' });

export const transcriptText = (lines) => lines.map((l) => `[${fmt(l.rel)}] ${l.speaker}: ${l.text}`).join('\n');

// A long meeting in one prompt gets summarised by its last part only, so the transcript is cut
// into ~15-minute blocks, each block is noted on its own, and the minutes are written from the notes.
const BLOCK_SECONDS = 15 * 60;

function blocksOf(lines) {
    const blocks = [];
    for (const l of lines) {
        const i = Math.floor((l.rel ?? 0) / BLOCK_SECONDS);
        (blocks[i] ||= []).push(l);
    }
    return blocks.filter(Boolean);
}

async function blockNotes(chat, block, n, total, dateText) {
    const from = fmt(block[0].rel), to = fmt(block.at(-1).rel);
    const out = await chat([
        { role: 'system', content: 'É a Mida, assistente da LF Seguros. Recebe UM bloco de uma reunião mais longa (transcrição automática em Português Europeu, pode ter erros de reconhecimento: corrija pelo contexto, sem inventar). Linhas de "Mida" são intervenções da assistente. Anote TUDO o que for relevante neste bloco, sem resumir em excesso. Responda APENAS em JSON: {"temas": ["tema: o que foi dito, por quem"], "decisoes": ["..."], "tarefas": [{"tarefa": "...", "responsavel": "nome ou null", "prazo": "DD/MM/AAAA ou o prazo tal como dito, senão null"}], "questoes_em_aberto": ["..."]}. Listas vazias quando não houver.' },
        { role: 'user', content: `Data da reunião: ${dateText}. Converta prazos relativos em DD/MM/AAAA; nunca invente o ano.\nBloco ${n} de ${total} (${from}–${to}).\n\nTranscrição:\n${transcriptText(block)}` },
    ], { json: true, maxTokens: 1800, temperature: 0.2 });
    return { from, to, ...out };
}

/** `chat` is injectable (per-meeting token counting, fakes in tests). */
export async function generateReport(sid, meta, { chat = azureChat } = {}) {
    const { lines, source, counts } = bestTranscript(sid, meta);
    if (!lines.length) throw new Error('sem transcrição ainda');
    const participantsSeen = [...new Set(lines.map((l) => l.speaker))];
    const dateText = meetingDate(meta);
    const blocks = blocksOf(lines);
    const notes = [];
    for (let i = 0; i < blocks.length; i++) notes.push(await blockNotes(chat, blocks[i], i + 1, blocks.length, dateText));
    const out = await chat([
        { role: 'system', content: 'É a Mida, assistente da LF Seguros. Escreva a ata de uma reunião em Português Europeu (PT-PT) a partir das notas de cada bloco da reunião, por ordem. A ata cobre a reunião INTEIRA: todos os blocos pesam por igual, o início tanto quanto o fim. Junte duplicados, não invente nada que não esteja nas notas. Responda APENAS em JSON com esta forma: {"titulo": "título curto", "participantes": ["nome"], "resumo": "um parágrafo curto por grande tema, pela ordem da reunião", "decisoes": ["..."], "tarefas": [{"tarefa": "...", "responsavel": "nome ou null", "prazo": "DD/MM/AAAA ou o prazo tal como dito, senão null"}], "questoes_em_aberto": ["..."]}. Listas vazias quando não houver.' },
        { role: 'user', content: `Data da reunião: ${dateText}.\nParticipantes detetados: ${participantsSeen.join(', ')} (a Mida, se aparecer, é a assistente virtual: liste-a como "Mida (assistente virtual)").\n\nNotas por bloco (JSON):\n${JSON.stringify(notes, null, 1)}` },
    ], { json: true, maxTokens: 4000, temperature: 0.2 });
    return {
        generatedAt: new Date().toISOString(),
        source,
        counts,
        lines: lines.length,
        blocks: notes.length,
        titulo: out.titulo || 'Reunião',
        participantes: out.participantes || participantsSeen,
        resumo: out.resumo || '',
        decisoes: out.decisoes || [],
        tarefas: out.tarefas || [],
        questoes_em_aberto: out.questoes_em_aberto || [],
    };
}

export function reportMarkdown(r, meta) {
    if (!r || !['participantes', 'decisoes', 'tarefas', 'questoes_em_aberto'].every((key) => Array.isArray(r[key]))) throw new Error('minutes artifact unavailable');
    const li = (xs) => (xs.length ? xs.map((x) => `- ${x}`).join('\n') : '- (nenhuma)');
    const tasks = r.tarefas.length
        ? r.tarefas.map((t) => `- ${t.tarefa} — Responsável: ${t.responsavel || 'Por definir'} — Prazo: ${t.prazo || 'Por definir'}`).join('\n')
        : '- (nenhuma)';
    const generated = r.generatedAt ? new Date(r.generatedAt).toLocaleString('pt-PT', { timeZone: 'Europe/Lisbon' }) : 'data desconhecida';
    return `# Ata — ${r.titulo}\n\nReunião: ${meta.title || meta.meetingUrl}\nGerada: ${generated} (fonte: ${r.source})\n\n## Participantes\n${li(r.participantes)}\n\n## Resumo\n${r.resumo}\n\n## Decisões\n${li(r.decisoes)}\n\n## Tarefas\n${tasks}\n\n## Questões em aberto\n${li(r.questoes_em_aberto)}\n`;
}
