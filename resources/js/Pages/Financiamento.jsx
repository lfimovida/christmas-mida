import { Link, useForm } from "@inertiajs/react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import PrimaryButton from "@/Components/PrimaryButton";
import InputError from "@/Components/InputError";
import SeoHead from "@/Components/SeoHead";
import RGPDConsentCheckbox from "@/Components/RGPDConsentCheckbox";
import CreditIntermediationDisclosure from "@/Components/Guest/CreditIntermediationDisclosure";
import { FaUser, FaSpinner } from "react-icons/fa";
import { useEffect, useState } from "react";

export default function FinanciamentoPage({ flash, creditDisclosure = {} }) {
    const [rgpdConsent, setRgpdConsent] = useState(false);
    const [rgpdError, setRgpdError] = useState("");

    const { data, setData, post, processing, errors, reset } = useForm({
        requested_capital: "",
        client_name: "",
        client_email: "",
        client_phone: "",
    });

    // Add conversion tracking function
    useEffect(() => {
        // Define the conversion tracking function globally
        window.gtag_report_conversion = function(url) {
            var callback = function () {
                if (typeof(url) != 'undefined') {
                    window.location = url;
                }
            };
            if (typeof window.gtag === 'function') {
                window.gtag('event', 'conversion', {
                    'send_to': 'AW-17872324702/WvvWCIiG_-gbEN6QmMpC',
                    'event_callback': callback
                });
            }
            return false;
        };
    }, []);

    const handleSubmit = (e) => {
        e.preventDefault();

        // Validate RGPD consent
        if (!rgpdConsent) {
            setRgpdError("Deve aceitar a Política de Privacidade para continuar.");
            return;
        }
        setRgpdError("");

        post(route('financiamento.store'), {
            onSuccess: () => {
                reset();
                setRgpdConsent(false);

                // Track conversion for financiamento form submission
                if (typeof window.gtag_report_conversion === 'function') {
                    window.gtag_report_conversion();
                }
            },
        });
    };

    return (
        <>
            <SeoHead
                title="Financiamento"
                description="Solicite um financiamento personalizado através da LF Seguros. Preencha o formulário e receba uma proposta adaptada às suas necessidades."
                canonical="/financiamento"
                ogImage="/img/logo.png"
            />

            <div className="relative min-h-screen flex flex-col bg-white">
                {/* Header */}
                <section
                    style={{
                        backgroundPosition: "bottom"
                    }}
                    className="bg-hero min-h-[300px] flex flex-col pt-6 sm:pt-8 md:pt-10 lg:pt-[50px] pb-6 sm:pb-8 md:pb-10 bg-neutral-900"
                >
                    <div className="flex justify-between px-4 sm:px-6 md:px-8 lg:px-[50px] items-center mb-8 sm:mb-12">
                        <Link href={route("welcome")}>
                            <ApplicationLogo
                                src="img/logo.png"
                                className="w-auto h-12 sm:h-16 md:h-20"
                            />
                        </Link>
                        <div className="inline-flex items-center space-x-4 sm:space-x-6">
                            <Link href={route("login")}>
                                <FaUser className="w-6 h-6 sm:w-[30px] sm:h-[30px] text-white" />
                            </Link>
                        </div>
                    </div>
                    <div className="flex-1 flex items-center justify-center">
                        <h1 className="uppercase text-4xl sm:text-5xl md:text-6xl lg:text-7xl font-black text-white text-center">
                            Financiamento
                        </h1>
                    </div>
                </section>

                {/* Content */}
                <section className="py-12 sm:py-16 md:py-20 px-4 sm:px-6 md:px-8 lg:px-12">
                    <div className="max-w-4xl mx-auto">
                        {/* Form Title */}
                        <h2 className="text-3xl sm:text-4xl md:text-5xl font-black text-neutral-900 mb-8 sm:mb-10 md:mb-12 text-center">
                            Solicite o seu Financiamento
                        </h2>

                        {/* Success Message */}
                        {flash?.success && (
                            <div className="mb-6 p-4 bg-green-100 border border-green-400 text-green-700 rounded-lg">
                                {flash.success}
                            </div>
                        )}

                        {/* Error Message */}
                        {errors?.error && (
                            <div className="mb-6 p-4 bg-red-100 border border-red-400 text-red-700 rounded-lg">
                                {errors.error}
                            </div>
                        )}

                        {/* Form */}
                        <form onSubmit={handleSubmit} className="space-y-6 sm:space-y-8">
                            {/* Client Information */}
                            <div className="bg-secondary rounded-2xl p-6 sm:p-8">
                                <h3 className="text-primary font-bold text-xl mb-6">Informações do Cliente</h3>
                                <div className="space-y-4 sm:space-y-6">
                                    <div>
                                        <label htmlFor="client_name" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                            Nome Completo *
                                        </label>
                                        <input
                                            type="text"
                                            id="client_name"
                                            name="client_name"
                                            value={data.client_name}
                                            onChange={(e) => setData('client_name', e.target.value)}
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
                                                name="client_email"
                                                value={data.client_email}
                                                onChange={(e) => setData('client_email', e.target.value)}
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
                                                name="client_phone"
                                                value={data.client_phone}
                                                onChange={(e) => setData('client_phone', e.target.value)}
                                                required
                                                className="w-full px-4 py-3 rounded-lg bg-white text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all"
                                                placeholder="O seu telefone"
                                            />
                                            <InputError message={errors.client_phone} />
                                        </div>
                                    </div>
                                </div>
                            </div>

                            {/* Funding Information */}
                            <div className="bg-secondary rounded-2xl p-6 sm:p-8">
                                <h3 className="text-primary font-bold text-xl mb-6">Informações do Financiamento</h3>
                                <div>
                                    <label htmlFor="requested_capital" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                        Capital Requisitado (€) *
                                    </label>
                                    <input
                                        type="number"
                                        id="requested_capital"
                                        name="requested_capital"
                                        step="0.01"
                                        min="0"
                                        value={data.requested_capital}
                                        onChange={(e) => setData('requested_capital', e.target.value)}
                                        required
                                        className="w-full px-4 py-3 rounded-lg bg-white text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all"
                                        placeholder="Ex: 50000"
                                    />
                                    <InputError message={errors.requested_capital} />
                                </div>
                            </div>

                            {/* RGPD Consent */}
                            <RGPDConsentCheckbox
                                checked={rgpdConsent}
                                onChange={setRgpdConsent}
                                error={rgpdError}
                                className="mt-6"
                            />

                            {/* Submit Button */}
                            <div className="flex justify-center pt-4">
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? (
                                        <>
                                            <FaSpinner className="animate-spin inline mr-2" />
                                            A enviar...
                                        </>
                                    ) : (
                                        "Enviar Pedido"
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

