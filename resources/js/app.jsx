import './bootstrap';
import '../css/app.css';

import * as Sentry from '@sentry/react';
import { createRoot } from 'react-dom/client';
import { createInertiaApp, router } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { QueryClientProvider } from '@tanstack/react-query';
import { queryClient } from './lib/react-query';
import { Toaster } from 'sonner';
import MidaMount from '@/Components/Mida/MidaMount';
import CookieConsentBanner from '@/Components/CookieConsent/CookieConsentBanner';
import { useLivePageFlag } from '@/lib/livePageProps';

// LF-1737 — a página do evento (televisão) não mostra o aviso de cookies: não
// carrega rastreio nenhum, e sem consentimento fica sem rastreio.
function CookieBannerMount() {
    const suppress = useLivePageFlag('suppressCookieBanner');
    return suppress ? null : <CookieConsentBanner />;
}
import { initTracking, setTrackingAuthenticated } from './lib/tracking';
import { handleToast } from '@/Components/toast';
import { makeInertiaExceptionHandler } from './lib/networkError';
import { installChunkReload, guardPageResolve } from '@/lib/chunkReload';
import { initLivePageProps, getLivePageProps, subscribeLivePageProps } from '@/lib/livePageProps';
import { serverFlash } from '@/lib/serverFlash';
import { invalidResponseAction } from '@/lib/inertiaFeedback';
import { installDraftSessionSync } from '@/Utils/draftStorage';
import { guardBackForwardLoad, installHistoryGuard, readInitialPage } from '@/lib/historyGuard';
import AppErrorBoundaryFallback from '@/Components/AppErrorBoundaryFallback';
import { installFilterMemory } from '@/lib/filterMemory';
import { recordVisit } from '@/lib/breadcrumbs';
import { buildSentryOptions } from '@/lib/sentryOptions';
import { scrubTokens } from '@/lib/sentryScrub';
import { formatDocumentTitle } from '@/lib/pageTitle';

// Only initialise Glitchtip outside of local — set VITE_SENTRY_ENVIRONMENT to
// development|production on the dev/prod servers to opt in.
// LF-1433 — aba aberta antes de um deploy pede chunks com hash que já não existem.
const handledChunkErrors = new WeakSet();
const chunkReload = installChunkReload({
    onInfo: (result, error) => {
        if (error && typeof error === 'object') handledChunkErrors.add(error);
        Sentry.addBreadcrumb({ category: 'chunk-reload', level: 'info', message: `chunk obsoleto: ${result}` });
    },
});

if (
    import.meta.env.VITE_SENTRY_DSN &&
    import.meta.env.VITE_SENTRY_ENVIRONMENT &&
    import.meta.env.VITE_SENTRY_ENVIRONMENT !== 'local'
) {
    Sentry.init(buildSentryOptions({
        dsn: import.meta.env.VITE_SENTRY_DSN,
        environment: import.meta.env.VITE_SENTRY_ENVIRONMENT,
        release: import.meta.env.VITE_SENTRY_RELEASE || undefined,
        tracesSampleRate: Number(import.meta.env.VITE_SENTRY_TRACES_SAMPLE_RATE ?? 0.1),
        handledChunkErrors,
    }));
}

// Force a fresh server request on browser back/forward within proposal pages.
// Inertia serves these from its in-memory cache by default, which leaves the
// server session's current_route out of sync with the displayed page.
window.addEventListener('popstate', (event) => {
    if (window.location.pathname.startsWith('/proposta/')) {
        event.stopImmediatePropagation(); // prevent Inertia from restoring stale cache
        window.location.reload();
    }
}, true); // capture phase — runs before Inertia's bubble-phase listener

// LF-100558 — o Voltar não volta a desenhar, a partir do histórico, a página de
// outra pessoa (ou de quem já saiu). Os dois caminhos do Inertia v1: o
// carregamento back_forward (antes do createInertiaApp, que lê o
// history.state) e o popstate (captura, registado DEPOIS do de /proposta/,
// que continua a recarregar sempre). Ver lib/historyGuard.js.
guardBackForwardLoad({ initialPage: readInitialPage() });
installHistoryGuard({ router });

// LF-100070 — um pedido Inertia que fica SEM resposta (status 0: rede do
// telemóvel caiu, ligação cortada a meio de um upload) não chama o onError de
// ninguém: o Inertia dispara `exception` e volta a rejeitar uma promessa que
// ninguém guarda — o «AxiosError: Network Error» por tratar do GlitchTip, sem
// uma palavra para o utilizador. O tratador vive na lib para poder ser testado;
// devolver false é o que diz ao Inertia que foi tratado.
router.on('exception', makeInertiaExceptionHandler({
    toast: handleToast,
    // Continua a contar no GlitchTip, como aviso, para se ver se o caso deixa de
    // ser isolado. Sem `config.url` não se inventa caminho: um evento sem pedido
    // conhecido não pode ficar rotulado como se fosse a raiz do site.
    capture: (exception) => {
        let requestPath;
        if (exception.config?.url) {
            try {
                requestPath = new URL(exception.config.url, window.location.origin).pathname;
            } catch {
                requestPath = undefined;
            }
        }
        Sentry.captureMessage('Pedido sem resposta (Network Error)', {
            level: 'warning',
            tags: { request_method: exception.config?.method, request_path: scrubTokens(requestPath) },
        });
    },
}));

