// Mudar o URL da página sem visita Inertia (o separador do detalhe do
// processo, a página da Equipa) — LF-100369 F6.
//
// Um `window.history.replaceState` sozinho não chega: o Inertia guarda a sua
// própria cópia da página (`router.page`) e, no início de CADA visita (gravar
// uma nota, carregar um documento, seguir uma ligação), faz
// `history.replaceState({...router.page}, '', router.page.url)`. O URL voltava
// ao de antes (sem `?tab=`/`?pagina=`), o Referer ia sem ele, o
// `redirect()->back()` caía no primeiro separador e o «voltar» na página 1
// (revisão rev-b do PR 2). Por isso o URL novo vai para o router do Inertia,
// que atualiza a sua página e o histórico de uma vez.
export function replaceUrlKeepingInertia(nextHref, router) {
    const url = new URL(nextHref, window.location.href);
    const relative = url.pathname + url.search + url.hash;
    if (router && router.page && typeof router.replaceState === 'function') {
        router.replaceState({ ...router.page, url: relative });
        return;
    }
    const state = window.history.state && typeof window.history.state === 'object'
        ? { ...window.history.state, url: relative }
        : window.history.state;
    window.history.replaceState(state, '', url.toString());
}
