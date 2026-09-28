/**
 * Optional opt-in for commercial email, shown on the public forms.
 *
 * Two rules this component exists to keep:
 *  - it is NEVER pre-checked (the parent owns the state and must start it at
 *    false — a ticked-by-default box is not consent under the RGPD);
 *  - it is NEVER required, so submitting without it must always work.
 *
 * The label text is fixed by the client and mirrored server-side in
 * MarketingConsent::CONSENT_TEXT, which is stored with every answer. Change one
 * and you must change the other.
 */
export default function MarketingConsentCheckbox({
    checked,
    onChange,
    id = "marketing_consent",
    variant = "light",
    className = "",
}) {
    const isDark = variant === "dark";

    return (
        <div className={`flex items-start gap-3 ${className}`}>
            <input
                type="checkbox"
                id={id}
                name={id}
                checked={checked === true}
                onChange={(e) => onChange(e.target.checked)}
                className={`mt-1 h-4 w-4 flex-shrink-0 cursor-pointer rounded-none text-accent-ink focus:ring-accent ${
                    isDark ? "border-white/30 bg-transparent" : "border-neutral-200"
                }`}
            />
            <label
                htmlFor={id}
                className={`text-sm leading-relaxed cursor-pointer ${
                    isDark ? "text-white/80" : "text-neutral-700"
                }`}
            >
                Dou o meu consentimento para receber comunicações de marketing e ofertas comerciais através do email fornecido.
                <span
                    className={`mt-1 block text-xs ${
                        isDark ? "text-white/50" : "text-neutral-600"
                    }`}
                >
                    Opcional. Pode retirar o seu consentimento a qualquer momento.
                </span>
            </label>
        </div>
    );
}
