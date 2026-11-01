import { useState } from "react";
import { useForm } from "@inertiajs/react";
import SeoHead from "@/Components/SeoHead";
import { useAskDialog } from "@/Components/AskDialog";
import { Button } from "@/Components/ui/button";

// Os quatro campos que o proprietário confirma antes de consentir — a mesma
// tabela da página do crédito (Public/RgpdConsent.jsx).
const DATA_FIELDS = [
    { key: "name", label: "Nome", type: "text", placeholder: "Preenche o teu nome" },
    { key: "nif", label: "NIF", type: "text", inputMode: "numeric", maxLength: 9, digitsOnly: true, placeholder: "Preenche o teu NIF" },
    { key: "email", label: "Email", type: "text", placeholder: "Preenche o teu email" },
    { key: "phone", label: "Contacto telefónico", type: "tel", placeholder: "Preenche o teu contacto" },
];

/**
 * Página pública do consentimento RGPD do proprietário de um imóvel
 * (LF-1166 F2). Réplica da página do crédito com o âmbito da mediação
 * imobiliária: quem pede, para quê, o que se trata, e as duas autorizações
 * (obrigatória + marketing opcional).
 */
export default function RealEstateRgpdConsent({ state, token, clientName, clientData, signedAt, rejectedAt, withdrawnAt = null, rejectedExplicit, marketingConsent = null }) {
    const [ask, askDialog] = useAskDialog();
    const { data, setData, post, processing, errors, setError, clearErrors } = useForm({
        name: clientData?.name || "",
        email: clientData?.email || "",
        nif: clientData?.nif || "",
        phone: clientData?.phone || "",
        terms_accepted: false,
        marketing_consent: false,
    });

    const validate = () => {
        const next = {};
        if (!data.name.trim()) next.name = "Indica o teu nome.";
        if (!data.email.trim()) next.email = "Indica o teu email.";
        else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(data.email.trim())) next.email = "Indica um email válido.";
        if (!data.nif.trim()) next.nif = "Indica o teu NIF.";
        else if (data.nif.length !== 9) next.nif = "O NIF deve ter 9 dígitos.";
        if (!data.phone.trim()) next.phone = "Indica o teu contacto telefónico.";
        return next;
    };

    const submit = (e) => {
        e.preventDefault();
        const clientErrors = validate();
        clearErrors();
        if (Object.keys(clientErrors).length > 0) {
            Object.entries(clientErrors).forEach(([field, message]) => setError(field, message));
            return;
        }
        post(route("public.real-estate-rgpd.accept", { token }));
    };

    const handleReject = async () => {
        if (!(await ask({
            title: "Tens a certeza que pretendes RECUSAR o consentimento RGPD?",
            message: "Esta ação não pode ser anulada e o processo de mediação do teu imóvel será encerrado.",
            confirmLabel: "Recusar consentimento",
            tone: "danger",
        }))) return;
        post(route("public.real-estate-rgpd.reject", { token }));
    };

    // LF-252: retirada depois de assinar, confirmada com o NIF.
    const withdrawForm = useForm({ nif: "" });
    const [withdrawOpen, setWithdrawOpen] = useState(false);
    const submitWithdrawal = (e) => {
        e.preventDefault();
        withdrawForm.post(route("public.real-estate-rgpd.withdraw", { token }), { preserveScroll: true });
    };

    const formatDate = (iso) => { try { return iso ? new Date(iso).toLocaleString("pt-PT") : ""; } catch { return iso; } };

    return (
        <div className="relative flex min-h-screen w-full items-center justify-center overflow-hidden bg-neutral-100 px-4 py-10 font-sans">
            <SeoHead title="Consentimento RGPD — Imobiliário" noindex />
            {askDialog}
            <img src="/img/rgpd-flame.webp" alt="" aria-hidden="true" className="pointer-events-none absolute bottom-0 right-[2%] z-0 w-[42%] max-w-[560px] translate-y-[16%] select-none" />

            <div className="relative z-10 mx-auto w-full max-w-5xl rounded-2xl bg-white px-6 py-12 text-left shadow-[0_12px_40px_rgba(0,0,0,0.08)] sm:px-16 sm:py-16">
                {state === "pending" && (
                    <>
                        <h1 className="text-2xl font-black text-black sm:text-4xl">A tua privacidade é importante para nós</h1>
                        <h2 className="mt-5 text-xl font-bold text-black sm:text-2xl">Olá{clientName ? `, ${clientName}` : ""}!</h2>
                        <p className="mt-4 leading-relaxed text-neutral-700">
                            Para podermos angariar, promover e acompanhar a venda do teu imóvel, o <span className="font-bold text-black">Grupo L&amp;F</span> precisa da tua autorização para tratar os teus dados pessoais.
                        </p>

                        <form onSubmit={submit} noValidate>
                            <p className="mt-8 font-bold text-black">Lista de dados que vais consentir que tratemos:</p>
                            <p className="mt-1 text-sm text-neutral-600">Confirma os teus dados e preenche o que estiver em falta.</p>
                            <div className="mt-3 overflow-hidden rounded-2xl">
                                {DATA_FIELDS.map(({ key, label, ...field }) => {
                                    const missing = !String(data[key] || "").trim();
                                    return (
                                        <div key={key} className="flex items-center justify-between gap-4 border-b border-white bg-neutral-100 px-5 py-3 last:border-0">
                                            <label htmlFor={key} className="flex items-center gap-2 text-sm font-bold text-black">
                                                {label}
                                                {missing && <span className="rounded-full bg-accent px-2 py-0.5 text-xs font-bold uppercase tracking-wide text-accent-foreground">Em falta</span>}
                                            </label>
                                            <input id={key} aria-label={label} value={data[key]} onChange={(e) => setData(key, field.digitsOnly ? e.target.value.replace(/\D/g, "") : e.target.value)} type={field.type} inputMode={field.inputMode} maxLength={field.maxLength} placeholder={field.placeholder}
                                                className={missing ? "w-3/5 rounded-full border border-accent bg-white px-3 py-1.5 text-right text-sm text-black placeholder-neutral-400 focus:outline-none focus:ring-2 focus:ring-accent" : "w-3/5 border-0 border-b-2 border-transparent bg-transparent p-0 py-0.5 text-right text-sm text-neutral-600 focus:border-accent focus:text-black focus:outline-none focus:ring-0"} />
                                        </div>
                                    );
                                })}
                            </div>
                            {DATA_FIELDS.map(({ key, label }) => (errors[key] ? <p key={`err-${key}`} className="mt-1 text-xs text-red-600">{label}: {errors[key]}</p> : null))}

                            <p className="mt-8 font-bold text-black">Para que fim:</p>
                            <ul className="mt-3 overflow-hidden rounded-2xl">
                                {["Registo e acompanhamento do processo de angariação do teu imóvel.", "Promoção do imóvel (fotografias, anúncios e divulgação a potenciais compradores).", "Comunicação contigo sobre visitas, propostas recebidas e contrato-promessa."].map((t) => (
                                    <li key={t} className="border-b border-white bg-neutral-100 px-5 py-3 text-sm font-bold text-black last:border-0">{t}</li>
                                ))}
                            </ul>

                            <div className="mt-8 space-y-2.5">
                                <label htmlFor="terms_accepted" className="flex cursor-pointer items-start gap-3">
                                    <input id="terms_accepted" type="checkbox" checked={data.terms_accepted} onChange={(e) => setData("terms_accepted", e.target.checked)} className="mt-0.5 h-4 w-4 flex-shrink-0 rounded-none border-neutral-400 text-accent-ink focus:ring-accent" />
                                    <span className="text-sm leading-relaxed text-neutral-600">
                                        Li e aceito as <a href={route("terms-of-use")} target="_blank" rel="noopener noreferrer" className="font-bold text-accent-ink underline">Condições gerais de utilização</a> e a{" "}
                                        <a href={route("privacy-policy")} target="_blank" rel="noopener noreferrer" className="font-bold text-accent-ink underline">Política de Privacidade</a> do Grupo L&amp;F, autorizando o tratamento dos meus dados para a mediação do meu imóvel (Obrigatório).
                                    </span>
                                </label>
                                <label htmlFor="marketing_consent" className="flex cursor-pointer items-start gap-3">
                                    <input id="marketing_consent" type="checkbox" checked={data.marketing_consent} onChange={(e) => setData("marketing_consent", e.target.checked)} className="mt-0.5 h-4 w-4 flex-shrink-0 rounded-none border-neutral-400 text-accent-ink focus:ring-accent" />
                                    <span className="text-sm leading-relaxed text-neutral-600">Autorizo o Grupo L&amp;F a utilizar as minhas informações de contacto para me enviar novidades, oportunidades e campanhas de marketing (Opcional).</span>
                                </label>
                            </div>
                            {errors.terms_accepted && <p className="mt-2 text-xs font-bold text-red-600">{errors.terms_accepted}</p>}

                            <p className="mt-4 text-sm text-neutral-600">Poderás <span className="font-bold text-accent-ink">retirar o teu consentimento</span> a qualquer momento contactando o consultor responsável pelo teu processo.</p>

                            <div className="mt-8 flex flex-wrap items-center gap-6">
                                <button type="button" onClick={handleReject} disabled={processing} className="text-base text-accent-ink underline hover:opacity-80 disabled:cursor-not-allowed disabled:opacity-50">Não autorizo</button>
                                <Button variant="primary" size="lg" type="submit" disabled={processing || !data.terms_accepted}>{processing ? "A registar…" : "Autorizar e avançar"}</Button>
                            </div>
                        </form>
                    </>
                )}

                {state === "accepted" && (
                    <div className="text-center">
                        <h1 className="mb-6 text-2xl font-black text-black sm:text-4xl">Consentimento registado</h1>
                        <h2 className="mb-5 text-xl font-bold text-black sm:text-2xl">Obrigado{clientName ? `, ${clientName}` : ""}!</h2>
                        <p className="mx-auto max-w-lg leading-relaxed text-neutral-700">O teu consentimento foi registado com sucesso. O teu consultor vai dar seguimento ao processo do teu imóvel.</p>
                        <div className="mx-auto mt-7 max-w-md rounded-2xl bg-neutral-100 p-5 text-left sm:p-6">
                            <p className="mb-3 text-center text-sm font-bold text-black">Dados que autorizaste a tratar</p>
                            <dl className="space-y-2 text-sm text-black">
                                {clientData?.name && <div><dt className="inline font-bold">Nome: </dt><dd className="inline">{clientData.name}</dd></div>}
                                {clientData?.email && <div><dt className="inline font-bold">Email: </dt><dd className="inline break-all">{clientData.email}</dd></div>}
                                {clientData?.nif && <div><dt className="inline font-bold">NIF: </dt><dd className="inline">{clientData.nif}</dd></div>}
                                {clientData?.phone && <div><dt className="inline font-bold">Contacto Telefónico: </dt><dd className="inline">{clientData.phone}</dd></div>}
                            </dl>
                            {marketingConsent !== null && (
                                <p className="mt-3 border-t border-neutral-300 pt-3 text-sm text-black"><span className="font-bold">Comunicações de marketing: </span>{marketingConsent ? "autorizadas" : "não autorizadas"}.</p>
                            )}
                        </div>
                        <div className="mx-auto mt-7 max-w-xl">
                            <p className="text-xs leading-relaxed text-neutral-600">Já não pretendes que tratemos os teus dados? Podes retirar o teu consentimento a qualquer momento: deixamos de te enviar marketing e a equipa apaga os teus dados que o contrato ou a lei não nos obriguem a guardar.</p>
                            {!withdrawOpen ? (
                                <button
                                    type="button"
                                    onClick={() => setWithdrawOpen(true)}
                                    className="mt-4 inline-block rounded-full border border-accent px-6 py-2 text-sm font-bold text-accent-ink hover:bg-accent hover:text-black transition-colors"
                                >
                                    Retirar consentimento
                                </button>
                            ) : (
                                <form onSubmit={submitWithdrawal} className="mx-auto mt-4 max-w-xs">
                                    <p id="re-rgpd-withdraw-nif-hint" className="mb-2 text-xs text-neutral-600">Para confirmares que és tu, indica o teu NIF.</p>
                                    <input
                                        type="text"
                                        inputMode="numeric"
                                        maxLength={9}
                                        placeholder="NIF (9 dígitos)"
                                        aria-label="NIF"
                                        aria-describedby="re-rgpd-withdraw-nif-hint"
                                        aria-invalid={withdrawForm.errors.nif ? true : undefined}
                                        value={withdrawForm.data.nif}
                                        onChange={(e) => withdrawForm.setData("nif", e.target.value.replace(/\D/g, ""))}
                                        className="w-full rounded-full border border-neutral-300 bg-white px-4 py-2 text-center"
                                        required
                                        autoFocus
                                    />
                                    {withdrawForm.errors.nif && <p className="mt-2 text-xs text-danger">{withdrawForm.errors.nif}</p>}
                                    <div className="mt-3 flex justify-center gap-2">
                                        <Button variant="secondary" type="button" onClick={() => setWithdrawOpen(false)} disabled={withdrawForm.processing}>Cancelar</Button>
                                        <Button variant="danger" type="submit" disabled={withdrawForm.processing || withdrawForm.data.nif.length !== 9}>
                                            {withdrawForm.processing ? "A retirar…" : "Confirmar retirada"}
                                        </Button>
                                    </div>
                                </form>
                            )}
                        </div>
                        {signedAt && <p className="mt-10 text-sm text-neutral-600">Registado em {formatDate(signedAt)}</p>}
                    </div>
                )}

                {state === "withdrawn" && (
                    <div className="text-center" role="status">
                        <h1 className="mb-6 text-2xl font-black text-black sm:text-4xl">Consentimento retirado</h1>
                        <p className="mx-auto mb-2 max-w-lg leading-relaxed text-neutral-700">A tua retirada ficou registada e deixámos de te enviar comunicações de marketing.</p>
                        <p className="mx-auto max-w-lg leading-relaxed text-neutral-700">O consultor responsável vai apagar os teus dados que o contrato ou a lei não nos obriguem a guardar e responde-te no prazo de um mês. Não precisas de repetir o pedido.</p>
                        {withdrawnAt && <p className="mt-6 text-sm text-neutral-600">Retirado em {formatDate(withdrawnAt)}</p>}
                    </div>
                )}

                {state === "expired" && (
                    <div className="text-center">
                        <h1 className="mb-6 text-2xl font-black text-black sm:text-4xl">{rejectedExplicit ? "Consentimento recusado" : "Pedido expirado"}</h1>
                        <p className="mx-auto mb-2 max-w-lg leading-relaxed text-neutral-700">{rejectedExplicit ? "A tua recusa do consentimento RGPD foi registada. O processo de mediação do teu imóvel foi encerrado." : "Este pedido de consentimento já não está ativo."}</p>
                        <p className="mx-auto max-w-lg leading-relaxed text-neutral-700">Se mudaste de ideias e ainda pretendes avançar, contacta o teu consultor para iniciar um novo processo.</p>
                        {rejectedAt && <p className="mt-6 text-sm text-neutral-600">Recusado em {formatDate(rejectedAt)}</p>}
                    </div>
                )}
            </div>
        </div>
    );
}
