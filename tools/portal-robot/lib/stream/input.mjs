// LF-1560 (fatia 2) — the client's input events, translated to CDP Input.*
// commands for the session tab. A pure function: no I/O, no logging.
//
// THE RULE: an input message is forwarded and forgotten. Nothing in this file
// (or its callers) keeps, logs, counts by key, or echoes the content of a
// message — what the client types on the login page is their NIF, password
// and 2FA code. Callers may only count how many messages arrived.
//
// Wire format (JSON, one object per WebSocket text message, ≤ 2 KB):
//   {t:'m', a:'move'|'down'|'up', x, y, b?:'left'|'middle'|'right', c?:1..3}  mouse, x/y normalised 0..1
//   {t:'w', x, y, dx, dy}                                                       wheel
//   {t:'k', a:'down'|'up', k:<special key>, s?:bool(shift)}                    special keys only
//   {t:'x', s:<text>}                                                           typed / pasted text (≤ 256 chars)
// Anything else is dropped.

export const VIEWPORT = Object.freeze({ width: 1280, height: 800 });
export const MAX_MESSAGE_BYTES = 2048;
export const MAX_TEXT = 256;

const SPECIAL = Object.freeze({
    Backspace: 8,
    Tab: 9,
    Enter: 13,
    Escape: 27,
    PageUp: 33,
    PageDown: 34,
    End: 35,
    Home: 36,
    ArrowLeft: 37,
    ArrowUp: 38,
    ArrowRight: 39,
    ArrowDown: 40,
    Delete: 46,
});

const BUTTONS = new Set(['left', 'middle', 'right']);

const num01 = (v) => typeof v === 'number' && Number.isFinite(v) && v >= 0 && v <= 1;
const clampDelta = (v) => (typeof v === 'number' && Number.isFinite(v) ? Math.max(-2000, Math.min(2000, v)) : 0);

/**
 * @param {unknown} msg the parsed message
 * @param {{width:number,height:number}} [viewport]
 * @returns {Array<[string, object]>|null} CDP commands, or null when dropped
 */
export function toCdp(msg, viewport = VIEWPORT) {
    if (!msg || typeof msg !== 'object' || Array.isArray(msg)) return null;
    const px = (v, size) => Math.round(v * (size - 1));

    switch (msg.t) {
        case 'm': {
            if (!num01(msg.x) || !num01(msg.y)) return null;
            const type = { move: 'mouseMoved', down: 'mousePressed', up: 'mouseReleased' }[msg.a];
            if (!type) return null;
            const button = type === 'mouseMoved' ? 'none' : BUTTONS.has(msg.b) ? msg.b : 'left';
            const clickCount = type === 'mouseMoved' ? 0 : Number.isInteger(msg.c) && msg.c >= 1 && msg.c <= 3 ? msg.c : 1;
            return [['Input.dispatchMouseEvent', { type, x: px(msg.x, viewport.width), y: px(msg.y, viewport.height), button, clickCount }]];
        }
        case 'w': {
            if (!num01(msg.x) || !num01(msg.y)) return null;
            return [
                [
                    'Input.dispatchMouseEvent',
                    { type: 'mouseWheel', x: px(msg.x, viewport.width), y: px(msg.y, viewport.height), deltaX: clampDelta(msg.dx), deltaY: clampDelta(msg.dy) },
                ],
            ];
        }
        case 'k': {
            const vk = Object.prototype.hasOwnProperty.call(SPECIAL, msg.k) ? SPECIAL[msg.k] : null;
            if (vk === null || (msg.a !== 'down' && msg.a !== 'up')) return null;
            const modifiers = msg.s === true ? 8 : 0; // Shift (Shift+Tab)
            const base = { key: msg.k, code: msg.k, windowsVirtualKeyCode: vk, nativeVirtualKeyCode: vk, modifiers };
            if (msg.a === 'up') return [['Input.dispatchKeyEvent', { type: 'keyUp', ...base }]];
            // Enter needs its text to submit a form; the others are raw keys.
            return msg.k === 'Enter'
                ? [['Input.dispatchKeyEvent', { type: 'keyDown', ...base, text: '\r', unmodifiedText: '\r' }]]
                : [['Input.dispatchKeyEvent', { type: 'rawKeyDown', ...base }]];
        }
        case 'x': {
            if (typeof msg.s !== 'string' || msg.s.length === 0 || msg.s.length > MAX_TEXT) return null;
            // printable text only: control characters go through 'k'
            if (/[\u0000-\u001f\u007f]/.test(msg.s)) return null;
            const cmds = [];
            for (const ch of msg.s) {
                // a real key press per character, so pages that listen to
                // keydown/keypress (NIF masks) see what they would see
                cmds.push(['Input.dispatchKeyEvent', { type: 'keyDown', key: ch, text: ch, unmodifiedText: ch }]);
                cmds.push(['Input.dispatchKeyEvent', { type: 'keyUp', key: ch }]);
            }
            return cmds;
        }
        default:
            return null;
    }
}

/** Parse one WebSocket text frame; null for anything malformed or too big. */
export function parseMessage(data) {
    const s = typeof data === 'string' ? data : Buffer.isBuffer(data) ? data.toString('utf8') : null;
    if (s === null || Buffer.byteLength(s) > MAX_MESSAGE_BYTES) return null;
    try {
        return JSON.parse(s);
    } catch {
        return null;
    }
}
