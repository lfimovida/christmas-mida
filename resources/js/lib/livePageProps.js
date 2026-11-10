/**
 * LF-100276 — os props partilhados da página ACTUAL, para quem vive FORA do `<App>`.
 *
 * O `setup({ props })` do Inertia entrega `props.initialPage`: a FOTOGRAFIA do
 * primeiro carregamento. Quem a lê fica preso a ela para sempre. Dentro do
 * `<App>` isso nunca se nota, porque o Inertia volta a renderizar a página com
 * os props novos a cada visita; fora dele — e a Mida está fora dele de propósito,
 * para a voz não ser cortada a meio de uma navegação — a fotografia velha é tudo
 * o que existe. Entrar na sessão é uma navegação Inertia, por isso a fotografia
 * é a da PÁGINA DE ENTRADA, onde ninguém tem Mida.
 *
 * Este módulo é a forma partilhada de dizer «o que é verdade AGORA» sem voltar a
 * montar nada:
 *
 *  - o valor actual é mantido num store de módulo, actualizado pelos eventos do
 *    Inertia, e lido com `useSyncExternalStore` — uma mudança de valor é um
 *    RE-RENDER do componente, nunca uma remontagem. Quem depende de não ser
 *    remontado (a conversa da Mida, o modelo 3D, a locução em curso) não paga
 *    nada por passar a ver o estado certo;
 *  - `navigate` cobre as navegações que mudam de URL (entrar na sessão, sair,
 *    entrar com outra conta) e o back/forward; `success` cobre as visitas que
 *    NÃO disparam `navigate` — o Inertia não o dispara quando o URL final é o
 *    mesmo (`setPage` com `replace`), que é precisamente o caso de um `update`
 *    que devolve `redirect()->back()`. Sem os dois, metade dos casos fica de fora.
 *
 * Deliberadamente NÃO se usa `usePage()`: esse hook lê um contexto React que só
 * existe dentro do `<App>`, e o objectivo é servir exactamente quem está fora.
 */
import { router } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';

/** Os props partilhados da página actual. */
let currentProps = {};

/**
 * LF-1559 — o componente e o URL da página actual, para o contexto da página
 * que a Mida manda com cada pergunta. Lido só no momento do envio (não é um
 * hook): mudar de página não re-renderiza ninguém por causa disto.
 */
let currentPage = { component: null, url: null };

function remember(page) {
    if (page && typeof page === 'object') {
        currentPage = { component: page.component ?? null, url: page.url ?? null };
    }
}

/** Assinaturas (React) e cancelamento dos ouvintes do Inertia. */
const listeners = new Set();
let unsubscribeRouter = null;

/**
 * A chave que só existe quando os props PARTILHADOS lá estão — ou seja, quando
 * a resposta passou pelo `HandleInertiaRequests`.
 *
 * Nem todas as páginas Inertia passam por lá. O `Errors/Private404` é
 * renderizado a partir do tratador de excepções, que está FORA do middleware, e
 * chega com `auth` e mais nada: sem `authUserId`, sem `mida*`. Como o URL muda,
 * o Inertia dispara `navigate` na mesma, e sem esta guarda o store publicava um
 * mundo em que ninguém está autenticado e ninguém tem Mida — uma navegação a
 * fazer o que só uma troca de pessoa pode fazer: apagar a conversa e cortar a
 * voz a meio da frase. Só o 404 faz isto; 419/403/405/429/503/500 devolvem
 * Blade e o cliente nem chega a chamar o `setPage`.
 */
const SHARED_PROPS_MARKER = 'authUserId';

/**
 * Tem esta página os props partilhados?
 *
 * Pela PRESENÇA DA CHAVE, nunca pelo valor. Sair da sessão é uma navegação
 * legítima e chega com `authUserId: null` — um teste por valor falsy tratava
 * uma saída de sessão como uma página sem props e deixava a Mida da pessoa
 * anterior montada, que é o defeito ao contrário.
 */
const hasSharedProps = (props) =>
    typeof props === 'object' && props !== null && SHARED_PROPS_MARKER in props;

function publish(props, page) {
    remember(page);
    if (!hasSharedProps(props)) return;

    currentProps = props;
    listeners.forEach((listener) => listener());
}

/**
 * Liga o store à página inicial e aos eventos do Inertia. Idempotente: chamar
 * duas vezes não duplica ouvintes (importa em recarregamentos do Vite em dev).
 *
 * @param {{props?: Record<string, unknown>}} [initialPage] o `props.initialPage` do `setup()`
 */
export function initLivePageProps(initialPage) {
    currentProps = initialPage?.props ?? {};
    remember(initialPage);

    if (unsubscribeRouter) return;

    const offNavigate = router.on('navigate', (event) => publish(event.detail?.page?.props, event.detail?.page));
    const offSuccess = router.on('success', (event) => publish(event.detail?.page?.props, event.detail?.page));

    unsubscribeRouter = () => {
        offNavigate?.();
        offSuccess?.();
        unsubscribeRouter = null;
    };
}

/** Só para testes: desliga os ouvintes e esvazia o store. */
export function resetLivePageProps() {
    unsubscribeRouter?.();
    listeners.clear();
    currentProps = {};
    currentPage = { component: null, url: null };
}

/** LF-1559 — a página actual: componente, URL e os props dela. */
export function getLivePage() {
    return { ...currentPage, props: currentProps };
}

/** Os props partilhados da página actual (não uma fotografia). */
export function getLivePageProps() {
    return currentProps;
}

/** Avisa `listener` sempre que a página muda. Devolve o cancelamento. */
export function subscribeLivePageProps(listener) {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

/**
 * Um prop partilhado da página actual, como booleano, a acompanhar as
 * navegações. Devolve um primitivo de propósito: `useSyncExternalStore` exige
 * que duas leituras seguidas do mesmo estado sejam `Object.is`-iguais, e um
 * objecto novo a cada leitura punha o React em ciclo infinito.
 */
export function useLivePageFlag(name) {
    return useSyncExternalStore(
        subscribeLivePageProps,
        () => !!getLivePageProps()[name],
        () => false,
    );
}

/**
 * LF-100276 (adenda) — QUEM está autenticado agora, ou `null`.
 *
 * O prop é o `authUserId` e não o `auth.user.id`: o `auth` é substituído por
 * algumas páginas com uma forma própria, e a identidade desaparecia numa
 * navegação para essas páginas — o que, para quem usa isto como «mudou de
 * pessoa?», seria pior do que não ter identidade nenhuma. Ver o comentário no
 * `HandleInertiaRequests::share()`.
 *
 * Escalar, como o `useLivePageFlag` e pela mesma razão: o `useSyncExternalStore`
 * exige que duas leituras do mesmo estado sejam `Object.is`-iguais.
 */
export function useLivePageUserId() {
    return useSyncExternalStore(
        subscribeLivePageProps,
        () => getLivePageProps().authUserId ?? null,
        () => null,
    );
}

export function useLivePageVisualAssets() {
    return useSyncExternalStore(
        subscribeLivePageProps,
        () => getLivePageProps().midaVisualAssets ?? null,
        () => null,
    );
}
