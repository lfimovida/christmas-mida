// LF-1560 — moving around an ALREADY AUTHENTICATED portal session.
//
// Nothing here fills, reads, types into or clicks a login page. When the
// session is gone (AT: acesso.gov.pt login URL; SS: CAS login or the FRAW
// «Sessão expirada» dialog) the current document stops with `login_required`
// and a human has to log in again. The robot never re-authenticates.
import { isAtDetourUrl, isAtLoginUrl, isSsLoginUrl } from './hosts.mjs';
import { isPdf, safeErrorNote } from './safe.mjs';

/** Ends the current document with a status; never an exception the caller has to read. */
export class StopDoc extends Error {
    constructor(status, note) {
        super(note);
        this.name = 'StopDoc';
        this.status = status;
        this.note = note;
    }
}

export const stop = (status, note) => new StopDoc(status, note);

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

/** `page.goto` that tolerates the portals' own redirects interrupting it. */
async function gotoTolerant(ctx, url) {
    try {
        await ctx.page.goto(url, { waitUntil: 'load', timeout: ctx.timeouts.nav });
    } catch (e) {
        const msg = String(e && e.message);
        if (/interrupted by another navigation|net::ERR_ABORTED/i.test(msg)) {
            await ctx.page.waitForLoadState('load', { timeout: ctx.timeouts.nav }).catch(() => {});
            return;
        }
        throw e;
    }
}

export async function ssSessionExpired(page) {
    return page.getByText('Sessão expirada').first().isVisible().catch(() => false);
}

/**
 * After a navigation: wait out the AT SSO bounce, then decide whether we are
 * on a login page. The decision is made from the URL only (and the FRAW
 * dialog for SS); the login page is never touched.
 */
export async function settle(ctx) {
    const { page, hosts, portal } = ctx;
    const deadline = Date.now() + ctx.timeouts.ssoGrace;
    for (;;) {
        const url = page.url();
        if (portal === 'at' && isAtLoginUrl(url, hosts)) {
            if (Date.now() >= deadline) {
                ctx.log('login_page', { doc: ctx.doc, path: url });
                throw stop('login_required', 'at_login_page');
            }
            await sleep(250);
            continue;
        }
        if (portal === 'ss' && isSsLoginUrl(url, hosts)) {
            ctx.log('login_page', { doc: ctx.doc, path: url });
            throw stop('login_required', 'ss_login_page');
        }
        break;
    }
    if (portal === 'ss' && (await ssSessionExpired(page))) {
        ctx.log('session_expired', { doc: ctx.doc, path: page.url() });
        throw stop('login_required', 'ss_session_expired');
    }
}

/**
 * Open a document page by URL. The «Dados de Contacto» detour (sitfiscal
 * dadosPessoais) is not clicked through: we navigate straight to the page we
 * wanted, once. If the portal insists, the screen is unexpected.
 */
export async function open(ctx, url) {
    ctx.log('navigate', { doc: ctx.doc, path: url });
    await gotoTolerant(ctx, url);
    await settle(ctx);
    if (ctx.portal === 'at' && isAtDetourUrl(ctx.page.url(), ctx.hosts)) {
        ctx.log('detour', { doc: ctx.doc, path: ctx.page.url() });
        await gotoTolerant(ctx, url);
        await settle(ctx);
        if (isAtDetourUrl(ctx.page.url(), ctx.hosts)) {
            throw stop('unexpected_screen', 'detour_persisted');
        }
    }
}

/** Waits for a locator; false instead of a timeout exception. */
export async function appears(locator, timeout) {
    try {
        await locator.waitFor({ state: 'visible', timeout });
        return true;
    } catch {
        return false;
    }
}

/** SS PrimeFaces: wait until no frawPageBlocker / blockUI overlay is visible. */
export async function waitFraw(ctx) {
    await ctx.page
        .waitForFunction(
            () => {
                const els = document.querySelectorAll('[id*="frawPageBlocker"], .ui-blockui');
                return [...els].every((e) => {
                    const s = getComputedStyle(e);
                    const r = e.getBoundingClientRect();
                    return s.display === 'none' || s.visibility === 'hidden' || r.width === 0 || r.height === 0;
                });
            },
            null,
            { timeout: ctx.timeouts.element },
        )
        .catch(() => {
            throw stop('unexpected_screen', 'page_blocker_stuck');
        });
}

/** What the browser shows instead of the PDF once the robot has the bytes. */
const CAPTURED_HTML =
    '<!doctype html><meta charset="utf-8"><title>Documento obtido</title><p>Documento obtido pelo robô. Pode fechar este separador.</p>';

/**
 * Run `trigger` and capture the PDF it produces, whichever way the portal
 * delivers it — a popup with the PDF inline (AT IRS, caderneta), a POST with
 * target=_blank (AT certificates) or an attachment (SS) — by intercepting the
 * matching request at the context level. The request goes to the portal ONCE
 * (same method, body and session cookies), the robot keeps the body, and the
 * browser gets a short HTML page instead of the PDF: no copy lands in the
 * Chrome's downloads folder or PDF viewer.
 *
 * Why not `response.body()` / the download event: in headless Chrome a PDF
 * navigation turns into a download that Playwright never finishes over CDP,
 * and body() then hangs (measured 30/10 against the mock portal).
 *
 * `match(urlObject)` picks the request. A response that is not a PDF is
 * handed to the browser untouched; if it ended on the AT login, the document
 * is `login_required`.
 */
