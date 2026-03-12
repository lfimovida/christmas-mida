import './bootstrap';
import '../css/app.css';

import { createRoot } from 'react-dom/client';
import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { QueryClientProvider } from '@tanstack/react-query';
import { queryClient } from './lib/react-query';
import { Toaster } from 'sonner';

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
        const root = createRoot(el);

        root.render(
            <QueryClientProvider client={queryClient}>
                <App {...props} />
                <Toaster />
            </QueryClientProvider>
        )

            ;
    },
    progress: {
        color: '#4B5563',
    },
});