const appName = import.meta.env.VITE_APP_NAME || 'Grupo L&F';

// LF-100369 D1 — o flash do servidor sai em toast em TODAS as páginas (antes
// só nas ~36 que o liam; o «não tem permissão» do RoleMiddleware nunca se
// via). `navigate` dispara também no carregamento inicial. Regras e dedupe em
// lib/flashToast.globalFlashToasts.
// LF-1622 — `navigate` não dispara num back() (mesmo URL): o flash passou a
// sair no `success` de cada visita, uma vez por objeto, e o servidor ganha ao
// texto fixo do onSuccess da página. Regras em lib/serverFlash.
router.on('navigate', (event) => {
    // LF-1413 — o «Voltar» dos breadcrumbs só usa history.back() quando há
    // uma página anterior neste documento (lib/breadcrumbs.js).
    recordVisit(event.detail.page);
    serverFlash.navigate(event.detail.page);
});
router.on('success', (event) => serverFlash.success(event.detail.page));
router.on('finish', () => serverFlash.finish());

// LF-100369 D5 — o «sem rede» é o tratador do LF-100070, lá em cima.
// LF-100369 D5 — 500/419 deixam de abrir o iframe cru do Inertia.
router.on('invalid', (event) => {
    const action = invalidResponseAction(event.detail.response?.status);
    if (!action.prevent) return;
    event.preventDefault();
    handleToast(action.toast);
    if (action.reload) setTimeout(() => window.location.reload(), 1500);
});

createInertiaApp({
    // LF-1728 — nome da página primeiro, marca no fim (como o <title> do servidor).
    title: (title) => formatDocumentTitle(title, appName),
    resolve: guardPageResolve(
        (name) => resolvePageComponent(`./Pages/${name}.jsx`, import.meta.glob('./Pages/**/*.jsx')),
        chunkReload.run,
    ),
    setup({ el, App, props }) {
        const root = createRoot(el);

        // LF-100276 — `props.initialPage` é a FOTOGRAFIA do primeiro
        // carregamento. Quem vive fora do <App> (a Mida, para a voz não ser
        // cortada a meio de uma navegação) tem de acompanhar a página actual,
        // senão fica preso ao que era verdade quando a aba abriu.
        initLivePageProps(props?.initialPage);

        // Loads Google Ads / Meta Pixel only once the visitor has accepted the
        // "marketing" cookie category, and reacts to later changes of mind.
        // Never in a signed-in session (LF-1135) — see lib/tracking.js. Lido
        // do store da página actual: entrar na sessão pode ser uma visita que
        // não dispara `navigate` (mesmo URL), e o `success` cobre-a.
        const signedIn = () => getLivePageProps().authUserId != null;
        initTracking({ authenticated: signedIn() });
        subscribeLivePageProps(() => setTrackingAuthenticated(signedIn()));

        // LF-100557 — os rascunhos da emissão (localStorage) só existem para
        // quem está na sessão: sair, a sessão expirar (página de entrada) ou
        // entrar com outra conta apaga os da pessoa anterior.
        installDraftSessionSync({ getProps: getLivePageProps, subscribe: subscribeLivePageProps });

        // LF-279 — os filtros das listas mantêm-se ao sair e voltar à página,
        // até o browser fechar (sessionStorage, só para quem os escolheu).
        installFilterMemory({ router, getProps: getLivePageProps });

        root.render(
            <QueryClientProvider client={queryClient}>
                {/* LF-100369 D2 — uma excepção de render deixava o ecrã em branco. */}
                <Sentry.ErrorBoundary fallback={<AppErrorBoundaryFallback />}>
                    <App {...props} />
                </Sentry.ErrorBoundary>
                {/* LF-100848 — o «×» dos avisos tem nome em português. */}
                <Toaster toastOptions={{ closeButtonAriaLabel: 'Fechar aviso' }} />
                {/* Irmã do <App>, DE PROPÓSITO: é isso que deixa a Mida continuar
                    a falar através de uma navegação Inertia. Os props dela vêm
                    do store da página actual — ver MidaMount. */}
                <MidaMount />
                <CookieBannerMount />
            </QueryClientProvider>
        )

            ;
    },
    // Dourado da marca: é a única indicação de carregamento das listas (os
    // dados vêm por props) e o cinzento #4B5563 dava 2,1:1 sobre o cabeçalho
    // escuro. showSpinner dá um segundo sinal em ligações lentas (LF-100369).
    progress: {
        color: '#EAB849',
        showSpinner: true,
    },
});
