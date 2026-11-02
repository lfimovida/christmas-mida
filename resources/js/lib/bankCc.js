// LF-1100 — the per-process CC of a bank, as the GC types it. Same split as
// App\Support\BankProcessCc::parse(): comma, semicolon, space or newline; the
// server validates and de-duplicates, this only decides whether anything
// changed (so a blur without edits does not hit the server).
export const splitCcInput = (raw) =>
    String(raw ?? '')
        .split(/[\s,;]+/u)
        .map((e) => e.trim())
        .filter(Boolean);

export const normaliseCcInput = (raw) => {
    const seen = new Set();
    return splitCcInput(raw)
        .map((e) => e.toLowerCase())
        .filter((e) => (seen.has(e) ? false : (seen.add(e), true)))
        .join(',');
};
