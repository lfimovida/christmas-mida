// LF-100645 — as opções do Sentry/GlitchTip do browser, fora do app.jsx para
// poderem ser testadas: se alguém tirar o scrub daqui, tests/js/sentryScrub
// fica vermelho (o app.jsx só faz Sentry.init(buildSentryOptions(...))).
import { scrubBreadcrumb, scrubEvent } from './sentryScrub.js';

export function buildSentryOptions({ dsn, environment, release, tracesSampleRate, handledChunkErrors }) {
    return {
        dsn,
        environment,
        release,
        tracesSampleRate,
        // LF-1433 — o chunk obsoleto tratado pela guarda (recarregar/aviso) não
        // é um erro; se a guarda desistiu (mesmo chunk já recarregado) o evento passa.
        beforeSend: (event, hint) => {
            const original = hint?.originalException;
            if (original && typeof original === 'object' && handledChunkErrors?.has(original)) return null;
            // O código dos links /publico/... nunca chega ao GlitchTip.
            return scrubEvent(event);
        },
        beforeSendTransaction: (event) => scrubEvent(event),
        beforeBreadcrumb: (breadcrumb) => scrubBreadcrumb(breadcrumb),
    };
}
