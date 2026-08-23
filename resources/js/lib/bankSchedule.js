// Pure helpers for the "Comunicação com os Bancos" scheduled-send card.
// Extracted from BanksCommunicationCard so the reactivity logic (LF-100109) can
// be unit-tested without a browser. No React, no JSX — plain functions.

// Parse a server "YYYY-MM-DD HH:MM:SS" timestamp as LOCAL time (matching how the
// card slices the string for display). Returns epoch ms, or NaN when the value
// is not a parseable timestamp.
export function parseScheduledAt(value) {
    if (!value || typeof value !== 'string') return NaN;
    const m = value.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?/);
    if (!m) return NaN;
    const [, y, mo, d, h, mi, s] = m;
    return new Date(+y, +mo - 1, +d, +h, +mi, s ? +s : 0).getTime();
}

// LF-100109: the "agendado para X às Y" card must clear on its own once the send
// fires — before this it only left with an F5. A scheduled send is still "coming"
// only while it is pending AND its time is in the future; once its moment passes
// it has fired (or is about to), so it stops being shown. Returns the soonest
// still-future pending send, or null.
export function nextPendingScheduledSend(sends, nowMs) {
    const future = (sends || [])
        .filter((s) => s && s.status === 'pending')
        .map((s) => ({ send: s, at: parseScheduledAt(s.scheduled_at) }))
        .filter((x) => Number.isFinite(x.at) && x.at > nowMs)
        .sort((a, b) => a.at - b.at);
    return future.length ? future[0].send : null;
}
