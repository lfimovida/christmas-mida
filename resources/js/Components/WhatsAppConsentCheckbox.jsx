/**
 * Optional opt-in for the WhatsApp channel, shown to the client on the RGPD
 * signing page — the first moment he can give it: the public financing form
 * creates a lead, not a holder, so there is nobody to consent before the RGPD
 * request goes out.
 *
 * Two rules it shares with MarketingConsentCheckbox:
 *  - it is NEVER required, so submitting without it must always work;
 *  - the label text is mirrored server-side in
 *    AccountHolder::WHATSAPP_CONSENT_TEXT, which is stored verbatim with every
 *    answer. Change one and you must change the other.
 *
 * One rule it deliberately does NOT share: this box MAY start checked. That is
 * not a ticked-by-default consent — the marketing box is right to forbid those.
 * Here a checked state reflects a consent the client has ALREADY given (on the
 * previous signature, or recorded by his consultant), which the RGPD page shows him
 * so he can see it and take it back. Rendering it unticked while the stored
 * value is true is the actual hazard: an ordinary submit would then withdraw a
 * live consent without him noticing.
 *
 * `priorSource` names where an existing consent came from, and the note is
 * driven by it and never by "is it checked" — telling a client "autorizaste no
 * nesta página" about something his consultant ticked for him would be a
 * statement he can prove false.
 */
export default function WhatsAppConsentCheckbox({
    checked,
    onChange,
    priorSource = null,
    id = "whatsapp_opt_in",
    variant = "light",
    className = "",
}) {
    // "rgpd" matches the signing page's own gold (#E2A90C) and neutral-600
    // label, which predate the `accent` token and differ from it by a shade.
    // The variants exist so the wording can live in one file while each screen
    // keeps the look it already has.
    const STYLES = {
        light: {
            input: "border-neutral-200 text-accent-ink focus:ring-accent",
            label: "text-neutral-700",
            note: "text-neutral-600",
        },
        dark: {
            input: "border-white/30 bg-transparent text-accent focus:ring-accent",
            label: "text-white/80",
            note: "text-white/50",
        },
        rgpd: {
            input: "border-neutral-400 text-accent-ink focus:ring-accent",
            label: "text-neutral-600",
            note: "text-neutral-600",
        },
    };
    const style = STYLES[variant] ?? STYLES.light;

    const priorNote = {
        rgpd_page: "Autorizaste nesta página. Desmarca para retirar a autorização.",
        staff: "Registado pelo teu consultor. Desmarca se não pretendes ser contactado por WhatsApp.",
    }[priorSource] ?? null;

    return (
        <div className={`flex items-start gap-3 ${className}`}>
            <input
                type="checkbox"
                id={id}
                name={id}
                checked={checked === true}
                onChange={(e) => onChange(e.target.checked)}
                className={`mt-1 h-4 w-4 flex-shrink-0 cursor-pointer rounded-none ${style.input}`}
            />
            <label
                htmlFor={id}
                className={`text-sm leading-relaxed cursor-pointer ${style.label}`}
            >
                Autorizo o Grupo L&amp;F a contactar-me por WhatsApp sobre o meu processo de crédito, no número indicado acima.
                <span className={`mt-1 block text-xs ${style.note}`}>
                    {priorNote ?? "Opcional. Pode retirar o seu consentimento a qualquer momento."}
                </span>
            </label>
        </div>
    );
}
