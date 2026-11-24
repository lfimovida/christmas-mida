// LF-100735 — a mensagem de erro a mostrar a quem usa o ecrã.
//
// Um pedido axios recusado traz a razão em `response.data.message` (ou no
// primeiro erro de validação). Sem ela, `error.message` é o texto cru do axios
// em inglês («Request failed with status code 500», «Network Error») — nunca
// deve chegar ao aviso. Nesse caso vale o texto de recurso em pt-PT.
// Um Error lançado pelo próprio código (sem `response`, não-axios) mantém a
// sua mensagem.
export function serverErrorMessage(error, fallback) {
    const data = error?.response?.data;
    const fromServer = (typeof data?.message === 'string' && data.message.trim() !== '' ? data.message : null)
        || Object.values(data?.errors || {}).flat()[0];

    if (fromServer) {
        return fromServer;
    }

    if (error?.response || error?.isAxiosError) {
        return fallback;
    }

    return error?.message || fallback;
}
