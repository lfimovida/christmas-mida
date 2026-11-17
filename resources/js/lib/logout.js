/**
 * LF-100558 — «Terminar Sessão» acaba num carregamento completo da página de
 * entrada, a SUBSTITUIR a entrada actual do histórico.
 *
 * Antes era um `<Link method="post">` do Inertia: o pedido saía por XHR e a
 * página seguinte entrava por `pushState` no MESMO documento, com a página da
 * pessoa (componente e props) ainda no `history.state` da entrada anterior —
 * um Voltar e o Inertia desenhava-a de novo, já sem sessão. E o que ficava em
 * memória (cache do react-query, a Mida) sobrevivia à saída.
 *
 * Agora: apaga os rascunhos (LF-100557) e os filtros guardados (LF-279), termina a sessão com um POST JSON e
 * faz `location.replace` para o login. O documento novo começa do zero e a
 * entrada de onde se saiu deixa de existir. As entradas mais antigas continuam
 * no histórico; essas são da guarda (lib/historyGuard.js).
 *
 * Se o POST falhar (sem rede, 419), não se finge que a sessão terminou: volta
 * ao caminho de sempre do Inertia, que mostra o erro.
 */
import { router } from '@inertiajs/react';
import { clearAllDrafts } from '@/Utils/draftStorage';
import { clearFilterMemory } from '@/lib/filterMemory';

/**
 * @param {object} deps
 * @param {(url: string) => Promise<unknown>} deps.post POST com CSRF (window.axios)
 * @param {(url: string) => void} deps.replace window.location.replace
 * @param {string} deps.logoutUrl
 * @param {string} deps.loginUrl
 * @param {() => void} [deps.clearDrafts]
 * @param {() => void} [deps.fallback] o POST do Inertia de antes
 * @returns {(event?: Event) => Promise<void>} o onClick do botão
 */
export function makeLogoutHandler({ post, replace, logoutUrl, loginUrl, clearDrafts = () => {}, fallback = () => {} }) {
    let pending = false;

    return async (event) => {
        // Impede o <Link> do Inertia de fazer a sua própria visita.
        event?.preventDefault?.();
        if (pending) return;
        pending = true;

        clearDrafts();
        try {
            await post(logoutUrl);
        } catch {
            pending = false;
            fallback();
            return;
        }
        replace(loginUrl);
    };
}

let defaultHandler = null;

/** O onClick de todos os botões «Terminar Sessão» / «Sair». */
export function logOut(event) {
    defaultHandler ??= makeLogoutHandler({
        post: (url) => window.axios.post(url, {}, { headers: { Accept: 'application/json' } }),
        replace: (url) => window.location.replace(url),
        logoutUrl: route('logout'),
        loginUrl: route('login'),
        // LF-279 — os filtros guardados (sessionStorage) também saem com a pessoa.
        clearDrafts: () => {
            clearAllDrafts();
            clearFilterMemory();
        },
        fallback: () => router.post(route('logout')),
    });
    return defaultHandler(event);
}
