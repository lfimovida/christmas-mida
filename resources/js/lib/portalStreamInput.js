// LF-1560 (fatia 2) — what the client's page sends to the stream service
// while they log in on the portal shown in the canvas. The wire format is the
// one tools/portal-robot/lib/stream/input.mjs accepts; anything else is
// dropped there.
//
// These helpers only BUILD messages. Nothing on this page logs, stores or
// sends a keystroke anywhere but the WebSocket to the stream service — not
// to the platform, not to the console, not to analytics.

export const SPECIAL_KEYS = new Set([
    'Backspace', 'Tab', 'Enter', 'Escape', 'PageUp', 'PageDown', 'End', 'Home',
    'ArrowLeft', 'ArrowUp', 'ArrowRight', 'ArrowDown', 'Delete',
]);

export const MAX_TEXT = 256;

const clamp01 = (v) => Math.min(1, Math.max(0, v));

/** Pointer position inside the canvas, normalised to 0..1. */
export function normalisePoint(clientX, clientY, rect) {
    if (!rect || !rect.width || !rect.height) return null;
    return { x: clamp01((clientX - rect.left) / rect.width), y: clamp01((clientY - rect.top) / rect.height) };
}

const BUTTONS = { 0: 'left', 1: 'middle', 2: 'right' };

export function mouseMessage(action, point, button = 0, clickCount = 1) {
    if (!point) return null;
    const msg = { t: 'm', a: action, x: point.x, y: point.y };
    if (action !== 'move') {
        msg.b = BUTTONS[button] || 'left';
        msg.c = Math.min(3, Math.max(1, clickCount || 1));
    }
    return msg;
}

export function wheelMessage(point, deltaX, deltaY) {
    if (!point) return null;
    return { t: 'w', x: point.x, y: point.y, dx: Math.round(deltaX), dy: Math.round(deltaY) };
}

/** A special key (down/up), or null for keys that arrive as text instead. */
export function keyMessage(action, key, shiftKey = false) {
    if (!SPECIAL_KEYS.has(key)) return null;
    const msg = { t: 'k', a: action, k: key };
    if (shiftKey && key === 'Tab') msg.s = true;
    return msg;
}

/** Typed or pasted text, split into frames the service accepts; control characters removed. */
export function textMessages(text) {
    const clean = String(text || '').replace(/[\u0000-\u001f\u007f]/g, '');
    const chars = Array.from(clean);
    const out = [];
    for (let i = 0; i < chars.length; i += MAX_TEXT) {
        out.push({ t: 'x', s: chars.slice(i, i + MAX_TEXT).join('') });
    }
    return out;
}
