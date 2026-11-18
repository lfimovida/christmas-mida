/**
 * LF-100558 — o botão Voltar não volta a desenhar as páginas de outra pessoa.
 *
 * O Inertia v1 guarda a página inteira (componente + props) no `history.state`
 * e, ao voltar atrás, desenha-a a partir daí SEM perguntar ao servidor — por
 * dois caminhos (node_modules/@inertiajs/core, router.ts):
 *
 *  - `popstate` dentro do mesmo documento: `handlePopstateEvent` faz
 *    `swapComponent(event.state)`;
 *  - carregamento de um documento com `navigation.type === 'back_forward'`
 *    (voltar a uma entrada de um documento anterior): `init` vê o
 *    `history.state` e `handleBackForwardVisit` desenha-o em vez da página que
 *    o servidor acabou de mandar.
 *
 * Depois de terminar a sessão, quem carregasse em Voltar via as páginas da
 * pessoa anterior (os passos da emissão, com NIF, CC e respostas de saúde). O
 * Inertia v2 resolve isto com `encryptHistory`; aqui, sem mudar de versão, a
 * guarda compara o `authUserId` da página guardada com quem está na sessão
 * AGORA, e essa resposta nunca vem do próprio histórico:
 *
 *  - no carregamento back_forward, é a página que o servidor mandou para este
 *    mesmo pedido (o `data-page`). As páginas com sessão saem com `no-store`
 *    (NoStoreForPages), por isso não é uma cópia guardada;
 *  - no `popstate` não há resposta do servidor nenhuma, por isso pergunta-se:
 *    GET /sessao/utilizador. Os props em memória da página actual não chegam:
 *    a sessão pode ter expirado ou terminado noutro separador.
 *
 * Se não for a mesma pessoa (ou já não houver sessão, ou não se conseguir
 * saber), não se desenha nada do histórico: recarrega-se a página, que pede
 * tudo ao servidor e deita fora o que estava em memória (o cache do
 * react-query, a Mida). Páginas de visitante guardadas (`authUserId: null`,
 * o login, o site público) não levam dados de ninguém e passam sem pergunta.
 *
 * Terceiro caminho, fora do Inertia: a bfcache. O browser pode devolver o
 * DOCUMENTO inteiro congelado (`pageshow` com `persisted`), sem popstate nem
 * carregamento — a validação no Chrome do #754 mostrou a página inicial de A
 * com a sessão de B, porque o documento tinha começado no login (sem sessão,
 * logo sem `no-store` na altura). As páginas passaram a sair todas com
 * `no-store`, e a guarda do `pageshow` pergunta ao servidor na mesma (também
 * nas páginas de visitante): outra pessoa ou sem sessão → recarrega.
 *
 * Uma página que o Voltar restaura do histórico também não diz quem está na
 * sessão: `isRestoringFromHistory()` deixa o draftStorage ignorá-la (uma volta
 * à página de entrada, ou a uma página de A, apagava os rascunhos de B).
 */

export const SESSION_USER_URL = '/sessao/utilizador';

let restoring = false;

/** A página actual foi restaurada do histórico pelo Voltar/Avançar? */
export function isRestoringFromHistory() {
    return restoring;
}

/** Uma página Inertia (e não o `{}` que os simuladores públicos empurram)? */
const isInertiaPage = (state) => !!state && typeof state === 'object' && typeof state.component === 'string';

/** O `authUserId` da página: um id, `null` (visitante) ou `undefined` (não diz). */
function pageUserId(page) {
    const props = page?.props;
    if (!props || typeof props !== 'object' || !('authUserId' in props)) return undefined;
    return props.authUserId ?? null;
}

/** Página de visitante declarada: não traz dados de ninguém. */
const isGuestPage = (page) => pageUserId(page) === null;

/** É a mesma pessoa? Um `undefined` (não se sabe) nunca é. */
export function sameUser(a, b) {
    if (a === undefined || b === undefined) return false;
    if (a === null || b === null) return a === b;
    return String(a) === String(b);
}

