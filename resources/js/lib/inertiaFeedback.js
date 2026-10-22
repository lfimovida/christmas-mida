// LF-100369 D5 — o que fazer quando uma navegação Inertia falha.
//
// Antes: sem rede, o clique não fazia nada e só ficava um `unhandledrejection`
// na consola; um 500 abria o modal cru do Inertia (iframe com a página de erro
// roxa, fora da marca, por cima da app). Estas funções são puras para o teste
// as exercitar; app.jsx liga-as ao evento `invalid`. O «sem rede» (evento
// `exception`) é do LF-100070, em lib/networkError.

export const SERVER_ERROR_TOAST = Object.freeze({
    type: "error",
    message: "Ocorreu um erro no servidor",
    description: "O pedido não foi concluído. Tente de novo dentro de momentos.",
});

export const SESSION_EXPIRED_TOAST = Object.freeze({
    type: "warning",
    message: "A sessão expirou",
    description: "A página vai ser recarregada.",
});

/**
 * Resposta que não é uma página Inertia (evento `invalid`). Devolve
 * `{ prevent, toast, reload }`: `prevent` tira o modal/iframe do Inertia;
 * `reload` recarrega a página (419: o token CSRF caducou).
 * Estados < 500 que não são 419 seguem o comportamento de sempre.
 */
export function invalidResponseAction(status) {
    if (status === 419) {
        return { prevent: true, toast: SESSION_EXPIRED_TOAST, reload: true };
    }
    if (typeof status === "number" && status >= 500) {
        return { prevent: true, toast: SERVER_ERROR_TOAST, reload: false };
    }
    return { prevent: false, toast: null, reload: false };
}
