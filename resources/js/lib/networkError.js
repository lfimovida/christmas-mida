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

// Um aviso que o utilizador tem de poder LER e AGIR: o sonner fecha ao fim de
// 4 s por omissão, e num telemóvel com rede fraca isso é a diferença entre uma
// correção e um flash (revisão E4).
export const ACTIONABLE_TOAST_DURATION = Infinity;
export const NOTICE_TOAST_DURATION = 10000;

/**
 * Cada zona de upload tem o SEU aviso (revisão E5): com um id partilhado, a
 * falha do verso substituía a da frente e levava com ela o botão de repetir.
 */
export function uploadToastId(side) {
    return `${NETWORK_ERROR_TOAST_ID}:upload:${side}`;
}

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

export const UNFINISHED_UPLOAD_COPY = {
    network: ['Falha na ligação', 'O documento não foi enviado. Verifique a ligação à internet e tente novamente.'],
    interrupted: ['Carregamento interrompido', 'O envio do documento foi interrompido antes de terminar. Tente novamente.'],
    server: ['O documento não foi carregado', 'O servidor não conseguiu receber o ficheiro. Tente novamente; se voltar a falhar, contacte o suporte.'],
};

/**
 * Aviso de um upload que não chegou ao fim, com botão de repetir.
 * Devolve true quando avisou — um erro sem `uploadUnfinished` já foi mostrado
 * pelo onError da própria visita.
 */
export function notifyUnfinishedUpload({ toast, side, error, retry }) {
    const copy = UNFINISHED_UPLOAD_COPY[error?.uploadUnfinished];
    if (!copy) return false;

    toast({
        id: uploadToastId(side),
        type: 'error',
        message: copy[0],
        description: copy[1],
        duration: ACTIONABLE_TOAST_DURATION,
        closeButton: true,
        action: { label: 'Tentar novamente', onClick: retry },
    });

    return true;
}

/**
 * O tratador do evento `inertia:exception`. Devolver `false` é o que faz o
 * Inertia NÃO voltar a rejeitar a promessa (é o que o router.on() converte em
 * preventDefault); devolver undefined deixa passar tudo o resto.
 */
export function makeInertiaExceptionHandler({ toast, capture }) {
    return (event) => {
        const exception = event?.detail?.exception;
        if (!isNetworkError(exception)) return undefined;

        toast({
            id: NETWORK_ERROR_TOAST_ID,
            type: 'error',
            message: NETWORK_ERROR_TITLE,
            description: NETWORK_ERROR_DESCRIPTION,
            duration: NOTICE_TOAST_DURATION,
        });

        if (capture) capture(exception);

        return false;
    };
}
