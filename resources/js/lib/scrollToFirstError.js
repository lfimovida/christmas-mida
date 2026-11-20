// LF-100787 — after a refused submit, bring the first field in error into view.
// On a phone the form is one long column: the «Cargo» error sits at the top and
// «Submeter» at the bottom, so without this the person sees nothing happen.
//
// The first match in page order wins: an input marked aria-invalid (TextInput
// and friends set it) or an InputError message (aria-live="polite"), for fields
// that mark only the message (role pickers, checkbox groups).
export const ERROR_SELECTOR = '[aria-invalid="true"], p[aria-live="polite"]';

const FOCUSABLE = 'input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled]), button:not([disabled])';

/** The element to show and the one to focus (null when nothing fits). */
export function firstErrorTarget(root) {
    const hit = root?.querySelector?.(ERROR_SELECTOR);
    if (!hit) return null;
    if (hit.matches?.(FOCUSABLE)) return { show: hit, focus: hit };
    // A message: the control that cites it (TextInput puts the message in the
    // label row, before the input and outside its block)…
    const id = hit.id ? (globalThis.CSS?.escape ? CSS.escape(hit.id) : hit.id.replace(/["\\]/g, "\\$&")) : "";
    const described = id ? root.querySelector(`[aria-describedby~="${id}"]`) : null;
    if (described?.matches?.(FOCUSABLE)) return { show: hit, focus: described };
    // …else the first control of the nearest enclosing block that has one
    // (role pickers: the message sits above the options), never past `root`.
    for (let block = hit.parentElement, depth = 0; block && depth < 3; block = block.parentElement, depth++) {
        const control = block.querySelector?.(FOCUSABLE);
        if (control) return { show: hit, focus: control };
        if (block === root) break;
    }
    return { show: hit, focus: null };
}

/**
 * The errors render after Inertia's onError, and React may commit them a frame
 * or two later (seen on DEV: one frame was not always enough). So: skip one
 * frame, then look on each frame, up to `maxFrames`, and act on the first
 * frame that has an error. Smooth scroll unless the person asked for reduced
 * motion.
 */
export function scrollToFirstError(root, win = typeof window !== "undefined" ? window : null, maxFrames = 10) {
    scrollWhenFirst(root, () => true, win, maxFrames);
}

/**
 * LF-1773 — the same, but only when the first error in page order sits inside
 * `container`: a form that does not scroll to its first error elsewhere can
 * still bring one late, far-down question into view without changing what it
 * does for the fields above it.
 */
export function scrollToErrorIfFirstIn(root, container, win = typeof window !== "undefined" ? window : null, maxFrames = 10) {
    if (!container) return;
    scrollWhenFirst(root, (target) => isInside(target.show, container), win, maxFrames);
}

function isInside(node, container) {
    for (let n = node; n; n = n.parentElement) {
        if (n === container) return true;
    }
    return false;
}

function scrollWhenFirst(root, accept, win, maxFrames) {
    if (!win || !root) return;
    const attempt = (left) => {
        const target = firstErrorTarget(root);
        if (!target) {
            if (left > 0) win.requestAnimationFrame(() => attempt(left - 1));
            return;
        }
        if (!accept(target)) return;
        const reduce = win.matchMedia?.("(prefers-reduced-motion: reduce)")?.matches;
        target.show.scrollIntoView?.({ block: "center", behavior: reduce ? "auto" : "smooth" });
        target.focus?.focus?.({ preventScroll: true });
    };
    win.requestAnimationFrame(() => win.requestAnimationFrame(() => attempt(maxFrames)));
}