/**
 * The PDF a tab already shows, asked again from that address: first inside the
 * tab (its own cookies, same origin), then from the browser context. Only a
 * real PDF counts; nothing about it is logged here.
 */
async function refetchInTab(tab, ctx) {
    try {
        const b64 = await tab.evaluate(async () => {
            const r = await fetch(location.href, { credentials: 'include' });
            const bytes = new Uint8Array(await r.arrayBuffer());
            let bin = '';
            for (let i = 0; i < bytes.length; i += 0x8000) bin += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
            return btoa(bin);
        });
        const buf = Buffer.from(b64, 'base64');
        if (isPdf(buf)) return buf;
    } catch {
        /* the next way */
    }
    try {
        const r = await ctx.context.request.get(tab.url(), { timeout: ctx.timeouts.pdf });
        const buf = await r.body();
        if (isPdf(buf)) return buf;
    } catch {
        /* none */
    }
    return null;
}

export async function capturePdf(ctx, trigger, { match }) {
    const { context } = ctx;
    let captured = null;
    let failure = null;
    const popups = [];
    const matcher = (url) => {
        try {
            return match(new URL(url));
        } catch {
            return false;
        }
    };
    const seen = { routed: 0, responses: 0, downloads: 0 };
    const handler = async (route) => {
        seen.routed++;
        try {
            const response = await route.fetch({ timeout: ctx.timeouts.pdf });
            const buf = await response.body();
            if (isPdf(buf)) {
                captured = captured || buf;
                await route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: CAPTURED_HTML });
                return;
            }
            if (ctx.portal === 'at' && isAtLoginUrl(response.url(), ctx.hosts)) {
                failure = failure || stop('login_required', 'at_login_instead_of_pdf');
            } else {
                failure = failure || stop('error', 'response_not_pdf');
            }
            await route.fulfill({ response, body: buf });
        } catch (e) {
            failure = failure || stop('error', safeErrorNote(e));
            await route.abort().catch(() => {});
        }
    };
    // Live run 05/11/2026 (IRS proof): the PDF tab opened, yet the route never saw it.
    // Also take it from the response itself, or from a download, when the address matches.
    const keep = (buf) => {
        if (!captured && isPdf(buf)) captured = buf;
    };
    const onResponse = async (response) => {
        try {
            if (captured || !matcher(response.url())) return;
            seen.responses++;
            const type = String(response.headers()['content-type'] || '').toLowerCase();
            if (!type.includes('pdf') && !type.includes('octet-stream')) return;
            keep(await response.body());
        } catch {
            /* the route or another source may still deliver it */
        }
    };
    const onDownload = async (download) => {
        try {
            if (captured || !matcher(download.url())) return;
            seen.downloads++;
            const stream = await download.createReadStream();
            const chunks = [];
            for await (const c of stream) chunks.push(c);
            keep(Buffer.concat(chunks));
        } catch {
            /* idem */
        }
    };
    const watched = new Set();
    const watch = (p) => {
        if (watched.has(p)) return;
        watched.add(p);
        p.on('download', onDownload);
    };
    const onPage = (p) => {
        popups.push(p);
        watch(p);
    };

    await context.route(matcher, handler);
    context.on('page', onPage);
    context.on('response', onResponse);
    watch(ctx.page);
    try {
        await trigger();
        const deadline = Date.now() + ctx.timeouts.pdf;
        let onAddressSince = null;
        while (Date.now() < deadline) {
            if (captured) return { buf: captured };
            if (failure) throw failure;
            for (const p of popups) {
                if (ctx.portal === 'at' && isAtLoginUrl(p.url(), ctx.hosts)) throw stop('login_required', 'at_login_in_popup');
            }
            // Live run 05/11/2026 (IRS proof): the tab reached the PDF address but no route,
            // response or download saw it. Once, after 2 s there: ask that address again.
            const tab = !seen.refetch && popups.find((p) => !p.isClosed() && matcher(p.url()));
            if (tab) {
                onAddressSince = onAddressSince || Date.now();
                if (Date.now() - onAddressSince >= 2000) {
                    const buf = await refetchInTab(tab, ctx);
                    seen.refetch = buf ? 'pdf' : 'failed';
                    if (buf) captured = captured || buf;
                }
            }
            await sleep(100);
        }
        // what happened after the click, without any page content (counts and the first tab's address)
        ctx.log('pdf_wait', { doc: ctx.doc, path: popups[0] ? popups[0].url() : ctx.page.url(), count: popups.length, reason: `routed=${seen.routed};responses=${seen.responses};downloads=${seen.downloads};refetch=${seen.refetch || 'no'}` });
        throw stop('error', 'no_pdf_received');
    } finally {
        await context.unroute(matcher, handler).catch(() => {});
        context.off('page', onPage);
        context.off('response', onResponse);
        for (const p of watched) p.off('download', onDownload);
        for (const p of popups) await p.close().catch(() => {});
    }
}
