import { useEffect, useRef, useState } from "react";
import { router, useForm, usePage } from "@inertiajs/react";
import SeoHead from "@/Components/SeoHead";
import GuestFooter from "@/Components/Guest/GuestFooter";
import { Button } from "@/Components/ui/button";
import YesNoToggle from "@/Components/ContactConsent/YesNoToggle";
import RefuseAllWarning from "@/Components/ContactConsent/RefuseAllWarning";

// LF-1773 (19/11) — the same sentences the server answers with (ContactPreferences::NONE_MESSAGES, informal).
const REFUSE_ALL = "Tens de escolher pelo menos uma forma de contacto. Se não escolheres nenhuma, a tua proposta de seguro será cancelada.";
// When the proposal cannot be cancelled (a policy, a final status): nothing is cancelled.
const REFUSE_ALL_KEEPS = "Se não escolheres nenhuma, deixas de receber por email e WhatsApp os avisos sobre o teu seguro.";

const yesNo = (value) => (value === true ? "Sim" : value === false ? "Não" : "—");

/**
 * LF-1773 — /publico/contacto/{token}: the insurance client confirms or changes
 * whether we may contact them by email and by WhatsApp. Same look and «tu»
 * register as the credit RGPD page; starts from the answer in force.
 */
export default function ContactPreferences({ token, firstName, insuranceName, email, phone, questions, answers, answeredByClient = false, savedAt, proposalCancelled = false, proposalState = null }) {
    const { errors: serverPageErrors } = usePage().props;
    // LF-101108: Inertia's page errors can't be cleared from here; once the client closes the
    // warning («Escolher…», a toggle) the errors of that response are no longer shown. The
    // next response brings a new errors object, shown again.
    const [dismissedPageErrors, setDismissedPageErrors] = useState(null);
    const pageErrors = serverPageErrors === dismissedPageErrors ? {} : serverPageErrors;
    const { data, setData, post, processing: posting, errors, setError, clearErrors } = useForm({
        email: answers?.email ?? null,
        whatsapp: answers?.whatsapp ?? null,
    });
    // After a confirmation the server sends savedAt: show the done state until
    // the client asks to change again.
    const [editing, setEditing] = useState(!savedAt);
    const doneHeading = useRef(null);
    const formHeading = useRef(null);

    useEffect(() => {
        if (savedAt) {
            setEditing(false);
        }
    }, [savedAt]);

    useEffect(() => {
        (editing ? formHeading : doneHeading).current?.focus();
    }, [editing]);

    const missing = data.email === null || data.whatsapp === null;
    const [triedEmpty, setTriedEmpty] = useState(false);
    const error = (triedEmpty && missing) || errors.email || errors.whatsapp || pageErrors?.email || pageErrors?.whatsapp
        ? "Responde às duas perguntas para confirmar."
        : null;

    // Both «Não»: warn before saving; the server refuses it without confirm_none.
    const [warnNone, setWarnNone] = useState(false);
    // LF-101116: the NIF asked before both «Não» cancels the proposal.
    const [noneNif, setNoneNif] = useState("");
    const showWarning = warnNone || !!errors.contact || !!pageErrors?.contact || !!errors.contact_nif || !!pageErrors?.contact_nif;

    const [confirming, setConfirming] = useState(false);
    // The server's one rule (ContactPreferences::proposalState).
    const cancellable = proposalState?.cancellable === true;
    // LF-101116 (a1 LOW, t3y): a stale page that the server says now cancels still gets the NIF field,
    // and the warning sentence follows it (LOW-3): the cancel sentence whenever the NIF is asked.
    const askNif = cancellable || !!errors.contact_nif || !!pageErrors?.contact_nif;
    const alreadyCancelled = proposalState?.cancelled === true;
    const processing = posting || confirming;

    // After a save: the done state, whose heading takes the focus (never <body>),
    // even when savedAt reads the same minute as the previous save.
    const saved = () => {
        setWarnNone(false);
        setEditing(false);
    };

    const save = () => {
        post(route("public.contact-preferences.update", { token }), {
            preserveScroll: true,
            onSuccess: saved,
        });
    };

    // Both «Não», confirmed: the confirmation travels in the request body
    // itself (not through useForm's transform, which may not reach a post
    // made in the same tick).
    const confirmNone = () => {
        router.post(
            route("public.contact-preferences.update", { token }),
            { email: data.email, whatsapp: data.whatsapp, confirm_none: true, ...(askNif ? { nif: noneNif } : {}) },
            {
                preserveScroll: true,
                onStart: () => setConfirming(true),
                onSuccess: saved,
                onError: (serverErrors) => setError(serverErrors),
                onFinish: () => setConfirming(false),
            },
        );
    };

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

    // LF-101108: closing the warning also drops a refused NIF (LF-101116) and the NIF typed:
    // the warning is shown while that error is there, so it stayed open for good.
    const closeWarning = () => {
        setWarnNone(false);
        clearErrors("contact");
        clearErrors("contact_nif");
        setNoneNif("");
        setDismissedPageErrors(serverPageErrors);
    };

    const backToChoose = () => {
        closeWarning();
        document.querySelector('[aria-labelledby="contact-q-email"] [role="radio"]')?.focus();
    };

    const choose = (field, value) => {
        setData(field, value);
        clearErrors(field);
        closeWarning();
    };

    const rows = [
        { field: "email", question: questions.email, detail: email },
        { field: "whatsapp", question: questions.whatsapp, detail: phone },
    ];

    return (
        <>
            <div className="relative flex min-h-screen w-full items-center justify-center overflow-hidden bg-neutral-100 px-4 py-10 font-sans">
                <SeoHead title="Preferências de contacto" noindex />

                <img
                    src="/img/rgpd-flame.webp"
                    alt=""
                    aria-hidden="true"
                    className="pointer-events-none absolute bottom-0 right-[2%] z-0 w-[42%] max-w-[560px] translate-y-[16%] select-none"
                />

                <main className="relative z-10 mx-auto w-full max-w-5xl rounded-2xl bg-white px-5 py-10 text-left shadow-lg sm:px-16 sm:py-16">
                    {editing ? (
                        <form onSubmit={submit} noValidate>
                            {alreadyCancelled && (
                                <p role="status" className="mb-5 rounded-lg bg-neutral-100 px-4 py-3 text-sm font-bold text-black" data-testid="contact-proposal-cancelled">
                                    A tua proposta de seguro foi cancelada.
                                </p>
                            )}
                            <h1 ref={formHeading} tabIndex={-1} className="text-2xl font-black text-black outline-none sm:text-4xl">
                                Como preferes ser contactado?
                            </h1>
                            <h2 className="mt-5 text-xl font-bold text-black sm:text-2xl">Olá{firstName ? `, ${firstName}` : ""}!</h2>
                            <p className="mt-4 leading-relaxed text-neutral-700">
                                {insuranceName ? (
                                    <>
                                        {proposalState?.policy_active ? "No teu seguro " : "Na tua proposta de "}
                                        <span className="font-bold text-black">{insuranceName}</span>,{" "}
                                    </>
                                ) : null}
                                {answeredByClient
                                    ? (insuranceName ? "estas são as respostas que nos deste da última vez." : "Estas são as respostas que nos deste da última vez.")
                                    : (insuranceName ? "ficaram registadas as respostas abaixo." : "Ficaram registadas as respostas abaixo.")}{" "}
                                Confirma-as ou muda o que quiseres: vale sempre a tua última escolha.
                            </p>

                            <div className="mt-6 overflow-hidden rounded-2xl">
                                {rows.map(({ field, question, detail }) => (
                                    <div
                                        key={field}
                                        className="flex flex-col gap-3 border-b border-white bg-neutral-100 px-5 py-4 last:border-b-0 sm:flex-row sm:items-center sm:justify-between"
                                    >
                                        <div id={`contact-q-${field}`} className="text-sm font-bold text-black">
                                            {question}
                                            {detail && <span className="mt-0.5 block break-all text-xs font-medium text-neutral-600">{detail}</span>}
                                        </div>
                                        <YesNoToggle
                                            value={data[field]}
                                            onChange={(value) => choose(field, value)}
                                            labelledBy={`contact-q-${field}`}
                                            invalid={!!error && data[field] === null}
                                            describedBy={error ? "contact-error" : undefined}
                                        />
                                    </div>
                                ))}
                            </div>

                            {error && (
                                <p id="contact-error" role="alert" className="mt-3 inline-block rounded-lg bg-surface-negative-subtle px-3 py-1.5 text-sm font-bold text-fg-negative">
                                    {error}
                                </p>
                            )}

                            {showWarning && (
                                <RefuseAllWarning
                                    id="contact-refuse-all"
                                    message={askNif ? REFUSE_ALL : REFUSE_ALL_KEEPS}
                                    confirmLabel={askNif ? "Não escolher nenhuma e cancelar a proposta" : "Não quero ser contactado(a)"}
                                    onBack={backToChoose}
                                    onConfirm={confirmNone}
                                    askNif={askNif}
                                    nif={noneNif}
                                    onNifChange={setNoneNif}
                                    nifLabel="O teu NIF"
                                    nifError={errors.contact_nif || pageErrors?.contact_nif || null}
                                    busy={processing}
                                />
                            )}

                            <p className="mt-4 text-sm leading-relaxed text-neutral-600">
                                Usamos estes contactos apenas para assuntos do teu seguro (apólice, pagamentos e renovações), de acordo com a{" "}
                                <a href={route("privacy-policy")} target="_blank" rel="noopener noreferrer" className="font-bold text-accent-ink underline">
                                    Política de Privacidade
                                </a>{" "}
                                do Grupo L&amp;F. Podes mudar esta escolha a qualquer momento, nesta página ou com o teu consultor.
                            </p>

                            {/* While the warning is open its two buttons are the only way on. */}
                            {!showWarning && (
                                <div className="mt-7">
                                    <Button type="submit" size="lg" disabled={processing}>
                                        {processing ? "A guardar…" : "Confirmar preferências"}
                                    </Button>
                                </div>
                            )}
                        </form>
                    ) : (
                        <div role="status" className="text-center">
                            <h1 ref={doneHeading} tabIndex={-1} className="text-2xl font-black text-black outline-none sm:text-4xl">
                                Preferências registadas
                            </h1>
                            <h2 className="mt-5 text-xl font-bold text-black sm:text-2xl">Obrigado{firstName ? `, ${firstName}` : ""}!</h2>
                            <p className="mt-4 leading-relaxed text-neutral-700">
                                {proposalCancelled
                                    ? "A tua proposta de seguro foi cancelada, como indicaste."
                                    : data.email === false && data.whatsapp === false
                                        ? "Não te vamos contactar por email nem por WhatsApp."
                                        : "Nos avisos do teu seguro, vamos usar só os canais que autorizaste."}
                            </p>
                            <dl className="mx-auto mt-6 max-w-md rounded-2xl bg-neutral-100 px-5 py-4 text-left text-sm">
                                <div className="flex justify-between py-1">
                                    <dt className="font-bold">Email</dt>
                                    <dd>{yesNo(data.email)}</dd>
                                </div>
                                <div className="flex justify-between py-1">
                                    <dt className="font-bold">WhatsApp</dt>
                                    <dd>{yesNo(data.whatsapp)}</dd>
                                </div>
                            </dl>
                            <p className="mt-4 text-sm text-neutral-600">
                                Registado em {savedAt}. Podes voltar a esta página pelo mesmo link para mudar.
                            </p>
                            <Button type="button" variant="secondary" onClick={() => setEditing(true)} className="mt-4 min-h-[44px]">
                                Mudar outra vez
                            </Button>
                        </div>
                    )}
                </main>
            </div>
            <GuestFooter />
        </>
    );
}
