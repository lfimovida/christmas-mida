import { useEffect, useRef, useState } from "react";
import { router, useForm } from "@inertiajs/react";
import SeoHead from "@/Components/SeoHead";
import { useAskDialog } from "@/Components/AskDialog";
import { Button } from "@/Components/ui/button";
import { contactChoicesText, displayDateTime, insuranceProposalLabel } from "@/lib/insuranceRgpd";
import RgpdPageContactSection from "@/Components/ContactConsent/RgpdPageContactSection";

/**
 * Página pública do consentimento RGPD de uma pessoa (tomador ou pessoa segura)
 * numa proposta de seguro (LF-1113 fase 1b). Telemóvel primeiro, tratamento por
 * «você». Estados: pending (formulário), accepted (recibo + retirar),
 * withdrawn / rejected (resposta registada). LF-1773: no link do tomador, a
 * secção «Como prefere ser contactado?» em todos os estados (com a flag).
 */
export default function InsuranceRgpdConsent({ state, token, clientName, data, insuranceType = null, entity = null, signedAt, rejectedAt, contact = null, proposalCancelled = false, ccRead = null, refusalErases = false, erased = false, healthData = false, ccReadingDeclined = false, ccReadContested = null, erasurePending = false, hasPolicy = false }) {
    const [ask, askDialog] = useAskDialog();
    const { data: form, setData, post, processing, errors, setError, clearErrors } = useForm({ terms_accepted: false, cc_reading: false, cc_read_answer: "", nif: "" });
    const [busy, setBusy] = useState(false);
    // LF-1773 — «Aceito» / «Não aceito» also send the contact section's changed answers.
    const contactRef = useRef(null);
    const withContact = (send, options) => (contactRef.current ? contactRef.current.prepare(send, options) : send(null));
    // LF-1923 — set while «Aceito» / «Não aceito» is on its way.
    const answering = useRef(false);
    const postRgpd = (routeName, body) => router.post(route(routeName, { token }), body, {
        onStart: () => {
            answering.current = true;
            setBusy(true);
        },
        onError: (serverErrors) => {
            setError(serverErrors);
            contactRef.current?.showServerErrors(serverErrors);
        },
        onFinish: () => setBusy(false),
    });

    // LF-1773 — the emission wizard already read the CC: say so, never «we will not read it».
    const noMoreReads = hasPolicy
        ? "A sua apólice mantém-se em vigor. Deixámos de fazer leituras automáticas dos seus documentos e a equipa foi avisada. Se quiser anular o seguro, fale com a sua consultora ou o seu consultor."
        : ccRead
        ? `Não faremos mais leituras automáticas dos seus documentos. A leitura feita a ${ccRead.date} serviu apenas para preencher a proposta.`
        : "Não faremos a leitura automática dos seus documentos.";
    // U6 — before the click, with a policy.
    const policyKept = "A sua apólice mantém-se em vigor. Deixaremos de fazer leituras automáticas dos seus documentos e a equipa será avisada. Se quiser anular o seguro, fale com a sua consultora ou o seu consultor.";

    const answerFormShown = state === "pending" && !proposalCancelled;
    // LF-1923 — once answered the form is gone: its result takes the focus (never
    // <body>) and reads the contact result shown with it as its description.
    useEffect(() => {
        if (busy || !answering.current) return;
        answering.current = false;
        if (!answerFormShown) document.getElementById("insurance-rgpd-result")?.focus();
    }, [busy, answerFormShown]);
    const contactResult = contact?.savedAt ? "rgpd-contact-saved" : undefined;

    // LF-1923 — «Aceito» also records the contact choices shown: said right above it, live.
    const [contactChoices, setContactChoices] = useState(contact?.answers ?? null);
    const contactConfirm = contact && contactChoices && contactChoices.email != null && contactChoices.whatsapp != null && (contactChoices.email || contactChoices.whatsapp)
        ? `Ao aceitar, confirma também como prefere ser contactado: ${contactChoicesText(contactChoices)} (pode mudar mais abaixo).`
        : null;
    const acceptBlocked = !form.terms_accepted || (ccRead && form.cc_read_answer === "");

    // «19/11/2026, 11:54», as on the proposal detail (no seconds).
    const formatDate = displayDateTime;

    const accept = (e) => {
        e.preventDefault();
        // LF-1923: the unchanged contact choices shown count as the client's answer too.
        withContact((contactAnswers) => postRgpd("public.insurance-rgpd.accept", {
            terms_accepted: form.terms_accepted,
            // LF-1773 (D): after a wizard reading, the required confirm/contest answer replaces the optional box.
            ...(ccRead ? { cc_read_answer: form.cc_read_answer } : {}),
            cc_reading: ccRead && form.cc_read_answer !== "confirm" ? false : form.cc_reading,
            ...(contactAnswers ? { contact: contactAnswers } : {}),
        }), { recordUnchanged: true });
    };

    // LF-1773 — without a policy, refusing or withdrawing cancels the proposal and erases its data.
    const erasesOn = (verb) => (proposalCancelled
        ? `Ao ${verb}, os seus dados e documentos são apagados.`
        : `Ao ${verb}, a proposta de seguro é cancelada e os seus dados e documentos são apagados.`);
    // W5 — a cancelled proposal (no policy, not erased): the person can still refuse, which erases.
    const canRefuseCancelled = proposalCancelled && !erased && state === "pending";

    // MED-1 (20/11) — the refusal cancels and erases: like the withdrawal, the person's NIF confirms it.
    const reject = async () => {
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
        withContact((contactAnswers) => postRgpd("public.insurance-rgpd.reject", { nif, ...(contactAnswers ? { contact: contactAnswers } : {}) }));
    };
    // A missing or wrong NIF on the refusal: said below its button (the withdrawal
    // form, which shows its own `nif` error, is never on the same page).
    const rejectNifError = errors.nif ? <p id="reject_nif_error" role="alert" className="mt-2 text-xs font-bold text-red-600">{errors.nif}</p> : null;

    const withdraw = async (e) => {
        e?.preventDefault();
        if (!(await ask({
            title: proposalCancelled && !erased && refusalErases ? "Retirar o consentimento e apagar os seus dados?" : "Retirar o consentimento?",
            message: refusalErases || (proposalCancelled && !erased) ? erasesOn("retirar") : hasPolicy ? policyKept : "A leitura automática do seu Cartão de Cidadão deixa de estar disponível nesta proposta.",
            confirmLabel: proposalCancelled && !erased && refusalErases ? "Retirar e apagar os meus dados" : "Retirar o consentimento",
            cancelLabel: "Voltar",
            tone: "danger",
        }))) return;
        setBusy(true);
        post(route("public.insurance-rgpd.withdraw", { token }), {
            onFinish: () => setBusy(false),
            // A wrong NIF: back to the field, so the error is read where it is.
            onError: () => document.getElementById("withdraw_nif")?.focus(),
        });
    };

    const rows = data
        ? [
              ["Nome", data.name],
              ["Data de nascimento", data.birth_date],
              ["Email", data.email],
              ["Documentos", data.documents],
          ].filter(([, value]) => value)
        : [];

    return (
        <div className="min-h-screen w-full bg-neutral-100 px-0 py-0 font-sans sm:flex sm:items-start sm:justify-center sm:px-4 sm:py-10">
            <SeoHead title="Consentimento RGPD — Seguros" noindex />
            {askDialog}
            <main className="mx-auto w-full max-w-md overflow-hidden bg-white shadow-[0_12px_40px_rgba(0,0,0,0.08)] sm:rounded-2xl">
                <div className="bg-neutral-900 px-5 py-4 font-black tracking-wide text-white">
                    L<span className="text-accent">&amp;</span>F Seguros
                </div>
                <div className="px-5 pb-7 pt-6">
                    {/* LF-1773 — the proposal is cancelled: nothing to answer (withdrawing stays possible). */}
                    {proposalCancelled && !(state === "accepted" && !erased) && (
                        <div role="status" id={state === "pending" ? "insurance-rgpd-result" : undefined} tabIndex={-1} aria-describedby={contactResult} className="mb-5 outline-none" data-testid="insurance-rgpd-proposal-cancelled">
                            {/* The page's heading when nothing else is shown; below it, the other states keep theirs. */}
                            {state === "pending" || erased
                                ? <h1 className="text-2xl font-black text-black">Proposta cancelada</h1>
                                : <h2 className="text-xl font-black text-black">Proposta cancelada</h2>}
                            {canRefuseCancelled ? (
                                <>
                                    <p className="mt-3 rounded-lg bg-neutral-100 px-3 py-2 text-sm font-bold text-black">A proposta de seguro foi cancelada. Se não quiser que guardemos os seus dados, pode recusar o consentimento.</p>
                                    <Button className="mt-3 w-full" variant="secondary" size="lg" type="button" onClick={reject} disabled={processing || busy} aria-describedby={errors.nif ? "reject_nif_error" : undefined}>Recusar e apagar os meus dados</Button>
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
                            <h1 className="text-2xl font-black text-black">A sua privacidade é importante para nós</h1>
                            <p className="mt-3 text-neutral-700">{clientName ? `Exmo(a). Senhor(a) ${clientName},` : "Exmo(a). Senhor(a),"}</p>
                            <p className="mt-2 text-neutral-700">
                                Para analisarmos e emitirmos a sua <strong>{insuranceProposalLabel(insuranceType)}</strong>
                                {entity ? <>, o <strong>{entity}</strong></> : ""} precisa da sua autorização para tratar os seus dados pessoais.
                            </p>

                            <h2 className="mt-5 text-base font-bold text-black">Confira os seus dados</h2>
                            <div className="mt-2 overflow-hidden rounded-2xl">
                                {rows.map(([label, value]) => (
                                    <div key={label} className="flex justify-between gap-3 border-b border-white bg-neutral-200 px-4 py-2.5 text-sm last:border-0">
                                        <span className="font-bold text-black">{label}</span>
                                        <span className="break-all text-right text-neutral-600">{value}</span>
                                    </div>
                                ))}
                            </div>
                            <p className="mt-2 text-xs text-neutral-600">Se algum dado estiver errado, peça a correção à sua consultora ou ao seu consultor antes de responder.</p>
                            {ccRead && (
                                <p className="mt-3 rounded-lg bg-neutral-100 px-3 py-2 text-sm text-neutral-800" data-testid="insurance-rgpd-cc-read">
                                    O seu Cartão de Cidadão foi lido automaticamente a {ccRead.date}, para preencher esta proposta, com a autorização que deu {ccRead.consultant ? `a ${ccRead.consultant}` : "à sua consultora ou ao seu consultor"}. A imagem usada nessa leitura não foi guardada; os dados lidos (nome, data de nascimento e outros dados de identificação do cartão) ficaram na proposta, revistos pela sua consultora ou pelo seu consultor.{ccRead.copyKept ? " A cópia do seu Cartão de Cidadão carregada pela sua consultora ou pelo seu consultor fica junto da proposta." : ""}
                                </p>
                            )}

                            <h2 className="mt-5 text-base font-bold text-black">Para que usamos os seus dados</h2>
                            {/* LF-1773 (B) — the required purpose; the CC reading is a separate, optional choice. */}
                            <p className="mt-2 text-sm text-neutral-700">
                                Analisar e emitir a proposta de seguro junto da seguradora{healthData ? ", incluindo os seus dados de saúde (peso, altura e respostas às questões de saúde)" : ""}.
                            </p>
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
                                    <legend className="text-sm font-bold text-black">A leitura do seu Cartão de Cidadão a {ccRead.date}</legend>
                                    {[["confirm", "Confirmo que autorizei essa leitura"], ["contest", "Não autorizei a leitura do meu Cartão de Cidadão"]].map(([value, label]) => (
                                        <label key={value} htmlFor={`cc_read_answer_${value}`} className="mt-2 flex cursor-pointer items-start gap-3 text-sm text-neutral-700">
                                            <input id={`cc_read_answer_${value}`} type="radio" name="cc_read_answer" value={value} checked={form.cc_read_answer === value} onChange={() => setData("cc_read_answer", value)} className="mt-0.5 h-4 w-4 flex-shrink-0 border-neutral-400 text-accent-ink focus:ring-2 focus:ring-neutral-800 focus:ring-offset-2" />
                                            <span>{label}</span>
                                        </label>
                                    ))}
                                    {errors.cc_read_answer && <p id="cc_read_answer_error" role="alert" className="mt-2 text-xs font-bold text-red-600">{errors.cc_read_answer}</p>}
                                </fieldset>
                            ) : null}
                            {(!ccRead || form.cc_read_answer === "confirm") && (<>
                            <h3 className="mt-5 text-sm font-bold text-black">Opcional</h3>
                            <label htmlFor="cc_reading" className="mt-2 flex cursor-pointer items-start gap-3 text-sm text-neutral-700" data-testid="insurance-rgpd-cc-reading">
                                <input id="cc_reading" type="checkbox" checked={form.cc_reading} onChange={(e) => setData("cc_reading", e.target.checked)} className="mt-0.5 h-4 w-4 flex-shrink-0 rounded-none border-neutral-400 text-accent-ink focus:ring-2 focus:ring-neutral-800 focus:ring-offset-2" />
                                <span>Ler automaticamente o seu Cartão de Cidadão para preencher o nome e a data de nascimento, sempre revistos por uma pessoa.</span>
                            </label>
                            {!form.cc_reading && <p className="mt-1 pl-7 text-xs text-neutral-600">{ccRead ? "Não faremos mais leituras automáticas dos seus documentos." : "Não faremos a leitura automática dos seus documentos."}</p>}
                            </>)}

                            <div className="mt-5 flex flex-col gap-2">
                                {contactConfirm && <p id="insurance_rgpd_accept_contact" className="text-sm text-neutral-700" data-testid="insurance-rgpd-accept-contact">{contactConfirm}</p>}
                                <Button variant="primary" size="lg" type="submit" disabled={processing || busy || acceptBlocked} aria-describedby={[contactConfirm && "insurance_rgpd_accept_contact", acceptBlocked && "insurance_rgpd_accept_hint"].filter(Boolean).join(" ") || undefined}>{processing || busy ? "A registar…" : "Aceito"}</Button>
                                <Button variant="secondary" size="lg" type="button" onClick={reject} disabled={processing || busy} aria-describedby={errors.nif ? "reject_nif_error" : undefined}>Não aceito</Button>
                            </div>
                            {rejectNifError}
                            {acceptBlocked && (
                                <p id="insurance_rgpd_accept_hint" className="mt-2 text-xs text-neutral-600" data-testid="insurance-rgpd-accept-hint">Marque a autorização obrigatória acima para continuar.</p>
                            )}
                            <p className="mt-4 text-xs text-neutral-600">Pode retirar o consentimento a qualquer momento neste mesmo link.</p>
                        </form>
                    )}

                    {state === "accepted" && !erased && (
                        <div>
                            <h1 className="text-2xl font-black text-black">Obrigado{clientName ? `, ${clientName.split(" ")[0]}` : ""}</h1>
                            <p role="status" id="insurance-rgpd-result" tabIndex={-1} aria-describedby={contactResult} className="mt-3 rounded-lg bg-emerald-100 px-3 py-2 text-sm text-emerald-900 outline-none">Consentimento registado{signedAt ? ` a ${formatDate(signedAt)}` : ""}.</p>
                            {/* U8 — cancelled after signing: the H1 first, then the notice; «retirar» said once. */}
                            {proposalCancelled ? (
                                <p className="mt-3 rounded-lg bg-neutral-100 px-3 py-2 text-sm font-bold text-black" data-testid="insurance-rgpd-proposal-cancelled">
                                    {refusalErases ? "A proposta de seguro foi cancelada. Se não quiser que guardemos os seus dados, pode retirar o consentimento aqui:" : "A sua proposta de seguro foi cancelada."}
                                </p>
                            ) : <p className="mt-3 text-neutral-700">A sua consultora ou o seu consultor já pode avançar com a proposta de seguro.</p>}
                            {ccReadContested && <p role="status" className="mt-3 rounded-lg bg-neutral-100 px-3 py-2 text-sm text-neutral-800" data-testid="insurance-rgpd-cc-read-contested">
                                Registámos que não autorizou a leitura do seu Cartão de Cidadão.{" "}
                                {{ deleted: "A cópia foi apagada e a sua consultora ou o seu consultor vai pedir-lhe de novo o documento de identificação.", pending: "A cópia vai ser apagada e a sua consultora ou o seu consultor vai pedir-lhe de novo o documento de identificação." }[ccReadContested] ?? "A sua consultora ou o seu consultor vai pedir-lhe de novo o documento de identificação."}
                            </p>}
                            {ccReadingDeclined && !ccReadContested && <p className="mt-3 text-sm text-neutral-700" data-testid="insurance-rgpd-cc-reading-declined">{ccRead ? `Confirmou a leitura feita a ${ccRead.date}. Não faremos mais leituras automáticas dos seus documentos.` : "Não autorizou a leitura automática do seu Cartão de Cidadão: não faremos a leitura automática dos seus documentos."}</p>}
                            {!(proposalCancelled && refusalErases) && <p className="mt-3 text-sm text-neutral-700">Se mudar de ideias, pode retirar o consentimento aqui:</p>}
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
                                    className={`mt-1 block w-full rounded-full border px-4 py-2 text-base ${errors.nif ? "border-red-600" : "border-neutral-500"}`}
                                />
                                {errors.nif && <p id="withdraw_nif_error" role="alert" className="mt-2 text-xs font-bold text-red-600">{errors.nif}</p>}
                                <Button className="mt-2 w-full" variant="secondary" size="lg" type="submit" disabled={processing || busy || form.nif.trim() === ""}>Retirar o consentimento</Button>
                            </form>
                        </div>
                    )}

                    {(state === "rejected" || state === "withdrawn") && (
                        <div role="status" id="insurance-rgpd-result" tabIndex={-1} aria-describedby={contactResult} className="outline-none">
                            <h1 className="text-2xl font-black text-black">Resposta registada</h1>
                            <p className="mt-3 rounded-lg bg-red-100 px-3 py-2 text-sm text-red-900">
                                {state === "withdrawn" ? "Retirou o consentimento" : "Não aceitou o tratamento dos seus dados"}{rejectedAt ? ` (${formatDate(rejectedAt)})` : ""}.
                            </p>
                            <p className="mt-3 text-neutral-700">{erased ? "A proposta de seguro foi cancelada e os seus dados foram apagados." : erasurePending ? "A proposta de seguro foi cancelada e os seus dados vão ser apagados." : noMoreReads} Se tiver dúvidas, peça esclarecimentos à sua consultora ou ao seu consultor.</p>
                        </div>
                    )}

                    {contact && <RgpdPageContactSection ref={contactRef} token={token} contact={contact} consentPending={answerFormShown} onChoicesChange={setContactChoices} />}
                </div>
            </main>
        </div>
    );
}
