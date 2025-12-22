import { Link, Head, useForm, usePage } from "@inertiajs/react";
import { useEffect, useRef, useState } from "react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import PrimaryButton from "@/Components/PrimaryButton";
import InputError from "@/Components/InputError";
import { FaUser, FaChevronDown } from "react-icons/fa";
import { isValidPhoneNumber } from "libphonenumber-js";
import PhoneInput from "react-phone-number-input";
import "react-phone-number-input/style.css";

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

    return (
        <>
            <Head title="Recrutamento" />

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

                {/* Content */}
                <section className="py-12 sm:py-16 md:py-20 px-4 sm:px-6 md:px-8 lg:px-12">
                    <div className="max-w-4xl mx-auto">
                        {/* Form Title */}
                        <h2 className="text-3xl sm:text-4xl md:text-5xl font-black text-neutral-900 mb-4 sm:mb-6 text-center">
                            Candidata-te
                        </h2>

                        {/* Position Explanation */}
                        <div className="bg-accent/5 border border-accent/30 rounded-lg p-4 sm:p-5 mb-6 sm:mb-8">
                            <div className="flex items-start gap-3 mb-3">
                                <div className="flex-shrink-0 w-1.5 h-1.5 rounded-full bg-accent mt-2.5"></div>
                                <div className="flex-1">
                                    <p className="text-sm sm:text-base text-neutral-700 leading-relaxed">
                                        Está a candidatar-se à <strong className="text-neutral-900">Academia LF Seguros</strong> para a posição de <strong className="text-accent">Consultor(a)</strong> - Mediação de seguros e atendimento ao cliente.
                                    </p>
                                </div>
                            </div>
                            <p className="text-xs sm:text-sm text-neutral-500 italic ml-4.5">
                                Após a submissão, entraremos em contacto para dar seguimento ao processo.
                            </p>
                        </div>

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
                                    <div className={`phone-input-wrapper ${(errors.contacto || validationErrors.contacto) ? 'phone-input-error' : ''}`}>
                                        <PhoneInput
                                            international
                                            defaultCountry="PT"
                                            value={data.contacto}
                                            onChange={(value) => handleInputChange('contacto', value || '')}
                                            countrySelectProps={{
                                                arrowComponent: () => <FaChevronDown className="phone-input-arrow-icon" />
                                            }}
                                            numberInputProps={{
                                                className: "w-full",
                                                placeholder: "O seu contacto telefónico"
                                            }}
                                        />
                                    </div>
                                    <InputError message={errors.contacto || validationErrors.contacto} />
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

