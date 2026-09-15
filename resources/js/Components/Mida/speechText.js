// Shared markdown → speech text for both Mida voice tiers (browser and Azure).
// Replies are markdown meant to be READ; speaking the source verbatim is useless.

import { expandPortugueseNumbersForSpeech } from "./speechSsml.js";

// A markdown table read aloud is unbearable: the voice recites every cell of every
// row. On screen the table is already there, so the spoken version just announces it.
function replaceTables(md) {
    const lines = String(md).split("\n");
    const out = [];
    let i = 0;
    while (i < lines.length) {
        const isRow = (l) => /^\s*\|.*\|\s*$/.test(l);
        const isSep = (l) => /^\s*\|?[\s:|-]+\|[\s:|-]*$/.test(l) && l.includes("-");
        if (isRow(lines[i]) && i + 1 < lines.length && isSep(lines[i + 1])) {
            const header = lines[i]
                .split("|")
                .map((c) => c.trim())
                .filter(Boolean);
            let j = i + 2;
            while (j < lines.length && isRow(lines[j])) j += 1;
            const rows = j - (i + 2);
            const cols = header.length;
            const rowWord = rows === 1 ? "linha" : "linhas";
            const colNames = header.slice(0, 3).join(", ");
            out.push(
                rows > 0
                    ? `Mostro uma tabela com ${rows} ${rowWord}${cols ? `, com ${colNames}` : ""}. Os detalhes estão no ecrã.`
                    : "Mostro uma tabela no ecrã."
            );
            i = j;
            continue;
        }
        out.push(lines[i]);
        i += 1;
    }
    return out.join("\n");
}

/**
 * Return the completed part of a streaming reply without cutting a Portuguese
 * formatted number in two. A trailing dot after a digit remains buffered until
 * the next character reveals whether it is punctuation or a thousands group.
 */
export function splitSpeakableBuffer(buffer) {
    const source = String(buffer ?? "");
    let lastEnd = -1;

    for (let index = 0; index < source.length; index += 1) {
        const character = source[index];
        if (character === ".") {
            const previousIsDigit = /\d/.test(source[index - 1] ?? "");
            const next = source[index + 1];
            if (previousIsDigit && (next === undefined || /\d/.test(next))) continue;
            lastEnd = index + 1;
        } else if (/[!?…:\n]/.test(character)) {
            lastEnd = index + 1;
        }
    }

    if (lastEnd < 0) return [null, source];
    return [source.slice(0, lastEnd), source.slice(lastEnd)];
}

/**
 * Flatten a markdown reply into something worth listening to.
 * Order matters: tables first (they are line-based), then inline syntax.
 */
export function stripMarkdownForSpeech(md) {
    const plain = replaceTables(String(md ?? ""))
        // fenced code blocks → mention, never spell out
        .replace(/```[\s\S]*?```/g, " Mostro um bloco de código no ecrã. ")
        .replace(/!\[[^\]]*\]\([^)]*\)/g, " ")
        .replace(/\[([^\]]+)\]\([^)]*\)/g, "$1")
        .replace(/`([^`]*)`/g, "$1")
        // any table pipes that survived (a stray row without a separator)
        .replace(/^\s*\|?[\s:|-]+\|[\s:|-]*$/gm, " ")
        .replace(/\|/g, ", ")
        .replace(/^\s{0,3}(#{1,6}|>|[-*+])\s+/gm, "")
        .replace(/^\s{0,3}\d+\.\s+/gm, "")
        .replace(/[*_~]/g, "")
        // Written-only noises. A neural voice spells these out letter by letter and it sounds
        // awful ("ahah" came out as a robot stutter). Warmth has to come from the wording, not
        // from onomatopoeia — so drop them, then tidy the punctuation they leave behind.
        .replace(/\b(?:ah|ha|he|hi|hu|eh|uh|hm|hum)(?:ah|ha|he|hi|hu|eh|uh|hm|hum)+h?\b/gi, " ")
        .replace(/\b(?:kk+|rsrs+|lol|lmao|hmm+|hum+|uhm+|ehh+|ahh+|ohh+|uff+|xD+)\b/gi, " ")
        .replace(/(^|\s)[:;=]-?[)(DPpoO3/|]+(?=\s|$)/g, " ")
        // emoji and other pictographs: neural voices read them out by name
        // ("cara sorridente"), which nobody wants. Also drop the joiners and
        // variation selectors that travel with them, keycap markers and flags.
        .replace(/[\p{Extended_Pictographic}\p{Emoji_Modifier}\p{Regional_Indicator}\u{FE0F}\u{200D}\u{20E3}]/gu, " ")
        // URLs are unreadable aloud
        .replace(/https?:\/\/\S+/g, " a ligação no ecrã ")
        // Tidy what the removals leave behind: " ," / doubled separators / a clause that now
        // starts with punctuation, so the voice does not read odd pauses.
        .replace(/\s+([,.;:!?…])/g, "$1")
        .replace(/([,;:])\s*(?=[,;:])/g, "")
        .replace(/(^|[.!?…])\s*[,;:—–-]\s*/g, "$1 ")
        .replace(/([—–-])\s*\1+/g, "$1")
        .replace(/([,;:])\s*([—–-])\s*/g, "$1 ")
        .replace(/([.!?…])(?=[A-Za-zÀ-ÿ])/g, "$1 ")
        .replace(/\s+/g, " ")
        .trim();

    return expandPortugueseNumbersForSpeech(plain);
}

export default stripMarkdownForSpeech;
