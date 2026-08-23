// Pure helpers for the "Comunicação com os Bancos" scheduled-send card.
// Extracted from BanksCommunicationCard so the reactivity logic (LF-100109) can
// be unit-tested without a browser. No React, no JSX — plain functions.

// The server stores/schedules bank sends in Europe/Lisbon wall-clock (the cron
// runs in that zone). A GC on a non-Lisbon clock must NOT read the timestamp as
// their own local time, or the "agendado para X às Y" card would flip an hour
// early or late. So we resolve the wall-clock components in Europe/Lisbon.
const SCHEDULE_TZ = 'Europe/Lisbon';

// Offset (ms) of the given UTC instant in `tz`: how far tz wall-clock is ahead
// of UTC at that moment (handles WET/WEST DST for Lisbon).
function zoneOffsetMs(utcMs, tz) {
    const dtf = new Intl.DateTimeFormat('en-US', {
        timeZone: tz,
        hourCycle: 'h23',
        year: 'numeric', month: '2-digit', day: '2-digit',
        hour: '2-digit', minute: '2-digit', second: '2-digit',
    });
    const p = {};
    for (const part of dtf.formatToParts(new Date(utcMs))) p[part.type] = part.value;
    const asIfUTC = Date.UTC(+p.year, +p.month - 1, +p.day, +p.hour, +p.minute, +p.second);
    return asIfUTC - utcMs;
}

// Parse a server "YYYY-MM-DD HH:MM:SS" timestamp as Europe/Lisbon wall-clock and
// return epoch ms. NaN when the value is not a parseable timestamp. Falls back to
// browser-local parsing only if Intl time-zone support is missing.
export function parseScheduledAt(value) {
    if (!value || typeof value !== 'string') return NaN;
    const m = value.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?/);
    if (!m) return NaN;
    const [, y, mo, d, h, mi, s] = m;
    const naiveUTC = Date.UTC(+y, +mo - 1, +d, +h, +mi, s ? +s : 0);
    try {
        // One correction pass: subtract the zone offset at the naive instant.
        // Accurate except within the ~1h DST transition, which no bank send hits.
        return naiveUTC - zoneOffsetMs(naiveUTC, SCHEDULE_TZ);
    } catch {
        return new Date(+y, +mo - 1, +d, +h, +mi, s ? +s : 0).getTime();
    }
}

// LF-100109: the soonest still-pending scheduled send, or null. Visibility is
// driven by the SERVER's status ('pending'), never by the wall clock — a send
// whose moment has passed stays visible (with "a ser enviado…" copy) until the
// server reports it is no longer pending. This is deliberate: PROD does not run
// the every-minute scheduler, so hiding a send at its due time would turn a real
// "still queued" state into a silent lie.
export function nextPendingSend(sends) {
    const pend = (sends || [])
        .filter((s) => s && s.status === 'pending')
        .map((s) => ({ send: s, at: parseScheduledAt(s.scheduled_at) }))
        .filter((x) => Number.isFinite(x.at))
        .sort((a, b) => a.at - b.at);
    return pend.length ? pend[0].send : null;
}

// Whether a send's scheduled moment has passed — drives the copy switch from
// "agendado para…" to "a ser enviado…". Does NOT hide the card.
export function isSendDue(send, nowMs) {
    const at = parseScheduledAt(send && send.scheduled_at);
    return Number.isFinite(at) && at <= nowMs;
}
