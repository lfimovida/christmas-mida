/**
 * LF-100646 — o toast do cliente quando um titular é guardado.
 *
 * O servidor responde «Titular guardado.» num caso simples, um aviso
 * (`flash.warning`) quando o email mudou mas algo falhou, e um `success` mais
 * longo quando o email mudou («…os links enviados para o endereço anterior
 * deixaram de funcionar…»). Com `overridesFlash` (LF-1622) o toast da página
 * substitui o do servidor, por isso:
 *  - aviso: a página não manda nada; o aviso sai sozinho no toast global;
 *  - sucesso que diz mais do que «guardado»: vai como descrição, 12 s;
 *  - sucesso simples: só «<Titular> guardado».
 * Pura (tests/js/holderSaveToast.test.mjs).
 */
export const PLAIN_HOLDER_SAVED = 'Titular guardado.';

export function holderSavedToast(noun, flash) {
    if (flash?.warning) return null;
    const said = flash?.success;
    return {
        message: `${noun} guardado`,
        type: 'success',
        overridesFlash: true,
        ...(said && said !== PLAIN_HOLDER_SAVED ? { description: said, duration: 12000 } : {}),
    };
}
