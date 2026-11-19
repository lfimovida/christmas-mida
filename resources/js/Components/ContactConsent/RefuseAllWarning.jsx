import { useEffect, useRef } from "react";
import { Button } from "@/Components/ui/button";

/**
 * LF-1773 (19/11) — the client chose «Não» for both email and WhatsApp: before
 * anything is saved, say that the proposal will be cancelled and ask to
 * confirm. When the proposal cannot be cancelled (a policy, a final status)
 * the page passes the other sentence and «Confirmar». `message` is the page's register (formal on the RGPD page, «tu» on
 * the contact page); the server refuses both «Não» without the confirmation
 * with the same sentence.
 */
export default function RefuseAllWarning({ id, message, onBack, onConfirm, busy = false, confirmLabel = "Confirmar e cancelar a proposta" }) {
    const ref = useRef(null);

    useEffect(() => {
        ref.current?.focus();
    }, []);

    return (
        <div
            id={id}
            ref={ref}
            tabIndex={-1}
            role="alert"
            className="mt-4 rounded-2xl border-2 border-danger bg-surface-negative-subtle px-4 py-4 text-sm text-fg-negative outline-none"
            data-testid="contact-refuse-all-warning"
        >
            <p className="font-bold">{message}</p>
            <div className="mt-3 flex flex-col gap-2 sm:flex-row">
                <Button type="button" variant="secondary" className="min-h-[44px]" onClick={onBack} disabled={busy}>
                    Voltar e escolher
                </Button>
                <Button type="button" variant="danger" className="min-h-[44px]" onClick={onConfirm} disabled={busy}>
                    {busy ? "A registar…" : confirmLabel}
                </Button>
            </div>
        </div>
    );
}
