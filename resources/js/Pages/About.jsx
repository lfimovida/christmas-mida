import { Link, useForm, usePage } from "@inertiajs/react";
import { useRef, useEffect, useState } from "react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import TitleWithUnderline from "@/Components/TitleWithUnderline";
import PrimaryButton from "@/Components/PrimaryButton";
import InputError from "@/Components/InputError";
import SeoHead from "@/Components/SeoHead";
import RGPDConsentCheckbox from "@/Components/RGPDConsentCheckbox";
import MarketingConsentCheckbox from "@/Components/MarketingConsentCheckbox";
import LoginIconLink from "@/Components/Guest/LoginIconLink";

const StatsContainer = ({ img, lefText, firstText, secondText, thirdText }) => {
    return (
        <div className="flex flex-col md:flex-row gap-2 sm:gap-3 md:gap-4 items-center md:items-start w-full">
            <div className="w-12 h-12 sm:w-16 sm:h-16 md:w-20 md:h-20 lg:w-24 lg:h-24 xl:w-32 xl:h-32 flex items-center justify-center flex-shrink-0">
                {img && (
                    <img
                        src={img}
                        className="max-h-full max-w-full object-contain"
                        alt=""
                    />
                )}
                {lefText && (
                    <span className="uppercase font-black text-white text-xl sm:text-2xl md:text-3xl lg:text-4xl xl:text-5xl">
                        {lefText}
                    </span>
                )}
            </div>

            <div className="flex flex-col justify-center items-center md:items-start min-w-0 flex-1 text-center md:text-left">
                <span
                    className="text-xl sm:text-2xl md:text-3xl lg:text-4xl text-accent font-black leading-tight"
                    dangerouslySetInnerHTML={{ __html: firstText }}
                />
                <span
                    className="text-sm sm:text-base md:text-lg lg:text-xl xl:text-2xl text-white font-black leading-tight"
                    dangerouslySetInnerHTML={{ __html: secondText }}
                />
                <span
                    className="text-xs sm:text-sm md:text-base lg:text-lg xl:text-xl text-white uppercase leading-tight"
                    dangerouslySetInnerHTML={{ __html: thirdText }}
                />
            </div>
        </div>
    );
};

const FaqEntry = ({ title, description }) => {
    const [showDescription, setShowDescription] = useState(false);
    return (
        <div className="flex flex-col">
            <div
                className="flex gap-2 sm:gap-3 md:gap-4 cursor-pointer items-start"
                onClick={() => setShowDescription(!showDescription)}
            >
                <span
                    className="font-medium text-black text-sm sm:text-base md:text-lg lg:text-xl flex-1 leading-relaxed"
                    dangerouslySetInnerHTML={{
                        __html: title,
                    }}
                />
                <span className="cursor-pointer font-black text-black text-lg sm:text-xl md:text-2xl flex-shrink-0 transition ease-out duration-500 mt-0.5">
                    {`${showDescription ? "-" : "+"}`}
                </span>
            </div>

            <div
                className={`mt-2 overflow-hidden transition-all duration-500 ease-in-out ${showDescription ? "max-h-96 opacity-100 mt-2" : "max-h-0 opacity-0"}
        `}
            >
                <p
                    className="block text-black text-sm sm:text-base leading-relaxed"
                    dangerouslySetInnerHTML={{
                        __html: description,
                    }}
                />
            </div>
        </div>
    );
};

