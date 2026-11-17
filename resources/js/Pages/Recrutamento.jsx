import { Link, useForm, usePage } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import PrimaryButton from "@/Components/PrimaryButton";
import InputError from "@/Components/InputError";
import SeoHead from "@/Components/SeoHead";
import RGPDConsentCheckbox from "@/Components/RGPDConsentCheckbox";
import MarketingConsentCheckbox from "@/Components/MarketingConsentCheckbox";
import { isValidPhoneNumber } from "libphonenumber-js";
import PhoneInput from "@/Components/PhoneInput";
import LoginIconLink from "@/Components/Guest/LoginIconLink";
import { Button } from "@/Components/ui/button";

// LF-319 — o currículo: os mesmos tipos que o servidor aceita
// (RecrutamentoController). A verificação aqui só poupa um envio; quem decide é
// o servidor, pelo conteúdo do ficheiro.
const CV_EXTENSIONS = ['pdf', 'doc', 'docx'];

export default function RecrutamentoPage({ cvMaxMb = 5, cvRetentionDays = 180 }) {
    const { flash } = usePage().props;
    const cvInputRef = useRef(null);
    const successMessageRef = useRef(null);
    const [validationErrors, setValidationErrors] = useState({});
    const { data, setData, post, processing, errors, reset } = useForm({
        nomeCompleto: "",
        email: "",
        contacto: "",
        localidade: "",
        curriculo: null,
        // Never pre-checked — see MarketingConsentCheckbox.
        marketing_consent: false,
    });

    const [rgpdConsent, setRgpdConsent] = useState(false);
    const [rgpdError, setRgpdError] = useState("");

    // Scroll to success message when it appears
    useEffect(() => {
        if (flash?.success && successMessageRef.current) {
            successMessageRef.current.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }, [flash?.success]);

    // Validate email format
    const validateEmail = (email) => {
        const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
        return emailRegex.test(email);
    };

    // Validate phone number using libphonenumber-js (supports all countries)
    const validatePhone = (phone) => {
        if (!phone || !phone.trim()) {
            return false;
        }

        try {
            // Validate phone number for any country
            return isValidPhoneNumber(phone);
        } catch (error) {
            return false;
        }
    };

    const validateCv = (file) => {
        if (!file) {
            return 'Anexe o seu currículo.';
        }
        const extension = file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : '';
        if (!CV_EXTENSIONS.includes(extension)) {
            return 'O currículo tem de ser um ficheiro PDF, DOC ou DOCX.';
        }
        if (file.size > cvMaxMb * 1024 * 1024) {
            return `O currículo não pode exceder ${cvMaxMb} MB.`;
        }
        return null;
    };

    // Client-side validation
    const validateForm = () => {
        const newErrors = {};

        // Validate nomeCompleto
        if (!data.nomeCompleto.trim()) {
            newErrors.nomeCompleto = 'O nome completo é obrigatório.';
        } else if (data.nomeCompleto.trim().length < 2) {
            newErrors.nomeCompleto = 'O nome completo deve ter pelo menos 2 caracteres.';
        }

        // Validate email
        if (!data.email.trim()) {
            newErrors.email = 'O email é obrigatório.';
        } else if (!validateEmail(data.email)) {
            newErrors.email = 'Por favor, introduza um endereço de email válido.';
        }

        // Validate contacto
        if (!data.contacto.trim()) {
            newErrors.contacto = 'O contacto é obrigatório.';
        } else if (!validatePhone(data.contacto)) {
            newErrors.contacto = 'Por favor, introduza um número de telefone válido.';
        }

        // Validate localidade
        if (!data.localidade.trim()) {
            newErrors.localidade = 'A localidade é obrigatória.';
        } else if (data.localidade.trim().length < 2) {
            newErrors.localidade = 'A localidade deve ter pelo menos 2 caracteres.';
        }

        // Validate curriculo
        const cvError = validateCv(data.curriculo);
        if (cvError) {
            newErrors.curriculo = cvError;
        }

        setValidationErrors(newErrors);
        return Object.keys(newErrors).length === 0;
    };

    const handleSubmit = (e) => {
        e.preventDefault();

        // Clear previous validation errors
        setValidationErrors({});

        // Validate form
        if (!validateForm()) {
            return;
        }

        // Validate RGPD consent
        if (!rgpdConsent) {
            setRgpdError("Deve aceitar a Política de Privacidade para continuar.");
            return;
        }
        setRgpdError("");

        post(route('recrutamento.store'), {
            preserveScroll: false,
            onSuccess: () => {
                // Reset form after successful submission
                reset();
                if (cvInputRef.current) {
                    cvInputRef.current.value = '';
                }
                setValidationErrors({});
                setRgpdConsent(false);
            },
        });
    };

    // Clear validation error when user starts typing
    const handleInputChange = (field, value) => {
        setData(field, value);
        if (validationErrors[field]) {
            setValidationErrors(prev => {
                const newErrors = { ...prev };
                delete newErrors[field];
                return newErrors;
            });
        }
    };

    // Scroll to form section
    const scrollToForm = () => {
        const formSection = document.getElementById('form-section');
        if (formSection) {
            formSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    };

    return (
        <>
            <SeoHead
                title="Recrutamento"
                description="Quer fazer parte da equipa Grupo L&F? Candidate-se como consultor de seguros e desenvolva a sua carreira numa empresa em crescimento. Preencha o formulário de candidatura."
                canonical="/recrutamento"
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
                            <LoginIconLink iconClassName="w-6 h-6 sm:w-[30px] sm:h-[30px] text-white" />
                        </div>
                    </div>
                    <div className="flex-1 flex items-center justify-center">
                        <h1 className="uppercase text-4xl sm:text-5xl md:text-6xl lg:text-7xl font-black text-white text-center">
                            Recrutamento
                        </h1>
                    </div>
                </section>

                {/* Hero Section - Two Column Layout */}
                <section className="py-12 sm:py-16 md:py-20 lg:py-24 px-4 sm:px-6 md:px-8 lg:px-12 bg-neutral-50">
                    <div className="max-w-7xl mx-auto">
                        <div className="grid grid-cols-1 lg:grid-cols-2 gap-8 lg:gap-12 items-center">
                            {/* Left Column - Text Content */}
                            <div className="space-y-6 sm:space-y-8">
                                {/* Main Title */}
                                <h1 className="text-4xl sm:text-5xl md:text-6xl lg:text-7xl font-black text-neutral-900 leading-tight">
                                    Ser consultor da L&F
                                </h1>

                                {/* Subtitle */}
                                <h2 className="text-xl sm:text-2xl md:text-3xl font-bold text-neutral-900 leading-relaxed">
                                    Na L&F, o nosso foco é simples: ajudar pessoas a poupar.
                                </h2>

                                {/* Main Text */}
                                <p className="text-base sm:text-lg text-neutral-700 leading-relaxed">
                                    Muitos clientes acabam por pagar mais do que deveriam simplesmente por não dominarem o tema ou por não serem devidamente informados. Tu vais estar lá para clarificar, orientar e apresentar as melhores soluções, sempre com foco no que é realmente melhor para o cliente. E enquanto o cliente, também ganhas com isso.
                                </p>

                                {/* CTA Button */}
                                <div className="pt-4">
                                    <Button variant="primary" size="lg"
                                        onClick={scrollToForm}
                                    >
                                        Quero candidatar-me
                                    </Button>
                                </div>
                            </div>

                            {/* Right Column - Image */}
                            <div className="flex items-center justify-center">
                                <img 
                                    src="img/RecrutamentoHomem.png" 
                                    alt="Recrutamento" 
                                    className="w-full h-auto object-contain rounded-2xl"
                                />
                            </div>
                        </div>
                    </div>
                </section>

                {/* Form Section */}
                <section 
                    id="form-section" 
                    className="py-12 sm:py-16 md:py-20 px-4 sm:px-6 md:px-8 lg:px-12 bg-white"
                >
                    <div className="max-w-4xl mx-auto">
                        {/* Form Title */}
                        <h1 className="text-3xl sm:text-4xl md:text-5xl font-black text-neutral-900 mb-4 sm:mb-6 text-center">
                            Candidata-te
                        </h1>

                        {/* Success Message */}
                        {flash?.success && (
                            <div
                                ref={successMessageRef}
                                className="mb-6 p-4 bg-green-100 border border-green-400 text-green-700 rounded-lg"
                            >
                                {flash.success}
                            </div>
                        )}

                        {/* Form */}
                        <form onSubmit={handleSubmit} noValidate className="space-y-6 sm:space-y-8">
                            {/* Nome Completo */}
                            <div>
                                <label htmlFor="nomeCompleto" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                    Nome Completo <span className="text-red-600">*</span>
                                </label>
                                <input
                                    type="text"
                                    id="nomeCompleto"
                                    name="nomeCompleto"
                                    value={data.nomeCompleto}
                                    onChange={(e) => handleInputChange('nomeCompleto', e.target.value)}
                                    className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${
                                        (errors.nomeCompleto || validationErrors.nomeCompleto) ? 'ring-2 ring-red-500' : ''
                                    }`}
                                    placeholder="O seu nome completo"
                                />
                                <InputError message={errors.nomeCompleto || validationErrors.nomeCompleto} />
                            </div>

                            {/* Email and Contacto - Side by side */}
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 sm:gap-6">
                                {/* Email */}
                                <div>
                                    <label htmlFor="email" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                        Email <span className="text-red-600">*</span>
                                    </label>
                                    <input
                                        type="text"
                                        id="email"
                                        name="email"
                                        value={data.email}
                                        onChange={(e) => handleInputChange('email', e.target.value)}
                                        className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${
                                            (errors.email || validationErrors.email) ? 'ring-2 ring-red-500' : ''
                                        }`}
                                        placeholder="O seu email"
                                    />
                                    <InputError message={errors.email || validationErrors.email} />
                                </div>

                                {/* Contacto */}
                                <div>
                                    <label htmlFor="contacto" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                        Contacto <span className="text-red-600">*</span>
                                    </label>
                                    <PhoneInput
                                        value={data.contacto}
                                        onChange={(value) => handleInputChange('contacto', value || '')}
                                        error={errors.contacto || validationErrors.contacto}
                                        placeholder="O seu contacto telefónico"
                                    />
                                </div>
                            </div>

                            {/* Localidade */}
                            <div>
                                <label htmlFor="localidade" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                    Localidade <span className="text-red-600">*</span>
                                </label>
                                <input
                                    type="text"
                                    id="localidade"
                                    name="localidade"
                                    value={data.localidade}
                                    onChange={(e) => handleInputChange('localidade', e.target.value)}
                                    className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all ${
                                        (errors.localidade || validationErrors.localidade) ? 'ring-2 ring-red-500' : ''
                                    }`}
                                    placeholder="A sua localidade"
                                    autoComplete="address-level2"
                                />
                                <InputError message={errors.localidade || validationErrors.localidade} />
                            </div>

                            {/* Currículo (LF-319) */}
                            <div>
                                <label htmlFor="curriculo" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                    Currículo <span className="text-red-600">*</span>
                                </label>
                                <input
                                    ref={cvInputRef}
                                    type="file"
                                    id="curriculo"
                                    name="curriculo"
                                    accept=".pdf,.doc,.docx,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document"
                                    onChange={(e) => handleInputChange('curriculo', e.target.files?.[0] ?? null)}
                                    aria-describedby="curriculo-ajuda"
                                    className={`w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all file:mr-4 file:rounded-lg file:border-0 file:bg-white file:px-4 file:py-2 file:text-sm file:font-medium file:text-neutral-900 ${
                                        (errors.curriculo || validationErrors.curriculo) ? 'ring-2 ring-red-500' : ''
                                    }`}
                                />
                                <p id="curriculo-ajuda" className="mt-2 text-xs sm:text-sm text-neutral-600">
                                    Ficheiro PDF, DOC ou DOCX, até {cvMaxMb} MB. O seu currículo é guardado de forma confidencial, só é consultado pela equipa de recrutamento e é apagado ao fim de {cvRetentionDays} dias se a candidatura não avançar.
                                </p>
                                <InputError message={errors.curriculo || validationErrors.curriculo} />
                            </div>

                            {/* RGPD Consent */}
                            <RGPDConsentCheckbox
                                checked={rgpdConsent}
                                onChange={setRgpdConsent}
                                error={rgpdError}
                                className="mt-6"
                            />

                            {/* Marketing Consent (optional) */}
                            <MarketingConsentCheckbox
                                checked={data.marketing_consent}
                                onChange={(value) => handleInputChange('marketing_consent', value)}
                            />

                            {/* Submit Button */}
                            <div className="flex justify-center pt-4">
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? 'A enviar...' : 'Quero candidatar-me'}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </section>
            </div>
            <GuestFooter />
        </>
    );
}

