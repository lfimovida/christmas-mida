import { useState } from "react";
import { router, useForm, usePage } from "@inertiajs/react";
import SeoHead from "@/Components/SeoHead";
import GuestFooter from "@/Components/Guest/GuestFooter";
import Modal from "@/Components/Modal";
import { Button } from "@/Components/ui/button";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import WhatsAppConsentCheckbox from "@/Components/WhatsAppConsentCheckbox";

// Os quatro campos que o titular confirma antes de consentir, na ordem do XD.
// Fora do componente: uma const dentro do corpo remontava a tabela a cada
// tecla e os inputs perdiam o foco.
const DATA_FIELDS = [
    { key: "name", label: "Nome", type: "text", placeholder: "Preenche o teu nome" },
    { key: "nif", label: "NIF", type: "text", inputMode: "numeric", maxLength: 9, digitsOnly: true, placeholder: "Preenche o teu NIF" },
    { key: "email", label: "Email", type: "text", placeholder: "Preenche o teu email" },
    { key: "phone", label: "Contacto telefónico", type: "tel", placeholder: "Preenche o teu contacto" },
];

export default function RgpdConsent({ state, token, clientName, clientData, signedAt, rejectedAt, withdrawnAt, partialWithdrawnAt = null, rejectedExplicit, isLateAddition, scopeDocuments = [], marketingConsent = null, whatsappOptIn = null, company = null, documentsPaused = false }) {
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
        // Canal WhatsApp (LF-152), também opcional. Ao contrário do de
        // marketing, este é ESTADO JÁ GUARDADO no titular, por isso é semeado
        // com o valor actual em vez de começar sempre desmarcado: uma caixa
        // desmarcada sobre um `true` guardado faria com que uma assinatura
        // normal retirasse uma autorização viva sem o cliente dar por isso.
        // Desmarcá-la de propósito é que é o caminho de retirada.
        whatsapp_opt_in: whatsappOptIn?.granted === true,
    });

    // Entidade responsável pelo tratamento, da fonte única (LF-100167). Estava
    // escrita à mão aqui numa terceira variante do nome, diferente da do rodapé
    // do site e da da prova de consentimento.
    const ci = usePage().props.creditIntermediary;

    // Modal-only form for the post-acceptance withdrawal flow. NIF acts as a
    // confirmation factor to mitigate token-via-email leak vectors.
    const withdrawForm = useForm({ nif: "" });
    const [withdrawModalOpen, setWithdrawModalOpen] = useState(false);
    const [whatsappSaving, setWhatsappSaving] = useState(false);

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

    return (
        <>
        <div className="relative flex min-h-screen w-full items-center justify-center overflow-hidden bg-neutral-100 px-4 py-10 font-sans">
            <SeoHead title="Consentimento RGPD" noindex />

            {/* Logo dourado a sangrar no canto inferior direito do ecrã, por trás do cartão */}
            <img
                src="/img/rgpd-flame.webp"
                alt=""
                aria-hidden="true"
                className="pointer-events-none absolute bottom-0 right-[2%] z-0 w-[42%] max-w-[560px] translate-y-[16%] select-none"
            />

            {/* Cartão branco */}
            <div className="relative z-10 mx-auto w-full max-w-5xl rounded-2xl bg-white px-6 py-12 text-left shadow-[0_12px_40px_rgba(0,0,0,0.08)] sm:px-16 sm:py-16">

                    {state === "pending" && (
                        <>
                            <h1 className="text-2xl font-black text-black sm:text-4xl">
                                A tua privacidade é importante para nós
                            </h1>

                            <h2 className="mt-5 text-xl font-bold text-black sm:text-2xl">
                                Olá{clientName ? `, ${clientName}` : ""}!
                            </h2>

                            {/* O responsável pelo tratamento é nomeado aqui, dentro da frase
                                que o XD já tem: é quem está a pedir, e o cliente tem direito a
                                saber quem é «nós» antes de consentir. Da fonte única
                                (LF-100167) — sem a prop, a frase cai na forma impessoal do XD
                                em vez de inventar uma quarta grafia do nome. */}
                            <p className="mt-4 leading-relaxed text-neutral-700">
                                Para podermos analisar e dar seguimento ao teu pedido de análise de crédito,{" "}
                                {ci?.entity ? (
                                    <>
                                        a <span className="font-bold text-black">{ci.entity}</span> precisa
                                    </>
                                ) : (
                                    "precisamos"
                                )}{" "}
                                da tua autorização para tratar os teus dados pessoais.
                            </p>

                            <form onSubmit={submit} noValidate>
                                {/* ——— Lista de dados ———
                                    Tabela de duas colunas, como no XD: o rótulo à esquerda e o
                                    valor à direita. Os valores vêm do que o consultor escreveu e
                                    é o titular que os confirma ou corrige antes de consentir. */}
                                {/* LF-1494: on a company credit the holder is a managing partner
                                    consenting in their own name; the page names the company they
                                    represent. Read-only: the credit manager records it. */}
                                {company?.name && (
                                    <>
                                        <p className="mt-8 font-bold text-black">
                                            Empresa que representas, como sócio-gerente:
                                        </p>
                                        <dl className="mt-3 overflow-hidden rounded-lg">
                                            {[
                                                ["Empresa", company.name],
                                                ["NIF da empresa", company.nif],
                                                ["Email da empresa", company.email],
                                            ].map(([label, value]) => (
                                                <div
                                                    key={label}
                                                    className="flex items-center justify-between gap-4 border-b border-white bg-neutral-100 px-5 py-3 last:border-0"
                                                >
                                                    <dt className="text-sm font-bold text-black">{label}</dt>
                                                    <dd className="min-w-0 break-all text-right text-sm text-neutral-700">{value || "—"}</dd>
                                                </div>
                                            ))}
                                        </dl>
                                    </>
                                )}

                                <p className="mt-8 font-bold text-black">
                                    Lista de dados que vais consentir que tratemos:
                                </p>
                                {/* Os valores vêm do que o consultor escreveu e há quase sempre
                                    algum em falta — o NIF, tipicamente, que é o que o titular vem
                                    cá dar. Dizê-lo aqui evita que o campo vazio seja descoberto só
                                    ao carregar no botão. */}
                                <p className="mt-1 text-sm text-neutral-600">
                                    Confirma os teus dados e preenche o que estiver em falta.
                                </p>

                                <div className="mt-3 overflow-hidden rounded-2xl">
                                    {DATA_FIELDS.map(({ key, label, ...field }) => {
                                        // Vazio lê-se como campo (caixa branca, placeholder e a
                                        // marca «Em falta»); preenchido lê-se como o valor do XD.
                                        // A tabela passa a explicar-se sozinha, em vez de o cliente
                                        // ter de descobrir o que falta ao carregar no botão.
                                        const missing = !String(data[key] || "").trim();
                                        return (
                                        <div
                                            key={key}
                                            className="flex items-center justify-between gap-4 border-b border-white bg-neutral-100 px-5 py-3 last:border-0"
                                        >
                                            <label htmlFor={key} className="flex items-center gap-2 text-sm font-bold text-black">
                                                {label}
                                                {missing && (
                                                    <span className="rounded-full bg-accent px-2 py-0.5 text-xs font-bold uppercase tracking-wide text-accent-foreground">
                                                        Em falta
                                                    </span>
                                                )}
                                            </label>
                                            {/* Editável no próprio sítio, com o aspeto do valor no
                                                XD. O XD desenha a tabela em leitura com um lápis
                                                dourado a abrir a edição, mas nenhum consentimento
                                                pendente chega aqui com os quatro campos preenchidos
                                                — o NIF é precisamente o que o titular vem dar — e um
                                                lápis que nunca aparece é pior do que nenhum. */}
                                            <input
                                                id={key}
                                                aria-label={label}
                                                value={data[key]}
                                                onChange={(e) =>
                                                    setData(
                                                        key,
                                                        field.digitsOnly
                                                            ? e.target.value.replace(/\D/g, "")
                                                            : e.target.value
                                                    )
                                                }
                                                type={field.type}
                                                inputMode={field.inputMode}
                                                maxLength={field.maxLength}
                                                placeholder={field.placeholder}
                                                className={
                                                    missing
                                                        ? "w-3/5 rounded-full border border-accent bg-white px-3 py-1.5 text-right text-sm text-black placeholder-neutral-400 focus:outline-none focus:ring-2 focus:ring-accent"
                                                        : "w-3/5 border-0 border-b-2 border-transparent bg-transparent p-0 py-0.5 text-right text-sm text-neutral-600 focus:border-accent focus:text-black focus:outline-none focus:ring-0"
                                                }
                                            />
                                        </div>
                                        );
                                    })}
                                </div>
                                {DATA_FIELDS.map(({ key, label }) =>
                                    errors[key] ? (
                                        <p key={`err-${key}`} className="mt-1 text-xs text-red-600">
                                            {label}: {errors[key]}
                                        </p>
                                    ) : null
                                )}

                                {/* ——— Documentos abrangidos ———
                                    O XD agrupa em Pessoal / Financeira / Patrimonial, mas os
                                    documentos exigidos não têm essa categoria; fica um separador
                                    só, com os documentos do tipo de financiamento do processo. */}
                                <p className="mt-8 font-bold text-black">
                                    Lista de documentos que vais consentir que tratemos:
                                </p>
                                <div className="mt-3">
                                    <span className="inline-block rounded-t-lg bg-accent px-4 py-1.5 text-xs font-bold text-accent-foreground">
                                        Documentos Abrangidos
                                    </span>
                                    {scopeDocuments.length > 0 ? (
                                        <ul className="overflow-hidden rounded-b-2xl rounded-tr-2xl">
                                            {scopeDocuments.map((doc, i) => (
                                                <li
                                                    key={i}
                                                    className="border-b border-white bg-neutral-100 px-5 py-3 text-sm font-bold text-black last:border-0"
                                                >
                                                    {doc.title}
                                                </li>
                                            ))}
                                        </ul>
                                    ) : (
                                        <div className="rounded-b-2xl rounded-tr-2xl bg-neutral-100 px-5 py-3 text-sm text-neutral-600">
                                            {documentsPaused
                                                ? "A gestora de crédito indica-te mais tarde os documentos necessários."
                                                : "Os documentos necessários serão indicados no pedido de documentação."}
                                        </div>
                                    )}
                                    {/* Diz QUANDO os pedimos. Sem isto, uma lista de documentos
                                        num ecrã de autorização lê-se como uma lista de coisas em
                                        falta — e o cliente não pode ter falhado nada: o pedido só
                                        sai depois de todos os titulares assinarem. */}
                                    {/* LF-1494: nothing is requested while the type's list is paused. */}
                                    {!documentsPaused && (
                                        <p className="mt-2 text-sm text-neutral-600">
                                            Vamos pedir-te estes documentos depois de autorizares.
                                        </p>
                                    )}
                                </div>

                                {/* ——— As duas autorizações ———
                                    A obrigatória é validada no servidor: desativar o botão não
                                    regista nada. A opcional nunca impede o "Autorizar e avançar". */}
                                <div className="mt-8 space-y-2.5">
                                    <label htmlFor="terms_accepted" className="flex cursor-pointer items-start gap-3">
                                        <input
                                            id="terms_accepted"
                                            type="checkbox"
                                            checked={data.terms_accepted}
                                            onChange={(e) => setData("terms_accepted", e.target.checked)}
                                            className="mt-0.5 h-4 w-4 flex-shrink-0 rounded-none border-neutral-400 text-accent-ink focus:ring-accent"
                                        />
                                        <span className="text-sm leading-relaxed text-neutral-600">
                                            Li e aceito as{" "}
                                            <a
                                                href={route("terms-of-use")}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="font-bold text-accent-ink underline"
                                            >
                                                Condições gerais de utilização
                                            </a>{" "}
                                            e a{" "}
                                            <a
                                                href={route("privacy-policy")}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="font-bold text-accent-ink underline"
                                            >
                                                Política de Privacidade
                                            </a>{" "}
                                            do Grupo L&amp;F, autorizando a partilha dos meus dados com os bancos
                                            parceiros para a análise do meu crédito (Obrigatório).
                                        </span>
                                    </label>

                                    <label htmlFor="marketing_consent" className="flex cursor-pointer items-start gap-3">
                                        <input
                                            id="marketing_consent"
                                            type="checkbox"
                                            checked={data.marketing_consent}
                                            onChange={(e) => setData("marketing_consent", e.target.checked)}
                                            className="mt-0.5 h-4 w-4 flex-shrink-0 rounded-none border-neutral-400 text-accent-ink focus:ring-accent"
                                        />
                                        <span className="text-sm leading-relaxed text-neutral-600">
                                            Autorizo o Grupo L&amp;F a utilizar as minhas informações de contacto
                                            para me enviar novidades, oportunidades e campanhas de marketing
                                            (Opcional).
                                        </span>
                                    </label>

                                    {/* Canal WhatsApp (LF-152). Opcional, e
                                        deliberadamente fora da condição que
                                        activa o botão — nunca pode condicionar
                                        a assinatura do RGPD. Só ao 1.º titular:
                                        o canal é dele. Todas as mensagens ao
                                        cliente menos o pedido de RGPD são
                                        dirigidas ao 1.º titular (o pedido de
                                        documentos é único e cobre os dois), e o
                                        próprio pedido de RGPD sai antes de
                                        existir consentimento, por email. Pedir
                                        esta autorização ao 2.º titular era
                                        recolher um consentimento que nunca
                                        chegaríamos a usar. */}
                                    {whatsappOptIn?.offered && (
                                        <WhatsAppConsentCheckbox
                                            variant="rgpd"
                                            checked={data.whatsapp_opt_in}
                                            onChange={(value) => setData("whatsapp_opt_in", value)}
                                            priorSource={whatsappOptIn?.granted ? whatsappOptIn?.source : null}
                                        />
                                    )}
                                </div>

                                {errors.terms_accepted && (
                                    <p className="mt-2 text-xs font-bold text-red-600">{errors.terms_accepted}</p>
                                )}

                                {/* A retirada, dita uma vez e nos termos que existem de facto:
                                    a ligação do email de confirmação e um pedido por escrito para
                                    financiamento@ (LF-1489: o consultor não é intermediário de
                                    crédito, como na prova de consentimento). Não há ligação de
                                    cancelamento em rodapé de email nenhum. */}
                                <p className="mt-4 text-sm text-neutral-600">
                                    Poderás{" "}
                                    <span className="font-bold text-accent-ink">retirar o teu consentimento</span>{" "}
                                    através do email de confirmação ou com um pedido por escrito para
                                    financiamento@lfimovida.pt.
                                </p>

                                <div className="mt-8 flex flex-wrap items-center gap-6">
                                    <button
                                        type="button"
                                        onClick={handleReject}
                                        disabled={processing}
                                        className="text-base text-accent-ink underline hover:opacity-80 disabled:cursor-not-allowed disabled:opacity-50"
                                    >
                                        Não autorizo
                                    </button>
                                    <Button variant="primary" size="lg"
                                        type="submit"
                                        disabled={processing || !data.terms_accepted}
                                        aria-describedby={!data.terms_accepted ? "rgpd-submit-reason" : undefined}
                                    >
                                        {processing ? "A registar…" : "Autorizar e avançar"}
                                    </Button>
                                </div>
                                {/* LF-100369 D9 — o botão ficava desativado sem dizer porquê. */}
                                {!data.terms_accepted && (
                                    <p id="rgpd-submit-reason" className="mt-3 text-sm text-neutral-700">
                                        Marca a autorização obrigatória acima para continuar.
                                    </p>
                                )}
                            </form>
                        </>
                    )}

                    {state === "accepted" && (
                        <div className="text-center">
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
                            <div className="mx-auto mt-7 max-w-md rounded-2xl bg-neutral-100 p-5 text-left sm:p-6">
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

                                {/* A autorização de WhatsApp, e a forma de a mudar.
                                    Faltavam as duas: a pessoa picava a caixa e a
                                    confirmação não a mencionava, e depois só podia
                                    desfazê-la retirando o consentimento INTEIRO — o
                                    que cancela o processo de financiamento. O Art.
                                    7.3 do RGPD pede que retirar seja tão fácil como
                                    dar; cancelar a candidatura para deixar de receber
                                    mensagens não é uma forma de retirar, é um
                                    dissuasor. */}
                                {whatsappOptIn?.offered && (
                                <div className="mt-3 border-t border-neutral-300 pt-3 text-sm text-black">
                                    <span className="font-bold">Contacto por WhatsApp: </span>
                                    {whatsappOptIn?.granted ? "autorizado" : "não autorizado"}.
                                    <button
                                        type="button"
                                        disabled={whatsappSaving}
                                        onClick={() => {
                                            setWhatsappSaving(true);
                                            router.post(
                                                route("public.rgpd.whatsapp", { token }),
                                                { whatsapp_opt_in: !whatsappOptIn?.granted },
                                                { preserveScroll: true, onFinish: () => setWhatsappSaving(false) },
                                            );
                                        }}
                                        className="ml-2 font-bold text-accent-ink underline underline-offset-2 hover:text-black disabled:opacity-50"
                                    >
                                        {whatsappSaving
                                            ? "A guardar…"
                                            : whatsappOptIn?.granted
                                                ? "Retirar"
                                                : "Autorizar"}
                                    </button>
                                    <span className="mt-1 block text-xs text-neutral-600">
                                        Isto muda apenas o WhatsApp. O teu processo e o restante consentimento
                                        mantêm-se, e continuas a receber tudo por email.
                                    </span>
                                </div>
                                )}

                                {/* Documentos como item explícito da prova — fica claro
                                    que o consentimento abrange também os documentos. */}
                                <div className="mt-3 border-t border-neutral-300 pt-3 text-sm text-black">
                                    <span className="font-bold">Documentos abrangidos: </span>
                                    {scopeDocuments.length > 0 ? (
                                        <span>{scopeDocuments.map((d) => d.title).join(", ")}.</span>
                                    ) : documentsPaused ? (
                                        // LF-1494: same promise as before signing; no private-person examples.
                                        <span>a gestora de crédito indica-te mais tarde os documentos necessários.</span>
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
                                <p className="text-xs leading-relaxed text-neutral-600">
                                    Já não pretendes que tratemos os teus dados? Podes retirar
                                    o teu consentimento. Esta ação é irreversível e cancela o
                                    processo de financiamento.
                                </p>
                                <button
                                    type="button"
                                    onClick={() => setWithdrawModalOpen(true)}
                                    className="mt-4 inline-block rounded-full border border-accent px-6 py-2 text-sm font-bold text-accent-ink hover:bg-accent hover:text-black transition-colors"
                                >
                                    Retirar consentimento
                                </button>
                            </div>

                            {signedAt && (
                                <p className="mt-10 text-sm text-neutral-600">
                                    Registado em {formatDate(signedAt)}
                                </p>
                            )}
                        </div>
                    )}

                    {state === "withdrawal_pending" && (
                        <div className="text-center" role="status">
                            <h1 className="mb-6 text-2xl font-black text-black sm:text-4xl">
                                Consentimento retirado
                            </h1>
                            <p className="text-sm leading-relaxed text-neutral-700">
                                A retirada foi registada e o tratamento dos dados está bloqueado.
                                A eliminação dos dados ainda está pendente. Não precisas de repetir o pedido.
                            </p>
                        </div>
                    )}

                    {state === "withdrawn" && (
                        <div className="text-center">
                            <h1 className="mb-6 text-2xl font-black text-black sm:text-4xl">
                                Consentimento já retirado
                            </h1>
                            <p className="mx-auto max-w-lg leading-relaxed text-neutral-700">
                                O consentimento deste processo já foi retirado e os dados já foram apagados. Não é preciso fazer mais nada.
                            </p>
                            {withdrawnAt && (
                                <p className="mt-6 text-sm text-neutral-400">
                                    Retirado em {formatDate(withdrawnAt)}
                                </p>
                            )}
                        </div>
                    )}

                    {state === "expired" && (
                        <div className="text-center">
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
                                <p className="mt-6 text-sm text-neutral-600">
                                    Recusada em {formatDate(rejectedAt)}
                                </p>
                            )}
                        </div>
                    )}

                    {state === "withdrawal_blocked" && (
                        <div className="text-center">
                            <h1 className="mb-6 text-2xl font-black text-black sm:text-4xl">
                                Retirar consentimento
                            </h1>
                            <p className="mx-auto mb-4 max-w-lg leading-relaxed text-neutral-700">
                                Este processo já foi escriturado. Por obrigações legais — em
                                particular as regras anti-branqueamento de capitais (7 anos) e
                                a retenção fiscal/contabilística (10 anos) — não nos é possível
                                apagar os dados deste processo, mesmo a teu pedido.
                            </p>
                            <p className="mx-auto mb-4 max-w-lg leading-relaxed text-neutral-700">
                                Podes, ainda assim, retirar o consentimento para o que dependia
                                só dele: deixamos de te enviar marketing e mensagens por WhatsApp
                                e de usar os dados deste processo no assistente Mida.
                            </p>
                            <button
                                type="button"
                                onClick={() => setWithdrawModalOpen(true)}
                                className="mt-2 inline-block rounded-full border border-accent px-6 py-2 text-sm font-bold text-accent-ink hover:bg-accent hover:text-black transition-colors"
                            >
                                Retirar consentimento
                            </button>
                            <p className="mx-auto mt-6 max-w-lg text-sm leading-relaxed text-neutral-600">
                                Para outras questões relacionadas com os teus dados, escreve-nos
                                para financiamento@lfimovida.pt.
                            </p>
                        </div>
                    )}

                    {/* LF-252: retirada parcial registada (crédito escriturado). */}
                    {state === "withdrawal_partial" && (
                        <div className="text-center" role="status">
                            <h1 className="mb-6 text-2xl font-black text-black sm:text-4xl">
                                Consentimento retirado
                            </h1>
                            <p className="mx-auto mb-4 max-w-lg leading-relaxed text-neutral-700">
                                A tua retirada ficou registada. Deixámos de te enviar marketing e
                                mensagens por WhatsApp e de usar os dados deste processo no
                                assistente Mida.
                            </p>
                            <p className="mx-auto max-w-lg leading-relaxed text-neutral-700">
                                Os dados do processo escriturado ficam guardados só pelo tempo que
                                a lei obriga (anti-branqueamento 7 anos, fiscal 10 anos). Não
                                precisas de repetir o pedido.
                            </p>
                            {partialWithdrawnAt && (
                                <p className="mt-6 text-sm text-neutral-600">
                                    Retirado em {formatDate(partialWithdrawnAt)}
                                </p>
                            )}
                        </div>
                    )}
                </div>

            {/* Modal de retirada — só aparece em state='accepted' depois de clicar no botão.
                Modal partilhado (LF-100369 B4): Esc e clique fora = Cancelar, nunca a meio do pedido. */}
            <Modal
                show={withdrawModalOpen}
                onClose={() => setWithdrawModalOpen(false)}
                closeable={!withdrawForm.processing}
                maxWidth="md"
                labelledBy="rgpd-withdraw-title"
                panelClassName="mb-0 p-6 sm:p-8"
            >
                        <h3 id="rgpd-withdraw-title" className="mb-2 text-lg font-black text-neutral-900">
                            Retirar consentimento RGPD
                        </h3>
                        {state === "withdrawal_blocked" ? (
                            <p className="mb-4 text-sm leading-relaxed text-neutral-700">
                                Deixamos de te enviar marketing e mensagens por WhatsApp e de usar
                                os dados deste processo no assistente Mida. Os dados do processo
                                escriturado ficam guardados pelo prazo legal.
                            </p>
                        ) : (
                            <p className="mb-4 text-sm leading-relaxed text-neutral-700">
                                Esta ação é <strong>irreversível</strong>. Ao retirar o consentimento, o
                                processo de financiamento será cancelado e os teus dados pessoais e
                                documentos serão apagados ou anonimizados conforme o RGPD Art. 17.
                            </p>
                        )}
                        <p id="rgpd-withdraw-nif-hint" className="mb-4 text-xs leading-relaxed text-neutral-600">
                            Para confirmares que és tu, indica o teu NIF (o mesmo que registaste no consentimento).
                        </p>
                        <form onSubmit={submitWithdrawal}>
                            <input
                                type="text"
                                inputMode="numeric"
                                maxLength={9}
                                placeholder="NIF (9 dígitos)"
                                aria-label="NIF"
                                aria-describedby="rgpd-withdraw-nif-hint"
                                aria-invalid={withdrawForm.errors.nif ? true : undefined}
                                value={withdrawForm.data.nif}
                                onChange={(e) => withdrawForm.setData("nif", e.target.value.replace(/\D/g, ""))}
                                className={cn(fieldClass({ size: "lg", invalid: !!withdrawForm.errors.nif }), "bg-white w-full text-center")}
                                required
                                autoFocus
                                data-autofocus
                            />
                            {withdrawForm.errors.nif && (
                                <p className="mt-2 text-center text-xs text-danger">{withdrawForm.errors.nif}</p>
                            )}
                            {withdrawForm.errors.rgpd_withdraw && (
                                <p className="mt-2 text-center text-xs text-danger">{withdrawForm.errors.rgpd_withdraw}</p>
                            )}
                            <div className="mt-5 flex flex-col gap-2 sm:flex-row sm:justify-end">
                                <Button variant="secondary"
                                    type="button"
                                    onClick={() => setWithdrawModalOpen(false)}
                                    disabled={withdrawForm.processing}
                                >
                                    Cancelar
                                </Button>
                                <Button
                                    type="submit"
                                    variant="danger"
                                    disabled={withdrawForm.processing || withdrawForm.data.nif.length !== 9}
                                >
                                    {withdrawForm.processing ? "A retirar…" : "Confirmar retirada"}
                                </Button>
                            </div>
                        </form>
            </Modal>
        </div>
        {/* LF-100484: rodapé único das páginas públicas do crédito (entidade de crédito, config/credit_intermediary.php). */}
        <GuestFooter variant="credit" />
        </>
    );
}
