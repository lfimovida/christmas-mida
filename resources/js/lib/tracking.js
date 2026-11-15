/**
 * Consent-gated loading of the third-party marketing tags.
 *
 * These used to be two <script> blocks inlined in resources/views/app.blade.php,
 * which meant Google Ads and the Meta Pixel set cookies on the very first page
 * view — before the visitor had been asked anything, and contrary to what
 * /cookies tells them. The blade file now only publishes the IDs on
 * `window.__lfTracking`; nothing loads until the "marketing" category is
 * accepted.
 */

import { hasConsent, onConsentChange } from './cookieConsent';

/**
 * Cookies dropped by the tags below. Cleared when consent is withdrawn — we
 * cannot unload an already-injected script, so we clear what it set and reload.
 */
const TRACKER_COOKIE_PREFIXES = ['_ga', '_gid', '_gcl', '_gac', '_fbp', '_fbc'];

let googleLoaded = false;
let metaLoaded = false;

/**
 * LF-1135 — whether the page belongs to a signed-in session. The tags never
 * load there: with enhanced conversions on, gtag reads form fields as they are
 * typed and ships the emails to Google, and in the backoffice those are the
 * CLIENTS' emails, typed by staff. A staff member's cookie consent cannot cover
 * someone else's data.
 */
let authenticated = false;

/**
 * Whether the last FULL page load was a signed-in one. It decides what logging
 * out can do: a page the server rendered for a signed-in session carries no tag
 * IDs, so the only way to get the tags back is a real request.
 */
let bootedAuthenticated = false;

/**
 * LF-100874 — a path segment that looks like a link token: 24+ characters of
 * the alphabet our tokens use (Str::random is [A-Za-z0-9]; ulids/uuids/hex too).
 * Real page names in this app are words with hyphens, never that long in one
 * piece without one, so the rule errs on the side of hiding.
 */
const TOKEN_SEGMENT = /^[A-Za-z0-9_]{24,}$|^[0-9a-fA-F-]{32,}$/;

/**
 * Second net behind the server (MarketingTagsScope): the server publishes no
 * tag IDs on the client's token pages, and this refuses to load the tags there
 * anyway. Same rule: nothing under /publico/ except the simulators, and no
 * path with a token-like segment anywhere.
 */
export function isTagFreePath(pathname) {
    const path = String(pathname || '/');
    const segments = path.split('/').filter(Boolean);

    if (segments[0] === 'publico' && segments[1] !== 'simular') {
        return true;
    }

    return segments.some((segment) => TOKEN_SEGMENT.test(segment));
}

/**
 * The URL we let Google see: origin + path with token-like segments replaced,
 * and no query string or fragment (a token can travel there too). Returns ''
 * for anything that does not parse, so a broken referrer reports nothing.
 */
export function scrubUrl(href) {
    if (!href) {
        return '';
    }

    let url;
    try {
        url = new URL(String(href));
    } catch {
        return '';
    }

    const path = url.pathname
        .split('/')
        .map((segment) => (TOKEN_SEGMENT.test(segment) ? ':token' : segment))
        .join('/');

    return `${url.origin}${path}`;
}

function currentPath() {
    return (typeof window !== 'undefined' && window.location && window.location.pathname) || '/';
}

function config() {
    return (typeof window !== 'undefined' && window.__lfTracking) || {};
}

/**
 * The `send_to` for a lead-submission conversion, or null when this environment
 * has no Google Ads configured. Callers must treat null as "don't report" —
 * a dev or staging build must never fire a conversion against the production
 * conversion action.
 */
export function googleAdsSendTo() {
    const { googleAdsId, googleAdsConversionLabel } = config();

    if (!googleAdsId || !googleAdsConversionLabel) {
        return null;
    }

    return `${googleAdsId}/${googleAdsConversionLabel}`;
}

function loadGoogleAds(id) {
    if (googleLoaded || !id) {
        return;
    }

    googleLoaded = true;

    const script = document.createElement('script');
    script.async = true;
    script.src = `https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(id)}`;
    document.head.appendChild(script);

    window.dataLayer = window.dataLayer || [];
    // Must stay a real `arguments`-forwarding function: gtag relies on the
    // arguments object itself being pushed, not an array of named params.
    window.gtag = function gtag() {
        window.dataLayer.push(arguments);
    };
    window.gtag('js', new Date());
    // LF-100874: never the raw URL. gtag's default page_view sends
    // location.href and document.referrer; send the scrubbed ones instead.
    // `set` makes them the default for every later event too (conversions),
    // `config` for the page_view it fires itself.
    const scrubbed = {
        page_location: scrubUrl(window.location && window.location.href),
        page_referrer: scrubUrl(typeof document !== 'undefined' ? document.referrer : ''),
    };
    window.gtag('set', scrubbed);
    window.gtag('config', id, scrubbed);
}

