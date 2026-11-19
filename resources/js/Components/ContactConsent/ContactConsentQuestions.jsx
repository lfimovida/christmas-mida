import YesNoToggle from "@/Components/ContactConsent/YesNoToggle";

/**
 * LF-1773 — «Autorização de contacto» on the policyholder's step of the
 * insurance emission wizard: ONE required Sim/Não answer, nothing pre-selected.
 * Email is not asked: it counts as authorised until the client answers on the
 * link sent on submit (19/11). WhatsApp needs a prior opt-in, so the
 * consultant declares what the client answered.
 */
export default function ContactConsentQuestions({ data, setData, errors, clearErrors }) {
    const error = errors.contact_consent_whatsapp;
    const value = typeof data.contact_consent_whatsapp === "boolean" ? data.contact_consent_whatsapp : null;

    return (
        <section
            className="mt-7 rounded-2xl border-2 border-surface-accent-muted bg-surface-accent-subtle px-4 py-4 sm:px-6 sm:py-5"
            aria-labelledby="wizard-consent-title"
            data-testid="wizard-contact-consent"
        >
            <h3 id="wizard-consent-title" className="text-base font-extrabold text-fg-primary sm:text-lg">
                Autorização de contacto
            </h3>

            <div className="mt-3 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between sm:gap-4">
                <div id="wizard-consent-whatsapp" className="text-sm font-bold text-fg-primary">
                    O cliente aceita receber mensagens da L&amp;F por <u>WhatsApp</u>?
                    <span className="mt-0.5 block text-xs font-medium text-fg-secondary">
                        No contacto telefónico indicado acima. Ao continuar, confirmas que fizeste esta pergunta ao cliente.
                    </span>
                </div>
                <YesNoToggle
                    value={value}
                    onChange={(next) => {
                        setData("contact_consent_whatsapp", next);
                        // The «Responde…» error goes as soon as there is an answer.
                        clearErrors?.("contact_consent_whatsapp");
                    }}
                    labelledBy="wizard-consent-whatsapp"
                    invalid={!!error && value === null}
                    describedBy={error ? "wizard-consent-error" : undefined}
                />
            </div>

            {error && (
                <p id="wizard-consent-error" role="alert" className="mt-3 inline-block rounded-lg bg-surface-negative-subtle px-3 py-1.5 text-sm font-bold text-fg-negative">
                    {error}
                </p>
            )}
        </section>
    );
}
