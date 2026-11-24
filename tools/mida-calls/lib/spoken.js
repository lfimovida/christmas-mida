// LF-100390 — text helpers for a voice line: what Mida writes becomes something a voice can say,
// and what the caller says becomes digits for the PIN check.

/** Markdown / links / lists → plain sentences, cut at a sentence end near `max` characters. */
export function toSpeech(text, max = 600) {
    let s = String(text ?? '');
    s = s.replace(/```[\s\S]*?```/g, ' ');
    s = s.replace(/!\[[^\]]*\]\([^)]*\)/g, ' ');
    s = s.replace(/\[([^\]]+)\]\([^)]*\)/g, '$1');
    s = s.replace(/https?:\/\/\S+/g, ' ');
    s = s.replace(/^\s{0,3}#{1,6}\s+/gm, '');
    s = s.replace(/^\s*(?:[-*+•]|\d+[.)])\s+/gm, '');
    s = s.replace(/\|/g, ', ');
    s = s.replace(/[*_`~]+/g, '');
    s = s.replace(/\s*\n+\s*/g, '. ');
    s = s.replace(/\.\s*\./g, '.').replace(/\s{2,}/g, ' ').trim();
    if (s.length <= max) return s;
    const cut = s.slice(0, max);
    const end = Math.max(cut.lastIndexOf('. '), cut.lastIndexOf('? '), cut.lastIndexOf('! '));
    return `${(end > max * 0.4 ? cut.slice(0, end + 1) : cut.replace(/\s+\S*$/, '')).trim()} Tem mais detalhe na plataforma.`;
}

const WORDS = {
    zero: '0', um: '1', uma: '1', dois: '2', duas: '2', 'três': '3', tres: '3', quatro: '4', cinco: '5',
    seis: '6', sete: '7', oito: '8', nove: '9',
};

/** «um dois 3 quatro», «1-2-3-4», «1234» → «1234». Only single digits are spelled. */
export function spokenDigits(text) {
    return String(text ?? '').toLowerCase()
        .split(/[^0-9a-zà-ú]+/i)
        .map((w) => (/^\d+$/.test(w) ? w : WORDS[w] ?? ''))
        .join('');
}

/** Constant-time compare of what was heard with the PIN. */
export function pinMatches(heard, pin) {
    const d = spokenDigits(heard);
    if (d.length !== pin.length) return false;
    let diff = 0;
    for (let i = 0; i < pin.length; i++) diff |= d.charCodeAt(i) ^ pin.charCodeAt(i);
    return diff === 0;
}
