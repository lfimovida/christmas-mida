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

/** The numeric id of the last assistant answer on screen, or null (an error bubble, a live stream). */
export function lastShownAnswerId(messages) {
    for (let i = (messages?.length ?? 0) - 1; i >= 0; i--) {
        if (messages[i].role === "assistant") return Number.isInteger(messages[i].id) ? messages[i].id : null;
    }
    return null;
}
