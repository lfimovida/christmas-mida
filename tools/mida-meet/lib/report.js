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
const CROSSTALK_BACK = 3;
const CROSSTALK_SPAN = 30; // seconds: a cross-talk turn never spans more
// A fragment that closes a sentence (. ? !, but not «...») is a finished turn: an answer after it belongs to it.
const closesSentence = (text) => /[.?!]["»”)]*\s*$/.test(text) && !/(\.\.\.|…)["»”)]*\s*$/.test(text);

/**
 * `midaTimes`: when Mida spoke (relative seconds). Mida's lines are merged in after grouping
 * (bestTranscript), so they are passed here as barriers: no join reaches back across one.
 */
export function groupLines(lines, { gap = 2.5, maxChars = 500, midaTimes = [] } = {}) {
    // Providers can deliver fragments out of order: sort by time first (stable), so nothing is joined backwards.
    // An untimed fragment inherits the time of the one before it, which keeps it in its place;
    // one before any timed fragment has no place, so it goes last (LF-100703).
    let carry = Infinity;
    const sorted = lines.map((l, i) => { if (Number.isFinite(l.rel)) carry = l.rel; return { l, i, key: carry }; })
        .sort((a, b) => (a.key === b.key ? 0 : a.key - b.key) || a.i - b.i).map(({ l }) => l);
    const barriers = midaTimes.filter(Number.isFinite);
    const out = [];
    const endOf = (x) => (Number.isFinite(x.end) ? x.end : x.rel);
    for (const l of sorted) {
        let target = null;
        const prev = out.at(-1);
        if (prev && prev.speaker === l.speaker) {
            // Consecutive lines of the same speaker: joined as before LF-1780.
            if (Number.isFinite(endOf(prev)) && Number.isFinite(l.rel) && l.rel - endOf(prev) <= gap) target = prev;
        } else {
            // LF-1780: in cross-talk two speakers' fragments interleave word by word («André: empresas já e
            // vou contactar» between «Francisco: Sim.»). Reach back up to CROSSTALK_BACK lines for the same
            // speaker's line, but only when that line was cut off mid-sentence, every line in between
            // started while it was still being spoken (real overlap, not quick turn-taking), the new
            // fragment follows the last line within half a second, and Mida did not speak in between.
            // An ordinary question → answer → next question is never reordered.
            for (let k = out.length - 2; k >= 0 && k >= out.length - 1 - CROSSTALK_BACK; k--) {
                if (out[k].mida || out[k + 1].mida) break; // never join across Mida speaking
                if (out[k].speaker !== l.speaker) continue;
                const cand = out[k];
                const candEnd = endOf(cand);
                const between = out.slice(k + 1);
                const overlapped = Number.isFinite(candEnd) && between.every((x) => Number.isFinite(x.rel) && x.rel <= candEnd);
                const last = out.at(-1);
                const follows = Number.isFinite(l.rel) && Number.isFinite(endOf(last)) && l.rel - endOf(last) <= 0.5 && l.rel - candEnd <= gap
                    && l.rel - cand.rel <= CROSSTALK_SPAN; // a bad provider `end` must not reach back minutes
                const midaBetween = barriers.some((t) => t >= cand.rel && t <= l.rel);
                if (overlapped && follows && !midaBetween && !closesSentence(cand.text)) target = cand;
                break;
            }
        }
        if (target && !l.mida && !target.mida && l.rel >= target.rel && target.text.length + l.text.length < maxChars) {
            target.text = `${target.text} ${l.text}`.replace(/\s+([,.!?;:])/g, '$1');
            target.end = Math.max(endOf(target), Number.isFinite(l.end) ? l.end : l.rel);
        } else out.push({ ...l });
    }
    return out;
}

const midaTimesOf = (sid) => store.readJsonl(sid, 'live.jsonl').filter((l) => l.mida).map((l) => l.rel);

export function recallFinalLines(sid, max = DEFAULT_MAX_REL_SECONDS, midaTimes = midaTimesOf(sid)) {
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
    }).filter((l) => l.text), { midaTimes });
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
    const midaTimes = mida.map((l) => l.rel);
    const final = recallFinalLines(sid, maxRelSeconds(meta), midaTimes);
    const rt = groupLines(store.readJsonl(sid, 'recall.jsonl'), { midaTimes });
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
