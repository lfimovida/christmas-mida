/** Only root-relative, same-origin destinations from the server are accepted. */
export function navigationUrl(action, origin) {
    if (!action || typeof action.url !== 'string' || !action.url.startsWith('/') || action.url.startsWith('//') || /[\\\x00-\x20]/.test(action.url)) return null;
    try {
        const url = new URL(action.url, origin);
        return url.origin === origin ? url.pathname + url.search + url.hash : null;
    } catch {
        return null;
    }
}
