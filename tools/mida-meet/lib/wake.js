// Wake-word detection on final pt-PT utterances.
// STRONG forms (Mida and close mis-hearings) count anywhere as a vocative; WEAK forms (real Portuguese
// words or names that STT may produce for "Mida") only count at the very start of the utterance.
// "mídia"/"média"/"media"/"midia" are different words and never match: \b + exact forms only.
const norm = (s) => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

const STRONG = ['mida', 'midda', 'maida', 'meida', 'mi da'];
const WEAK = ['nida', 'meda', 'mira', 'mita'];
const NEVER = /\b(midia|media|medias|midias|multimedia)\b/;

const strongRe = new RegExp(`\\b(${STRONG.join('|')})\\b`);
const weakStartRe = new RegExp(`^(ola|oi|ei|ok|entao|e)?\\s*,?\\s*(${WEAK.join('|')})\\s*[,!?.:]`);
// "a Mida vai gravar", "pela Mida", "à Mida": third person, not a call.
const ARTICLE_BEFORE = /\b(a|da|na|pela|com a|para a|e a|que a)\s*$/;

const SILENCE = /\b(silencio|cala[- ]?te|para de falar|chiu|pausa|fica calada|nao fales)\b/;
const RESUME = /\b(podes falar|pode falar|ja podes falar|volta a falar|fala a vontade)\b/;

/**
 * `weak` = the caller should confirm with the LLM before answering (look-alike name or third-person use).
 * @returns {{ kind: 'addressed'|'bare'|'mention'|'none', rest: string, reason: string, command: 'silence'|'resume'|null, weak: boolean }}
 */
export function detect(text) {
    const raw = text.trim();
    const n = norm(raw);
    const words = n.replace(/[^a-z0-9 ]/g, ' ').split(/\s+/).filter(Boolean);
    let hit = null;
    let where = -1;

    const m = strongRe.exec(n);
    if (m) {
        hit = m[1];
        where = n.slice(0, m.index).replace(/[^a-z0-9 ]/g, ' ').split(/\s+/).filter(Boolean).length;
    } else if (weakStartRe.test(n)) {
        hit = weakStartRe.exec(n)[2];
        where = 0;
    }
    if (!hit) {
        return { kind: 'none', rest: raw, reason: NEVER.test(n) ? 'only a look-alike word (mídia/média)' : 'no wake word', command: null, weak: false };
    }
    const weakForm = WEAK.includes(hit);

    const rest = raw.replace(new RegExp(`^.*?\\b${hit.replace(' ', '\\s')}\\b[\\s,.!?:]*`, 'i'), '').trim() || '';
    const restN = norm(rest);
    const command = SILENCE.test(n) ? 'silence' : RESUME.test(n) ? 'resume' : null;
    const restWords = restN.replace(/[^a-z0-9 ]/g, ' ').split(/\s+/).filter(Boolean);

    const before = n.slice(0, m ? m.index : 0);
    const thirdPerson = ARTICLE_BEFORE.test(before);

    if (command && !thirdPerson) return { kind: 'addressed', rest, reason: `command ${command} (wake "${hit}")`, command, weak: weakForm };
    if (restWords.length === 0 && where <= 2 && !thirdPerson) return { kind: 'bare', rest: '', reason: `bare wake word "${hit}", waiting for follow-up`, command: null, weak: weakForm };
    if (thirdPerson) return { kind: 'mention', rest: raw, reason: `wake "${hit}" after an article (third person)`, command: null, weak: true };
    // Vocative positions: first 3 words ("Mida, ..." / "Olá Mida, ...") or last 2 words ("..., Mida?").
    if (where <= 2) return { kind: 'addressed', rest, reason: `wake "${hit}" at word ${where}`, command: null, weak: weakForm };
    if (where >= words.length - 2) return { kind: 'addressed', rest: raw, reason: `wake "${hit}" at the end`, command: null, weak: weakForm };
    return { kind: 'mention', rest: raw, reason: `wake "${hit}" mid-sentence (word ${where}/${words.length})`, command: null, weak: true };
}

// LF-100582: right after Mida asks «Confirma …?» a plain «sim» / «não» is the answer, even without
// her name. Only yes/no-shaped utterances qualify; the platform decides whether it really confirms.
const YES_NO = /^(sim|nao|confirmo|confirma|confirmado|pode avancar|avanca|esta bem|de acordo|cancela|cancelar|ok sim)\b/;
export const isYesNo = (text) => YES_NO.test(norm(text).replace(/^[^a-z]+/, ''));
/** «Sim, Mida.» / «Mida, sim.» → «Sim» / «sim.»: her name (strong forms) is not part of the answer. */
export const stripWake = (text) => String(text).replace(/(^|[\s,.!?:;])(m[ií]da|midda|maida|meida)(?=$|[\s,.!?:;])[\s,.!?:;]*/giu, '$1')
    .replace(/^[\s,.!?:;]+/, '').replace(/[\s,;:]+$/, '').trim();

export const isCommandText = (text) => {
    const n = norm(text);
    return SILENCE.test(n) ? 'silence' : RESUME.test(n) ? 'resume' : null;
};