export default function AboutUsPage() {
    const { flash } = usePage().props;
    const { data, setData, post, processing, errors, reset } = useForm({
        name: "",
        phone: "",
        email: "",
        message: "",
        // Never pre-checked — see MarketingConsentCheckbox.
        marketing_consent: false,
    });

    const [rgpdConsent, setRgpdConsent] = useState(false);
    const [rgpdError, setRgpdError] = useState("");

    const contactFormRef = useRef(null);
    const successMessageRef = useRef(null);

    useEffect(() => {
        // Check if URL has #contact hash and scroll to it
        if (window.location.hash === "#contact" && contactFormRef.current) {
            setTimeout(() => {
                contactFormRef.current?.scrollIntoView({ behavior: "smooth", block: "start" });
            }, 100);
        }
    }, []);

    // Scroll to success message when it appears
    useEffect(() => {
        if (flash?.success && successMessageRef.current) {
            successMessageRef.current.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
    }, [flash?.success]);

    const handleSubmit = (e) => {
        e.preventDefault();

        // Validate RGPD consent
        if (!rgpdConsent) {
            setRgpdError("Deve aceitar a Política de Privacidade para continuar.");
            return;
        }
        setRgpdError("");

        post(route('contact.store'), {
            preserveScroll: false,
            onSuccess: () => {
                reset();
                setRgpdConsent(false);
            },
        });
    };

    return (
        <>
            <SeoHead
                title="Sobre Nós"
                description="Conheça a Grupo L&F - uma equipa experiente dedicada a cuidar do que é mais importante: a sua vida e a segurança dos seus entes queridos. Oferecemos soluções personalizadas de seguros."
                canonical="/sobre"
            />

            <div className="relative min-h-screen flex flex-col">
                <section
                    style={{
                        backgroundImage: "url(img/about/new-about.png)",
                        backgroundSize: "cover",
                        backgroundPosition: "center",
                        height: "100dvh",
                        width: "100%",
                    }}
                    className="pt-[50px]"
                >
                    <div className="flex justify-between px-4 sm:px-6 md:px-8 lg:px-[50px] items-center">
                        <Link href={route("welcome")}>
                            <ApplicationLogo
                                src="img/logo-black.svg"
                                className="w-auto h-12 sm:h-16 md:h-20"
                            />
                        </Link>
                        <div className="inline-flex items-center space-x-6">
                            {/* <Dropdown>
                                <Dropdown.Trigger>
                                    <VscSearch className="w-[30px] h-[30px] text-white" />
                                </Dropdown.Trigger>

                                <Dropdown.Content>
                                    <Dropdown.Link href="">
                                        WTV IS NEEDED
                                    </Dropdown.Link>
                                </Dropdown.Content>
                            </Dropdown> */}

                            <LoginIconLink iconClassName="w-[30px] h-[30px] text-white" />

                            {/* <Dropdown>
                                <Dropdown.Trigger>
                                    <AiOutlineMenu className="w-[40px] h-[40px] text-white" />
                                </Dropdown.Trigger>

                                <Dropdown.Content>
                                    <Dropdown.Link href="">
                                        WTV IS NEEDED
                                    </Dropdown.Link>
                                </Dropdown.Content>
                            </Dropdown> */}
                        </div>
                    </div>
                </section>

                <section className="py-8 sm:py-12 md:py-16 lg:py-20 px-4 sm:px-6 md:px-8 lg:px-12 xl:px-20">
                    <div className="flex justify-center">
                        <TitleWithUnderline
                            title="Sobre Nós"
                            titleColor="text-primary"
                            size="text-3xl sm:text-4xl md:text-5xl lg:text-6xl xl:text-7xl"
                            className="mb-6 sm:mb-8"
                            underlineWidth="w-1/2"
                            underlineThickness="h-1.5"
                        />
                    </div>

                    <div className="flex justify-center mt-4 sm:mt-6 md:mt-8">
                        <div className="flex justify-center text-center w-full sm:w-5/6 md:w-4/5 lg:w-3/4 xl:w-1/2 max-w-4xl">
                            <p className="text-base sm:text-lg md:text-xl text-black leading-relaxed">
                                Estamos aqui para cuidar do que é mais
                                importante: A sua vida e a segurança dos seus
                                entes queridos. A nossa equipa experiente está
                                pronta para guiá-lo com soluções personalizadas,
                                garantindo tranquilidade financeira em qualquer
                                situação. Oferecemos planos de seguro de vida
                                variados e também fornecemos orientações sobre o
                                assunto.
                            </p>
                        </div>
                    </div>
                    <div className="flex justify-center mt-6 sm:mt-8 md:mt-10">
                        {/* LF-100369 G2 — era invisível (bg-lf-blue não existe) e levava a
                            «/em-breve», uma rota com login. O recrutamento público é /recrutamento. */}
                        <Link href={route("recrutamento")} className="inline-flex items-center rounded-full text-white font-bold bg-primary hover:bg-primary-hover px-6 sm:px-8 md:px-[30px] py-3 text-sm sm:text-base uppercase transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2">
                            Candidata-te
                        </Link>
                    </div>
                </section>

                <section className="bg-primary py-6 sm:py-8 md:py-12 lg:py-20 px-4 sm:px-6 md:px-8 lg:px-12 xl:px-20">
                    <div className="max-w-7xl mx-auto">
                        <div className="grid grid-cols-1 lg:grid-cols-2 gap-8 lg:gap-12 xl:gap-16">
                            {/* Heading Section */}
                            <div className="flex justify-center lg:justify-center">
                                <div className="flex flex-col items-center justify-center">
                                    <span className="uppercase text-2xl sm:text-3xl md:text-4xl lg:text-5xl xl:text-6xl text-white font-black text-center">
                                        Os nossos
                                    </span>
                                    <span className="mt-1 sm:mt-2 uppercase text-2xl sm:text-3xl md:text-4xl lg:text-5xl xl:text-6xl text-accent font-black text-center">
                                        Números
                                    </span>
                                </div>
                            </div>

                            {/* Stats Section — LF-1916: números do cliente (19/11); o 4.º bloco
                                («Até 60%») espera a decisão do André. */}
                            <div className="w-full">
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4 sm:gap-6 md:gap-8">
                                    <div className="flex flex-col gap-3 sm:gap-4 md:gap-6">
                                        <StatsContainer
                                            img="img/about/person.svg"
                                            firstText="+400"
                                            secondText="Consultores"
                                            thirdText="Registados em todo o país"
                                        />
                                        <StatsContainer
                                            img="img/about/graph.svg"
                                            firstText="+844&nbsp;M€"
                                            secondText="Em proteção"
                                            thirdText="Em Portugal"
                                        />
                                    </div>
                                    <div className="flex flex-col gap-3 sm:gap-4 md:gap-6">
                                        <StatsContainer
                                            img="img/about/document.svg"
                                            firstText="+3&nbsp;M€"
                                            secondText="Protegidos"
                                            thirdText="Por mês"
                                        />
                                        <StatsContainer
                                            lefText="Até"
                                            firstText="60%"
                                            secondText="Redução<br>de Preço"
                                            thirdText="Comparado a<br>outros bancos"
                                        />
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>

                {/* Contact Form Section */}
                <section id="contact" ref={contactFormRef} className="py-8 sm:py-12 md:py-16 lg:py-20 px-4 sm:px-6 md:px-8 lg:px-12 xl:px-20 bg-secondary">
                    <div className="max-w-2xl mx-auto">
                        <h2 className="text-3xl sm:text-4xl md:text-5xl font-black text-accent-ink mb-8 sm:mb-10 md:mb-12 text-center">
                            Fale Connosco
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

                        <form onSubmit={handleSubmit} className="space-y-4 sm:space-y-6">
                            {/* Nome */}
                            <div>
                                <label htmlFor="name" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                    Nome
                                </label>
                                <input
                                    type="text"
                                    id="name"
                                    name="name"
                                    value={data.name}
                                    onChange={(e) => setData('name', e.target.value)}
                                    required
                                    className="w-full px-4 py-3 rounded-lg bg-white text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all"
                                    placeholder="O seu nome"
                                />
                                <InputError message={errors.name} />
                            </div>

                            {/* Contacto telefónico */}
                            <div>
                                <label htmlFor="phone" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                    Contacto telefónico
                                </label>
                                <input
                                    type="tel"
                                    id="phone"
                                    name="phone"
                                    value={data.phone}
                                    onChange={(e) => setData('phone', e.target.value)}
                                    required
                                    className="w-full px-4 py-3 rounded-lg bg-white text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all"
                                    placeholder="O seu contacto telefónico"
                                />
                                <InputError message={errors.phone} />
                            </div>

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
                                    className="w-full px-4 py-3 rounded-lg bg-white text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all"
                                    placeholder="O seu email"
                                />
                                <InputError message={errors.email} />
                            </div>

                            {/* Mensagem */}
                            <div>
                                <label htmlFor="message" className="block text-sm sm:text-base font-medium text-neutral-900 mb-2">
                                    Qual é a sua mensagem?
                                </label>
                                <textarea
                                    id="message"
                                    name="message"
                                    value={data.message}
                                    onChange={(e) => setData('message', e.target.value)}
                                    required
                                    rows={6}
                                    className="w-full px-4 py-3 rounded-lg bg-white text-neutral-900 border-none focus:outline-none focus:ring-2 focus:ring-accent transition-all resize-none"
                                    placeholder="A sua mensagem"
                                />
                                <InputError message={errors.message} />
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
                                onChange={(value) => setData('marketing_consent', value)}
                            />

                            {/* Submit Button */}
                            <div className="flex justify-center pt-4">
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? 'A enviar...' : 'Enviar'}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </section>

                {/* Identificação Legal - visível na página Sobre */}
                <section className="py-8 sm:py-12 md:py-16 px-4 sm:px-6 md:px-8 lg:px-12 xl:px-20 bg-neutral-100">
                    <div className="max-w-3xl mx-auto">
                        <h2 className="text-2xl sm:text-3xl font-black text-primary mb-6 sm:mb-8 text-center">
                            Identificação Legal
                        </h2>
                        <div className="space-y-3 sm:space-y-4 text-sm sm:text-base text-neutral-800">
                            <p>
                                <span className="font-semibold">Nome da empresa:</span>{" "}
                                GRUPO LIBERDADE FINANCEIRA, UNIPESSOAL LDA
                            </p>
                            <p>
                                <span className="font-semibold">NIF:</span> 515326720
                            </p>
                            <p>
                                <span className="font-semibold">Morada:</span><br />
                                Regia Douro Park - Parque de Ciência e Tecnologia,<br />
                                Edifício Incubadora, Sala Cowork,<br />
                                5000 - 033 Andrães
                            </p>
                            <p>
                                <span className="font-semibold">Email:</span>{" "}
                                <a href="mailto:geral@lfimovida.pt" className="text-accent-ink hover:underline">geral@lfimovida.pt</a>
                            </p>
                            <p>
                                <span className="font-semibold">Telefone:</span>{" "}
                                <a href="tel:+351912653866" className="text-accent-ink hover:underline">+351 912 653 866</a>
                            </p>
                        </div>
                        <div className="mt-6 sm:mt-8 pt-6 border-t border-neutral-300 space-y-3 text-xs sm:text-sm text-neutral-600 leading-relaxed">
                            <p>
                                O &quot;Grupo L&F&quot; é uma marca titulada pelo Grupo Liberdade Financeira, Unipessoal LDA, registada na Autoridade de Supervisão de Seguros e Fundos de Pensões, com a categoria de Agente de Seguros, sob o n.º 419555048, com autorização para os Ramos Vida e Não Vida, verificável em{" "}
                                <a href="https://www.asf.com.pt" target="_blank" rel="noopener noreferrer" className="text-accent-ink hover:underline">https://www.asf.com.pt</a>
                            </p>
                            <p>O Grupo L&F atua como intermediária de seguros da Real Vida Seguros.</p>
                            <p className="italic">A presente informação não dispensa a leitura da documentação pré-contratual e contratual legalmente exigida.</p>
                        </div>
                    </div>
                </section>

                {/* TEMPORARY: FAQ section hidden - uncomment when ready to show */}
                {/* <section className="py-8 sm:py-12 md:py-16 lg:py-20 px-4 sm:px-6 md:px-8 lg:px-12 xl:px-20">
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-8 lg:gap-12 xl:gap-16">
                        <div className="flex justify-center lg:justify-center order-2 lg:order-1">
                            <img
                                src="img/about/faq.svg"
                                alt="FAQ"
                                className="w-full max-w-[300px] sm:max-w-[350px] md:max-w-[400px] h-auto"
                            />
                        </div>
                        <div className="flex justify-start lg:justify-start order-1 lg:order-2">
                            <div className="flex flex-col gap-4 sm:gap-6 md:gap-8 lg:gap-10 w-full">
                                <FaqEntry
                                    title="Porque é que as coberturas da Real Vida Seguros<br> são melhores que o meu seguro do banco?"
                                    description="A Real Vida Seguros atualmente garante a ITP a 60% e é a única<br>companhia que dá capital aos herdeiros legais em caso de morte por<br> acidente ou se forem menores."
                                />
                                <FaqEntry title="Porque é que as coberturas da Real Vida Seguros<br> são melhores que o meu seguro do banco?" />
                                <FaqEntry title="Porque é que as coberturas da Real Vida Seguros<br> são melhores que o meu seguro do banco?" />
                                <FaqEntry title="Porque é que as coberturas da Real Vida Seguros<br> são melhores que o meu seguro do banco?" />
                            </div>
                        </div>
                    </div>
                </section> */}
            </div>
            <GuestFooter />
        </>
    );
}
