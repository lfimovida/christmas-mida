import { useState } from "react";
import { router, useForm } from "@inertiajs/react";
import { Button } from "@/Components/ui/button";
import YesNoToggle from "@/Components/ContactConsent/YesNoToggle";
import RefuseAllWarning from "@/Components/ContactConsent/RefuseAllWarning";

// The same sentence the server answers with (ContactPreferences::NONE_FORMAL).
const REFUSE_ALL = "Tem de manter pelo menos uma forma de contacto. Sem email nem WhatsApp, a sua proposta de seguro será cancelada automaticamente.";
// When the proposal cannot be cancelled (a policy, a final status): nothing is cancelled.
const REFUSE_ALL_KEEPS = "Tem de manter pelo menos uma forma de contacto. Sem email nem WhatsApp, deixa de receber por estes canais os avisos sobre o seu seguro.";
const MISSING = "Responda às duas perguntas para guardar.";

/**
 * LF-1773 (19/11) — «Como prefere ser contactado?» on the policyholder's RGPD
 * page (formal register, like the rest of that page). Shown in every RGPD
 * state and saved on its own, independent of the RGPD answer. Starts from the
 * answer in force (email «Sim» until the client answers).
 */
export default function RgpdPageContactSection({ token, contact }) {
    const { data, setData, post, processing, errors, setError, clearErrors } = useForm({
        email: contact.answers?.email ?? null,
        whatsapp: contact.answers?.whatsapp ?? null,
    });
    const [warnNone, setWarnNone] = useState(false);
    const [triedEmpty, setTriedEmpty] = useState(false);
    const [confirming, setConfirming] = useState(false);
    const busy = processing || confirming;
    // The server's one rule (ContactPreferences::proposalState).
    const cancellable = contact.proposalState?.cancellable === true;
    const alreadyCancelled = contact.proposalState?.cancelled === true;

    const missing = data.email === null || data.whatsapp === null;
    const error = (triedEmpty && missing) || errors.email || errors.whatsapp ? MISSING : null;
    const showWarning = warnNone || !!errors.contact;

    const save = () => {
        post(route("public.insurance-rgpd.contact", { token }), {
            preserveScroll: true,
            onSuccess: () => setWarnNone(false),
        });
    };

    // Both «Não», confirmed: the confirmation travels in the request body
    // itself (not through useForm's transform, which may not reach a post
    // made in the same tick).
    const confirmNone = () => {
        router.post(
            route("public.insurance-rgpd.contact", { token }),
            { email: data.email, whatsapp: data.whatsapp, confirm_none: true },
            {
                preserveScroll: true,
                onStart: () => setConfirming(true),
                onSuccess: () => setWarnNone(false),
                onError: (serverErrors) => setError(serverErrors),
                onFinish: () => setConfirming(false),
            },
        );
    };

    // «Preferências registadas» only while the selection is what was saved.
    const matchesSaved = data.email === (contact.answers?.email ?? null) && data.whatsapp === (contact.answers?.whatsapp ?? null);

    const submit = (event) => {
        event.preventDefault();
        if (missing) {
            setTriedEmpty(true);
            return;
        }
        if (data.email === false && data.whatsapp === false) {
            setWarnNone(true);
            return;
        }
        save();
    };

    const choose = (field, value) => {
        setData(field, value);
        clearErrors(field);
        clearErrors("contact");
        setWarnNone(false);
    };

    const backToChoose = () => {
        setWarnNone(false);
        clearErrors("contact");
        document.querySelector('[aria-labelledby="rgpd-contact-q-email"] [role="radio"]')?.focus();
    };

    const rows = [
        { field: "email", question: contact.questions.email, detail: contact.email },
        { field: "whatsapp", question: contact.questions.whatsapp, detail: contact.phone },
    ];

    return (
        <section className="mt-8 border-t border-neutral-200 pt-6" aria-labelledby="rgpd-contact-title" data-testid="rgpd-contact-section">
            <form onSubmit={submit} noValidate>
                <h2 id="rgpd-contact-title" className="text-lg font-black text-black">Como prefere ser contactado?</h2>
                {alreadyCancelled && !contact.proposalCancelled && (
                    <p role="status" className="mt-2 rounded-lg bg-neutral-100 px-3 py-2 text-sm font-bold text-black" data-testid="rgpd-contact-proposal-cancelled">
                        A sua proposta de seguro foi cancelada.
                    </p>
                )}
                <p className="mt-2 text-sm text-neutral-700">
                    Indique por onde lhe podemos falar sobre o seu seguro. Esta escolha é independente da resposta ao consentimento e pode mudá-la a qualquer momento neste mesmo link.
                </p>

                <div className="mt-3 overflow-hidden rounded-2xl">
                    {rows.map(({ field, question, detail }) => (
                        <div key={field} className="flex flex-col gap-3 border-b border-white bg-neutral-100 px-4 py-3 last:border-b-0">
                            <div id={`rgpd-contact-q-${field}`} className="text-sm font-bold text-black">
                                {question}
                                {detail && <span className="mt-0.5 block break-all text-xs font-medium text-neutral-600">{detail}</span>}
                            </div>
                            <YesNoToggle
                                value={data[field]}
                                onChange={(value) => choose(field, value)}
                                labelledBy={`rgpd-contact-q-${field}`}
                                invalid={!!error && data[field] === null}
                                describedBy={error ? "rgpd-contact-error" : undefined}
                                disabled={busy}
                            />
                        </div>
                    ))}
                </div>

                {error && (
                    <p id="rgpd-contact-error" role="alert" className="mt-3 inline-block rounded-lg bg-surface-negative-subtle px-3 py-1.5 text-sm font-bold text-fg-negative">
                        {error}
                    </p>
                )}

                {showWarning && (
                    <RefuseAllWarning
                        id="rgpd-contact-refuse-all"
                        message={cancellable ? REFUSE_ALL : REFUSE_ALL_KEEPS}
                        confirmLabel={cancellable ? undefined : "Confirmar"}
                        onBack={backToChoose}
                        onConfirm={confirmNone}
                        busy={busy}
                    />
                )}

                {contact.savedAt && !showWarning && matchesSaved && (
                    <div role="status" className="mt-3 rounded-lg bg-emerald-100 px-3 py-2 text-sm text-emerald-900">
                        <p className="font-bold">Preferências registadas</p>
                        {contact.proposalCancelled
                            ? <p className="mt-1">A sua proposta de seguro foi cancelada, como indicou.</p>
                            : data.email === false && data.whatsapp === false && <p className="mt-1">Não o vamos contactar por email nem por WhatsApp.</p>}
                    </div>
                )}

                <Button className="mt-4 w-full" variant="secondary" size="lg" type="submit" disabled={busy}>
                    {busy ? "A guardar…" : "Guardar preferências"}
                </Button>
            </form>
        </section>
    );
}
