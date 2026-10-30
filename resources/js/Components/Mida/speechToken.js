// Quando é que o token de voz do Azure deixa de servir — LF-100278.
//
// O bug que este módulo fecha: o cliente fazia `expiresAt = Date.now() + 9 min`,
// ou seja, assumia que um token acabado de RECEBER tinha acabado de ser EMITIDO.
// Não tinha: o servidor guarda um único token em cache e partilha-o por todos os
// separadores, por isso o que chega pode já estar a meio da vida. Quem recebia
// um token com dois minutos de vida acreditava nele durante nove, e nesse
// intervalo cada ligação ao Azure levava 401 no upgrade do websocket — que o
// browser entrega como um fecho 1006 sem razão, sem um único SSML enviado e sem
// uma linha na consola. A Mida ficava muda durante minutos e voltava sozinha
// quando o cliente finalmente renovava.
//
// A regra é uma só e está aqui para poder ser testada sem browser:
// **o prazo do cliente nunca pode passar o prazo real do token.**
//
// ── Porque é que se usam DOIS prazos e se fica com o menor ───────────────────
// O `expires_at` absoluto sozinho promoveria o relógio do browser a terceiro
// árbitro: passariam a ser três relógios (Azure, servidor, browser) onde antes
// eram dois. Um portátil >135 s atrasado calcularia vida positiva num token que
// o Azure já recusa — o bug original de volta, só para aquele utilizador. O
// `expires_in` relativo não tem esse problema (mede-se com o mesmo relógio que
// depois conta o tempo), mas ignora a viagem da resposta. Ficando com o MÍNIMO
// dos dois, nenhum relógio mal acertado consegue ALARGAR a validade: só
// encurtá-la, que é o lado seguro de errar.

/** Folga para a viagem até ao Azure e para o handshake do websocket. */
export const TOKEN_SAFETY_MS = 60 * 1000;

/**
 * Quanto assumir quando a resposta não traz validade nenhuma (servidor antigo).
 * O MÍNIMO plausível, nunca o máximo: pedir um token a mais custa um pedido à
 * nossa própria API, que o guarda em cache; confiar a mais custa dois minutos de
 * assistente muda.
 */
export const TOKEN_FALLBACK_MS = 60 * 1000;

/**
 * O instante (ms epoch) a partir do qual se deve pedir um token novo.
 *
 * @param {{ expires_at?: number|string, expires_in?: number|string }} data
 *        corpo de /web-api/mida/speech/token
 * @param {number} now  ms epoch (injectável para testes)
 * @returns {number}
 */
export function resolveTokenExpiry(data, now = Date.now()) {
    // `expires_at` vem em segundos unix (é o `exp` do JWT do Azure, tal e qual);
    // `expires_in` em segundos a contar de quando o servidor respondeu.
    const absolute = positive(data?.expires_at) ? Number(data.expires_at) * 1000 - TOKEN_SAFETY_MS : null;
    const relative = positive(data?.expires_in) ? now + Number(data.expires_in) * 1000 - TOKEN_SAFETY_MS : null;

    if (absolute === null && relative === null) return now + TOKEN_FALLBACK_MS;
    if (absolute === null) return relative;
    if (relative === null) return absolute;

    // O menor dos dois. Um prazo no passado é um resultado legítimo: obriga o
    // pedido seguinte a renovar em vez de tentar falar com um token morto.
    return Math.min(absolute, relative);
}

const positive = (v) => {
    const n = Number(v);
    return Number.isFinite(n) && n > 0;
};

export default resolveTokenExpiry;

// ── LF-100579: a voz muda quando se grava, não quando o token expira ──────────
// O token vem com a voz, o estilo, o ritmo e o tom (MidaController::speechToken),
// e o widget guarda tudo junto até o token expirar. A Mida não é remontada numa
// navegação (MidaMount), por isso quem mudava a voz em Definições Gerais continuava
// a ouvir a antiga até ~10 minutos depois — parecia que a mudança não tinha pegado.
// Ao gravar, a página avisa e o widget deita fora o que tem em cache; a locução
// seguinte pede um token novo e com ele a voz nova. Outros separadores e outras
// pessoas apanham-na na renovação normal do token (no máximo ~10 minutos).

export const SPEECH_SETTINGS_CHANGED = "mida:speech-settings-changed";

/** Chamado por Definições Gerais depois de uma gravação bem-sucedida. */
export function announceSpeechSettingsChanged(target = globalThis.window) {
    target?.dispatchEvent?.(new Event(SPEECH_SETTINGS_CHANGED));
}

/** @returns {() => void} para desligar (devolvido tal e qual a um useEffect) */
export function onSpeechSettingsChanged(listener, target = globalThis.window) {
    if (!target?.addEventListener) return () => {};
    target.addEventListener(SPEECH_SETTINGS_CHANGED, listener);
    return () => target.removeEventListener(SPEECH_SETTINGS_CHANGED, listener);
}
