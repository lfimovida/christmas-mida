import { Link, Head, useForm, usePage } from "@inertiajs/react";
import { useEffect, useRef } from "react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import PrimaryButton from "@/Components/PrimaryButton";
import InputError from "@/Components/InputError";
import { FaUser } from "react-icons/fa";

export default function RecrutamentoPage() {
    const { flash } = usePage().props;
    const successMessageRef = useRef(null);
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

    const handleSubmit = (e) => {
        e.preventDefault();
        post(route('recrutamento.store'), {
            preserveScroll: false,
            onSuccess: () => {
                // Reset form after successful submission
                reset();
            },
        });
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
                        <h2 className="text-3xl sm:text-4xl md:text-5xl font-black text-neutral-900 mb-8 sm:mb-10 md:mb-12 text-center">
                            Candidata-te
                        </h2>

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
                        <form onSubmit={handleSubmit} className="space-y-6 sm:space-y-8">
                            {/* Nome Completo */}
                            <div>
                                <label htmlFor="nomeCompleto" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                    Nome Completo
                                </label>
                                <input
                                    type="text"
                                    id="nomeCompleto"
                                    name="nomeCompleto"
                                    value={data.nomeCompleto}
                                    onChange={(e) => setData('nomeCompleto', e.target.value)}
                                    required
                                    className="w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all"
                                    placeholder="O seu nome completo"
                                />
                                <InputError message={errors.nomeCompleto} />
                            </div>

                            {/* Email and Contacto - Side by side */}
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 sm:gap-6">
                                {/* Email */}
                                <div>
                                    <label htmlFor="email" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                        Email
                                    </label>
                                    <input
                                        type="email"
                                        id="email"
                                        name="email"
                                        value={data.email}
                                        onChange={(e) => setData('email', e.target.value)}
                                        required
                                        className="w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all"
                                        placeholder="O seu email"
                                    />
                                    <InputError message={errors.email} />
                                </div>

                                {/* Contacto */}
                                <div>
                                    <label htmlFor="contacto" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                        Contacto
                                    </label>
                                    <input
                                        type="tel"
                                        id="contacto"
                                        name="contacto"
                                        value={data.contacto}
                                        onChange={(e) => setData('contacto', e.target.value)}
                                        required
                                        className="w-full px-4 py-3 rounded-lg bg-secondary text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all"
                                        placeholder="O seu contacto"
                                    />
                                    <InputError message={errors.contacto} />
                                </div>
                            </div>

                            {/* GDPR Consent Text */}
                            <div className="space-y-4 text-sm sm:text-base text-neutral-900 leading-relaxed">
                                <p>
                                    Em conformidade com o Regulamento Geral de Proteção de Dados (RGPD), solicitamos o seu consentimento livre, específico, informado e inequívoco para o tratamento dos seus dados pessoais, incluindo a captação e utilização da sua imagem. Estes dados serão armazenados e geridos pela FRANCISCO MEIRELES BARBOSA, UNIPESSOAL LDA, no âmbito da sua atividade de mediação de seguros, registada na Autoridade de Supervisão de Seguros e Fundos de Pensões (ASF) sob o n.º X419555048.
                                </p>
                                <p>
                                    Garantimos que a utilização da sua imagem será exclusivamente para fins profissionais, em conformidade com os princípios do RGPD, e que todos os dados serão tratados de forma segura e confidencial.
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

