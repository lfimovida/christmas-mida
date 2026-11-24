/**
 * References of the server-rendered action blocks in an answer
 * (MidaWriteGate::block: «**Ação por confirmar (M-XXXX): …**»).
 */
export function actionReferences(content) {
    const refs = [];
    for (const m of String(content ?? "").matchAll(/\*\*Ação por confirmar \((M-[A-Z0-9]{4})\):/g)) {
        if (!refs.includes(m[1])) refs.push(m[1]);
    }
    return refs;
}

/**
 * LF-100947 — the references a «Confirmar» button may be drawn for: only an
 * answer the server persisted (numeric id). A bubble the widget builds itself
 * (the browser task's result, `b-…`, with text from external sites) or an
 * error bubble never gets a button, whatever its text imitates.
 */
export function confirmableReferences(message) {
    if (message?.role !== "assistant" || !Number.isInteger(message?.id)) return [];
    return actionReferences(message.content);
}

/** The numeric id of the last assistant answer on screen, or null (an error bubble, a live stream). */
export function lastShownAnswerId(messages) {
    for (let i = (messages?.length ?? 0) - 1; i >= 0; i--) {
        if (messages[i].role === "assistant") return Number.isInteger(messages[i].id) ? messages[i].id : null;
    }
    return null;
}

/**
 * LF-1953 part 3 — an answer's «Confirmar» buttons stay while nobody has spoken or
 * typed since: by voice Mida's spoken reply lands AFTER the preview block, so «the
 * last bubble» would hide them at once. A new turn of the person hides them (the
 * server still checks the reference, its expiry and that the block is visible).
 */
export function confirmableAt(messages, index) {
    const m = messages?.[index];
    if (!m || m.role !== "assistant") return false;
    for (let i = index + 1; i < messages.length; i++) {
        if (messages[i].role !== "assistant") return false;
    }
    return true;
}
