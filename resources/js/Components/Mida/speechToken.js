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

/** Folga para a viagem até ao Azure e para o handshake do websocket. */
export const TOKEN_SAFETY_MS = 60 * 1000;

/**
 * Quanto assumir quando a resposta não traz validade absoluta (servidor antigo).
 * O MÍNIMO plausível, nunca o máximo: pedir um token a mais custa um pedido à
 * nossa própria API, que o guarda em cache; confiar a mais custa dois minutos de
 * assistente muda.
 */
export const TOKEN_FALLBACK_MS = 60 * 1000;

/**
 * O instante (ms epoch) a partir do qual se deve pedir um token novo.
 *
 * @param {{ expires_at?: number|string }} data  corpo de /web-api/mida/speech/token
 * @param {number} now  ms epoch (injectável para testes)
 * @returns {number}
 */
export function resolveTokenExpiry(data, now = Date.now()) {
    const exp = Number(data?.expires_at);
    if (!Number.isFinite(exp) || exp <= 0) {
        return now + TOKEN_FALLBACK_MS;
    }

    // `expires_at` vem em segundos unix (é o `exp` do JWT do Azure, tal e qual).
    const deadline = exp * 1000 - TOKEN_SAFETY_MS;

    // Um token que já chega sem margem não se usa: devolve-se um prazo no
    // passado para que o próximo pedido force uma renovação em vez de tentar
    // falar com um token morto.
    return deadline;
}

export default resolveTokenExpiry;
