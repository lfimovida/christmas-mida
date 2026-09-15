import { Link, useForm } from "@inertiajs/react";
import { useState } from "react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import PrimaryButton from "@/Components/PrimaryButton";
import InputError from "@/Components/InputError";
import SeoHead from "@/Components/SeoHead";
import CreditIntermediationDisclosure from "@/Components/Guest/CreditIntermediationDisclosure";
import SimulationFields from "@/Components/CreditSimulator/SimulationFields";
import { FaUser, FaSpinner } from "react-icons/fa";

// LF-264 — simulador de crédito público. Lead PRIMEIRO: os dados de contacto e
// os consentimentos seguem no mesmo submit que os inputs da simulação, e os
// resultados só existem na página seguinte, depois de o lead ficar guardado.
// A4 — `marketingConsentText` vem do servidor
// (CreditSimulatorController::MARKETING_CONSENT_TEXT). A redação mostrada e a
// redação gravada no registo de consentimentos são a MESMA string: a prova do
// que a pessoa leu não pode depender de manter dois ficheiros sincronizados.
export default function SimularCredito({
    flash,
    creditDisclosure = {},
    limits = {},
    marketingConsentText = "",
}) {
    const [consentError, setConsentError] = useState("");

    const { data, setData, post, processing, errors } = useForm({
        // Campo-armadilha (M-7): invisível e não focável, fica sempre vazio para
        // uma pessoa. Preenchido = robô, e o servidor recusa a submissão.
        website: "",
        financing_type: "aquisicao",
        loan_amount: "",
        acquisition_value: "",
        term_years: "",
        birth_date_1: "",
        birth_date_2: "",
        client_name: "",
        client_email: "",
        client_phone: "",
        data_consent: false,
        privacy_consent: false,
        marketing_consent: false,
    });

    const handleSubmit = (e) => {
        e.preventDefault();
        if (!data.data_consent || !data.privacy_consent) {
            setConsentError("Deve aceitar ambos os termos para continuar.");
            return;
        }
        setConsentError("");
        post(route("credit-simulator.public.store"));
    };

    return (
        <>
            <SeoHead
                title="Simulador de Crédito"
                description="Simule o seu crédito habitação com a L&F: prestação, impostos de escritura e seguro de vida, em cenários de taxa variável, mista e fixa."
                canonical="/simular-credito"
                ogImage="/img/logo.png"
            />

            <div className="relative min-h-screen flex flex-col bg-white">
                {/* Header */}
                <section
                    style={{ backgroundPosition: "bottom" }}
                    className="bg-hero min-h-[300px] flex flex-col pt-6 sm:pt-8 md:pt-10 lg:pt-[50px] pb-6 sm:pb-8 md:pb-10 bg-neutral-900"
                >
                    <div className="flex justify-between px-4 sm:px-6 md:px-8 lg:px-[50px] items-center mb-8 sm:mb-12">
                        <Link href={route("welcome")}>
                            <ApplicationLogo src="img/logo.png" className="w-auto h-12 sm:h-16 md:h-20" />
                        </Link>
                        <div className="inline-flex items-center space-x-4 sm:space-x-6">
                            <Link href={route("login")}>
                                <FaUser className="w-6 h-6 sm:w-[30px] sm:h-[30px] text-white" />
                            </Link>
                        </div>
                    </div>
                    <div className="flex-1 flex items-center justify-center">
                        <h1 className="uppercase text-4xl sm:text-5xl md:text-6xl lg:text-7xl font-black text-white text-center">
                            Simulador de Crédito
                        </h1>
                    </div>
                </section>

                {/* Content */}
                <section className="py-12 sm:py-16 md:py-20 px-4 sm:px-6 md:px-8 lg:px-12">
                    <div className="max-w-4xl mx-auto">
                        <h2 className="text-3xl sm:text-4xl md:text-5xl font-black text-neutral-900 mb-4 text-center">
                            Simule o seu crédito
                        </h2>
                        <p className="text-neutral-600 text-center mb-8 sm:mb-10 md:mb-12 max-w-2xl mx-auto">
                            Prestação, impostos de escritura e seguro de vida — em cenários de taxa variável, mista e
                            fixa, como os mapas que preparamos para os nossos clientes.
                        </p>

                        {errors?.error && (
                            <div className="mb-6 p-4 bg-red-100 border border-red-400 text-red-700 rounded-lg">
                                {errors.error}
                            </div>
                        )}

                        <form onSubmit={handleSubmit} className="space-y-6 sm:space-y-8">
                            {/* Honeypot — fora do fluxo visual e do tab order, e
                                escondido dos leitores de ecrã. */}
                            <div aria-hidden="true" className="absolute w-px h-px -left-[9999px] overflow-hidden">
                                <label htmlFor="website">Não preencher</label>
                                <input
                                    type="text"
                                    id="website"
                                    name="website"
                                    tabIndex={-1}
                                    autoComplete="off"
                                    value={data.website}
                                    onChange={(e) => setData("website", e.target.value)}
                                />
                            </div>

                            {/* Dados da simulação */}
                            <div className="bg-secondary rounded-2xl p-6 sm:p-8">
                                <h3 className="text-primary font-bold text-xl mb-6">Dados da Simulação</h3>
                                <SimulationFields data={data} setData={setData} errors={errors} limits={limits} />
                            </div>

                            {/* Dados de contacto */}
                            <div className="bg-secondary rounded-2xl p-6 sm:p-8">
                                <h3 className="text-primary font-bold text-xl mb-6">Os seus dados</h3>
                                <div className="space-y-4 sm:space-y-6">
                                    <div>
                                        <label htmlFor="client_name" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                            Nome Completo *
                                        </label>
                                        <input
                                            type="text"
                                            id="client_name"
                                            value={data.client_name}
                                            onChange={(e) => setData("client_name", e.target.value)}
                                            required
                                            className="w-full px-4 py-3 rounded-lg bg-white text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all"
                                            placeholder="O seu nome completo"
                                        />
                                        <InputError message={errors.client_name} />
                                    </div>
                                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 sm:gap-6">
                                        <div>
                                            <label htmlFor="client_email" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                                Email *
                                            </label>
                                            <input
                                                type="email"
                                                id="client_email"
                                                value={data.client_email}
                                                onChange={(e) => setData("client_email", e.target.value)}
                                                required
                                                className="w-full px-4 py-3 rounded-lg bg-white text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all"
                                                placeholder="O seu email"
                                            />
                                            <InputError message={errors.client_email} />
                                        </div>
                                        <div>
                                            <label htmlFor="client_phone" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                                Telefone *
                                            </label>
                                            <input
                                                type="tel"
                                                id="client_phone"
                                                value={data.client_phone}
                                                onChange={(e) => setData("client_phone", e.target.value)}
                                                required
                                                className="w-full px-4 py-3 rounded-lg bg-white text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all"
                                                placeholder="O seu telefone"
                                            />
                                            <InputError message={errors.client_phone} />
                                        </div>
                                    </div>
                                </div>
                            </div>

                            {/* Consentimentos — mesmo padrão do formulário de financiamento */}
                            <div className="mt-6 space-y-3">
                                <div className="flex items-start gap-3">
                                    <input
                                        type="checkbox"
                                        id="data_consent"
                                        checked={data.data_consent}
                                        onChange={(e) => setData("data_consent", e.target.checked)}
                                        className="mt-1 h-4 w-4 rounded border-gray-300 text-accent focus:ring-accent cursor-pointer"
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
                                        className="mt-1 h-4 w-4 rounded border-gray-300 text-accent focus:ring-accent cursor-pointer"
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
                                        className="mt-1 h-4 w-4 rounded border-gray-300 text-accent focus:ring-accent cursor-pointer"
                                    />
                                    <label htmlFor="marketing_consent" className="text-sm text-neutral-700 leading-relaxed cursor-pointer">
                                        {marketingConsentText}
                                    </label>
                                </div>

                                {consentError && <p className="text-sm text-red-600">{consentError}</p>}

                                <p className="text-xs text-neutral-500 leading-relaxed pt-1">
                                    *Após a simulação, a nossa equipa poderá contactá-lo através dos meios indicados
                                    (telefone ou email) para dar seguimento ao seu pedido.
                                </p>
                            </div>

                            <div className="flex justify-center pt-4">
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? (
                                        <>
                                            <FaSpinner className="animate-spin inline mr-2" />
                                            A simular...
                                        </>
                                    ) : (
                                        "Ver a minha simulação"
                                    )}
                                </PrimaryButton>
                            </div>
                        </form>

                        <CreditIntermediationDisclosure {...creditDisclosure} />
                    </div>
                </section>
            </div>
            <GuestFooter />
        </>
    );
}