function loadMetaPixel(id) {
    if (metaLoaded || !id) {
        return;
    }

    metaLoaded = true;

    /* eslint-disable */
    !function(f,b,e,v,n,t,s)
    {if(f.fbq)return;n=f.fbq=function(){n.callMethod?
    n.callMethod.apply(n,arguments):n.queue.push(arguments)};
    if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
    n.queue=[];t=b.createElement(e);t.async=!0;
    t.src=v;s=b.getElementsByTagName(e)[0];
    s.parentNode.insertBefore(t,s)}(window, document,'script',
    'https://connect.facebook.net/en_US/fbevents.js');
    /* eslint-enable */

    // LF-100874 — the pixel fires its own PageView on every pushState (an
    // Inertia visit), with the NEW url, before our reload net can run. Off:
    // only the full-load PageView below is sent.
    window.fbq.disablePushState = true;
    window.fbq('init', id);
    window.fbq('track', 'PageView');
}

/**
 * Every domain suffix a tracker could plausibly have written on, from the full
 * host up to the registrable domain — `lf.outsmartis.dev` yields
 * `lf.outsmartis.dev` and `outsmartis.dev`, each bare and dotted.
 *
 * We stop at two labels rather than consulting a public-suffix list: it covers
 * what this site is served from (lfimovida.pt, outsmartis.dev) and never
 * reaches a suffix a browser would refuse to set anyway.
 */
function cookieDomainCandidates(host) {
    // An IP or a single-label host (localhost) has nothing to walk up.
    if (!host || /^[\d.]+$/.test(host)) {
        return host ? [host] : [];
    }

    const labels = host.split('.');
    const candidates = [];

    for (let i = 0; i <= labels.length - 2; i++) {
        const suffix = labels.slice(i).join('.');
        candidates.push(suffix, `.${suffix}`);
    }

    return candidates.length ? candidates : [host];
}

function clearTrackerCookies() {
    if (typeof document === 'undefined') {
        return;
    }

    // Trackers set cookies on the REGISTRABLE domain, not on the host we are
    // served from, so expiring them needs the same Domain attribute they were
    // written with. On lf.outsmartis.dev the cookie lives on .outsmartis.dev:
    // trying only the host would leave it behind. Walk the labels upwards and
    // try every suffix, bare and dotted, plus the host-only case (no Domain).
    const domains = [null, ...cookieDomainCandidates(window.location.hostname)];

    document.cookie.split('; ').forEach((row) => {
        const name = row.split('=')[0];

        if (!TRACKER_COOKIE_PREFIXES.some((prefix) => name.startsWith(prefix))) {
            return;
        }

        domains.forEach((domain) => {
            document.cookie =
                `${name}=; Max-Age=0; Path=/` +
                (domain ? `; Domain=${domain}` : '');
        });
    });
}

function applyConsent() {
    if (authenticated) {
        return;
    }

    // LF-100874 — the Meta pixel takes no URL override (it reads
    // document.location itself), so on a token page nothing loads at all.
    if (isTagFreePath(currentPath())) {
        return;
    }

    const { googleAdsId, metaPixelId } = config();

    if (hasConsent('marketing')) {
        loadGoogleAds(googleAdsId);
        loadMetaPixel(metaPixelId);
    }
}

/**
 * Wire the tags to the stored consent. Safe to call once, at boot.
 *
 * @param {{authenticated?: boolean}} options whether the first page is a signed-in session
 */
export function initTracking({ authenticated: signedIn = false } = {}) {
    if (typeof window === 'undefined') {
        return;
    }

    authenticated = signedIn;
    bootedAuthenticated = signedIn;

    applyConsent();

    onConsentChange(({ consent, previous }) => {
        const wasGranted = previous?.marketing === true;

        if (!consent.marketing && wasGranted && (googleLoaded || metaLoaded)) {
            // Withdrawal has to actually stop the tracking, and a loaded pixel
            // cannot be un-loaded. Drop what it set and start the page clean.
            clearTrackerCookies();
            window.location.reload();
            return;
        }

        applyConsent();
    });
}

/**
 * Follow the session across Inertia visits. Signing in is an XHR visit, so a
 * tag loaded on a public page would otherwise stay loaded in the backoffice;
 * a full reload is the only way to unload it (the server no longer publishes
 * the IDs to a signed-in session).
 */
export function setTrackingAuthenticated(signedIn) {
    if (typeof window === 'undefined') {
        return;
    }

    // LF-100874 — an Inertia visit from a tagged page (a simulator) onto a
    // token page keeps the loaded tags, and the pixel follows history changes
    // on its own. Only a full load unloads them, and the server publishes no
    // IDs for that page.
    if ((googleLoaded || metaLoaded) && isTagFreePath(currentPath())) {
        window.location.reload();

        return;
    }

    const signedInNow = signedIn && !authenticated;
    const signedOutNow = ! signedIn && authenticated;
    authenticated = signedIn;

    if (signedInNow && (googleLoaded || metaLoaded)) {
        window.location.reload();

        return;
    }

    // Signing out is an XHR visit too, so the page keeps whatever the server
    // published on the last full load. If that load was signed in, there are no
    // IDs on the page and consent stays inert until someone presses F5 — while
    // a visitor who signed in and out without a reload still has the guest IDs
    // and gets the tags straight back. Same consent, two behaviours, decided by
    // whether the tags happened to be loaded at login. One request settles it.
    if (signedOutNow && bootedAuthenticated && hasConsent('marketing')) {
        window.location.reload();

        return;
    }

    applyConsent();
}
