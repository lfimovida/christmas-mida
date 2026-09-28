import { usePage } from "@inertiajs/react";

// LF-100272 / LF-100338 — «a rota deixa este utilizador entrar?», decidido no
// servidor pela MESMA guarda que a rota aplica (HandleInertiaRequests →
// `routeAccess`). Um cartão da página inicial só se desenha quando isto é true.
// Nada de listas de papéis no JSX: era por elas que os cartões divergiam das
// rotas. Sem a prop (ou sem a entrada), não se desenha — um cartão a mais leva
// a um erro, um a menos não.
export function useRouteAccess(key) {
    return usePage().props?.routeAccess?.[key] === true;
}
