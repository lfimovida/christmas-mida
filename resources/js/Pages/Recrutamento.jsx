import { Link, useForm, usePage } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import PrimaryButton from "@/Components/PrimaryButton";
import InputError from "@/Components/InputError";
import SeoHead from "@/Components/SeoHead";
import { FaUser, FaHandshake, FaChartLine, FaShieldAlt } from "react-icons/fa";
import { isValidPhoneNumber } from "libphonenumber-js";
import PhoneInput from "@/Components/PhoneInput";

export default function RecrutamentoPage() {
    const { flash } = usePage().props;
    const successMessageRef = useRef(null);
    const [validationErrors, setValidationErrors] = useState({});
    const { data, setData, post, processing, errors, reset } = useForm({
        nomeCompleto: "",
        email: "",
        contacto: "",
    });

    // Debug: Log flash messages
    useEffect(() => {
        console.log('Flash messages:', flash);
    }, [flash]);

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

        post(route('recrutamento.store'), {
            preserveScroll: false,
            onSuccess: () => {
                // Reset form after successful submission
                reset();
                setValidationErrors({});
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
                description="Quer fazer parte da equipa LF Seguros? Candidate-se como consultor de seguros e desenvolva a sua carreira numa empresa em crescimento. Preencha o formulário de candidatura."
                canonical="/recrutamento"
                ogImage="/img/logo.png"
            />

            <div className="relative min-h-screen flex flex-col bg-white">
                {/* Header */}
                <section
                    style={{
                        backgroundImage: "url(img/background.png)",
                        backgroundSize: "cover",
                        backgroundPosition: "bottom"
                    }}
                    className="min-h-[300px] flex flex-col pt-6 sm:pt-8 md:pt-10 lg:pt-[50px] pb-6 sm:pb-8 md:pb-10 bg-neutral-900"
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
                                    <button
                                        onClick={scrollToForm}
                                        className="inline-flex items-center justify-center px-8 py-4 bg-accent hover:bg-accent-hover border border-transparent rounded-3xl font-semibold text-lg text-white focus:outline-none focus:ring-2 focus:ring-accent focus:ring-offset-2 transition-all duration-500 ease-in-out hover:scale-105"
                                    >
                                        Quero candidatar-me
                                    </button>
                                </div>
                            </div>

                            {/* Right Column - Visual Element */}
                            <div className="relative h-[400px] sm:h-[500px] lg:h-[600px] rounded-2xl overflow-hidden bg-gradient-to-br from-neutral-100 via-white to-neutral-50 shadow-2xl border border-neutral-200">
                                {/* Subtle Background Elements */}
                                <div className="absolute inset-0">
                                    {/* Large accent circle */}
                                    <div className="absolute top-0 right-0 w-72 h-72 bg-accent/20 rounded-full -mr-36 -mt-36 blur-3xl"></div>
                                    <div className="absolute bottom-0 left-0 w-64 h-64 bg-accent/15 rounded-full -ml-32 -mb-32 blur-3xl"></div>
                                </div>
                                
                                {/* Main Visual Content */}
                                <div className="absolute inset-0 flex items-center justify-center p-8">
                                    <div className="relative z-10 w-full h-full flex flex-col items-center justify-center">
                                        {/* Professional Icons Grid */}
                                        <div className="grid grid-cols-3 gap-6 w-full max-w-sm">
                                            <div className="flex flex-col items-center justify-center p-4 bg-white/80 backdrop-blur-sm rounded-xl shadow-lg transform hover:scale-110 transition-transform duration-300">
                                                <FaHandshake className="w-10 h-10 sm:w-12 sm:h-12 text-accent mb-2" />
                                                <span className="text-xs sm:text-sm font-semibold text-neutral-700 text-center">Ajudar</span>
                                            </div>
                                            <div className="flex flex-col items-center justify-center p-4 bg-white/80 backdrop-blur-sm rounded-xl shadow-lg transform hover:scale-110 transition-transform duration-300">
                                                <FaChartLine className="w-10 h-10 sm:w-12 sm:h-12 text-accent mb-2" />
                                                <span className="text-xs sm:text-sm font-semibold text-neutral-700 text-center">Crescer</span>
                                            </div>
                                            <div className="flex flex-col items-center justify-center p-4 bg-white/80 backdrop-blur-sm rounded-xl shadow-lg transform hover:scale-110 transition-transform duration-300">
                                                <FaShieldAlt className="w-10 h-10 sm:w-12 sm:h-12 text-accent mb-2" />
                                                <span className="text-xs sm:text-sm font-semibold text-neutral-700 text-center">Proteger</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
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
                                    Nome Completo <span className="text-red-500">*</span>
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
                                        Email <span className="text-red-500">*</span>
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
                                        Contacto <span className="text-red-500">*</span>
                                    </label>
                                    <PhoneInput
                                        value={data.contacto}
                                        onChange={(value) => handleInputChange('contacto', value || '')}
                                        error={errors.contacto || validationErrors.contacto}
                                        placeholder="O seu contacto telefónico"
                                    />
                                </div>
                            </div>

                            {/* GDPR Consent Text */}
                            <div className="text-sm text-neutral-900 leading-relaxed">
                                <p>
                                    Ao submeter este formulário, aceita o tratamento dos seus dados pessoais pela FRANCISCO MEIRELES BARBOSA, UNIPESSOAL LDA, em conformidade com o RGPD. Consulte a nossa{" "}
                                    <Link
                                        href={route("privacy-policy")}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="text-accent hover:underline font-medium"
                                    >
                                        Política de Privacidade
                                    </Link>
                                    {" "}para mais informações.
                                </p>
                            </div>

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

