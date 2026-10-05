/**
 * Que toast mostrar a partir do `flash` que o servidor mandou — LF-100242.
 *
 * Vive fora do `Components/toast.jsx` de propósito: ali o ficheiro importa
 * `sonner` e JSX, e a regra ficava por testar. Aqui é uma função pura, e o
 * teste (tests/js/toastFlash.test.mjs) exercita ESTA, não uma cópia.
 *
 * A regra, que já falhou duas vezes em revisão:
 *  - um `flash.warning` NUNCA sai como toast verde — é ele o título, e o texto
 *    de «guardado» desce a subtítulo. Um aviso que se confunde com um sucesso é
 *    um aviso que ninguém lê;
 *  - um `flash.success` ganha sempre ao texto fixo do cliente: é o servidor que
 *    sabe se o processo avançou sozinho de etapa, se recuar à mão desligou o
 *    avanço automático, ou quantos processos passam a usar a checklist que se
 *    acabou de gravar;
 *  - sem flash nenhum, vale o texto do cliente.
 *
 * @param {object|undefined} page objeto que o Inertia passa ao `onSuccess`
 * @param {string} fallback texto do cliente, usado só quando não há flash
 * @returns {{type: 'success'|'warning', message: string, description?: string}}
 */
export function flashToastPayload(page, fallback) {
    const flash = page?.props?.flash || {};

    if (flash.warning) {
        return {
            type: 'warning',
            message: flash.warning,
            description: flash.success || fallback,
        };
    }

    return { type: 'success', message: flash.success || fallback };
}
