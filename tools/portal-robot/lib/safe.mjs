// LF-1560 — what the robot is allowed to say about what it saw.
//
// Logs carry doc ids, statuses and URL paths WITHOUT query strings, nothing
// else: never page text, NIFs, names or field values. Long digit runs inside a
// path (declaration ids, predioId, the NIF some portals put in a path) are
// masked too, so a path can never carry an identifier.
import crypto from 'node:crypto';

export const STATUSES = Object.freeze(['ok', 'login_required', 'not_available', 'unexpected_screen', 'error', 'identity_mismatch', 'identity_unknown']);

/** host + path of a URL, no query, no fragment, digit runs of 5+ masked. */
export function safePath(url) {
    try {
        const u = new URL(String(url));
        return `${u.host}${u.pathname}`.replace(/\d{5,}/g, '<n>');
    } catch {
        return '<invalid-url>';
    }
}

/**
 * The robot's only logger. `fields` is filtered to an allowlist so a caller
 * cannot slip page content in by accident.
 */
export function makeLogger(sink = (line) => process.stderr.write(line + '\n')) {
    const ALLOWED = new Set(['doc', 'status', 'step', 'path', 'part', 'count', 'reason', 'rows', 'links', 'matches', 'sid', 'phase']);
    return (event, fields = {}) => {
        const out = { t: new Date().toISOString(), event };
        for (const [k, v] of Object.entries(fields)) {
            if (!ALLOWED.has(k) || v === undefined) continue;
            out[k] = k === 'path' ? safePath(v) : (typeof v === 'number' ? v : String(v).slice(0, 80));
        }
        sink(JSON.stringify(out));
    };
}

/** Error messages from Playwright can quote selectors and page text: keep only the class of failure. */
export function safeErrorNote(err) {
    const name = err && err.name ? String(err.name) : 'Error';
    if (name === 'TimeoutError' || /timeout/i.test(String(err && err.message))) return 'timeout';
    if (/Target (page|closed)|has been closed/i.test(String(err && err.message))) return 'page_closed';
    return name.replace(/[^A-Za-z]/g, '').slice(0, 40) || 'error';
}

export function isPdf(buf) {
    return Buffer.isBuffer(buf) && buf.length >= 5 && buf.subarray(0, 5).toString('latin1') === '%PDF-';
}

export function sha256(buf) {
    return crypto.createHash('sha256').update(buf).digest('hex');
}

/**
 * Page count without a PDF library: the number of /Type /Page objects
 * (not /Pages). Good enough for a manifest hint; null when none are visible
 * (compressed object streams).
 */
export function countPages(buf) {
    const n = (buf.toString('latin1').match(/\/Type\s*\/Page(?![a-zA-Z])/g) || []).length;
    return n > 0 ? n : null;
}
