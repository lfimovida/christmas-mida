// LF-101093 — inertiaBrowserStub plus a router.reload that, like Inertia,
// finishes asynchronously and calls the visit's callbacks.
export * from './inertiaBrowserStub.jsx';
import { router as base } from './inertiaBrowserStub.jsx';
export const router = {
    ...base,
    get page() { return window.__INERTIA_PAGE__; },
    reload(options = {}) {
        window.__RELOADS__ = (window.__RELOADS__ || 0) + 1;
        setTimeout(() => { options.onSuccess?.(); options.onFinish?.(); }, 20);
    },
};
