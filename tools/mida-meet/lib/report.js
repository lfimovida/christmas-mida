// Meeting minutes (ata) in pt-PT from the best transcript available.
import * as store from './store.js';
import { chat as azureChat } from './azure.js';
import { config } from './config.js';
import { SUMMARY_PROMPT, validateBlockOutput, normalizeBlock, assembleMinutes } from './grounded-minutes.js';

/** Without both meeting dates a relative time may be at most one day (the worker's live ceiling). */
export const DEFAULT_MAX_REL_SECONDS = 24 * 60 * 60;
/** Recall's times run from the recording start, which trails our liveAt (meeting.js ingestFinalTranscript). */
const DURATION_SLACK_SECONDS = 5 * 60;

/**
 * LF-100703 — the ONE rule for a provider relative time (seconds): a JSON number (a string "5" is
 * anomalous data), finite, >= 0 and <= `max`; anything else is unknown (null), shown as --:-- and
 * sorted last. Same rule as MeetingPdf::time on the platform.
 */
export const relTime = (v, max = DEFAULT_MAX_REL_SECONDS) => (typeof v === 'number' && Number.isFinite(v) && v >= 0 && v <= max ? v : null);

/** The observed meeting duration plus slack, or one day when liveAt/endedAt are missing or invalid. */
export function maxRelSeconds(meta = {}) {
    const start = Date.parse(meta.liveAt), end = Date.parse(meta.endedAt);
    return Number.isFinite(start) && Number.isFinite(end) && end >= start ? (end - start) / 1000 + DURATION_SLACK_SECONDS : DEFAULT_MAX_REL_SECONDS;
}

/** Unknown times sort after every known one (stable), as in the platform PDF. */
const timeKey = (l) => (Number.isFinite(l.rel) ? l.rel : Infinity);
const byTime = (a, b) => (timeKey(a) === timeKey(b) ? 0 : timeKey(a) - timeKey(b));

const fmt = (sec) => {
    // Already validated by relTime against the meeting's own bound; here only printable or not.
    if (!(typeof sec === 'number' && Number.isFinite(sec) && sec >= 0)) return '--:--';
    const s = Math.round(sec);
    return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
};

/**
 * Recall hands over one segment per burst of words, so a meeting becomes pages of one-word lines.
 * Merge consecutive lines of the same speaker (gap <= `gap` s, <= `maxChars`) into sentence-level lines.
 * ponytail: time/length heuristic, not sentence detection - revisit if blocks still read choppy.
 */
export function groupLines(lines, { gap = 2.5, maxChars = 500 } = {}) {
    // Providers can deliver fragments out of order: sort by time first (stable), so nothing is joined backwards.
    // An untimed fragment inherits the time of the one before it, which keeps it in its place;
    // one before any timed fragment has no place, so it goes last (LF-100703).
    let carry = Infinity;
    const sorted = lines.map((l, i) => { if (Number.isFinite(l.rel)) carry = l.rel; return { l, i, key: carry }; })
        .sort((a, b) => (a.key === b.key ? 0 : a.key - b.key) || a.i - b.i).map(({ l }) => l);
    const out = [];
    for (const l of sorted) {
        const last = out.at(-1);
        const lastEnd = last && (Number.isFinite(last.end) ? last.end : last.rel);
        if (last && !l.mida && !last.mida && last.speaker === l.speaker && Number.isFinite(l.rel) && Number.isFinite(lastEnd)
            && l.rel >= last.rel && l.rel - lastEnd <= gap && last.text.length + l.text.length < maxChars) {
            last.text = `${last.text} ${l.text}`.replace(/\s+([,.!?;:])/g, '$1');
            last.end = Math.max(lastEnd, Number.isFinite(l.end) ? l.end : l.rel);
        } else out.push({ ...l });
    }
    return out;
}

export function recallFinalLines(sid, max = DEFAULT_MAX_REL_SECONDS) {
    const data = store.readJson(sid, 'recall-final.json');
    if (!Array.isArray(data)) return [];
    return groupLines(data.filter((seg) => String(seg.participant?.name || '').trim().toLowerCase() !== config.botName.toLowerCase()).map((seg) => {
        const words = seg.words || [];
        return {
            rel: relTime(words[0]?.start_timestamp?.relative, max),
            end: relTime(words.at(-1)?.end_timestamp?.relative, max),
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
    const final = recallFinalLines(sid, maxRelSeconds(meta));
    const rt = groupLines(store.readJsonl(sid, 'recall.jsonl'));
    const humanWords = (ls) => ls.reduce((n, l) => n + l.text.split(/\s+/).length, 0);
    const liveWords = humanWords(liveHuman);
    let base = liveHuman, source = 'live (Azure STT)';
    if (final.length && humanWords(final) >= 0.6 * liveWords && coversLive(final, liveHuman)) { base = final; source = 'Recall (final)'; }
    else if (rt.length && humanWords(rt) >= 0.8 * liveWords && coversLive(rt, liveHuman)) { base = rt; source = 'Recall (tempo real)'; }
    const lines = [...base, ...mida].sort(byTime);
    return { lines, source, counts: { live: liveHuman.length, recallRealtime: rt.length, recallFinal: final.length, mida: mida.length } };
}

const meetingDate = (meta) => new Date([meta.liveAt, meta.joinAt, meta.createdAt].find((value) => value && Number.isFinite(Date.parse(value))) || Date.now())
    .toLocaleDateString('pt-PT', { timeZone: 'Europe/Lisbon', weekday: 'long', day: '2-digit', month: '2-digit', year: 'numeric' });

export const transcriptText = (lines) => lines.map((l) => `[${fmt(l.rel)}] ${l.speaker}: ${l.text}`).join('\n');

// A long meeting in one prompt gets summarised by its last part only, so the transcript is cut
// into ~15-minute blocks, each summarised on its own and merged without a second LLM pass.
const BLOCK_SECONDS = 15 * 60;

// Lines with no known time are not «said at the start»: they get their own last block (LF-100703).
function blocksOf(lines) {
    const blocks = [], untimed = [];
    for (const l of lines) {
        if (!Number.isFinite(l.rel)) { untimed.push(l); continue; }
        (blocks[Math.floor(l.rel / BLOCK_SECONDS)] ||= []).push(l);
    }
    const timed = blocks.filter(Boolean);
    return untimed.length ? [...timed, untimed] : timed;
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
