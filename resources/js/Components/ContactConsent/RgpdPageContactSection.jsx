import { forwardRef, useEffect, useImperativeHandle, useLayoutEffect, useRef, useState } from "react";
import { router, useForm } from "@inertiajs/react";
import { Button } from "@/Components/ui/button";
import YesNoToggle from "@/Components/ContactConsent/YesNoToggle";
import RefuseAllWarning from "@/Components/ContactConsent/RefuseAllWarning";
import { contactChoicesText } from "@/lib/insuranceRgpd";

// The same sentences the server answers with (ContactPreferences::NONE_MESSAGES, formal).
const REFUSE_ALL = "Tem de escolher pelo menos uma forma de contacto. Se não escolher nenhuma, a sua proposta de seguro será cancelada.";
// When the proposal cannot be cancelled (a policy, a final status): nothing is cancelled.
const REFUSE_ALL_KEEPS = "Se não escolher nenhuma, deixa de receber por email e WhatsApp os avisos sobre o seu seguro.";
const MISSING = "Responda às duas perguntas para guardar.";
// LF-101108 — in the answer form there is no «Guardar»: the answer goes on with «Aceito» / «Não aceito».
const MISSING_IN_ANSWER_FORM = "Responda às duas perguntas para continuar.";

/**
 * LF-1773 (19/11) — «Como prefere ser contactado?» on the policyholder's RGPD
 * page (formal register, like the rest of that page). Shown in every RGPD
 * state. Starts from the answer in force (email «Sim» until the client answers).
 *
 * LF-101108 — while the RGPD answer is pending (`consentPending`) the page renders
 * it inside its answer form, right above «Aceito» / «Não aceito»: no form of its
 * own and no «Guardar preferências», «Aceito» records the choices (LF-1923). Once
 * answered it sits below the result and is saved on its own («Guardar preferências»).
 * `withConsentAnswer`: this instance mounted with the result of the page's own
 * «Aceito» / «Não aceito», so its saved box is read through that result.
 * `onWarningChange` (answer form only): the both-«Não» warning opened / closed.
 *
 * The page's «Aceito» / «Não aceito» call `prepare(onReady)` through the ref,
 * so a changed answer is not lost: onReady gets the answers to send along
 * (null when unchanged; with `recordUnchanged`, «Aceito» also sends the
 * unchanged choices shown). Both «Não» go through the warning first; a missing
 * answer stops here. `showServerErrors` shows what the server refused.
 */
