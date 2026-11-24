import { useEffect, useRef } from "react";
import { Button } from "@/Components/ui/button";

/**
 * LF-1773 (19/11) — the client chose «Não» for both email and WhatsApp: before
 * anything is saved, say what will happen (the proposal is cancelled, or —
 * with a policy or a final status — the client only stops getting the
 * notices) and let them choose. The page passes the sentence and the confirm
 * label in its register; the server refuses both «Não» without the
 * confirmation with the same sentence. Focus starts on «Escolher uma forma de
 * contacto», the safe choice.
 *
 * LF-101116: when the answer cancels the proposal, the holder's NIF is asked
 * here too (as the RGPD refusal): the server refuses the cancellation without it.
 * LF-101108: Enter in that field is this warning's confirmation — never an implicit
 * submission of the form around it (the insurance RGPD answer form, while pending).
 */
export default function RefuseAllWarning({ id, message, onBack, onConfirm, confirmLabel, busy = false, askNif = false, nif = "", onNifChange, nifLabel, nifError = null }) {
    const backRef = useRef(null);
    const nifRef = useRef(null);
    const mounted = useRef(false);

    // Opened: the safe choice. LF-101108: a NIF the server refused (also after a repeated try,
    // once the request is over) takes the focus to the field, so it can be corrected.
    useEffect(() => {
        const first = !mounted.current;
        mounted.current = true;
        if (nifError && !busy) nifRef.current?.focus();
        else if (first) backRef.current?.focus();
    }, [nifError, busy]);

    return (
        <div
            id={id}
            role="alert"
            className="mt-4 rounded-2xl border-2 border-danger bg-surface-negative-subtle px-4 py-4 text-sm text-fg-negative"
            data-testid="contact-refuse-all-warning"
        >
            <p className="font-bold">{message}</p>
            {askNif && (
                <div className="mt-3">
                    <label htmlFor={`${id}-nif`} className="block font-bold text-neutral-900">
                        {nifLabel}
                    </label>
                    <input
                        ref={nifRef}
                        id={`${id}-nif`}
                        name="nif"
                        type="text"
                        inputMode="numeric"
                        autoComplete="off"
                        maxLength={20}
                        value={nif}
                        onChange={(event) => onNifChange?.(event.target.value)}
                        onKeyDown={(event) => {
                            if (event.key !== "Enter") return;
                            event.preventDefault();
                            if (!busy) onConfirm?.();
                        }}
                        aria-invalid={nifError ? "true" : undefined}
                        aria-describedby={nifError ? `${id}-nif-error` : undefined}
                        className="mt-1 block w-full max-w-xs rounded-lg border-2 border-neutral-300 bg-white px-3 py-2 text-base text-neutral-900"
                        data-testid="contact-refuse-all-nif"
                    />
                    {nifError && (
                        <p id={`${id}-nif-error`} className="mt-1 font-bold">
                            {nifError}
                        </p>
                    )}
                </div>
            )}
            <div className="mt-3 flex flex-col gap-2 sm:flex-row sm:flex-wrap">
                <Button ref={backRef} type="button" variant="secondary" className="min-h-[44px]" onClick={onBack} disabled={busy}>
                    Escolher uma forma de contacto
                </Button>
                <Button type="button" variant="danger" className="min-h-[44px]" onClick={onConfirm} disabled={busy}>
                    {busy ? "A registar…" : confirmLabel}
                </Button>
            </div>
        </div>
    );
}
