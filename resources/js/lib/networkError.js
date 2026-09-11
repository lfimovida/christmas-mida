// LF-100070 — «AxiosError: Network Error».
//
// Quando um pedido fica SEM resposta (rede do telemóvel caiu, ligação cortada a
// meio de um upload, proxy que fecha a ligação), o Inertia 1.x não chama o
// onError da visita: dispara o evento `inertia:exception` e volta a rejeitar
// uma promessa que ninguém guarda (router.post devolve void). Resultado em
// produção (GlitchTip 257, POST /proposta/upload-cc, status 0): rejeição não
// tratada, nenhum aviso ao cliente e — no upload do CC — um spinner que nunca
// pára, porque só o onSuccess/onError resolviam a promessa do componente.

export const NETWORK_ERROR_TOAST_ID = 'network-error';

export const NETWORK_ERROR_TITLE = 'Sem ligação ao servidor';
export const NETWORK_ERROR_DESCRIPTION =
    'O pedido não chegou ao fim: a ligação falhou ou foi interrompida. Verifique a rede e tente novamente.';

/**
 * Pedido que não recebeu resposta nenhuma (o axios não tem `response`).
 * Um cancelamento deliberado (nova visita, AbortController) não conta.
 */
export function isNetworkError(error) {
    if (!error || typeof error !== 'object') return false;
    if (error.response) return false;
    if (error.code === 'ERR_CANCELED' || error.name === 'CanceledError') return false;

    return error.code === 'ERR_NETWORK'
        || error.code === 'ECONNABORTED'
        || error.message === 'Network Error';
}

/**
 * Porque é que uma visita do Inertia acabou (onFinish) sem onSuccess nem
 * onError:
 *  - 'interrupted' — outra visita começou ou foi cancelada a meio;
 *  - 'network'     — o pedido ficou sem resposta;
 *  - 'server'      — o servidor respondeu, mas não com uma página Inertia
 *                    (413/500 em HTML, que o próprio Inertia mostra num modal).
 */
export function unfinishedVisitReason(visit, exception) {
    if (visit?.interrupted || visit?.cancelled) return 'interrupted';
    if (isNetworkError(exception)) return 'network';
    return 'server';
}
