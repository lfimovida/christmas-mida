import { globalFlashToasts } from './flashToast.js';

/**
 * LF-1622 — one owner for the server's flash toast, and the server wins over
 * a page's hard-coded success toast for the same response.
 *
 * Why: in @inertiajs/core 1.2 `navigate` only fires when the URL changes, so
 * a `back()` never reached the global toast. Pages compensated with their own
 * `useEffect([flash])` (~15) and fixed `onSuccess` toasts (~100); whenever the
 * client text differed from the server's ("…sucesso!" vs "…sucesso.") the user
 * got two toasts for one save.
 *
 * The rules, all here and pure (tests/js/serverFlashWindow.test.mjs):
 *  - visits: the flash is shown on the router `success` event, which fires on
 *    every successful visit, same URL or not;
 *  - `navigate` shows it only for the document's first page (initial load,
 *    a 409 location visit), never on back/forward, which replays stale
 *    history state;
 *  - each `flash` object is shown once. A partial reload without `flash` in
 *    `only` keeps the old object in the merged props, so polls never repeat it;
 *  - between `success` and `finish` (both fire without awaiting, with the
 *    visit's `onSuccess`/`onFinish` in between) every toast is held, and the
 *    winner is decided when the window closes on a microtask after `finish`
 *    (no show-then-dismiss flicker, no race with React or axios):
 *      · a server message (success, warning or error) drops the client's
 *        success toasts for that response;
 *      · a client toast with `overridesFlash: true` replaces the server one
 *        (the client says more: document type, holder, month);
 *      · a client error/warning whose title or description is the server
 *        message replaces the server toast (keeps its colour and title);
 *      · other client errors/warnings always show;
 *      · no server message: every client toast shows as it was.
 */

/** Decide which toasts of one response are shown. Pure. */
export function decideResponseToasts(serverToasts, clientToasts) {
    const strip = ({ overridesFlash, ...rest }) => rest;

    if (serverToasts.length === 0) {
        return clientToasts.map(strip);
    }

    const overriding = clientToasts.filter((t) => t.overridesFlash);
    const notSuccess = clientToasts.filter((t) => !t.overridesFlash && t.type !== 'success');

    if (overriding.length > 0) {
        return [...overriding, ...notSuccess].map(strip);
    }

    // A client error/warning that already carries the server's text, as its
    // title or as its description, is that message in the page's own words.
    const clientTexts = new Set(notSuccess.flatMap((t) => [t.message, t.description]).filter(Boolean));
    const server = serverToasts.filter((t) => !clientTexts.has(t.message));

    return [...server, ...notSuccess].map(strip);
}

/**
 * The stateful part, wired to the router in app.jsx and to handleToast in
 * Components/toast.jsx. `render` shows a toast without going through the
 * window; `schedule` defaults to queueMicrotask (injectable for tests).
 */
export function createServerFlash({ render = () => {}, schedule = (fn) => queueMicrotask(fn), isBackForwardLoad = () => false } = {}) {
    const seen = new WeakSet();
    let firstPageHandled = false;
    let windowOpen = null;

    const serverToastsFor = (page) => {
        const flash = page?.props?.flash;
        if (!flash || typeof flash !== 'object' || seen.has(flash)) return [];
        seen.add(flash);
        return globalFlashToasts(page);
    };

    const api = {
        setRenderer(fn) {
            render = fn;
        },

        /** router `navigate`: only the document's first page shows its flash. */
        navigate(page) {
            if (firstPageHandled) return;
            firstPageHandled = true;
            if (isBackForwardLoad()) {
                // Mark it as seen so a later partial reload keeps it silent.
                const flash = page?.props?.flash;
                if (flash && typeof flash === 'object') seen.add(flash);
                return;
            }
            serverToastsFor(page).forEach((t) => render(t));
        },

        /** router `success`: open the window for this response. */
        success(page) {
            firstPageHandled = true;
            const server = serverToastsFor(page);
            if (windowOpen) {
                windowOpen.server.push(...server);
                return;
            }
            windowOpen = { server, client: [] };
        },

        /** router `finish`: close the window once onFinish has run. */
        finish() {
            if (!windowOpen) return;
            const current = windowOpen;
            schedule(() => {
                if (windowOpen !== current) return;
                windowOpen = null;
                decideResponseToasts(current.server, current.client).forEach((t) => render(t));
            });
        },

        /** handleToast: hold the toast while a response window is open. */
        hold(toast) {
            if (!windowOpen) return false;
            windowOpen.client.push(toast);
            return true;
        },
    };

    return api;
}

function isBackForwardNavigation() {
    try {
        const entry = window.performance?.getEntriesByType?.('navigation')?.[0];
        return entry?.type === 'back_forward';
    } catch {
        return false;
    }
}

/** The app-wide instance (handleToast and app.jsx share it). */
export const serverFlash = createServerFlash({
    isBackForwardLoad: () => typeof window !== 'undefined' && isBackForwardNavigation(),
});
