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
import { initTracking, setTrackingAuthenticated } from './lib/tracking';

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

const appName = import.meta.env.VITE_APP_NAME || 'Grupo L&F';

createInertiaApp({
    title: (title) => title ? `${appName} - ${title}` : appName,
    resolve: (name) => resolvePageComponent(`./Pages/${name}.jsx`, import.meta.glob('./Pages/**/*.jsx')),
    setup({ el, App, props }) {
        // Loads Google Ads / Meta Pixel only once the visitor has accepted the
        // "marketing" cookie category, and reacts to later changes of mind.
        // Never in a signed-in session (LF-1135) — see lib/tracking.js.
        initTracking({ authenticated: Boolean(props.initialPage?.props?.auth?.user) });
        router.on('navigate', (event) => {
            setTrackingAuthenticated(Boolean(event.detail.page?.props?.auth?.user));
        });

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
