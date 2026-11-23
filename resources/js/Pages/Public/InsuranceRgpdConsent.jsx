import { useEffect, useRef, useState } from "react";
import { router, useForm } from "@inertiajs/react";
import SeoHead from "@/Components/SeoHead";
import { useAskDialog } from "@/Components/AskDialog";
import { Button } from "@/Components/ui/button";
import { displayDateTime, insurancePolicyLabel, insuranceProposalLabel } from "@/lib/insuranceRgpd";
import RgpdPageContactSection from "@/Components/ContactConsent/RgpdPageContactSection";

/**
 * Página pública do consentimento RGPD de uma pessoa (tomador ou pessoa segura)
 * numa proposta de seguro (LF-1113 fase 1b). Telemóvel primeiro, tratamento por
 * «você». Estados: pending (formulário), accepted (recibo + retirar),
 * rejected (resposta registada), withdrawn (consentimento retirado). LF-1773: no link do tomador, a
 * secção «Como prefere ser contactado?» em todos os estados (com a flag).
 * LF-101108: while pending it sits inside the answer form, right above «Aceito».
 */
export default function InsuranceRgpdConsent({ state, token, clientName, data, insuranceType = null, entity = null, signedAt, rejectedAt, contact = null, proposalCancelled = false, ccRead = null, refusalErases = false, erased = false, healthData = false, ccReadContested = null, ccReadable = true, erasurePending = false, hasPolicy = false, policyActive = false }) {
    const [ask, askDialog] = useAskDialog();
    const { data: form, setData, post, processing, errors, setError, clearErrors } = useForm({ terms_accepted: false, cc_read_answer: "", nif: "" });
    const [busy, setBusy] = useState(false);
    // LF-1773 — «Aceito» / «Não aceito» also send the contact section's changed answers.
    const contactRef = useRef(null);
    const withContact = (send, options) => (contactRef.current ? contactRef.current.prepare(send, options) : send(null));
    // LF-1923 — set while «Aceito» / «Não aceito» is on its way (and, LF-101105, once a withdrawal went through).
    const answering = useRef(false);
    // LF-101108 — «Aceito» / «Não aceito» went out from this page: the contact section that
    // mounts below the result reads its saved box through that result (no second live region).
    const [answeredHere, setAnsweredHere] = useState(false);
    // LF-101108 — the both-«Não» warning open in the answer form: its two buttons are the only way on.
    const [contactWarning, setContactWarning] = useState(false);
    // LF-101105 — the button of a refusal on its way: a refused NIF brings the focus back to it.
    const refuser = useRef(null);
    const postRgpd = (routeName, body) => router.post(route(routeName, { token }), body, {
        onStart: () => {
            answering.current = true;
            setAnsweredHere(true);
            setBusy(true);
        },
        onError: (serverErrors) => {
            setError(serverErrors);
            contactRef.current?.showServerErrors(serverErrors);
        },
        onFinish: () => setBusy(false),
    });

    // LF-101106 — with a policy no reads happen, so none are mentioned; an annulled policy
    // (hasPolicy, not policyActive) is not «em vigor»: only the team is told. `verb`: «será» / «foi».
    const policyInForce = (verb) => (policyActive
        ? `A sua apólice mantém-se em vigor e a equipa ${verb} avisada. Se quiser anular o seguro, fale com a sua consultora ou o seu consultor.`
        : `A equipa ${verb} avisada.`);
    // LF-1773 — the emission wizard already read the CC: say so, never «we will not read it».
    const noMoreReads = hasPolicy
        ? policyInForce("foi")
        : ccRead
        ? `Não faremos mais leituras automáticas dos seus documentos. A leitura feita a ${ccRead.date} serviu apenas para preencher a proposta.`
        : "Não faremos a leitura automática dos seus documentos.";
    // U6 — before the click, with a policy.
    const policyKept = policyInForce("será");
    // LF-101106 — an active policy: said below the buttons and read with «Não aceito».
    const policyKeptHint = policyActive ? "insurance_rgpd_policy_kept" : undefined;

    const answerFormShown = state === "pending" && !proposalCancelled;
    // LF-1923 — once answered the form is gone: its result takes the focus (never
    // <body>) and reads the contact result shown with it as its description.
    useEffect(() => {
        if (busy || !answering.current) return;
        answering.current = false;
        const refused = refuser.current;
        refuser.current = null;
        // LF-101105 — a refusal the server sent back (a wrong NIF, said right below its button, the
        // cancelled proposal's too): that button, enabled again, with the error scrolled into view.
        if (state === "pending" && refused?.isConnected) {
            refused.focus();
            document.getElementById("reject_nif_error")?.scrollIntoView({ block: "nearest" });
        } else if (!answerFormShown) document.getElementById("insurance-rgpd-result")?.focus();
    }, [busy, answerFormShown]);
    const contactResult = contact?.savedAt ? "rgpd-contact-saved" : undefined;

    const blocksAccept = (values) => !values.terms_accepted || (ccRead && values.cc_read_answer === "");
    const acceptBlocked = blocksAccept(form);
    // LF-101108 — the both-«Não» warning keeps «Aceito» waiting until it is confirmed: what is
    // posted then is the consent form on screen at that moment, never the one at the press.
    const formNow = useRef(form);
    formNow.current = form;
    // LF-1925 — the hint names what is missing: the required box first, then the CC question.
    const acceptHint = form.terms_accepted && ccRead && form.cc_read_answer === ""
        ? "Responda à pergunta sobre a leitura do seu Cartão de Cidadão para continuar."
        : "Marque a autorização obrigatória acima para continuar.";
    // LF-1925 — «Aceito» covers the automatic CC reading; after a wizard reading it would be a new one.
    const ccReadingNotice = `Para preencher a proposta, podemos ${ccRead ? "voltar a " : ""}ler automaticamente o nome e a data de nascimento do seu Cartão de Cidadão, sempre revistos por uma pessoa.`;
    const ccReadingContested = "Como não autorizou a leitura, não faremos leituras automáticas do seu Cartão de Cidadão.";

    // «19/11/2026, 11:54», as on the proposal detail (no seconds).
    const formatDate = displayDateTime;

    const accept = (e) => {
        e.preventDefault();
        // LF-101105 — a refusal's wrong NIF is no longer the answer: never left on the withdrawal field.
        clearErrors("nif");
        // LF-1923: the unchanged contact choices shown count as the client's answer too.
        withContact((contactAnswers) => {
            const current = formNow.current;
            // Unticked while the warning was open: nothing is signed; the «Aceito» hint says
            // what is missing and the focus goes to it. (A press already blocked is left to the server, as before.)
            if (blocksAccept(current) && !blocksAccept(form)) {
                document.getElementById(current.terms_accepted ? "cc_read_answer_confirm" : "terms_accepted")?.focus();
                return;
            }
            postRgpd("public.insurance-rgpd.accept", {
                terms_accepted: current.terms_accepted,
                // LF-1773 (D): after a wizard reading, the person confirms or contests it (required).
                ...(ccRead ? { cc_read_answer: current.cc_read_answer } : {}),
                ...(contactAnswers ? { contact: contactAnswers } : {}),
            });
        }, { recordUnchanged: true });
    };

    // LF-1773 — without a policy, refusing or withdrawing cancels the proposal and erases its data.
    const erasesOn = (verb) => (proposalCancelled
        ? `Ao ${verb}, os seus dados e documentos são apagados.`
        : `Ao ${verb}, a proposta de seguro é cancelada e os seus dados e documentos são apagados.`);
    // W5 — a cancelled proposal (no policy, not erased): the person can still refuse, which erases.
    const canRefuseCancelled = proposalCancelled && !erased && state === "pending";

    // MED-1 (20/11) — the refusal cancels and erases: like the withdrawal, the person's NIF confirms it.
    const reject = async (e) => {
        const button = e?.currentTarget;
        const nif = await ask({
            title: canRefuseCancelled ? "Recusar e apagar os seus dados?" : "Tem a certeza de que não aceita?",
            message: `${refusalErases || canRefuseCancelled ? erasesOn("não aceitar") : hasPolicy ? policyKept : noMoreReads} Pode pedir esclarecimentos à sua consultora ou ao seu consultor antes de decidir.`,
            confirmLabel: canRefuseCancelled ? "Recusar e apagar os meus dados" : "Não aceito",
            cancelLabel: "Voltar",
            tone: "danger",
            input: { label: "O seu NIF, para confirmar", required: true, single: true, maxLength: 20 },
        });
        if (nif === null) return;
        clearErrors("nif");
        withContact((contactAnswers) => {
            refuser.current = button;
            postRgpd("public.insurance-rgpd.reject", { nif, ...(contactAnswers ? { contact: contactAnswers } : {}) });
        });
    };
    // A missing or wrong NIF on the refusal: said below its button (the withdrawal
    // form, which shows its own `nif` error, is never on the same page).
    const rejectNifError = errors.nif ? <p id="reject_nif_error" role="alert" className="mt-2 text-xs font-bold text-red-600">{errors.nif}</p> : null;

    const withdraw = async (e) => {
        e?.preventDefault();
        if (!(await ask({
            title: proposalCancelled && !erased && refusalErases ? "Retirar o consentimento e apagar os seus dados?" : "Retirar o consentimento?",
            // LF-101107 — erasure only when it happens: a proposal cancelled with a policy keeps its data.
            message: refusalErases ? erasesOn("retirar") : hasPolicy ? policyKept : "A leitura automática do seu Cartão de Cidadão deixa de estar disponível nesta proposta.",
            confirmLabel: proposalCancelled && !erased && refusalErases ? "Retirar e apagar os meus dados" : "Retirar o consentimento",
            cancelLabel: "Voltar",
            tone: "danger",
        }))) return;
        setBusy(true);
        post(route("public.insurance-rgpd.withdraw", { token }), {
            // LF-101105 — done: its result takes the focus, as after a refusal.
            onSuccess: () => {
                answering.current = true;
            },
            onFinish: () => setBusy(false),
            // A wrong NIF: back to the field, so the error is read where it is.
            onError: () => document.getElementById("withdraw_nif")?.focus(),
        });
    };

    const rows = data
        ? [
              ["Nome", data.name],
              ["Data de nascimento", data.birth_date],
              ["Email", data.email, true],
              ["Documentos", data.documents],
          ].filter(([, value]) => value)
        : [];

    return (
        // LF-1924 — the same shell as the credit and real estate RGPD pages (flame, wide card).
        <div className="relative flex min-h-screen w-full items-center justify-center overflow-hidden bg-neutral-100 px-4 py-10 font-sans">
            <SeoHead title="Consentimento RGPD — Seguros" noindex />
            {askDialog}
            <img
                src="/img/rgpd-flame.webp"
                alt=""
                aria-hidden="true"
                className="pointer-events-none absolute bottom-0 right-[2%] z-0 w-[42%] max-w-[560px] translate-y-[16%] select-none"
            />
            <main className="relative z-10 mx-auto w-full max-w-5xl rounded-2xl bg-white px-6 py-12 text-left shadow-[0_12px_40px_rgba(0,0,0,0.08)] sm:px-16 sm:py-16">
                {/* LF-1773 — the proposal is cancelled: nothing to answer (withdrawing stays possible). */}
                {proposalCancelled && !(state === "accepted" && !erased) && (
                    <div role="status" id={state === "pending" ? "insurance-rgpd-result" : undefined} tabIndex={-1} aria-describedby={contactResult} className="mb-5 outline-none" data-testid="insurance-rgpd-proposal-cancelled">
                        {/* The page's heading when nothing else is shown; below it, the other states keep theirs. */}
                        {state === "pending" || erased
                            ? <h1 className="text-2xl font-black text-black sm:text-4xl">Proposta cancelada</h1>
                            : <h2 className="text-xl font-black text-black sm:text-2xl">Proposta cancelada</h2>}
                        {canRefuseCancelled ? (
                            <>
                                <p className="mt-3 rounded-lg bg-neutral-100 px-3 py-2 text-sm font-bold text-black">A proposta de seguro foi cancelada. Se não quiser que guardemos os seus dados, pode recusar o consentimento.</p>
                                <Button className="mt-4 w-full sm:w-auto" variant="secondary" size="lg" type="button" onClick={reject} disabled={processing || busy} aria-describedby={errors.nif ? "reject_nif_error" : undefined}>Recusar e apagar os meus dados</Button>
                                {rejectNifError}
                            </>
                        ) : erased ? (
                            // U9 — erased after someone else's refusal: say it, as the refuser's page does.
                            <p className="mt-3 rounded-lg bg-neutral-100 px-3 py-2 text-sm font-bold text-black">A sua proposta de seguro foi cancelada e os seus dados foram apagados.</p>
                        ) : (
                            <p className="mt-3 rounded-lg bg-neutral-100 px-3 py-2 text-sm font-bold text-black">A sua proposta de seguro foi cancelada. Não precisa de responder a este pedido.</p>
                        )}
                    </div>
                )}

                {answerFormShown && (
                    <form onSubmit={accept} noValidate>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">A sua privacidade é importante para nós</h1>
                        <p className="mt-5 text-lg font-bold text-black sm:text-xl">{clientName ? `Exmo(a). Senhor(a) ${clientName},` : "Exmo(a). Senhor(a),"}</p>
                        {/* LF-101106 — once the policy is issued (annulled too) the answer is about managing it. */}
                        <p className="mt-4 leading-relaxed text-neutral-700">
                            {hasPolicy
                                ? <>Para gerirmos a sua <strong>{insurancePolicyLabel(insuranceType)}</strong> junto da seguradora</>
                                : <>Para analisarmos e emitirmos a sua <strong>{insuranceProposalLabel(insuranceType)}</strong></>}
                            {entity ? <>, o <strong>{entity}</strong></> : ""} precisa da sua autorização para tratar os seus dados pessoais.
                        </p>

                        <h2 className="mt-8 text-base font-bold text-black">Confira os seus dados</h2>
                        <div className="mt-2 overflow-hidden rounded-2xl">
                            {/* LF-101108 — a value keeps its words whole (the label wraps instead); only the
                                email may shrink, so one longer than the row breaks inside it. */}
                            {rows.map(([label, value, mayBreak]) => (
                                <div key={label} className="flex items-center justify-between gap-4 border-b border-white bg-neutral-100 px-5 py-3 text-sm last:border-0">
                                    <span className="font-bold text-black">{label}</span>
                                    <span className={`${mayBreak ? "min-w-0 " : ""}break-words text-right text-neutral-700`}>{value}</span>
                                </div>
                            ))}
                        </div>
                        <p className="mt-2 text-xs text-neutral-600">Se algum dado estiver errado, peça a correção à sua consultora ou ao seu consultor antes de responder.</p>
                        {ccRead && (
                            <p className="mt-3 rounded-lg bg-neutral-100 px-3 py-2 text-sm text-neutral-800" data-testid="insurance-rgpd-cc-read">
                                O seu Cartão de Cidadão foi lido automaticamente a {ccRead.date}, para preencher esta proposta, com a autorização que deu {ccRead.consultant ? `a ${ccRead.consultant}` : "à sua consultora ou ao seu consultor"}. A imagem usada nessa leitura não foi guardada; os dados lidos (nome, data de nascimento e outros dados de identificação do cartão) ficaram na proposta, revistos pela sua consultora ou pelo seu consultor.{ccRead.copyKept ? " A cópia do seu Cartão de Cidadão carregada pela sua consultora ou pelo seu consultor fica junto da proposta." : ""}
                            </p>
                        )}

                        <h2 className="mt-8 text-base font-bold text-black">Para que usamos os seus dados</h2>
                        {/* LF-1925 — the required purpose covers the automatic CC reading: said here (also after a
                            wizard reading). While the person answers «Não autorizei» the same place says the reading
                            is blocked; both texts share one grid cell, so the swap never moves the radios below.
                            The reading only reads a CC: no notice for a passport, residence permit or other.
                            LF-101106: none once a policy exists — the CC is no longer read (InsuranceRgpdController). */}
                        <p className="mt-2 text-sm text-neutral-700">
                            {hasPolicy ? "Gerir a sua apólice de seguro junto da seguradora" : "Analisar e emitir a proposta de seguro junto da seguradora"}{healthData ? ", incluindo os seus dados de saúde (peso, altura e respostas às questões de saúde)" : ""}.
                        </p>
                        {hasPolicy ? null : ccRead ? (
                            <div className="mt-2 grid text-sm text-neutral-700" aria-live="polite">
                                {[[ccReadingNotice, form.cc_read_answer !== "contest"], [ccReadingContested, form.cc_read_answer === "contest"]].map(([text, shown]) => (
                                    <p key={text} className={`col-start-1 row-start-1 ${shown ? "" : "invisible"}`} aria-hidden={shown ? undefined : "true"} data-testid={shown ? "insurance-rgpd-cc-reading-notice" : undefined}>{text}</p>
                                ))}
                            </div>
                        ) : ccReadable ? (
                            <p className="mt-2 text-sm text-neutral-700" data-testid="insurance-rgpd-cc-reading-notice">{ccReadingNotice}</p>
                        ) : null}
                        <label htmlFor="terms_accepted" className="mt-3 flex cursor-pointer items-start gap-3 text-sm text-neutral-700">
                            <input id="terms_accepted" type="checkbox" checked={form.terms_accepted} onChange={(e) => setData("terms_accepted", e.target.checked)} className="mt-0.5 h-4 w-4 flex-shrink-0 rounded-none border-neutral-400 text-accent-ink focus:ring-2 focus:ring-neutral-800 focus:ring-offset-2" />
                            <span>
                                Li e aceito o tratamento dos meus dados para esta finalidade, de acordo com a{" "}
                                <a href={route("privacy-policy")} target="_blank" rel="noopener noreferrer" className="font-bold text-accent-ink underline">Política de Privacidade</a>.
                            </span>
                        </label>
                        {errors.terms_accepted && <p className="mt-2 text-xs font-bold text-red-600">{errors.terms_accepted}</p>}

                        {ccRead ? (
                            <fieldset className="mt-5" data-testid="insurance-rgpd-cc-read-answer" aria-describedby={errors.cc_read_answer ? "cc_read_answer_error" : undefined}>
                                <legend className="text-sm font-bold text-black">Autorizou a leitura do seu Cartão de Cidadão feita a {ccRead.date}?</legend>
                                {[["confirm", "Confirmo que autorizei essa leitura"], ["contest", "Não autorizei a leitura do meu Cartão de Cidadão"]].map(([value, label]) => (
                                    <label key={value} htmlFor={`cc_read_answer_${value}`} className="mt-2 flex cursor-pointer items-start gap-3 text-sm text-neutral-700">
                                        <input id={`cc_read_answer_${value}`} type="radio" name="cc_read_answer" value={value} checked={form.cc_read_answer === value} onChange={() => setData("cc_read_answer", value)} className="mt-0.5 h-4 w-4 flex-shrink-0 border-neutral-400 text-accent-ink focus:ring-2 focus:ring-neutral-800 focus:ring-offset-2" />
                                        <span>{label}</span>
                                    </label>
                                ))}
                                {errors.cc_read_answer && <p id="cc_read_answer_error" role="alert" className="mt-2 text-xs font-bold text-red-600">{errors.cc_read_answer}</p>}
                            </fieldset>
                        ) : null}

                        {/* LF-101108 — the contact choices right above the answer: «Aceito» records them
                            (LF-1923), so no «Guardar preferências» and no sentence pointing further down. */}
                        {contact && <RgpdPageContactSection ref={contactRef} token={token} contact={contact} consentPending onWarningChange={setContactWarning} />}
                        {/* LF-101108 — hidden, not unmounted, while the warning is open: the same «Não aceito»
                            node takes the focus back after a refused NIF. */}
                        <div hidden={contactWarning} data-testid="insurance-rgpd-answer-row">
                            {/* Side by side from sm, stacked on a phone: refusing stays as visible as accepting. */}
                            <div className="mt-8 flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                                <Button variant="primary" size="lg" type="submit" disabled={processing || busy || acceptBlocked} aria-describedby={acceptBlocked ? "insurance_rgpd_accept_hint" : undefined}>{processing || busy ? "A registar…" : "Aceito"}</Button>
                                <Button variant="secondary" size="lg" type="button" onClick={reject} disabled={processing || busy} aria-describedby={[policyKeptHint, errors.nif && "reject_nif_error"].filter(Boolean).join(" ") || undefined}>Não aceito</Button>
                            </div>
                            {policyKeptHint && <p id={policyKeptHint} className="mt-3 text-sm text-neutral-700" data-testid="insurance-rgpd-policy-kept">Se não aceitar, a sua apólice mantém-se em vigor.</p>}
                            {rejectNifError}
                            {acceptBlocked && (
                                <p id="insurance_rgpd_accept_hint" className="mt-3 text-sm text-neutral-700" data-testid="insurance-rgpd-accept-hint">{acceptHint}</p>
                            )}
                        </div>
                        <p className="mt-4 text-xs text-neutral-600">Pode retirar o consentimento a qualquer momento neste mesmo link.</p>
                    </form>
                )}

                {state === "accepted" && !erased && (
                    <div>
                        {/* U8 / LF-101107 — cancelled after signing: no «Obrigado» nor green box; the notice first,
                            then the consent on record as a plain line. The result wraps both, so the focus reads
                            the outcome whole (cancelled, consent kept); «retirar» said once, right above the form. */}
                        {proposalCancelled ? (
                            <>
                                <h1 className="text-2xl font-black text-black sm:text-4xl">Proposta cancelada</h1>
                                <div role="status" id="insurance-rgpd-result" tabIndex={-1} aria-describedby={contactResult} className="outline-none">
                                    <p className="mt-3 rounded-lg bg-neutral-100 px-3 py-2 text-sm font-bold text-black" data-testid="insurance-rgpd-proposal-cancelled">
                                        {refusalErases ? "A proposta de seguro foi cancelada." : erasurePending ? "A proposta de seguro foi cancelada e os seus dados vão ser apagados." : "A sua proposta de seguro foi cancelada."}
                                    </p>
                                    <p className="mt-3 text-sm text-neutral-700">Consentimento registado{signedAt ? ` a ${formatDate(signedAt)}` : ""}.</p>
                                    {/* Nothing to withdraw: the next step, as the refused and withdrawn states say it. */}
                                    {erasurePending && <p className="mt-3 text-sm text-neutral-700">Se tiver dúvidas, peça esclarecimentos à sua consultora ou ao seu consultor.</p>}
                                </div>
                            </>
                        ) : (
                            <>
                                <h1 className="text-2xl font-black text-black sm:text-4xl">Obrigado{clientName ? `, ${clientName.split(" ")[0]}` : ""}</h1>
                                <p role="status" id="insurance-rgpd-result" tabIndex={-1} aria-describedby={contactResult} className="mt-3 rounded-lg bg-emerald-100 px-3 py-2 text-sm text-emerald-900 outline-none">Consentimento registado{signedAt ? ` a ${formatDate(signedAt)}` : ""}.</p>
                                {hasPolicy ? null : <p className="mt-3 text-neutral-700">A sua consultora ou o seu consultor já pode avançar com a proposta de seguro.</p>}
                            </>
                        )}
                        {ccReadContested && <p role="status" className="mt-3 rounded-lg bg-neutral-100 px-3 py-2 text-sm text-neutral-800" data-testid="insurance-rgpd-cc-read-contested">
                            Registámos que não autorizou a leitura do seu Cartão de Cidadão.{" "}
                            {/* LF-101107 — a cancelled proposal asks for no document again: only what happens to the copy. */}
                            {proposalCancelled
                                ? { deleted: "A cópia foi apagada.", pending: "A cópia vai ser apagada." }[ccReadContested] ?? ""
                                : { deleted: "A cópia foi apagada e a sua consultora ou o seu consultor vai pedir-lhe de novo o documento de identificação.", pending: "A cópia vai ser apagada e a sua consultora ou o seu consultor vai pedir-lhe de novo o documento de identificação." }[ccReadContested] ?? "A sua consultora ou o seu consultor vai pedir-lhe de novo o documento de identificação."}
                        </p>}
                        {/* LF-101107 — another person's answer already has the data on its way out: nothing to withdraw. */}
                        {!(proposalCancelled && erasurePending) && (
                            <>
                                <p className="mt-3 text-sm text-neutral-700">{proposalCancelled && refusalErases ? "Se não quiser que guardemos os seus dados, pode retirar o consentimento aqui:" : "Se mudar de ideias, pode retirar o consentimento aqui:"}</p>
                                <form onSubmit={withdraw} data-testid="insurance-rgpd-withdraw">
                                    <label htmlFor="withdraw_nif" className="mt-2 block text-sm font-semibold text-neutral-900">O seu NIF, para confirmar</label>
                                    <input
                                        id="withdraw_nif"
                                        name="nif"
                                        inputMode="numeric"
                                        autoComplete="off"
                                        maxLength={20}
                                        value={form.nif}
                                        onChange={(e) => setData("nif", e.target.value)}
                                        aria-invalid={errors.nif ? "true" : undefined}
                                        aria-describedby={errors.nif ? "withdraw_nif_error" : undefined}
                                        className={`mt-1 block w-full rounded-full border px-4 py-2 text-base sm:max-w-xs ${errors.nif ? "border-red-600" : "border-neutral-500"}`}
                                    />
                                    {errors.nif && <p id="withdraw_nif_error" role="alert" className="mt-2 text-xs font-bold text-red-600">{errors.nif}</p>}
                                    <Button className="mt-3 w-full sm:w-auto" variant="secondary" size="lg" type="submit" disabled={processing || busy || form.nif.trim() === ""}>Retirar o consentimento</Button>
                                </form>
                            </>
                        )}
                    </div>
                )}

                {(state === "rejected" || state === "withdrawn") && (
                    <div role="status" id="insurance-rgpd-result" tabIndex={-1} aria-describedby={contactResult} className="outline-none">
                        {/* LF-101107 — a withdrawal is not a refusal: its own heading and a neutral box, no red. */}
                        {state === "withdrawn" ? (
                            <>
                                <h1 className="text-2xl font-black text-black sm:text-4xl">Consentimento retirado</h1>
                                <p className="mt-3 rounded-lg bg-neutral-100 px-3 py-2 text-sm text-neutral-800">Retirou o consentimento{rejectedAt ? ` a ${formatDate(rejectedAt)}` : ""}.</p>
                            </>
                        ) : (
                            <>
                                <h1 className="text-2xl font-black text-black sm:text-4xl">Resposta registada</h1>
                                <p className="mt-3 rounded-lg bg-red-100 px-3 py-2 text-sm text-red-900">Não aceitou o tratamento dos seus dados{rejectedAt ? ` (${formatDate(rejectedAt)})` : ""}.</p>
                            </>
                        )}
                        <p className="mt-3 text-neutral-700">{erased ? "A proposta de seguro foi cancelada e os seus dados foram apagados." : erasurePending ? "A proposta de seguro foi cancelada e os seus dados vão ser apagados." : noMoreReads} Se tiver dúvidas, peça esclarecimentos à sua consultora ou ao seu consultor.</p>
                    </div>
                )}

                {/* Once answered (and on a cancelled proposal): below the result, saved on its own. */}
                {contact && !answerFormShown && <RgpdPageContactSection ref={contactRef} token={token} contact={contact} withConsentAnswer={answeredHere} />}
            </main>
        </div>
    );
}
