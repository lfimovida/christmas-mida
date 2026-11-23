import { useCallback, useEffect, useRef, useState } from "react";
import * as DialogPrimitive from "@radix-ui/react-dialog";

/**
 * The platform's replacement for window.confirm / window.prompt, drawn like
 * the inline modals of the credit process detail (black/50 backdrop, white
 * rounded-xl card, «Cancelar» outline + one action button). Radix gives the
 * focus trap, Escape and the dialog role; the look is ours.
 *
 * Usage:
 *   const [ask, askDialog] = useAskDialog();
 *   if (!(await ask({ title: "Remover?", confirmLabel: "Remover", tone: "danger" }))) return;
 *   const reason = await ask({ title: "Recusar?", input: { label: "Porquê?", required: true } });
 *   ...
 *   return <>{askDialog}...</>;
 *
 * Without `input` it resolves true/false; with `input` it resolves the text
 * typed (trimmed, possibly "") or null when cancelled — the same contract as
 * window.confirm / window.prompt, so callers keep their early returns.
 * `input.single: true` draws a one-line numeric-keyboard field (e.g. a NIF)
 * instead of the textarea; Enter submits it.
 */
export function useAskDialog() {
    const [request, setRequest] = useState(null);

    const ask = useCallback((options) => new Promise((resolve) => setRequest({ ...options, resolve })), []);

    const close = (value) => {
        request?.resolve(value);
        setRequest(null);
    };

    const element = request ? (
        <AskDialog
            {...request}
            onCancel={() => close(request.input ? null : false)}
            onConfirm={(value) => close(request.input ? value : true)}
        />
    ) : null;

    return [ask, element];
}

// LF-101105 — the dark ring of the page's own buttons (Components/ui/button), also on the field below: the gold one was 1.8:1 on white.
const focusRing = "focus:outline-none focus-visible:ring-2 focus-visible:ring-neutral-800 focus-visible:ring-offset-2";

export const dialogButtonClass = {
    cancel: `px-4 py-2 rounded-lg border border-neutral-200 text-neutral-800 text-sm font-semibold hover:bg-neutral-50 disabled:opacity-50 ${focusRing}`,
    default: `px-4 py-2 rounded-lg border border-transparent bg-accent text-black text-sm font-semibold hover:bg-accent/90 disabled:opacity-50 ${focusRing}`,
    danger: `px-4 py-2 rounded-lg border border-transparent bg-red-600 text-white text-sm font-semibold hover:bg-red-700 disabled:opacity-50 ${focusRing}`,
};

// LF-101105 — the opener of the dialog that has just closed, while its focus
// return (Radix runs it in a setTimeout after the unmount) is still pending.
// A chained question — a second ask() right after the first resolves — opens
// in that gap with the focus on <body>: it takes this opener over, so the
// focus ends where the first question started. Cleared by that return, so a
// dialog opened later never inherits an older dialog's opener.
let closingOpener = null;

const canTakeFocus = (element) => !!element && element !== document.body && element.isConnected && !element.disabled;

/**
 * The modal shell shared by the confirmation above and by dialogs that need
 * their own fields (e.g. registering an offer). Closing by the backdrop or
 * Escape counts as «Cancelar».
 *
 * On close the focus goes back to the element that had it when the dialog
 * opened, if it is still on the page and enabled and nothing else took the
 * focus meanwhile; otherwise it is left alone. Radix only returns it to a
 * Dialog.Trigger, and these dialogs have none. A caller that moves the focus
 * after the answer does it once the dialog has gone (an effect): a focus()
 * while the dialog is still mounted is pulled back into it by its focus trap.
 */
