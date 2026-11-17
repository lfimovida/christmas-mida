/**
 * Should a link in a Mida answer open in a new tab?
 *
 * Only links that leave the application. Mida is told by its own system prompt to emit
 * internal links such as `/processos/detalhe/123`; forcing those to `target="_blank"`
 * takes the user out of Inertia and makes the app do a full page load — a new tab, a lost
 * scroll position, and a fresh boot of the SPA, for a link to a page they are already in.
 *
 * External official sources (DRE, IMPIC, ASF, Banco de Portugal) are the ones that should
 * open isolated, with rel="noopener noreferrer".
 */
export function opensInNewTab(href) {
    if (typeof href !== "string") {
        return false;
    }

    const value = href.trim();

    if (value === "") {
        return false;
    }

    // Protocol-relative (//host/path) leaves the origin just as surely as https://.
    if (value.startsWith("//")) {
        return true;
    }

    // Anything with an explicit http(s) scheme. Relative paths ("/x", "x", "?a=1", "#b")
    // and non-navigational schemes (mailto:, tel:) are left to the browser's own handling.
    return /^https?:\/\//i.test(value);
}

/**
 * LF-100651 — the only image a Mida answer may show: a manual screenshot. Two places hold them,
 * both static files Apache serves off our own origin (no PHP, no redirect, no session-bound
 * content):
 *  - the seeded articles (database/seeders/manual/*.md) cite the repo's own
 *    public/img/manual/{name}.png as `![alt](/img/manual/…)`;
 *  - Admin › Manual uploads to the public disk as /storage/manual/{article id|tmp}/{random}.{ext}
 *    and puts `![alt](APP_URL/storage/manual/…)` in the article body.
 *
 * Anything else is null: other hosts, protocol-relative, other schemes, any other path on
 * this origin (it may need a login, act on a GET, or redirect), %-encoding, backslashes,
 * dot segments, query strings, whitespace or control characters. Raster only (no SVG).
 * The result is rebuilt from the match, never the input. `origin` is the page's own origin
 * (window.location.origin); without it only the relative form passes.
 */
const MANUAL_IMAGE = /^\/storage\/manual\/(\d{1,10}|tmp)\/([A-Za-z0-9]{1,64})\.(png|jpe?g|webp)$/;
const SEEDED_MANUAL_IMAGE = /^\/img\/manual\/([a-z0-9-]{1,120})\.png$/;

export function midaImageSrc(src, origin) {
    if (typeof src !== "string") {
        return null;
    }
    let path = src;
    if (typeof origin === "string" && /^https?:\/\/[A-Za-z0-9.-]+(:\d+)?$/.test(origin) && src.startsWith(`${origin}/`)) {
        path = src.slice(origin.length);
    }
    const upload = MANUAL_IMAGE.exec(path);
    if (upload) {
        return `/storage/manual/${upload[1]}/${upload[2]}.${upload[3]}`;
    }
    const seeded = SEEDED_MANUAL_IMAGE.exec(path);

    return seeded ? `/img/manual/${seeded[1]}.png` : null;
}

/**
 * LF-100882 — the hosts a link in a Mida answer may point to outside the platform: our own
 * public sites and the official sources Mida cites (DRE, IMPIC, ASF, Banco de Portugal).
 * Keep in step with App\Support\MidaLinkPolicy::HOSTS (tests/js/midaAnswerLinks.test.mjs
 * compares the two).
 */
export const MIDA_LINK_HOSTS = [
    "lfimovida.pt", "www.lfimovida.pt",
    "diariodarepublica.pt", "www.diariodarepublica.pt", "files.diariodarepublica.pt", "dre.pt", "www.dre.pt", "data.dre.pt",
    "impic.pt", "www.impic.pt",
    "asf.com.pt", "www.asf.com.pt",
    "bportugal.pt", "www.bportugal.pt", "bpstat.bportugal.pt",
];

/**
 * LF-100882 — the href a link in a Mida answer may keep, or null (the link is shown as text).
 *
 * A Mida answer carries third-party text (client documents, process notes and emails, lead
 * names from the public form, web pages). A planted «[Ver documento](https://fora/?d=<NIF>)»
 * or «mailto:fora@…?body=…» was one click away from sending the data out. Only these pass:
 *  - a path on the platform («/processos/detalhe/1», «#x», «?a=1»), never «//host» or «/\host»;
 *  - an absolute URL on the page's own origin;
 *  - http(s) to a host in MIDA_LINK_HOSTS, with no user, password or port;
 *  - «tel:» with only digits, spaces and «+» (it dials, it carries nothing out).
 * Everything else, including mailto:, javascript:, data: and lookalike hosts, is null.
 */
export function midaLinkHref(href, origin) {
    if (typeof href !== "string") {
        return null;
    }
    const value = href;
    if (/^tel:/i.test(value)) {
        return /^tel:\+?[0-9][0-9 ]{2,19}$/i.test(value) ? value : null;
    }
    if (value === "" || /[\s\u0000-\u001f\u007f\\]/.test(value)) {
        return null;
    }
    if (/^[#?]/.test(value) || (value.startsWith("/") && !value.startsWith("//"))) {
        return value;
    }
    if (!/^https?:\/\//i.test(value)) {
        return null;
    }
    let url;
    try {
        url = new URL(value);
    } catch {
        return null;
    }
    if (url.username !== "" || url.password !== "") {
        return null;
    }
    if (typeof origin === "string" && origin !== "" && url.origin === origin) {
        return url.href;
    }

    return url.port === "" && MIDA_LINK_HOSTS.includes(url.hostname) ? url.href : null;
}
