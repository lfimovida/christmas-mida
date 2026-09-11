import './bootstrap';
import '../css/app.css';

import * as Sentry from '@sentry/react';
import { createRoot } from 'react-dom/client';
import { createInertiaApp, router } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { QueryClientProvider } from '@tanstack/react-query';
import { queryClient } from './lib/react-query';
import { Toaster } from 'sonner';
import MidaWidget from '@/Components/Mida/MidaWidget';
import CookieConsentBanner from '@/Components/CookieConsent/CookieConsentBanner';
import { initTracking } from './lib/tracking';
import { handleToast } from '@/Components/toast';
import {
    NETWORK_ERROR_DESCRIPTION,
    NETWORK_ERROR_TITLE,
    NETWORK_ERROR_TOAST_ID,
    isNetworkError,
} from './lib/networkError';

// Only initialise Glitchtip outside of local — set VITE_SENTRY_ENVIRONMENT to
// development|production on the dev/prod servers to opt in.
if (
    import.meta.env.VITE_SENTRY_DSN &&
    import.meta.env.VITE_SENTRY_ENVIRONMENT &&
    import.meta.env.VITE_SENTRY_ENVIRONMENT !== 'local'
) {
    Sentry.init({
        dsn: import.meta.env.VITE_SENTRY_DSN,
        environment: import.meta.env.VITE_SENTRY_ENVIRONMENT,
        release: import.meta.env.VITE_SENTRY_RELEASE || undefined,
        tracesSampleRate: Number(import.meta.env.VITE_SENTRY_TRACES_SAMPLE_RATE ?? 0.1),
    });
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

// Loads Google Ads / Meta Pixel only once the visitor has accepted the
// "marketing" cookie category, and reacts to later changes of mind.
initTracking();

// LF-100070 — um pedido Inertia que fica SEM resposta (status 0: rede do
// telemóvel caiu, ligação cortada a meio de um upload) não chama o onError de
// ninguém: o Inertia dispara `exception` e volta a rejeitar uma promessa que
// ninguém guarda — o «AxiosError: Network Error» por tratar do GlitchTip, sem
// uma palavra para o utilizador. Aqui vira uma mensagem em pt-PT; devolver
// false diz ao Inertia que foi tratado. Continua a contar no GlitchTip, como
// aviso, para se ver se deixa de ser um caso isolado.
router.on('exception', (event) => {
    const exception = event.detail.exception;
    if (!isNetworkError(exception)) {
        return;
    }

    handleToast({
        id: NETWORK_ERROR_TOAST_ID,
        type: 'error',
        message: NETWORK_ERROR_TITLE,
        description: NETWORK_ERROR_DESCRIPTION,
    });

    let requestPath;
    try {
        requestPath = new URL(exception.config?.url ?? '', window.location.origin).pathname;
    } catch {
        requestPath = undefined;
    }
    Sentry.captureMessage('Pedido sem resposta (Network Error)', {
        level: 'warning',
        tags: { request_method: exception.config?.method, request_path: requestPath },
    });

    return false;
});

const appName = import.meta.env.VITE_APP_NAME || 'Grupo L&F';

createInertiaApp({
    title: (title) => title ? `${appName} - ${title}` : appName,
    resolve: (name) => resolvePageComponent(`./Pages/${name}.jsx`, import.meta.glob('./Pages/**/*.jsx')),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(
            <QueryClientProvider client={queryClient}>
                <App {...props} />
                <Toaster />
                <MidaWidget enabled={!!props?.initialPage?.props?.midaEnabled} />
                <CookieConsentBanner />
            </QueryClientProvider>
        )

            ;
    },
    progress: {
        color: '#4B5563',
    },
});
