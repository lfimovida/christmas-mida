// Meeting minutes (ata) in pt-PT from the best transcript available.
import * as store from './store.js';
import { chat as azureChat } from './azure.js';
import { config } from './config.js';
import { SUMMARY_PROMPT, validateBlockOutput, normalizeBlock, assembleMinutes } from './grounded-minutes.js';

/**
 * A relative time (seconds) we can show, or null for unknown: finite, not negative, and an exact
 * whole number of seconds once rounded. Not a duration limit: beyond Number.MAX_SAFE_INTEGER the
 * mm:ss arithmetic itself breaks (1e300 printed as 1.6e+298:00), and a negative value used to be
 * clamped into a plausible-looking 00:00.
 */
const relTime = (v) => (typeof v === 'number' && v >= 0 && Number.isSafeInteger(Math.round(v)) ? v : null);

const fmt = (sec) => {
    if (relTime(sec) == null) return '--:--';
    const s = Math.round(sec);
    return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
};

/**
 * Recall hands over one segment per burst of words, so a meeting becomes pages of one-word lines.
 * Merge consecutive lines of the same speaker (gap <= `gap` s, <= `maxChars`) into sentence-level lines.
 * ponytail: time/length heuristic, not sentence detection - revisit if blocks still read choppy.
 */
const CROSSTALK_BACK = 3;

export function groupLines(lines, { gap = 2.5, maxChars = 500 } = {}) {
    // Providers can deliver fragments out of order: sort by time first (stable), so nothing is joined backwards.
    // An untimed fragment inherits the time of the one before it, which keeps it in its place.
    let carry = -Infinity;
    const sorted = lines.map((l, i) => { if (Number.isFinite(l.rel)) carry = l.rel; return { l, i, key: carry }; })
        .sort((a, b) => (a.key === b.key ? 0 : a.key - b.key) || a.i - b.i).map(({ l }) => l);
    const out = [];
    const endOf = (x) => (Number.isFinite(x.end) ? x.end : x.rel);
    for (const l of sorted) {
        // LF-1780: in cross-talk two speakers' fragments interleave word by word («André: empresas já e
        // vou contactar» between «Francisco: Sim.»). Join the fragment to the same speaker's line up to
        // CROSSTALK_BACK lines back while every line in between started inside that gap, so each turn
        // reads as one sentence and the minutes can tell who said «vou contactar».
        let target = null;
        for (let k = out.length - 1; k >= 0 && k >= out.length - 1 - CROSSTALK_BACK; k--) {
            const cand = out[k];
            const candEnd = endOf(cand);
            if (!Number.isFinite(candEnd) || !Number.isFinite(l.rel) || l.rel - candEnd > gap) break;
            if (cand.speaker === l.speaker) { target = cand; break; }
            if (cand.mida) break; // never join across Mida speaking
        }
        if (target && !l.mida && !target.mida && l.rel >= target.rel && target.text.length + l.text.length < maxChars) {
            target.text = `${target.text} ${l.text}`.replace(/\s+([,.!?;:])/g, '$1');
            target.end = Math.max(endOf(target), Number.isFinite(l.end) ? l.end : l.rel);
        } else out.push({ ...l });
    }
    return out;
}

export function recallFinalLines(sid) {
    const data = store.readJson(sid, 'recall-final.json');
    if (!Array.isArray(data)) return [];
    return groupLines(data.filter((seg) => String(seg.participant?.name || '').trim().toLowerCase() !== config.botName.toLowerCase()).map((seg) => {
        const words = seg.words || [];
        return {
            rel: relTime(words[0]?.start_timestamp?.relative),
            end: relTime(words.at(-1)?.end_timestamp?.relative),
            speaker: seg.participant?.name || 'Participante',
            text: words.map((w) => w.text).join(' ').replace(/\s+([,.!?;:])/g, '$1').trim(),
        };
    }).filter((l) => l.text));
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
    const rt = groupLines(store.readJsonl(sid, 'recall.jsonl'));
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
// into ~15-minute blocks, each summarised on its own and merged without a second LLM pass.
const BLOCK_SECONDS = 15 * 60;

function blocksOf(lines) {
    const blocks = [];
    for (const l of lines) {
        const i = Math.floor((l.rel ?? 0) / BLOCK_SECONDS);
        (blocks[i] ||= []).push(l);
    }
    return blocks.filter(Boolean);
}

/** `chat` is injectable (per-meeting token counting, fakes in tests). */
export async function generateReport(sid, meta, { chat = azureChat } = {}) {
    const { lines, source, counts } = bestTranscript(sid, meta);
    if (!lines.length) throw new Error('sem transcrição ainda');
    const participantsSeen = [...new Set(lines.map((l) => l.mida ? 'Mida (assistente virtual)' : l.speaker))];
    const dateText = meetingDate(meta);
    const blocks = blocksOf(lines);
    const notes = [];
    for (let i = 0; i < blocks.length; i++) {
        const output = await chat([
            { role: 'system', content: SUMMARY_PROMPT },
            { role: 'user', content: `Data da reunião: ${dateText}. Preserve prazos literais.
Bloco ${i + 1} de ${blocks.length}.
Transcrição:
<transcricao>
${transcriptText(blocks[i]).replaceAll('</transcricao>', '')}
</transcricao>` },
        ], { json: true, maxTokens: 4000, temperature: 0 });
        validateBlockOutput(output, blocks[i]);
        notes.push(normalizeBlock(output));
    }
    return assembleMinutes(notes, { participants: participantsSeen, source, counts, lines: lines.length });
}

export function reportMarkdown(r, meta) {
    if (!r || !['participantes', 'decisoes', 'tarefas', 'questoes_em_aberto'].every((key) => Array.isArray(r[key]))) throw new Error('minutes artifact unavailable');
    const li = (xs) => (xs.length ? xs.map((x) => `- ${x}`).join('\n') : 'Nenhuma identificada.');
    const tasks = r.tarefas.length
        ? r.tarefas.map((t) => `- ${t.tarefa} — Responsável: ${t.responsavel || 'Por definir'} — Prazo: ${t.prazo || 'Por definir'}`).join('\n')
        : 'Nenhuma identificada.';
    const generated = r.generatedAt ? new Date(r.generatedAt).toLocaleString('pt-PT', { timeZone: 'Europe/Lisbon' }) : 'data desconhecida';
    const review = r.quality?.requiresHumanReview ? `\n\nRevisão necessária: ${r.quality.notice}` : '';
    return `# Ata — ${r.titulo}\n\nReunião: ${meta.title || meta.meetingUrl}\nGerada: ${generated} (fonte: ${r.source})${review}\n\n## Participantes\n${li(r.participantes)}\n\n## Resumo\n${r.resumo || 'Sem conteúdo suficiente para resumir.'}\n\n## Decisões\n${li(r.decisoes)}\n\n## Tarefas\n${tasks}\n\n## Questões em aberto\n${li(r.questoes_em_aberto)}\n`;
}