export function DialogShell({ title, description, onCancel, children, footer, wide = false }) {
    // Read once, on the first render: by the first effect Radix has moved the focus inside.
    const [opener] = useState(() => {
        if (typeof document === "undefined") return null;
        const active = document.activeElement;
        return active && active !== document.body ? active : closingOpener?.element ?? null;
    });
    const handover = useRef(null);

    useEffect(() => {
        // A chained question took the closing dialog's opener: that dialog no longer returns it.
        if (opener && closingOpener?.element === opener) closingOpener = null;
        return () => {
            handover.current = opener ? { element: opener } : null;
            closingOpener = handover.current;
        };
    }, [opener]);

    const returnFocus = (event) => {
        event.preventDefault();
        // Taken over by a chained question (or nothing to return): leave the focus alone.
        if (!handover.current || closingOpener !== handover.current) return;
        closingOpener = null;
        // Only a lost focus comes back: what the caller focused after the answer keeps it.
        const active = document.activeElement;
        if (active && active !== document.body) return;
        if (canTakeFocus(opener)) opener.focus();
    };

    return (
        <DialogPrimitive.Root open onOpenChange={(open) => { if (!open) onCancel(); }}>
            <DialogPrimitive.Portal>
                <DialogPrimitive.Overlay className="fixed inset-0 z-50 bg-black/50" />
                <DialogPrimitive.Content
                    onCloseAutoFocus={returnFocus}
                    // Without a description the title says it all: no aria-describedby.
                    {...(description ? {} : { "aria-describedby": undefined })}
                    className={`fixed left-1/2 top-1/2 z-50 -translate-x-1/2 -translate-y-1/2 w-[calc(100%-2rem)] ${wide ? "max-w-2xl" : "max-w-lg"} max-h-[calc(100dvh-2rem)] overflow-y-auto bg-white rounded-2xl p-6 sm:p-8 shadow-sm focus:outline-none`}
                >
                    <DialogPrimitive.Title className="text-lg font-bold text-neutral-900 mb-2">{title}</DialogPrimitive.Title>
                    {description && (
                        <DialogPrimitive.Description asChild>
                            <div className="text-sm text-neutral-700 mb-4 whitespace-pre-line">{description}</div>
                        </DialogPrimitive.Description>
                    )}
                    {children}
                    <div className="flex flex-col-reverse sm:flex-row sm:justify-end gap-2 mt-4">{footer}</div>
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}

function AskDialog({ title, message, warning, confirmLabel = "Confirmar", cancelLabel = "Cancelar", tone = "default", input, onCancel, onConfirm }) {
    const [value, setValue] = useState(input?.initial ?? "");
    const fieldRef = useRef(null);

    useEffect(() => {
        if (input) fieldRef.current?.focus();
    }, [input]);

    const trimmed = value.trim();
    const minLength = input?.required ? (input.minLength ?? 1) : 0;
    const ready = !input || trimmed.length >= minLength;

    const submit = (e) => {
        e?.preventDefault();
        if (ready) onConfirm(trimmed);
    };

    return (
        <DialogShell
            title={title}
            description={message}
            onCancel={onCancel}
            footer={(
                <>
                    <button type="button" onClick={onCancel} className={dialogButtonClass.cancel}>{cancelLabel}</button>
                    <button type="button" onClick={submit} disabled={!ready} className={dialogButtonClass[tone] || dialogButtonClass.default}>{confirmLabel}</button>
                </>
            )}
        >
            {warning && (
                <p className="text-sm font-semibold text-amber-900 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2 mb-4 whitespace-pre-line">{warning}</p>
            )}
            {input && (
                <form onSubmit={submit}>
                    <label className="block text-sm font-semibold text-neutral-900 mb-1" htmlFor="ask-dialog-field">
                        {input.label}
                        {!input.required && <span className="font-normal text-neutral-600"> (opcional)</span>}
                    </label>
                    {input.single ? (
                        <input
                            id="ask-dialog-field"
                            ref={fieldRef}
                            type="text"
                            inputMode="numeric"
                            autoComplete="off"
                            aria-required={input.required ? "true" : undefined}
                            maxLength={input.maxLength ?? 2000}
                            value={value}
                            onChange={(e) => setValue(e.target.value)}
                            placeholder={input.placeholder || ""}
                            aria-describedby={input.hint ? "ask-dialog-field-hint" : undefined}
                            className="w-full rounded-lg border border-neutral-200 px-3 py-2 text-base focus:border-neutral-800 focus:ring-2 focus:ring-neutral-800"
                        />
                    ) : (
                        <textarea
                            id="ask-dialog-field"
                            ref={fieldRef}
                            rows={input.rows ?? 3}
                            maxLength={input.maxLength ?? 2000}
                            value={value}
                            onChange={(e) => setValue(e.target.value)}
                            placeholder={input.placeholder || ""}
                            className="w-full rounded-lg border border-neutral-200 px-3 py-2 text-sm focus:border-neutral-800 focus:ring-2 focus:ring-neutral-800"
                        />
                    )}
                    {input.hint && <p id="ask-dialog-field-hint" className="text-xs text-neutral-600 mt-1">{input.hint}</p>}
                </form>
            )}
        </DialogShell>
    );
}
