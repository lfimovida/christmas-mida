// Minimal iCalendar (RFC 5545) reader for meeting invitations: METHOD, VEVENT UID/SEQUENCE/
// RECURRENCE-ID/DTSTART/DTEND/SUMMARY/ORGANIZER/LOCATION/DESCRIPTION, TZID-aware.
// Plus join-link extraction for Zoom, Google Meet, Teams and Webex.

// Outlook/Teams write Windows zone names in TZID. Lisbon itself is "GMT Standard Time" (same rules as London).
const WINDOWS_TZ = {
    'GMT Standard Time': 'Europe/Lisbon',
    'Greenwich Standard Time': 'Atlantic/Reykjavik',
    'UTC': 'UTC',
    'Coordinated Universal Time': 'UTC',
    'W. Europe Standard Time': 'Europe/Berlin',
    'Romance Standard Time': 'Europe/Paris',
    'Central Europe Standard Time': 'Europe/Budapest',
    'Central European Standard Time': 'Europe/Warsaw',
    'Azores Standard Time': 'Atlantic/Azores',
    'Cape Verde Standard Time': 'Atlantic/Cape_Verde',
    'E. South America Standard Time': 'America/Sao_Paulo',
    'Eastern Standard Time': 'America/New_York',
    'Pacific Standard Time': 'America/Los_Angeles',
    'Central Standard Time': 'America/Chicago',
};
export const DEFAULT_TZ = 'Europe/Lisbon';

function validZone(tz) {
    try { new Intl.DateTimeFormat('en-US', { timeZone: tz }); return true; } catch { return false; }
}

