import { useState } from "react";
import { useForm } from "@inertiajs/react";
import InputError from "@/Components/InputError";
import PrimaryButton from "@/Components/PrimaryButton";
import { FaSpinner, FaEnvelope, FaPhoneAlt, FaCheckCircle } from "react-icons/fa";

// LF-100171 — o passo OPCIONAL de contacto do simulador público. Aparece
// DEPOIS dos resultados, e só o formulário em si aparece quando a pessoa
// escolhe uma das duas ofertas: receber a simulação por email ou o contacto
// de um gestor de crédito. É a proposta de valor da troca de contactos — e é
// o único caminho que grava uma lead (com pelo menos um contacto e os
// consentimentos RGPD; o de marketing continua opcional).
//
// `marketingConsentText` vem do servidor (CreditSimulatorController::
// MARKETING_CONSENT_TEXT): a redação mostrada e a redação gravada no registo
// de consentimentos são a MESMA string (A4).
const inputClass =
    "w-full px-4 py-3 rounded-lg bg-white text-neutral-900 border border-neutral-200 focus:outline-none focus:ring-2 focus:ring-accent transition-all";

export default function ContactRequestCard({ contactRequest = {}, marketingConsentText = "", flash = {} }) {
    const { submitted = false, requestEmail = false, requestCall = false, emailSent = false } = contactRequest || {};

    // null = nenhuma oferta escolhida ainda (só os dois botões); "email" ou
    // "call" = a que a pessoa carregou, e o formulário abre com essa opção
    // marcada. A outra fica disponível na mesma.
    const [chosen, setChosen] = useState(null);
    const [consentError, setConsentError] = useState("");

    const { data, setData, post, processing, errors } = useForm({
        website: "",
        client_name: "",
        client_email: "",
        client_phone: "",
        request_email: false,
        request_call: false,
        data_consent: false,
        privacy_consent: false,
        marketing_consent: false,
    });

    const choose = (which) => {
        setChosen(which);
        setData((prev) => ({
            ...prev,
            request_email: which === "email" ? true : prev.request_email,
            request_call: which === "call" ? true : prev.request_call,
        }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        if (!data.data_consent || !data.privacy_consent) {
            setConsentError("Para guardarmos os seus contactos precisa de aceitar ambos os termos.");
            return;
        }
        setConsentError("");
        post(route("credit-simulator.public.contact"), { preserveScroll: true });
    };

    if (submitted) {
        return (
            <div className="bg-secondary rounded-2xl p-6 sm:p-8 text-center space-y-3">
                <FaCheckCircle className="w-10 h-10 text-accent-ink mx-auto" aria-hidden="true" />
                <h2 className="text-2xl sm:text-3xl font-black text-neutral-900">Pedido registado</h2>
                <p className="text-neutral-700 max-w-xl mx-auto">
                    {flash?.success ||
                        [
                            requestEmail
                                ? emailSent
                                    ? "Enviámos a simulação para o seu email."
                                    : "Registámos o seu pedido para receber a simulação por email."
                                : null,
                            requestCall ? "Registámos o seu pedido de contacto." : null,
                        ]
                            .filter(Boolean)
                            .join(" ")}
                </p>
                <p className="text-sm text-neutral-600">
                    Pode continuar a explorar os cenários acima ou fazer uma nova simulação.
                </p>
            </div>
        );
    }

    return (
        <div className="bg-secondary rounded-2xl p-6 sm:p-8 space-y-6">
            <div className="text-center space-y-3">
                <h2 className="text-2xl sm:text-3xl font-black text-neutral-900">Quer guardar esta simulação?</h2>
                <p className="text-neutral-600 max-w-xl mx-auto">
                    Receba estes cenários no seu email para os comparar com calma — ou peça o contacto de um gestor
                    de crédito, que negoceia por si as melhores condições junto de vários bancos, sem custos.
                </p>
            </div>

            <div className="flex flex-col sm:flex-row justify-center gap-3">
                <button
                    type="button"
                    onClick={() => choose("email")}
                    className={`inline-flex justify-center items-center gap-2 px-6 py-3 rounded-full font-bold transition-colors ${
                        chosen === "email"
                            ? "bg-accent text-accent-foreground"
                            : "bg-accent hover:bg-accent-dark text-accent-foreground"
                    }`}
                >
                    <FaEnvelope aria-hidden="true" />
                    Receber a simulação por email
                </button>
                <button
                    type="button"
                    onClick={() => choose("call")}
                    className={`inline-flex justify-center items-center gap-2 px-6 py-3 rounded-full font-bold transition-colors border-2 ${
                        chosen === "call"
                            ? "bg-primary text-white border-primary"
                            : "border-primary text-primary hover:bg-primary hover:text-white"
                    }`}
                >
                    <FaPhoneAlt aria-hidden="true" />
                    Quero que um gestor me contacte
                </button>
            </div>

            {chosen && (
                <form onSubmit={handleSubmit} className="space-y-5 pt-2" data-testid="contact-request-form">
                    {/* Honeypot — fora do fluxo visual e do tab order. */}
                    <div aria-hidden="true" className="absolute w-px h-px -left-[9999px] overflow-hidden">
                        <label htmlFor="contact_website">Não preencher</label>
                        <input
                            type="text"
                            id="contact_website"
                            name="website"
                            tabIndex={-1}
                            autoComplete="off"
                            value={data.website}
                            onChange={(e) => setData("website", e.target.value)}
                        />
                    </div>

                    <div className="space-y-2">
                        <label className="flex min-h-11 sm:min-h-0 items-start gap-3 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={data.request_email}
                                onChange={(e) => setData("request_email", e.target.checked)}
                                className="mt-1 h-4 w-4 rounded-none border-neutral-200 text-accent-ink focus:ring-accent cursor-pointer"
                            />
                            <span className="text-sm text-neutral-800">Enviar-me esta simulação por email</span>
                        </label>
                        <label className="flex min-h-11 sm:min-h-0 items-start gap-3 cursor-pointer">
                            <input
                                type="checkbox"
                                checked={data.request_call}
                                onChange={(e) => setData("request_call", e.target.checked)}
                                className="mt-1 h-4 w-4 rounded-none border-neutral-200 text-accent-ink focus:ring-accent cursor-pointer"
                            />
                            <span className="text-sm text-neutral-800">Quero que um gestor de crédito me contacte</span>
                        </label>
                        <InputError message={errors.request_call || errors.request_email} />
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label htmlFor="client_email" className="block text-sm font-medium text-neutral-900 mb-2">
                                Email{data.request_email ? " *" : ""}
                            </label>
                            <input
                                type="email"
                                id="client_email"
                                value={data.client_email}
                                onChange={(e) => setData("client_email", e.target.value)}
                                required={data.request_email}
                                className={inputClass}
                                placeholder="O seu email"
                                autoComplete="email"
                            />
                            <InputError message={errors.client_email} />
                        </div>
                        <div>
                            <label htmlFor="client_phone" className="block text-sm font-medium text-neutral-900 mb-2">
                                Telefone{data.request_call ? " *" : ""}
                            </label>
                            <input
                                type="tel"
                                id="client_phone"
                                value={data.client_phone}
                                onChange={(e) => setData("client_phone", e.target.value)}
                                required={data.request_call}
                                className={inputClass}
                                placeholder="O seu telefone"
                                autoComplete="tel"
                            />
                            <InputError message={errors.client_phone} />
                        </div>
                        <div className="sm:col-span-2">
                            <label htmlFor="client_name" className="block text-sm font-medium text-neutral-900 mb-2">
                                Nome <span className="text-neutral-600 font-normal">(opcional)</span>
                            </label>
                            <input
                                type="text"
                                id="client_name"
                                value={data.client_name}
                                onChange={(e) => setData("client_name", e.target.value)}
                                className={inputClass}
                                placeholder="Como o devemos tratar"
                                autoComplete="name"
                            />
                            <InputError message={errors.client_name} />
                        </div>
                    </div>

                    {/* Consentimentos — mesmo padrão do formulário de financiamento */}
                    <div className="space-y-3">
                        <div className="flex items-start gap-3">
                            <input
                                type="checkbox"
                                id="data_consent"
                                checked={data.data_consent}
                                onChange={(e) => setData("data_consent", e.target.checked)}
                                className="mt-1 h-4 w-4 rounded-none border-neutral-200 text-accent-ink focus:ring-accent cursor-pointer"
                                required
                            />
                            <label htmlFor="data_consent" className="text-sm text-neutral-700 leading-relaxed cursor-pointer">
                                Aceito o tratamento dos meus dados pessoais pela{" "}
                                <span className="font-semibold">Liberdade Financeira Lda.</span>, pertencente ao{" "}
                                <span className="font-semibold">Grupo Liberdade Financeira Lda.</span>, em conformidade com o RGPD.
                            </label>
                        </div>
                        <div className="flex items-start gap-3">
                            <input
                                type="checkbox"
                                id="privacy_consent"
                                checked={data.privacy_consent}
                                onChange={(e) => setData("privacy_consent", e.target.checked)}
                                className="mt-1 h-4 w-4 rounded-none border-neutral-200 text-accent-ink focus:ring-accent cursor-pointer"
                                required
                            />
                            <label htmlFor="privacy_consent" className="text-sm text-neutral-700 leading-relaxed cursor-pointer">
                                Li e aceito a{" "}
                                <a
                                    href={route("privacy-policy")}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    className="font-semibold hover:underline"
                                >
                                    Política de Privacidade.
                                </a>
                            </label>
                        </div>
                        <div className="flex items-start gap-3">
                            <input
                                type="checkbox"
                                id="marketing_consent"
                                checked={data.marketing_consent}
                                onChange={(e) => setData("marketing_consent", e.target.checked)}
                                className="mt-1 h-4 w-4 rounded-none border-neutral-200 text-accent-ink focus:ring-accent cursor-pointer"
                            />
                            <label htmlFor="marketing_consent" className="text-sm text-neutral-700 leading-relaxed cursor-pointer">
                                {marketingConsentText}
                            </label>
                        </div>

                        {consentError && <p className="text-sm text-red-600">{consentError}</p>}
                        <InputError message={errors.data_consent || errors.privacy_consent} />

                        <p className="text-xs text-neutral-600 leading-relaxed pt-1">
                            Usamos os contactos apenas para o que pediu aqui. Pode pedir o apagamento dos seus dados a
                            qualquer momento.
                        </p>
                    </div>

                    <div className="flex justify-center pt-2">
                        <PrimaryButton type="submit" disabled={processing}>
                            {processing ? (
                                <>
                                    <FaSpinner className="animate-spin inline mr-2" />
                                    A enviar...
                                </>
                            ) : (
                                "Confirmar pedido"
                            )}
                        </PrimaryButton>
                    </div>
                </form>
            )}
        </div>
    );
}
