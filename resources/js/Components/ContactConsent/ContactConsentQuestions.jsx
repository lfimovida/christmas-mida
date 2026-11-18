import YesNoToggle from "@/Components/ContactConsent/YesNoToggle";

const QUESTIONS = [
    {
        field: "contact_consent_email",
        id: "wizard-consent-email",
        label: (
            <>
                O cliente autoriza ser contactado por <u>email</u> sobre esta proposta?
            </>
        ),
        hint: "Apólice criada, pagamentos em atraso e outros avisos automáticos.",
    },
    {
        field: "contact_consent_whatsapp",
        id: "wizard-consent-whatsapp",
        label: (
            <>
                O cliente autoriza ser contactado por <u>WhatsApp</u>?
            </>
        ),
        hint: "No contacto telefónico indicado acima.",
    },
];

/**
 * LF-1773 — «Autorização de contacto» on the policyholder's step of the
 * insurance emission wizard: two required Sim/Não answers, nothing
 * pre-selected. The consultant declares what the client answered.
 */
export default function ContactConsentQuestions({ data, setData, errors }) {
    const error = errors.contact_consent_email || errors.contact_consent_whatsapp;

    return (
        <section
            className="mt-7 rounded-2xl border-2 border-surface-accent-muted bg-surface-accent-subtle px-4 py-4 sm:px-6 sm:py-5"
            aria-labelledby="wizard-consent-title"
            data-testid="wizard-contact-consent"
        >
            <h3 id="wizard-consent-title" className="text-base font-extrabold text-fg-primary sm:text-lg">
                Autorização de contacto
            </h3>
            <p className="mt-1 text-sm text-fg-secondary">
                Pergunta ao cliente e marca o que ele respondeu. As duas respostas são obrigatórias.
            </p>

            <div className="mt-3">
                {QUESTIONS.map((q) => (
                    <div
                        key={q.field}
                        className="flex flex-col gap-2 border-t border-surface-accent-muted py-3 first:border-t-0 sm:flex-row sm:items-center sm:justify-between sm:gap-4"
                    >
                        <div id={q.id} className="text-sm font-bold text-fg-primary">
                            {q.label}
                            <span className="mt-0.5 block text-xs font-medium text-fg-secondary">{q.hint}</span>
                        </div>
                        <YesNoToggle
                            value={typeof data[q.field] === "boolean" ? data[q.field] : null}
                            onChange={(value) => setData(q.field, value)}
                            labelledBy={q.id}
                            invalid={!!error && typeof data[q.field] !== "boolean"}
                            describedBy={error ? "wizard-consent-error" : undefined}
                        />
                    </div>
                ))}
            </div>

            {error && (
                <p id="wizard-consent-error" role="alert" className="mt-1 inline-block rounded-lg bg-surface-negative-subtle px-3 py-1.5 text-sm font-bold text-fg-negative">
                    {error}
                </p>
            )}

            <p className="mt-3 text-xs text-fg-secondary">
                Ao continuar, confirmas que fizeste estas perguntas ao cliente. Se ele autorizar o email, recebe no email da apólice
                um link para confirmar ou mudar a resposta.
            </p>
        </section>
    );
}
