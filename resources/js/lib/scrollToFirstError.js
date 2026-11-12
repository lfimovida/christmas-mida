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
    // A message: focus the first control of the same field (its parent block).
    const field = hit.parentElement;
    return { show: hit, focus: field?.querySelector?.(FOCUSABLE) ?? null };
}

/**
 * Wait one frame (the errors render after Inertia's onError), then scroll and
 * focus. Smooth only when the person has not asked for reduced motion.
 */
export function scrollToFirstError(root, win = typeof window !== "undefined" ? window : null) {
    if (!win || !root) return;
    win.requestAnimationFrame(() => {
        const target = firstErrorTarget(root);
        if (!target) return;
        const reduce = win.matchMedia?.("(prefers-reduced-motion: reduce)")?.matches;
        target.show.scrollIntoView?.({ block: "center", behavior: reduce ? "auto" : "smooth" });
        target.focus?.focus?.({ preventScroll: true });
    });
}