/** O tipo da navegação que carregou este documento ('navigate', 'reload', 'back_forward'). */
export function navigationTypeOf(win = window) {
    try {
        const entry = win.performance?.getEntriesByType?.('navigation')?.[0];
        return entry?.type ?? 'navigate';
    } catch {
        return 'navigate';
    }
}

/** A página que o servidor mandou com este documento (o mesmo que o createInertiaApp lê). */
export function readInitialPage(doc = document, id = 'app') {
    try {
        return JSON.parse(doc.getElementById(id)?.dataset?.page ?? 'null');
    } catch {
        return null;
    }
}

/**
 * LF-1800 — muda o URL da barra (os simuladores públicos fazem-no para o
 * Google Analytics: /simulacao-concluida-*) SEM deixar no histórico uma
 * entrada que o Inertia não sabe desenhar. Um `pushState({}, …)` deixava um
 * `{}` que o Voltar/Avançar entregava ao Inertia, e este pedia o componente
 * `undefined` («Page not found: ./Pages/undefined.jsx»). A entrada nova leva
 * a página Inertia actual tal como está, `url` incluído: o servidor não tem
 * rota para /simulacao-concluida-*, por isso o que o Inertia restaurar (e
 * qualquer recarga dele) volta ao URL verdadeiro do simulador.
 */
export function pushUrlKeepingPage(url, win = window) {
    const state = win.history.state;
    win.history.pushState(isInertiaPage(state) ? state : null, '', url);
}

/**
 * Corre ANTES do createInertiaApp. Num carregamento back_forward cujo
 * `history.state` é de outra pessoa (ou de ninguém que se saiba), apaga-o:
 * o Inertia deixa de o ver e desenha a página que o servidor mandou.
 *
 * @returns {'none'|'restore'|'fresh'} o que o Inertia vai desenhar
 */
export function guardBackForwardLoad({ win = window, initialPage, navigationType = navigationTypeOf(win) }) {
    const state = win.history.state;
    if (navigationType !== 'back_forward' || state == null) return 'none';
    // LF-1800 — um estado que não é uma página Inertia (o `{}` que os
    // simuladores públicos empurravam) faria o Inertia pedir o componente
    // `undefined`. Apaga-se: desenha-se a página que o servidor mandou.
    if (!isInertiaPage(state)) {
        win.history.replaceState(null, '', win.location.href);
        return 'fresh';
    }
    if (isGuestPage(state) || sameUser(pageUserId(state), pageUserId(initialPage))) return 'restore';

    win.history.replaceState(null, '', win.location.href);
    return 'fresh';
}

/** Quem está na sessão agora, perguntado ao servidor (null = ninguém). */
export async function fetchSessionUserId(fetchImpl = fetch) {
    const response = await fetchImpl(SESSION_USER_URL, {
        credentials: 'same-origin',
        cache: 'no-store',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
    });
    if (!response.ok) throw new Error(`sessão: HTTP ${response.status}`);
    const body = await response.json();
    if (!body || typeof body !== 'object' || !('sessionUserId' in body)) throw new Error('sessão: resposta sem sessionUserId');
    return body.sessionUserId ?? null;
}

/**
 * Liga a guarda do `popstate`. Tem de ser registada em fase de captura no
 * `window`, antes do ouvinte do Inertia (que é de bolha e só existe depois do
 * `router.init`): `stopImmediatePropagation` impede-o de desenhar a página
 * guardada enquanto se pergunta ao servidor. Sendo a mesma pessoa, o mesmo
 * `popstate` é reenviado e desta vez segue para o Inertia, que restaura a
 * página como sempre (estado dos formulários e posição incluídos).
 *
 * @param {object} deps
 * @param {Window} [deps.win]
 * @param {{on: Function}} deps.router o router do Inertia (só o `on('start')`)
 * @param {() => Promise<number|string|null>} [deps.getSessionUserId]
 * @param {() => void} [deps.reload]
 * @param {() => object|null} [deps.getCurrentPage] a página do documento
 *   restaurado da bfcache (o Inertia mantém-na no `history.state` da entrada)
 * @param {(hidden: boolean) => void} [deps.setHidden] esconde o documento
 *   restaurado enquanto se pergunta ao servidor
 * @param {number} [deps.pageshowTimeoutMs] sem resposta neste tempo, recarrega
 * @returns {() => void} cancelamento
 */
