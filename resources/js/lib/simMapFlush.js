/**
 * LF-100233 — «Gerar rascunho» e «Enviar» gravam o mapa antes de pedir dados
 * ao servidor: sem esperar pelo autosave (debounce de ~1s), uma edição feita
 * mesmo antes ainda podia não estar gravada quando o servidor lê o mapa.
 *
 * Devolve `true` só quando o que está no ecrã é o que está gravado: nada por
 * gravar, ou gravado com sucesso. Qualquer falha — um conflito (409), um 500,
 * um 422, a rede — deixa o mapa por gravar e devolve `false`, para quem chama
 * abortar em vez de seguir sobre os dados de antes da edição. A prova é a
 * chave do payload, não a ausência de conflito: um doSave que falhe sem
 * conflito não mexe na chave gravada.
 *
 * @param {object} o
 * @param {{current: boolean}} o.savingRef     gravação em curso
 * @param {{current: boolean}} o.conflictRef   conflito por resolver
 * @param {{current: string}}  o.savedKeyRef   chave do último payload gravado
 * @param {() => string}       o.currentKey    chave do payload no ecrã
 * @param {boolean}            o.canSave       o mapa é editável/gravável aqui
 * @param {() => Promise<unknown>} o.doSave    a mesma gravação do autosave
 * @param {(ms: number) => Promise<void>} [o.sleep]
 */
export async function flushSimMapSave({ savingRef, conflictRef, savedKeyRef, currentKey, canSave, doSave, sleep }) {
    const wait = sleep || ((ms) => new Promise((resolve) => setTimeout(resolve, ms)));
    while (savingRef.current) await wait(100);
    if (conflictRef.current) return false;
    if (!canSave) return true;
    if (currentKey() === savedKeyRef.current) return true;
    await doSave?.();
    while (savingRef.current) await wait(100);
    return !conflictRef.current && currentKey() === savedKeyRef.current;
}
