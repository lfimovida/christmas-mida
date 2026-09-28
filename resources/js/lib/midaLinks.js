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