export function resolveZone(tzid) {
    if (!tzid) return DEFAULT_TZ;
    const t = tzid.replace(/^"|"$/g, '').replace(/^\/[^/]+\//, ''); // strip quotes and "/mozilla.org/..." prefixes
    if (WINDOWS_TZ[t]) return WINDOWS_TZ[t];
    if (validZone(t)) return t;
    return DEFAULT_TZ;
}

/** Wall-clock time in `tz` → UTC Date (handles DST by iterating on the zone offset). */
export function zonedToUtc(y, mo, d, h, mi, s, tz) {
    const fmt = new Intl.DateTimeFormat('en-US', { timeZone: tz, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' });
    const asUtc = Date.UTC(y, mo - 1, d, h, mi, s);
    let guess = asUtc;
    for (let i = 0; i < 3; i++) {
        const p = Object.fromEntries(fmt.formatToParts(new Date(guess)).map((x) => [x.type, x.value]));
        const shown = Date.UTC(+p.year, +p.month - 1, +p.day, +p.hour, +p.minute, +p.second);
        guess += asUtc - shown;
    }
    return new Date(guess);
}

export function parseIcsDate(value, params = {}) {
    if (!value) return null;
    const m = /^(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})?(Z)?)?$/.exec(value.trim());
    if (!m) return null;
    const [, y, mo, d, h, mi, s, z] = m;
    if (h === undefined) return { date: zonedToUtc(+y, +mo, +d, 0, 0, 0, resolveZone(params.TZID)), allDay: true };
    if (z) return { date: new Date(Date.UTC(+y, +mo - 1, +d, +h, +mi, +(s || 0))), allDay: false };
    return { date: zonedToUtc(+y, +mo, +d, +h, +mi, +(s || 0), resolveZone(params.TZID)), allDay: false, tz: resolveZone(params.TZID) };
}

const unescapeText = (v) => v.replace(/\\n/gi, '\n').replace(/\\([,;\\])/g, '$1');

function parseLine(line) {
    // NAME;PARAM=a;PARAM2="b:c":VALUE  (colon inside quoted params must not split)
    let i = 0, inQ = false;
    for (; i < line.length; i++) {
        const c = line[i];
        if (c === '"') inQ = !inQ;
        else if (c === ':' && !inQ) break;
    }
    const head = line.slice(0, i), value = line.slice(i + 1);
    const [name, ...rawParams] = head.split(/;(?=(?:[^"]*"[^"]*")*[^"]*$)/);
    const params = {};
    for (const p of rawParams) {
        const eq = p.indexOf('=');
        if (eq > 0) params[p.slice(0, eq).toUpperCase()] = p.slice(eq + 1).replace(/^"|"$/g, '');
    }
    return { name: name.toUpperCase(), params, value };
}

/** @returns {{ method: string|null, events: object[] }} */
export function parseIcs(text) {
    const lines = text.replace(/\r\n/g, '\n').replace(/\n[ \t]/g, '').split('\n');
    let method = null;
    const events = [];
    let cur = null;
    for (const line of lines) {
        if (!line) continue;
        const { name, params, value } = parseLine(line);
        if (name === 'METHOD' && !cur) method = value.trim().toUpperCase();
        else if (name === 'BEGIN' && value.trim() === 'VEVENT') cur = {};
        else if (name === 'END' && value.trim() === 'VEVENT') { if (cur) events.push(cur); cur = null; }
        else if (cur) {
            switch (name) {
                case 'UID': cur.uid = value.trim(); break;
                case 'SEQUENCE': cur.sequence = parseInt(value, 10) || 0; break;
                case 'RECURRENCE-ID': cur.recurrenceId = value.trim(); break;
                case 'RRULE': cur.rrule = value.trim(); break;
                case 'STATUS': cur.status = value.trim().toUpperCase(); break;
                case 'SUMMARY': cur.summary = unescapeText(value); break;
                case 'LOCATION': cur.location = unescapeText(value); break;
                case 'DESCRIPTION': cur.description = unescapeText(value); break;
                case 'URL': cur.url = value.trim(); break;
                case 'DTSTART': cur.start = parseIcsDate(value, params); break;
                case 'DTEND': cur.end = parseIcsDate(value, params); break;
                case 'ORGANIZER': cur.organizer = { email: value.replace(/^mailto:/i, '').trim().toLowerCase(), name: params.CN || null }; break;
                default:
                    if (name.startsWith('X-') && /^https?:\/\//.test(value)) (cur.xUrls ||= []).push(value.trim());
            }
        }
    }
    return { method, events };
}

const LINK_PATTERNS = [
    ['zoom', /https:\/\/(?:[\w-]+\.)*zoom\.us\/(?:j|w|my|s)\/[^\s"'<>)\]]+/i],
    ['google_meet', /https:\/\/meet\.google\.com\/[a-z]{3}-[a-z]{4}-[a-z]{3}(?:\?[^\s"'<>)\]]*)?/i],
    ['teams', /https:\/\/teams\.(?:microsoft|live)\.com\/(?:l\/meetup-join|meet)\/[^\s"'<>)\]]+/i],
    ['webex', /https:\/\/[\w-]+\.webex\.com\/(?:meet|join|[\w-]+\/j\.php|wbxmjs\/joinservice)[^\s"'<>)\]]*/i],
];

/** First meeting join link in `text` (HTML entities decoded, trailing punctuation trimmed). */
export function findJoinLink(text) {
    if (!text) return null;
    const t = text.replace(/&amp;/g, '&').replace(/&#x3D;|&#61;/g, '=').replace(/=\r?\n/g, '');
    for (const [platform, re] of LINK_PATTERNS) {
        const m = re.exec(t);
        if (m) return { platform, url: m[0].replace(/[.,;:!?]+$/, '') };
    }
    return null;
}

/** Allowlist entries: exact address or "*@domain". */
export function allowed(email, list) {
    if (!email) return false;
    const e = email.toLowerCase().trim();
    return list.some((p) => {
        const q = p.toLowerCase().trim();
        return q.startsWith('*@') ? e.endsWith(q.slice(1)) : e === q;
    });
}
