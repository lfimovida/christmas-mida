// LF-100584: the pure half of turn-taking. Mida speaks an answer sentence by sentence, so a barge-in
// knows exactly where she stopped; «não, não, continua» resumes there with a short bridge.
const norm = (s) => String(s).normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
const words = (s) => norm(s).replace(/[^a-z0-9 ]/g, ' ').split(/\s+/).filter(Boolean).join(' ');

/** Split a reply into sentences; a fragment shorter than 12 characters stays with its neighbour. */
export function splitSentences(text) {
    const raw = String(text || '').trim();
    if (!raw) return [];
    const parts = raw.split(/(?<=[.!?…])\s+(?=[«"(A-ZÀ-Ý0-9¿¡])/u);
    const out = [];
    for (const part of parts) {
        if (out.length && (out[out.length - 1].length < 12 || part.length < 12)) out[out.length - 1] += ` ${part}`;
        else out.push(part);
    }
    return out;
}

export const BRIDGE = 'Como dizia, ';
/** «O prazo é…» → «Como dizia, o prazo é…» (the voice reads it the same; the caption reads naturally). */
export const bridged = (sentence) => BRIDGE + sentence.replace(/^(\p{Lu})(?=\p{Ll}|\s)/u, (c) => c.toLowerCase());

// «não, não, continua», «podes continuar», «diz, diz», «sim, continua», «desculpa, continua»: the whole
// utterance is fillers + a «go on» verb (+ «por favor»). «Não continues» or «diz-me uma coisa» do not match.
const FILLER = '(?:nao|sim|desculpa|desculpe|perdao|ok|okay|pronto|ah|ai|claro|pois|entao|esta bem|ta bem|mida|ja|olha)';
const GO_ON = '(?:continua|continue|continuar|podes continuar|pode continuar|podes seguir|pode seguir|segue|siga|diz|diga|fala|fale|vai|vai em frente|acaba|acabe|termina|podes acabar|pode acabar|podes terminar|estavas a dizer|estava a dizer|como estavas a dizer)';
const TAIL = '(?:por favor|la|entao|mida|a vontade|desculpa|desculpe)';
const CONTINUE = new RegExp(`^(?:${FILLER} )*${GO_ON}(?: ${GO_ON})*(?: ${TAIL})*$`);
export const isContinueText = (text) => CONTINUE.test(words(text));

// Only a bare yes/no («sim», «não, não», «ok sim»), not «sim, mas qual é o prazo?».
const BARE_YES = /^(?:(?:sim|ok|okay|claro|isso|exato|certo|pois|confirmo|esta bem|ta bem)\s?)+$/;
const BARE_NO = /^(?:(?:nao|cancela|cancelar)\s?)+$/;
export const bareYesNo = (text) => { const w = words(text); return BARE_YES.test(w) ? 'yes' : BARE_NO.test(w) ? 'no' : null; };

/** Short enough to ask the model whether it means «go on» (the fallback after the matcher). */
export const continueCandidate = (text) => { const w = words(text); return !!w && w.split(' ').length <= 7 && !/\?\s*$/.test(String(text).trim()); };
export const isQuestion = (text) => /\?\s*[»"]?\s*$/.test(String(text).trim());
