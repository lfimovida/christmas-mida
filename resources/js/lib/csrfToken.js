/**
 * CSRF token — VIA ÚNICA (LF-1149).
 *
 * O token vem SEMPRE do cookie `XSRF-TOKEN`, nunca do `<meta name="csrf-token">`.
 *
 * Porquê: o `<meta>` é escrito uma vez, quando a página é renderizada, e fica
 * congelado enquanto a página estiver aberta. O Laravel roda o token da sessão
 * em qualquer nova autenticação (p.ex. entrar noutro separador) e nesse momento
 * o `<meta>` passa a apontar para um token que já não existe: a sessão continua
 * viva mas o pedido leva 419 e NEM CHEGA AO CONTROLADOR (por isso não deixa uma
 * linha de log). Foi exatamente isto que travou o «Gerar rascunho» da Mida em
 * produção (processo 5009 / proposal 266): 7x 419 no `rascunho-ia`, enquanto o
 * POST vizinho do Inertia, 13 segundos depois, deu 302.
 *
 * O cookie `XSRF-TOKEN`, esse, é reescrito pelo Laravel em CADA resposta — é o
 * que o Inertia e o axios usam (daí funcionarem sempre). Quem não pode usar o
 * axios (fetch cru, `keepalive` no unload) usa `csrfHeaders()` daqui.
 */

/** Nome do cookie que o Laravel (VerifyCsrfToken) escreve em cada resposta. */
const XSRF_COOKIE = 'XSRF-TOKEN';

/**
 * Lê o token CSRF atual do cookie `XSRF-TOKEN`.
 *
 * O valor vai cifrado (o Laravel decifra-o no cabeçalho `X-XSRF-TOKEN`) e
 * url-encoded no cookie, daí o `decodeURIComponent`.
 *
 * @returns {string} O token, ou "" quando o cookie ainda não existe.
 */
export function getCsrfToken() {
    if (typeof document === 'undefined') return '';
    const match = document.cookie
        .split('; ')
        .find((c) => c.startsWith(`${XSRF_COOKIE}=`));
    if (!match) return '';
    try {
        return decodeURIComponent(match.slice(XSRF_COOKIE.length + 1));
    } catch (_) {
        return '';
    }
}

/**
 * Cabeçalhos CSRF para um pedido feito com `fetch` (o axios já faz isto sozinho,
 * ver `bootstrap.js`). Devolve `{}` quando não há cookie, para não enviar um
 * cabeçalho vazio.
 *
 * @returns {Record<string, string>}
 */
export function csrfHeaders() {
    const token = getCsrfToken();
    return token ? { 'X-XSRF-TOKEN': token } : {};
}

/**
 * Força o servidor a reemitir o cookie `XSRF-TOKEN` e devolve o token novo.
 *
 * Só é preciso depois de um 419: a resposta 419 é lançada DENTRO do
 * `VerifyCsrfToken`, antes de o middleware anexar o cookie, por isso é a única
 * resposta da app que não traz um token fresco.
 *
 * @returns {Promise<string>} O token novo, ou "" se não foi possível renovar.
 */
export async function refreshCsrfToken() {
    try {
        await fetch(route('sanctum.csrf-cookie'), {
            method: 'GET',
            credentials: 'include',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
    } catch (error) {
        console.error('Error refreshing CSRF token:', error?.message, error?.response?.status);
        return '';
    }
    return getCsrfToken();
}