export function installHistoryGuard({
    win = window,
    router,
    getSessionUserId = () => fetchSessionUserId(win.fetch.bind(win)),
    reload = () => win.location.reload(),
    getCurrentPage = () => win.history.state,
    setHidden = (hidden) => {
        const el = win.document?.documentElement;
        if (el) el.style.visibility = hidden ? 'hidden' : '';
    },
    pageshowTimeoutMs = 5000,
}) {
    let latest = 0;
    let shown = 0;
    const replayed = new WeakSet();

    const onPopstate = (event) => {
        if (replayed.has(event)) return; // o reenvio: segue para o Inertia

        const state = event.state;
        latest += 1;
        if (state === null || state === undefined) return; // âncora (#): o Inertia trata
        if (!isInertiaPage(state)) {
            // LF-1800 — estado que não é do Inertia (o `{}` antigo dos
            // simuladores): o Inertia pediria o componente `undefined`. Fica a
            // página que está desenhada; só muda o URL.
            event.stopImmediatePropagation();
            return;
        }
        if (isGuestPage(state)) {
            restoring = true;
            return;
        }

        event.stopImmediatePropagation();
        const ticket = latest;
        const href = win.location.href;
        const stillCurrent = () => ticket === latest && win.location.href === href;

        Promise.resolve()
            .then(() => getSessionUserId())
            .then(
                (current) => {
                    if (!stillCurrent()) return;
                    if (!sameUser(pageUserId(state), current)) {
                        reload();
                        return;
                    }
                    restoring = true;
                    const again = new win.PopStateEvent('popstate', { state });
                    replayed.add(again);
                    win.dispatchEvent(again);
                },
                () => {
                    // Sem saber quem está na sessão, não se mostra nada guardado.
                    if (stillCurrent()) reload();
                },
            );
    };

    // bfcache: o documento volta inteiro, sem popstate. Também as páginas de
    // visitante: o documento pode ter começado no login e ter páginas de A.
    //
    // Contador PRÓPRIO (`shown`), não o `latest` do popstate: um Voltar a meio
    // da pergunta não pode deixar o documento escondido (página em branco). A
    // pergunta do pageshow responde sempre — mostra ou recarrega — e só um
    // pageshow mais novo a substitui. Com limite de tempo: um servidor lento
    // recarrega em vez de deixar a página escondida.
    const onPageshow = (event) => {
        if (!event.persisted) return;
        shown += 1;
        const ticket = shown;
        const page = getCurrentPage();
        setHidden(true);
        let timer;
        const timeout = new Promise((_, rejectTimeout) => {
            timer = setTimeout(() => rejectTimeout(new Error('sessão: sem resposta a tempo')), pageshowTimeoutMs);
        });
        Promise.race([Promise.resolve().then(() => getSessionUserId()), timeout])
            .finally(() => clearTimeout(timer))
            .then(
                (current) => {
                    if (ticket !== shown) return;
                    if (!sameUser(pageUserId(page), current)) {
                        reload();
                        return;
                    }
                    setHidden(false);
                },
                () => {
                    if (ticket === shown) reload();
                },
            );
    };

    win.addEventListener('popstate', onPopstate, true);
    win.addEventListener('pageshow', onPageshow);
    // Qualquer visita nova (clique, formulário, recarga parcial) já não é do histórico.
    const offStart = router.on('start', () => {
        restoring = false;
    });

    return () => {
        win.removeEventListener('popstate', onPopstate, true);
        win.removeEventListener('pageshow', onPageshow);
        offStart?.();
        restoring = false;
    };
}
