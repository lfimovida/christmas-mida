import { useState } from "react";
import { useForm, usePage } from "@inertiajs/react";
import SeoHead from "@/Components/SeoHead";

export default function RgpdConsent({ state, token, clientName, clientData, signedAt, rejectedAt, rejectedExplicit, isLateAddition, scopeDocuments = [], marketingConsent = null }) {
    const { data, setData, post, processing, errors, setError, clearErrors } = useForm({
        name: clientData?.name || "",
        email: clientData?.email || "",
        nif: clientData?.nif || "",
        phone: clientData?.phone || "",
        // Aceitação OBRIGATÓRIA das CGU + Política de Privacidade e da partilha
        // com os bancos parceiros (XD «Fluxo 1 — RGPD SEGUIMENTO»). A §4 da prova
        // de consentimento já declarava que o titular «leu e aceitou
        // expressamente» ambos os documentos; até aqui nada o registava.
        terms_accepted: false,
        // Consentimento de marketing OPCIONAL — separado e nunca obrigatório
        // para o consentimento de intermediação. Começa desmarcado (opt-in).
        marketing_consent: false,
    });

    // Entidade responsável pelo tratamento, da fonte única (LF-100167). Estava
    // escrita à mão aqui numa terceira variante do nome, diferente da do rodapé
    // do site e da da prova de consentimento.
    const ci = usePage().props.creditIntermediary;

    // Modal-only form for the post-acceptance withdrawal flow. NIF acts as a
    // confirmation factor to mitigate token-via-email leak vectors.
    const withdrawForm = useForm({ nif: "" });
    const [withdrawModalOpen, setWithdrawModalOpen] = useState(false);

    // Validação no cliente em JS (sem validação nativa do HTML), para
    // mostrarmos as mensagens com o nosso próprio estilo em vez do popup do browser.
    const validate = () => {
        const next = {};
        if (!data.name.trim()) next.name = "Indica o teu nome.";
        if (!data.email.trim()) {
            next.email = "Indica o teu email.";
        } else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(data.email.trim())) {
            next.email = "Indica um email válido.";
        }
        if (!data.nif.trim()) {
            next.nif = "Indica o teu NIF.";
        } else if (data.nif.length !== 9) {
            next.nif = "O NIF deve ter 9 dígitos.";
        }
        if (!data.phone.trim()) next.phone = "Indica o teu contacto telefónico.";
        return next;
    };

    const submit = (e) => {
        e.preventDefault();
        const clientErrors = validate();
        if (Object.keys(clientErrors).length > 0) {
            clearErrors();
            Object.entries(clientErrors).forEach(([field, message]) => setError(field, message));
            return;
        }
        clearErrors();
        post(route("public.rgpd.accept", { token }));
    };

    const handleReject = () => {
        const ok = window.confirm(
            "Tens a certeza que pretendes RECUSAR o consentimento RGPD?\n\n" +
            "Esta acção não pode ser anulada e a tua proposta será imediatamente recusada."
        );
        if (!ok) return;
        post(route("public.rgpd.reject", { token }));
    };

    const submitWithdrawal = (e) => {
        e.preventDefault();
        withdrawForm.post(route("public.rgpd.reject", { token }), {
            preserveScroll: true,
            onSuccess: () => setWithdrawModalOpen(false),
        });
    };

    const formatDate = (iso) => {
        if (!iso) return "";
        try {
            return new Date(iso).toLocaleString("pt-PT");
        } catch {
            return iso;
        }
    };

    const pillClass =
        "w-full rounded-full bg-[#E6E6E6] px-6 py-3 text-center text-sm text-black placeholder-neutral-500 focus:outline-none focus:ring-2 focus:ring-[#E2A90C]";

    return (
        <div className="relative flex min-h-screen w-full items-center justify-center overflow-hidden bg-[#E6E6E6] px-4 py-10 font-sans">
            <SeoHead title="Consentimento RGPD" />

            {/* Logo dourado a sangrar no canto inferior direito do ecrã, por trás do cartão */}
            <img
                src="/img/rgpd-flame.webp"
                alt=""
                aria-hidden="true"
                className="pointer-events-none absolute bottom-0 right-[2%] z-0 w-[42%] max-w-[560px] translate-y-[16%] select-none"
            />

            {/* Cartão branco */}
            <div className="relative z-10 mx-auto w-full max-w-4xl rounded-[20px] bg-white px-6 py-12 text-center shadow-[0_12px_40px_rgba(0,0,0,0.08)] sm:px-16 sm:py-16">

                    {state === "pending" && (
                        <>
                            <h1 className="mb-8 text-2xl font-black text-black sm:text-4xl">
                                A tua privacidade é importante para nós
                            </h1>

                            <h2 className="mb-6 text-xl font-bold text-black sm:text-2xl">
                                Olá{clientName ? `, ${clientName}` : ""}!
                            </h2>

                            <p className="mx-auto mb-6 max-w-lg leading-relaxed text-neutral-700">
                                Para podermos analisar e dar seguimento ao teu pedido de
                                análise de crédito, precisamos da tua autorização para
                                tratar os teus dados pessoais e os documentos que venhas a
                                fornecer para esta análise.
                            </p>

                            <p className="mb-4 text-neutral-700">
                                Lista de dados que vais consentir que tratemos:
                            </p>

                            <form onSubmit={submit} noValidate>
                                <div className="mx-auto grid max-w-lg grid-cols-1 gap-3 sm:grid-cols-2">
                                    <div>
                                        <input
                                            id="name"
                                            type="text"
                                            aria-label="Nome"
                                            placeholder="Nome"
                                            value={data.name}
                                            onChange={(e) => setData("name", e.target.value)}
                                            className={pillClass}
                                        />
                                        {errors.name && <p className="mt-1 px-3 text-left text-xs text-red-600">{errors.name}</p>}
                                    </div>

                                    <div>
                                        <input
                                            id="email"
                                            type="text"
                                            aria-label="Email"
                                            placeholder="Email"
                                            value={data.email}
                                            onChange={(e) => setData("email", e.target.value)}
                                            className={pillClass}
                                        />
                                        {errors.email && <p className="mt-1 px-3 text-left text-xs text-red-600">{errors.email}</p>}
                                    </div>

                                    <div>
                                        <input
                                            id="nif"
                                            type="text"
                                            inputMode="numeric"
                                            maxLength={9}
                                            aria-label="NIF"
                                            placeholder="NIF"
                                            value={data.nif}
                                            onChange={(e) => setData("nif", e.target.value.replace(/\D/g, ""))}
                                            className={pillClass}
                                        />
                                        {errors.nif && <p className="mt-1 px-3 text-left text-xs text-red-600">{errors.nif}</p>}
                                    </div>

                                    <div>
                                        <input
                                            id="phone"
                                            type="tel"
                                            aria-label="Contacto Telefónico"
                                            placeholder="Contacto Telefónico"
                                            value={data.phone}
                                            onChange={(e) => setData("phone", e.target.value)}
                                            className={pillClass}
                                        />
                                        {errors.phone && <p className="mt-1 px-3 text-left text-xs text-red-600">{errors.phone}</p>}
                                    </div>
                                </div>

                                {/* Documentos como item explícito da lista de consentimento —
                                    pill no mesmo estilo dos campos para o cliente perceber que
                                    também ficam abrangidos. */}
                                {/* «Documentos Abrangidos» — os documentos exigidos
                                    deste tipo de financiamento, a mesma lista que a
                                    prova de consentimento e os emails do fluxo
                                    mostram. Antes a página só dava exemplos, e pedia
                                    consentimento para um âmbito que nunca enunciava. */}
                                <div className="mx-auto mt-6 max-w-lg text-left">
                                    <div className="inline-block rounded-t-xl bg-[#E2A90C] px-5 py-2 text-sm font-bold text-white">
                                        Documentos Abrangidos
                                    </div>
                                    {scopeDocuments.length > 0 ? (
                                        <ul className="overflow-hidden rounded-b-xl rounded-tr-xl border border-neutral-200">
                                            {scopeDocuments.map((doc, i) => (
                                                <li
                                                    key={i}
                                                    className="flex items-center justify-between gap-4 border-b border-neutral-100 bg-white px-5 py-3 last:border-0"
                                                >
                                                    <span className="text-sm font-bold text-neutral-900">{doc.title}</span>
                                                    <span className="text-right text-xs text-neutral-500">
                                                        {doc.delivered ? "Entregue" : "A submeter (ainda não entregue)"}
                                                    </span>
                                                </li>
                                            ))}
                                        </ul>
                                    ) : (
                                        <div className="rounded-b-xl rounded-tr-xl border border-neutral-200 bg-white px-5 py-3 text-sm text-neutral-500">
                                            Os documentos necessários serão indicados no pedido de documentação.
                                        </div>
                                    )}
                                </div>

                                {/* Aceitação OBRIGATÓRIA — a primeira das duas caixas
                                    do XD. Validada também no servidor: desativar o
                                    botão não é registo de nada. */}
                                <div className="mx-auto mt-6 max-w-lg rounded-2xl border border-neutral-200 bg-[#F7F7F7] px-5 py-4 text-left">
                                    <label htmlFor="terms_accepted" className="flex cursor-pointer items-start gap-3">
                                        <input
                                            id="terms_accepted"
                                            type="checkbox"
                                            checked={data.terms_accepted}
                                            onChange={(e) => setData("terms_accepted", e.target.checked)}
                                            className="mt-0.5 h-5 w-5 flex-shrink-0 rounded border-neutral-400 text-[#E2A90C] focus:ring-[#E2A90C]"
                                        />
                                        <span className="text-sm leading-relaxed text-neutral-700">
                                            Li e aceito as{" "}
                                            <a
                                                href={route("terms-of-use")}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="font-bold text-[#E2A90C] underline"
                                            >
                                                Condições Gerais de Utilização
                                            </a>{" "}
                                            e a{" "}
                                            <a
                                                href={route("privacy-policy")}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="font-bold text-[#E2A90C] underline"
                                            >
                                                Política de Privacidade
                                            </a>{" "}
                                            do Grupo L&F, autorizando a partilha dos meus dados com os bancos
                                            parceiros para a análise do meu crédito.{" "}
                                            <span className="font-bold text-black">(Obrigatório)</span>
                                        </span>
                                    </label>
                                    {errors.terms_accepted && (
                                        <p className="mt-2 text-xs font-bold text-red-600">{errors.terms_accepted}</p>
                                    )}
                                </div>

                                {/* Consentimento de marketing OPCIONAL — visualmente
                                    separado do consentimento obrigatório de
                                    intermediação. Deixar por marcar NÃO impede
                                    "Autorizar e avançar". */}
                                <div className="mx-auto mt-3 max-w-lg rounded-2xl border border-neutral-200 bg-[#F7F7F7] px-5 py-4 text-left">
                                    <label htmlFor="marketing_consent" className="flex cursor-pointer items-start gap-3">
                                        <input
                                            id="marketing_consent"
                                            type="checkbox"
                                            checked={data.marketing_consent}
                                            onChange={(e) => setData("marketing_consent", e.target.checked)}
                                            className="mt-0.5 h-5 w-5 flex-shrink-0 rounded border-neutral-400 text-[#E2A90C] focus:ring-[#E2A90C]"
                                        />
                                        <span className="text-sm leading-relaxed text-neutral-700">
                                            <span className="font-bold text-black">Autorizo receber comunicações de marketing</span>{" "}
                                            (opcional). Aceito que a{" "}
                                            <strong className="font-bold text-black">{ci?.entity || "Liberdade Financeira"}</strong>{" "}
                                            utilize os meus contactos para me enviar novidades, campanhas e
                                            ofertas. Este consentimento é independente e não é necessário para
                                            avançar com a análise de crédito. Podes cancelar estas comunicações
                                            a qualquer momento, pela ligação de cancelamento do email de
                                            confirmação que vais receber, contactando{" "}
                                            <span className="font-bold text-black">financiamento@lfimovida.pt</span>{" "}
                                            ou falando com o consultor responsável pelo teu processo.
                                            Sabe mais na nossa{" "}
                                            <a
                                                href={route("privacy-policy")}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="font-bold text-[#E2A90C] underline"
                                            >
                                                Política de Privacidade
                                            </a>.
                                        </span>
                                    </label>
                                </div>

                                <button
                                    type="submit"
                                    disabled={processing || !data.terms_accepted}
                                    className="mt-7 rounded-full bg-[#E2A90C] px-10 py-3.5 text-base font-bold text-black transition-colors hover:bg-[#c8950a] disabled:cursor-not-allowed disabled:opacity-50"
                                >
                                    {processing ? "A registar…" : "Autorizar e avançar"}
                                </button>
                            </form>

                            <p className="mx-auto mt-7 max-w-xl text-xs leading-relaxed text-neutral-500">
                                Ao clicar em "Autorizar e avançar", permites que a{" "}
                                <strong className="font-bold text-black">Liberdade Financeira Lda.</strong> utilize
                                as tuas informações e os documentos que nos venhas a entregar
                                exclusivamente para os fins desta proposta de crédito{" "}
                                {/* Dizia "os mutuantes parceiros indicados no rodapé", e esta
                                    página não tem rodapé nenhum — mandava o cliente procurar,
                                    antes de assinar, uma lista que ali não existe (e que a
                                    Política de Privacidade também não reproduz). Sem apontador:
                                    a frase passa a ser verdadeira por si só. */}
                                — incluindo a partilha com as instituições de crédito parceiras
                                do Grupo L&amp;F —
                                de acordo com a nossa{" "}
                                <a
                                    href={route("privacy-policy")}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="font-bold text-[#E2A90C] underline"
                                >
                                    Política de Privacidade
                                </a>{" "}
                                e as nossas{" "}
                                {/* CGU = página pública /condicoes-gerais (decisão L&F 28/08);
                                    apresentada aqui para que a prova de consentimento possa
                                    declarar a sua aceitação com verdade. */}
                                <a
                                    href={route("terms-of-use")}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="font-bold text-[#E2A90C] underline"
                                >
                                    Condições Gerais de Utilização
                                </a>.
                            </p>

                            <p className="mx-auto mt-3 max-w-xl text-xs leading-relaxed text-neutral-500">
                                Depois de autorizares, podes{" "}
                                <strong className="font-bold text-[#E2A90C]">retirar o teu consentimento</strong>{" "}
                                quando quiseres. Em todos os emails que enviarmos vais ter um link para isso,
                                ou podes contactar o consultor responsável.
                            </p>

                            <button
                                type="button"
                                onClick={handleReject}
                                disabled={processing}
                                className="mt-6 text-sm font-semibold text-[#E2A90C] underline hover:opacity-80 disabled:cursor-not-allowed disabled:opacity-50"
                            >
                                Não autorizo
                            </button>
                        </>
                    )}

                    {state === "accepted" && (
                        <>
                            <h1 className="mb-6 text-2xl font-black text-black sm:text-4xl">
                                Consentimento registado
                            </h1>
                            <h2 className="mb-5 text-xl font-bold text-black sm:text-2xl">
                                Obrigado{clientName ? `, ${clientName}` : ""}!
                            </h2>
                            <p className="mx-auto max-w-lg leading-relaxed text-neutral-700">
                                O teu consentimento foi registado com sucesso.
                            </p>

                            {/* Dados consentidos — prova do que o cliente autorizou tratar */}
                            <div className="mx-auto mt-7 max-w-md rounded-2xl bg-[#E6E6E6] p-5 text-left sm:p-6">
                                <p className="mb-3 text-center text-sm font-bold text-black">Dados que autorizaste a tratar</p>
                                <dl className="space-y-2 text-sm text-black">
                                    {clientData?.name && (
                                        <div><dt className="inline font-bold">Nome: </dt><dd className="inline">{clientData.name}</dd></div>
                                    )}
                                    {clientData?.email && (
                                        <div><dt className="inline font-bold">Email: </dt><dd className="inline break-all">{clientData.email}</dd></div>
                                    )}
                                    {clientData?.nif && (
                                        <div><dt className="inline font-bold">NIF: </dt><dd className="inline">{clientData.nif}</dd></div>
                                    )}
                                    {clientData?.phone && (
                                        <div><dt className="inline font-bold">Contacto Telefónico: </dt><dd className="inline">{clientData.phone}</dd></div>
                                    )}
                                </dl>

                                {/* A resposta que deste à caixa de marketing. Ficava
                                    só no backoffice, para o gestor: quem consentiu
                                    não tinha, em lado nenhum, como ver o que
                                    respondeu. `null` é um consentimento anterior à
                                    funcionalidade — nunca perguntado — e nesse caso
                                    a linha não aparece de todo. */}
                                {marketingConsent !== null && (
                                    <p className="mt-3 border-t border-neutral-300 pt-3 text-sm text-black">
                                        <span className="font-bold">Comunicações de marketing: </span>
                                        {marketingConsent ? "autorizadas" : "não autorizadas"}.
                                    </p>
                                )}

                                {/* Documentos como item explícito da prova — fica claro
                                    que o consentimento abrange também os documentos. */}
                                <div className="mt-3 border-t border-neutral-300 pt-3 text-sm text-black">
                                    <span className="font-bold">Documentos abrangidos: </span>
                                    {scopeDocuments.length > 0 ? (
                                        <span>{scopeDocuments.map((d) => d.title).join(", ")}.</span>
                                    ) : (
                                        <span>
                                            os que enviares para a análise do crédito (ex.: cartão de cidadão,
                                            comprovativos de rendimento, extratos bancários e certidões).
                                        </span>
                                    )}
                                </div>
                            </div>

                            {/* Retirada do consentimento (RGPD Art. 7.3) */}
                            <div className="mx-auto mt-7 max-w-xl text-center">
                                <p className="text-xs leading-relaxed text-neutral-500">
                                    Já não pretendes que tratemos os teus dados? Podes retirar
                                    o teu consentimento. Esta ação é irreversível e cancela o
                                    processo de financiamento.
                                </p>
                                <button
                                    type="button"
                                    onClick={() => setWithdrawModalOpen(true)}
                                    className="mt-4 inline-block rounded-full border border-[#E2A90C] px-6 py-2 text-sm font-bold text-[#E2A90C] hover:bg-[#E2A90C] hover:text-black transition-colors"
                                >
                                    Retirar consentimento
                                </button>
                            </div>

                            {signedAt && (
                                <p className="mt-10 text-sm text-neutral-400">
                                    Registado em {formatDate(signedAt)}
                                </p>
                            )}
                        </>
                    )}

                    {state === "expired" && (
                        <>
                            <h1 className="mb-6 text-2xl font-black text-black sm:text-4xl">
                                {rejectedExplicit ? "Consentimento recusado" : "Pedido expirado"}
                            </h1>
                            <p className="mx-auto mb-2 max-w-lg leading-relaxed text-neutral-700">
                                {rejectedExplicit
                                    ? (isLateAddition
                                        ? "A tua recusa do consentimento RGPD foi registada. Não vais ser incluído neste processo de financiamento."
                                        : "A tua recusa do consentimento RGPD foi registada. A proposta foi recusada.")
                                    : "Este pedido de consentimento já expirou. A proposta foi automaticamente recusada."}
                            </p>
                            <p className="mx-auto max-w-lg leading-relaxed text-neutral-700">
                                {isLateAddition
                                    ? "Se foi engano e ainda queres entrar neste financiamento, fala com o consultor — ele volta a enviar-te o pedido."
                                    : (<>Se mudaste de ideias e ainda pretendes prosseguir, contacta o teu
                                consultor para iniciar um novo processo.</>)}
                            </p>
                            {rejectedAt && (
                                <p className="mt-6 text-sm text-neutral-400">
                                    Recusada em {formatDate(rejectedAt)}
                                </p>
                            )}
                        </>
                    )}

                    {state === "withdrawal_blocked" && (
                        <>
                            <h1 className="mb-6 text-2xl font-black text-black sm:text-4xl">
                                Retirada de consentimento indisponível
                            </h1>
                            <p className="mx-auto mb-4 max-w-lg leading-relaxed text-neutral-700">
                                Este processo já foi escriturado. Por obrigações legais — em
                                particular as regras anti-branqueamento de capitais (7 anos) e
                                a retenção fiscal/contabilística (10 anos) — não nos é possível
                                apagar os dados deste processo, mesmo a teu pedido.
                            </p>
                            <p className="mx-auto max-w-lg leading-relaxed text-neutral-700">
                                Para outras questões relacionadas com os teus dados, contacta o
                                consultor responsável pelo teu processo.
                            </p>
                        </>
                    )}
                </div>

            {/* Modal de retirada — só aparece em state='accepted' depois de clicar no botão */}
            {withdrawModalOpen && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4"
                    onClick={() => !withdrawForm.processing && setWithdrawModalOpen(false)}
                >
                    <div
                        className="w-full max-w-md rounded-2xl bg-white p-6 shadow-xl sm:p-8"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <h3 className="mb-2 text-lg font-black text-black">
                            Retirar consentimento RGPD
                        </h3>
                        <p className="mb-4 text-sm leading-relaxed text-neutral-700">
                            Esta ação é <strong>irreversível</strong>. Ao retirar o consentimento, o
                            processo de financiamento será cancelado e os teus dados pessoais e
                            documentos serão apagados ou anonimizados conforme o RGPD Art. 17.
                        </p>
                        <p className="mb-4 text-xs leading-relaxed text-neutral-500">
                            Para confirmares que és tu, indica o teu NIF (o mesmo que registaste no consentimento).
                        </p>
                        <form onSubmit={submitWithdrawal}>
                            <input
                                type="text"
                                inputMode="numeric"
                                maxLength={9}
                                placeholder="NIF (9 dígitos)"
                                value={withdrawForm.data.nif}
                                onChange={(e) => withdrawForm.setData("nif", e.target.value.replace(/\D/g, ""))}
                                className="w-full rounded-full bg-[#E6E6E6] px-6 py-3 text-center text-sm text-black placeholder-neutral-500 focus:outline-none focus:ring-2 focus:ring-[#E2A90C]"
                                required
                                autoFocus
                            />
                            {withdrawForm.errors.nif && (
                                <p className="mt-2 text-center text-xs text-red-600">{withdrawForm.errors.nif}</p>
                            )}
                            {withdrawForm.errors.rgpd_withdraw && (
                                <p className="mt-2 text-center text-xs text-red-600">{withdrawForm.errors.rgpd_withdraw}</p>
                            )}
                            <div className="mt-5 flex flex-col gap-2 sm:flex-row sm:justify-end">
                                <button
                                    type="button"
                                    onClick={() => setWithdrawModalOpen(false)}
                                    disabled={withdrawForm.processing}
                                    className="rounded-full border border-neutral-300 px-5 py-2 text-sm font-semibold text-neutral-700 hover:bg-neutral-50 disabled:opacity-50"
                                >
                                    Cancelar
                                </button>
                                <button
                                    type="submit"
                                    disabled={withdrawForm.processing || withdrawForm.data.nif.length !== 9}
                                    className="rounded-full bg-red-600 px-5 py-2 text-sm font-bold text-white hover:bg-red-700 disabled:cursor-not-allowed disabled:opacity-50"
                                >
                                    {withdrawForm.processing ? "A retirar…" : "Confirmar retirada"}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </div>
    );
}