const RgpdPageContactSection = forwardRef(function RgpdPageContactSection({ token, contact, consentPending = false, withConsentAnswer = false, onWarningChange }, ref) {
    const { data, setData, post, processing, errors, setError, clearErrors } = useForm({
        email: contact.answers?.email ?? null,
        whatsapp: contact.answers?.whatsapp ?? null,
    });
    const [warnNone, setWarnNone] = useState(false);
    // LF-101116: the NIF asked before both «Não» cancels the proposal.
    const [noneNif, setNoneNif] = useState("");
    const [triedEmpty, setTriedEmpty] = useState(false);
    const [confirming, setConfirming] = useState(false);
    // Set when the warning was opened by «Aceito» / «Não aceito»: confirming continues that action.
    const pendingAction = useRef(null);
    const resultRef = useRef(null);
    const [focusResult, setFocusResult] = useState(0);
    // LF-1923: a result that came with «Aceito» / «Não aceito» is read as the page's result
    // description (aria-describedby), not as a second live region in the same render.
    // LF-101108: the answer moves the section out of the form, so the new instance starts with it.
    const [withAnswer, setWithAnswer] = useState(withConsentAnswer);
    const busy = processing || confirming;
    // The server's one rule (ContactPreferences::proposalState).
    const cancellable = contact.proposalState?.cancellable === true;
    // LF-101116 (a1 LOW, t3y): a stale page that the server says now cancels still gets the NIF field,
    // and the warning sentence follows it (LOW-3): the cancel sentence whenever the NIF is asked.
    const askNif = cancellable || !!errors.contact_nif;

    const missing = data.email === null || data.whatsapp === null;
    const error = (triedEmpty && missing) || errors.email || errors.whatsapp ? (consentPending ? MISSING_IN_ANSWER_FORM : MISSING) : null;
    const showWarning = warnNone || !!errors.contact || !!errors.contact_nif;
    const bothNo = data.email === false && data.whatsapp === false;
    // What is in force (saved) vs the selection on screen.
    const matchesSaved = data.email === (contact.answers?.email ?? null) && data.whatsapp === (contact.answers?.whatsapp ?? null);

    // LF-101108 — in the answer form the page hides «Aceito» / «Não aceito» while the warning is open
    // (before paint: the row never shows next to the open warning).
    useLayoutEffect(() => {
        if (consentPending) onWarningChange?.(showWarning);
    }, [consentPending, showWarning]);

    // After a save the result message takes the focus (never <body>).
    useEffect(() => {
        if (focusResult > 0) resultRef.current?.focus();
    }, [focusResult]);

    const saved = () => {
        setWarnNone(false);
        setFocusResult((n) => n + 1);
    };

    const save = () => {
        post(route("public.insurance-rgpd.contact", { token }), { preserveScroll: true, onSuccess: saved });
    };

    // Both «Não», confirmed: the confirmation travels in the request body
    // itself (not through useForm's transform, which may not reach a post
    // made in the same tick).
    const confirmNone = () => {
        const answers = { email: data.email, whatsapp: data.whatsapp, confirm_none: true, ...(askNif ? { nif: noneNif } : {}) };
        if (pendingAction.current) {
            const action = pendingAction.current;
            pendingAction.current = null;
            setWarnNone(false);
            // LF-101108: a new try; a refused NIF reopens the warning on its field.
            clearErrors("contact_nif");
            action(answers);
            return;
        }
        router.post(route("public.insurance-rgpd.contact", { token }), answers, {
            preserveScroll: true,
            onStart: () => setConfirming(true),
            onSuccess: saved,
            onError: (serverErrors) => setError(serverErrors),
            onFinish: () => setConfirming(false),
        });
    };

    const focusFirstQuestion = () => document.querySelector('[aria-labelledby="rgpd-contact-q-email"] [role="radio"]')?.focus();
    // LF-101108 — a missing answer: the first unanswered question's tab stop, never an answered one.
    const focusMissingQuestion = () => {
        const field = data.email === null ? "email" : data.whatsapp === null ? "whatsapp" : "email";
        document.querySelector(`[aria-labelledby="rgpd-contact-q-${field}"] [role="radio"][tabindex="0"]`)?.focus();
    };
    // LF-101105 — «Não aceito» calls prepare() while its confirmation is still mounted, and
    // that dialog's focus trap would pull a focus() back: the question takes it after the render.
    const [focusQuestion, setFocusQuestion] = useState(0);
    useEffect(() => {
        if (focusQuestion > 0) focusMissingQuestion();
    }, [focusQuestion]);

    useImperativeHandle(ref, () => ({
        prepare(onReady, { recordUnchanged = false } = {}) {
            setWithAnswer(true);
            if (matchesSaved) {
                // LF-1923: «Aceito» records the choices shown as the client's answer, unless
                // the client already answered here, one is missing, or both are «Não».
                // `unchanged` lets the server skip them when this page is stale.
                const record = recordUnchanged && !contact.clientAnsweredAt && !missing && !bothNo;
                onReady(record ? { email: data.email, whatsapp: data.whatsapp, unchanged: true } : null);
                return;
            }
            if (missing) {
                setTriedEmpty(true);
                setFocusQuestion((n) => n + 1);
                return;
            }
            if (bothNo) {
                pendingAction.current = onReady;
                setWarnNone(true);
                return;
            }
            onReady({ email: data.email, whatsapp: data.whatsapp });
        },
        showServerErrors(serverErrors) {
            const picked = Object.fromEntries(Object.entries(serverErrors ?? {}).filter(([key]) => ["email", "whatsapp", "contact", "contact_nif"].includes(key)));
            if (Object.keys(picked).length > 0) setError(picked);
        },
    }));

    const submit = (event) => {
        event.preventDefault();
        pendingAction.current = null;
        setWithAnswer(false);
        if (missing) {
            setTriedEmpty(true);
            setFocusQuestion((n) => n + 1);
            return;
        }
        if (bothNo) {
            setWarnNone(true);
            return;
        }
        save();
    };

    // LF-101108: closing the warning also drops a refused NIF (LF-101116) and the NIF typed:
    // the warning is shown while that error is there, so it stayed open for good.
    const closeWarning = () => {
        setWarnNone(false);
        pendingAction.current = null;
        clearErrors("contact");
        clearErrors("contact_nif");
        setNoneNif("");
    };

    const choose = (field, value) => {
        setData(field, value);
        clearErrors(field);
        closeWarning();
    };

    const backToChoose = () => {
        closeWarning();
        focusFirstQuestion();
    };

    const rows = [
        { field: "email", question: contact.questions.email, detail: contact.email },
        { field: "whatsapp", question: contact.questions.whatsapp, detail: contact.phone },
    ];
    const justSaved = contact.savedAt && matchesSaved;
    // LF-101108 — pending: a part of the page's answer form (its heading style, no separator,
    // no form of its own); answered: its own block below the result, as before.
    const inAnswerForm = consentPending;

    const body = (
        <>
            <h2 id="rgpd-contact-title" className={inAnswerForm ? "text-base font-bold text-black" : "text-lg font-black text-black"}>Como prefere ser contactado?</h2>
            <p className="mt-2 text-sm text-neutral-700">
                {consentPending
                    ? "Indique por onde lhe podemos falar sobre o seu seguro. Ao carregar em «Aceito», estas escolhas ficam registadas com o consentimento, e pode mudá-las a qualquer momento neste mesmo link."
                    : "Indique por onde lhe podemos falar sobre o seu seguro. Esta escolha é independente da resposta ao consentimento e pode mudá-la a qualquer momento neste mesmo link."}
            </p>

            {/* A returning holder sees what is saved. */}
            {contact.clientAnsweredAt && !justSaved && (
                <p className="mt-2 text-sm text-neutral-700" data-testid="rgpd-contact-summary">
                    Preferências registadas em {contact.clientAnsweredAt}: {contactChoicesText(contact.answers)}
                </p>
            )}

            <div className="mt-3 overflow-hidden rounded-2xl">
                {rows.map(({ field, question, detail }) => (
                    <div key={field} className="flex flex-col gap-3 border-b border-white bg-neutral-100 px-5 py-3 last:border-b-0 sm:flex-row sm:items-center sm:justify-between sm:gap-6">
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
                    message={askNif ? REFUSE_ALL : REFUSE_ALL_KEEPS}
                    confirmLabel={askNif ? "Não escolher nenhuma e cancelar a proposta" : "Não quero ser contactado(a)"}
                    onBack={backToChoose}
                    onConfirm={confirmNone}
                    askNif={askNif}
                    nif={noneNif}
                    onNifChange={setNoneNif}
                    nifLabel="O seu NIF"
                    nifError={errors.contact_nif || null}
                    busy={busy}
                />
            )}

            {justSaved && !showWarning && (
                <div ref={resultRef} id="rgpd-contact-saved" tabIndex={-1} role={withAnswer ? undefined : "status"} className="mt-3 rounded-lg bg-emerald-100 px-3 py-2 text-sm text-emerald-900 outline-none" data-testid="rgpd-contact-saved">
                    <p className="font-bold">Preferências registadas: {contactChoicesText(contact.answers)}</p>
                    {contact.proposalCancelled
                        ? <p className="mt-1">A sua proposta de seguro foi cancelada, como indicou.</p>
                        : bothNo && <p className="mt-1">Não o vamos contactar por email nem por WhatsApp.</p>}
                </div>
            )}

            {/* While the warning is open its two buttons are the only way on. In the answer
                form «Aceito» records the choices: no second button (LF-101108). */}
            {!inAnswerForm && !showWarning && (
                <Button className="mt-4 w-full sm:w-auto" variant="secondary" size="lg" type="submit" disabled={busy}>
                    {busy ? "A guardar…" : "Guardar preferências"}
                </Button>
            )}
        </>
    );

    return (
        <section className={inAnswerForm ? "mt-8" : "mt-8 border-t border-neutral-200 pt-6"} aria-labelledby="rgpd-contact-title" data-testid="rgpd-contact-section">
            {inAnswerForm ? body : <form onSubmit={submit} noValidate>{body}</form>}
        </section>
    );
});

export default RgpdPageContactSection;
