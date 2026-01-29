import { Link } from "@inertiajs/react";
import { useState, useRef, useEffect } from "react";

import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import TitleWithUnderline from "@/Components/TitleWithUnderline";
import PrimaryButton from "@/Components/PrimaryButton";
import NeutralButton from "@/Components/NeutralButton";
import SeoHead from "@/Components/SeoHead";
import { AiOutlineMenu } from "react-icons/ai";
import { FaUser, FaWhatsapp } from "react-icons/fa";
import { VscSearch } from "react-icons/vsc";
import Dropdown from "@/Components/Dropdown";
import { BsFillHouseFill } from "react-icons/bs";
import { FaCloudRain } from "react-icons/fa";
import { GiHealthNormal } from "react-icons/gi";
import { FaPills } from "react-icons/fa";
import { FaEuroSign } from "react-icons/fa";
import { FaPersonFalling } from "react-icons/fa6";

function HeaderText({ children }) {
    return (
        <span className="font-black uppercase text-white text-3xl sm:text-4xl md:text-5xl lg:text-6xl xl:text-7xl">
            {children}
        </span>
    );
}

export default function WelcomePage() {
    const [serviceToShow, setServiceToShow] = useState("");

    // Create references for each service section
    const vidaHabitacaoRef = useRef(null);
    const vidaPlenoRef = useRef(null);
    const seguroSaudeRef = useRef(null);
    const acidentesPessoaisRef = useRef(null);
    const produtosServicosRef = useRef(null);

    useEffect(() => {
        // Scroll to the relevant section after it has rendered
        if (serviceToShow === "Vida Habitação" && vidaHabitacaoRef.current) {
            vidaHabitacaoRef.current.scrollIntoView({ behavior: "smooth" });
        } else if (serviceToShow === "Vida Pleno" && vidaPlenoRef.current) {
            vidaPlenoRef.current.scrollIntoView({ behavior: "smooth" });
        } else if (serviceToShow === "Seguro Saúde" && seguroSaudeRef.current) {
            seguroSaudeRef.current.scrollIntoView({ behavior: "smooth" });
        } else if (serviceToShow === "Acidentes Pessoais Global" && acidentesPessoaisRef.current) {
            acidentesPessoaisRef.current.scrollIntoView({ behavior: "smooth" });
        }
    }, [serviceToShow]);
    return (
        <>
            <SeoHead
                title="Grupo L&F - Seguros, Intermediação de crédito e Imobiliária"
                description="Intermediação de seguros, crédito habitação e Imobiliária. Soluções personalizadas, com acompanhamento online em todo o país. Contacta-nos."
                canonical="/inicio"
                ogImage="/img/logo.png"
            />

            <div className="relative min-h-screen flex flex-col overflow-x-hidden">
                <section
                    style={{
                        backgroundImage: "url(img/background.png)",
                        backgroundSize: "cover",
                        backgroundPosition: "bottom"
                    }}
                    className="min-h-[100dvh] flex flex-col pt-6 sm:pt-8 md:pt-10 lg:pt-[50px] pb-6 sm:pb-8 md:pb-10 bg-neutral-900"
                >
                    <div className="flex justify-end px-4 sm:px-6 md:px-8 lg:px-[50px] items-center">
                        { /* <ApplicationLogo
                            src="img/logo.png"
                            className="w-auto h-12 sm:h-16 md:h-20"
                        /> */}
                        <div className="inline-flex items-center space-x-4 sm:space-x-6">
                            {/* TEMPORARY: Search box hidden - uncomment when ready to show */}
                            {/* <Dropdown>
                                <Dropdown.Trigger>
                                    <VscSearch className="w-[30px] h-[30px] text-white" />
                                </Dropdown.Trigger>

                                <Dropdown.Content>
                                    <SearchInput />
                                </Dropdown.Content>
                            </Dropdown> */}

                            <Link href={route("login")}>
                                <FaUser className="w-6 h-6 sm:w-[30px] sm:h-[30px] text-white" />
                            </Link>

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
                    <div className="flex-1 flex flex-col justify-between">
                        <div className="flex-1 flex items-center justify-center px-4 sm:px-6 md:px-8">
                            <ApplicationLogo
                                src="img/logo.png"
                                className="w-auto h-48 sm:h-56 md:h-64 lg:h-72 xl:h-80 2xl:h-96"
                            />
                        </div>
                        <div className="flex flex-col items-center gap-y-3 sm:gap-y-4 md:gap-y-5 lg:gap-y-6 px-4 sm:px-6 md:px-0 pb-4 sm:pb-6 md:pb-8 lg:pb-10 xl:pb-12">
                            <div className="flex flex-wrap items-center justify-center gap-x-1.5 sm:gap-x-2 md:gap-x-3 lg:gap-x-4 text-white text-xs sm:text-sm md:text-base lg:text-lg font-medium uppercase">
                                <span className="whitespace-nowrap">FELICIDADE</span>
                                <span className="text-white">|</span>
                                <span className="whitespace-nowrap">SAÚDE</span>
                                <span className="text-white">|</span>
                                <span className="whitespace-nowrap">TEMPO</span>
                                <span className="text-white">|</span>
                                <span className="whitespace-nowrap">DINHEIRO</span>
                            </div>
                            <Link href={route("simulate")}>
                                <PrimaryButton className="text-lg">
                                    Quero simular
                                </PrimaryButton>
                            </Link>
                        </div>
                    </div>

                    {/* WhatsApp Button - Fixed bottom right */}
                    <a
                        href="https://wa.me/351912653866"
                        target="_blank"
                        rel="noopener noreferrer"
                        className="fixed bottom-20 right-6 z-50 bg-[#25D366] hover:bg-[#20BA5A] text-white rounded-full p-4 shadow-lg hover:shadow-xl transition-all duration-300 flex items-center justify-center group"
                        aria-label="Contact us on WhatsApp"
                    >
                        <FaWhatsapp className="w-6 h-6 sm:w-7 sm:h-7" />
                    </a>
                </section>

                <section ref={produtosServicosRef} className="bg-white py-10 sm:py-16 md:py-20 relative px-4 sm:px-6 md:px-8 lg:px-12 overflow-x-hidden">
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-8 md:gap-0 max-w-7xl mx-auto">
                        <div className="flex justify-center items-center">
                            <div className="flex flex-col space-y-1 sm:space-y-2">
                                <span className="font-black uppercase text-xl sm:text-2xl md:text-3xl lg:text-4xl text-neutral-900 text-center md:text-left">
                                    Produtos
                                </span>
                                <span className="font-black uppercase text-xl sm:text-2xl md:text-3xl lg:text-4xl text-neutral-900 text-center md:text-left">
                                    e serviços
                                </span>
                            </div>
                        </div>

                        <div className="grid grid-cols-2 sm:grid-cols-3 gap-3 sm:gap-4 md:gap-6 lg:gap-8 xl:gap-10 w-full">
                            {/* Primeira Linha */}
                            {/* Coluna 1: Vida Habitação */}
                            <div
                                className="cursor-pointer group flex flex-col items-center space-y-2 w-full"
                                onClick={() => {
                                    if (serviceToShow == "Vida Habitação")
                                        setServiceToShow("");
                                    else setServiceToShow("Vida Habitação");
                                }}
                            >
                                <BsFillHouseFill className="size-8 sm:size-10 text-accent flex-shrink-0" />
                                <span className="uppercase text-center text-xs sm:text-sm md:text-base lg:group-hover:translate-y-5 transform transition-all duration-300 ease-in-out break-words px-1">
                                    Vida<br></br>Habitação
                                </span>
                            </div>

                            {/* Coluna 2: Vida Pleno */}
                            <div
                                className="cursor-pointer group flex flex-col items-center space-y-2 w-full"
                                onClick={() => {
                                    if (serviceToShow == "Vida Pleno")
                                        setServiceToShow("");
                                    else setServiceToShow("Vida Pleno");
                                }}
                            >
                                <FaCloudRain className="size-8 sm:size-10 text-accent flex-shrink-0" />
                                <span className="uppercase text-center text-xs sm:text-sm md:text-base lg:group-hover:translate-y-5 transform transition-all duration-300 ease-in-out break-words px-1">
                                    Vida<br></br>Pleno
                                </span>
                            </div>

                            {/* Coluna 3: Acidentes Pessoais Global */}
                            <div
                                className="cursor-pointer group flex flex-col items-center space-y-2 w-full"
                                onClick={() => {
                                    if (
                                        serviceToShow ==
                                        "Acidentes Pessoais Global"
                                    )
                                        setServiceToShow("");
                                    else
                                        setServiceToShow(
                                            "Acidentes Pessoais Global"
                                        );
                                }}
                            >
                                <FaPersonFalling className="size-8 sm:size-10 text-accent flex-shrink-0" />
                                <span className="uppercase text-center text-xs sm:text-sm md:text-base lg:group-hover:translate-y-5 transform transition-all duration-300 ease-in-out break-words px-1">
                                    Acidentes<br></br>Pessoais Global
                                </span>
                            </div>

                            {/* Segunda Linha */}
                            {/* Coluna 1: Seguro Saúde */}
                            <div
                                className="cursor-pointer group flex flex-col items-center space-y-2 w-full"
                                onClick={() => {
                                    if (serviceToShow == "Seguro Saúde")
                                        setServiceToShow("");
                                    else setServiceToShow("Seguro Saúde");
                                }}
                            >
                                <GiHealthNormal className="size-8 sm:size-10 text-accent flex-shrink-0" />
                                <span className="uppercase text-center text-xs sm:text-sm md:text-base lg:group-hover:translate-y-5 transform transition-all duration-300 ease-in-out break-words px-1">
                                    Seguro<br></br>Saúde
                                </span>
                            </div>

                            {/* Coluna 2: Imobiliário */}
                            <Link href={route("real-estate")} className="group flex flex-col items-center space-y-2 w-full">
                                <BsFillHouseFill className="size-8 sm:size-10 text-accent flex-shrink-0" />
                                <span className="uppercase text-center text-xs sm:text-sm md:text-base lg:group-hover:translate-y-5 transform transition-all duration-300 ease-in-out break-words px-1">
                                    Imobiliário
                                </span>
                            </Link>

                            {/* Coluna 3: Intermediação de Crédito */}
                            <Link href={route("financiamento")} className="group flex flex-col items-center space-y-2 w-full">
                                <FaEuroSign className="size-8 sm:size-10 text-accent flex-shrink-0" />
                                <span className="uppercase text-center text-xs sm:text-sm md:text-base lg:group-hover:translate-y-5 transform transition-all duration-300 ease-in-out break-words px-1">
                                    Intermediação de<br></br>Crédito
                                </span>
                            </Link>
                        </div>
                    </div>
                </section>

                <section className="relative min-h-[600px] sm:min-h-[700px] md:min-h-[800px] lg:min-h-[900px] flex items-center justify-center px-4 sm:px-6 md:px-8 lg:px-12">
                    {/* Imagem de fundo em preto e branco */}
                    <div
                        style={{
                            backgroundImage: "url(img/welcome/about-us.png)",
                            backgroundSize: "cover",
                            backgroundPosition: "center",
                            backgroundRepeat: "no-repeat",
                            filter: "grayscale(100%)",
                        }}
                        className="absolute inset-0"
                    ></div>

                    <div className="absolute inset-0 bg-neutral-900 opacity-40"></div>

                    {/* Conteúdo */}
                    <div className="relative z-10 flex flex-col items-center max-w-4xl mx-auto w-full">
                        {/* Título com traço */}
                        <TitleWithUnderline
                            title="QUEM SOMOS"
                            titleColor="text-white"
                            size="text-xl sm:text-2xl md:text-3xl lg:text-4xl"
                            className="mb-6 sm:mb-8 md:mb-10"
                            underlineWidth="w-1/2"
                            underlineThickness="h-1.5"
                        />

                        {/* Texto descritivo */}
                        <p className="text-white text-base sm:text-lg md:text-xl text-center font-medium leading-relaxed max-w-3xl">
                            Estamos aqui para cuidar do que é mais
                            importante: A sua vida e a segurança dos
                            seus entes queridos. A nossa equipa
                            experiente está pronta para guiá-lo com
                            soluções personalizadas, garantindo
                            tranquilidade financeira em qualquer
                            situação. Oferecemos planos de seguro de
                            vida variados e também fornecemos
                            orientações sobre o assunto.
                        </p>

                        {/* Botões */}
                        <div className="mt-8 sm:mt-10 md:mt-12 flex flex-col sm:flex-row items-center justify-center gap-4 sm:gap-6 w-full px-4 sm:px-0">
                            <Link href={route("about")}>
                                <NeutralButton variant="light">
                                    Conheça-nos melhor
                                </NeutralButton>
                            </Link>
                            <Link href={route("recrutamento")}>
                                <PrimaryButton>
                                    Quero ser consultor
                                </PrimaryButton>
                            </Link>
                            <Link href={`${route("about")}#contact`}>
                                <PrimaryButton>
                                    Contacte-nos
                                </PrimaryButton>
                            </Link>
                        </div>
                    </div>
                </section>

                <section className="bg-white py-12 sm:py-16 md:py-20 px-4 sm:px-6 md:px-8 lg:px-12">
                    <div className="flex flex-col items-center max-w-4xl mx-auto">
                        {/* Título com traço */}
                        <TitleWithUnderline
                            title="SEGURO DE VIDA CRÉDITO HABITAÇÃO"
                            titleColor="text-primary"
                            size="text-xl sm:text-2xl md:text-3xl lg:text-4xl"
                            className="mb-6 sm:mb-8"
                            underlineWidth="w-1/2"
                            underlineThickness="h-1.5"
                        />

                        {/* Pergunta */}
                        <h3 className="mt-6 sm:mt-8 text-lg sm:text-xl md:text-2xl text-neutral-900 text-center">
                            Porque devo aderir ao seguro de vida?
                        </h3>

                        {/* Texto descritivo */}
                        <p className="mt-4 sm:mt-6 text-base sm:text-lg text-neutral-900 text-center leading-relaxed max-w-3xl">
                            Aderir ao seguro de vida ao fazer um crédito
                            habitação oferece proteção financeira
                            à sua família em caso de falecimento ou invalidez, garantindo que o seu
                            empréstimo seja saldado ou reduzido.
                        </p>

                        {/* Botão */}
                        <div className="mt-8 sm:mt-10 md:mt-12">
                            <PrimaryButton onClick={() => {
                                produtosServicosRef.current?.scrollIntoView({ behavior: "smooth" });
                            }}>
                                Quero simular
                            </PrimaryButton>
                        </div>
                    </div>
                </section>

                {/* Seção do vídeo */}
                <section className="bg-white py-8 sm:py-12 md:py-16 px-4 sm:px-6 md:px-8 lg:px-12">
                    <div className="flex justify-center items-center max-w-6xl mx-auto">
                        <div className="w-full max-w-5xl aspect-video">
                            <video
                                className="w-full h-full rounded-lg shadow-lg object-cover"
                                controls
                                autoPlay
                                muted
                                loop
                                title="Video Novidades"
                            >
                                <source src="/videos/Video Novidades.mp4" type="video/mp4" />
                                Seu navegador não suporta o elemento de vídeo.
                            </video>
                        </div>
                    </div>
                </section>

                {serviceToShow == "Vida Habitação" && (
                    <>
                        <section
                            ref={vidaHabitacaoRef}
                            style={{
                                backgroundImage: "url(img/background.png)",
                                backgroundSize: "cover",
                                backgroundPosition: "center",
                                backgroundRepeat: "no-repeat"
                            }}
                            className="relative grid grid-cols-1 md:grid-cols-2 py-10 sm:py-16 md:py-20 px-4 sm:px-6 md:px-0 transition ease-out duration-500 gap-6 md:gap-0 bg-neutral-900"
                        >
                            <div className="flex justify-center">
                                <div className="flex flex-col w-full md:w-3/4 space-y-10 sm:space-y-16 md:space-y-20 px-4 md:px-0">
                                    <div className="flex flex-col space-y-4 sm:space-y-6">
                                        <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                            A quem se
                                            <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                                &nbsp;destina
                                            </span>
                                            ?
                                        </span>
                                        <span className="mt-4 sm:mt-6 font-regular text-base sm:text-lg text-balance text-white">
                                            A pessoas que vão contrair um
                                            crédito bancário para compra de
                                            habitação. A pessoas que querem
                                            transferir o seguro do crédito à
                                            habitação para pagar menos. A
                                            subscrição pode ser individual ou
                                            conjunta abrangendo duas Pessoas
                                            Seguras (com o mesmo empréstimo).
                                        </span>
                                    </div>
                                    <div className="flex flex-col space-y-4 sm:space-y-6">
                                        <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                            Descrição
                                            <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                                &nbsp;:
                                            </span>
                                        </span>
                                        <span className="mt-4 sm:mt-6 font-regular text-base sm:text-lg text-balance text-white">
                                            Trata-se de um Seguro de Vida que o
                                            protege a si e aos seus projectos
                                            pessoais e familiares. Associado ao
                                            seu crédito à habitação, garante o
                                            pagamento do capital em dívida à
                                            entidade credora em caso de Morte ou
                                            Invalidez. <br></br>
                                            <br></br>Faça um simulação e
                                            surpreenda-se.
                                        </span>
                                    </div>
                                </div>
                            </div>
                            <div className="flex justify-center items-center px-4 md:px-0">
                                <div className="flex flex-col items-center">
                                    <BsFillHouseFill
                                        color="white"
                                        className="size-48 sm:size-64 md:size-80 lg:size-96"
                                    ></BsFillHouseFill>
                                    <div className="mt-6 sm:mt-8 md:mt-10">
                                        <Link href={route("simulate.vh.public")}>
                                            <PrimaryButton>
                                            Simular
                                            </PrimaryButton>
                                        </Link>
                                    </div>
                                </div>
                            </div>
                        </section>
                        <section className="py-2 bg-white" />
                    </>
                )}

                {serviceToShow == "Vida Pleno" && (
                    <>
                        <section
                            ref={vidaPlenoRef}
                            style={{
                                backgroundImage: "url(img/background.png)",
                                backgroundSize: "cover",
                                backgroundPosition: "center",
                                backgroundRepeat: "no-repeat"
                            }}
                            className="relative grid grid-cols-1 md:grid-cols-2 py-10 sm:py-16 md:py-20 px-4 sm:px-6 md:px-0 transition ease-out duration-500 gap-6 md:gap-0 bg-neutral-900"
                        >
                            <div className="flex justify-center">
                                <div className="flex flex-col w-full md:w-3/4 space-y-10 sm:space-y-16 md:space-y-20 px-4 md:px-0">
                                    <div className="flex flex-col space-y-4 sm:space-y-6">
                                        <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                            A quem se
                                            <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                                &nbsp;destina
                                            </span>
                                            ?
                                        </span>
                                        <span className="mt-4 sm:mt-6 font-regular text-base sm:text-lg text-balance text-white">
                                            O Real Seguro de Vida Pleno
                                            destina-se a quem pretende um Seguro
                                            de Vida que responda às suas reais
                                            preocupações de protecção pessoal ou
                                            familiar, e que seja uma garantia de
                                            estabilidade financeira nos momentos
                                            mais delicados da vida. <br></br>
                                            <br></br>Pode ser subscrito entre os
                                            18 e os 70 anos, mantendo-se activo
                                            até a Pessoa Segura completar 75
                                            anos.
                                        </span>
                                    </div>
                                    <div className="flex flex-col space-y-4 sm:space-y-6">
                                        <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                            Descrição
                                            <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                                &nbsp;:
                                            </span>
                                        </span>
                                        <span className="mt-4 sm:mt-6 font-regular text-base sm:text-lg text-balance text-white">
                                            O Real Seguro de Vida Pleno é um
                                            seguro flexível que permite escolher
                                            garantias personalizadas para
                                            diferentes fases da vida. Oferece
                                            apoio financeiro em caso de Doença
                                            Grave (opcional), com Medicina de
                                            Precisão e testes genéticos para
                                            familiares. <br></br>
                                            <br></br>Inclui coberturas de
                                            Invalidez Total e Permanente e
                                            proteção extra em caso de morte por
                                            acidente. As Doenças Graves cobertas
                                            são cancro, "by-pass" coronário,
                                            enfarte do miocárdio, insuficiência
                                            renal terminal, AVC e transplante de
                                            órgão principal. Oferece ainda
                                            Médico Online, Médico ao Domicílio e
                                            Aconselhamento Médico Telefónico..
                                        </span>
                                    </div>
                                </div>
                            </div>
                            <div className="flex justify-center items-center px-4 md:px-0">
                                <div className="flex flex-col items-center">
                                    <FaCloudRain
                                        color="white"
                                        className="size-48 sm:size-64 md:size-80 lg:size-96"
                                    ></FaCloudRain>
                                    <div className="mt-6 sm:mt-8 md:mt-10">
                                        <Link href={route("simulate.vp.public")}>
                                            <PrimaryButton>
                                            Simular
                                            </PrimaryButton>
                                        </Link>
                                    </div>
                                </div>
                            </div>
                        </section>
                        <section className="py-2 bg-white" />
                    </>
                )}

                {serviceToShow == "Seguro Saúde" && (
                    <>
                        <section
                            ref={seguroSaudeRef}
                            style={{
                                backgroundImage: "url(img/background.png)",
                                backgroundSize: "cover",
                                backgroundPosition: "center",
                                backgroundRepeat: "no-repeat"
                            }}
                            className="relative grid grid-cols-1 md:grid-cols-2 py-10 sm:py-16 md:py-20 px-4 sm:px-6 md:px-0 transition ease-out duration-500 gap-6 md:gap-0 bg-neutral-900"
                        >
                            <div className="flex justify-center">
                                <div className="flex flex-col w-full md:w-3/4 space-y-10 sm:space-y-16 md:space-y-20 px-4 md:px-0">
                                    <div className="flex flex-col space-y-4 sm:space-y-6">
                                        <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                            A quem se
                                            <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                                &nbsp;destina
                                            </span>
                                            ?
                                        </span>
                                        <span className="mt-4 sm:mt-6 font-regular text-base sm:text-lg text-balance text-white">
                                            Os Seguros de Saúde da Real Vida
                                            Seguros proporcionam protecção e
                                            tranquilidade, suportados por uma
                                            Rede de Prestadores de Cuidados
                                            Médicos com grande abrangência a
                                            nível nacional que lhe permitem
                                            flexibilidade na escolha.<br></br>
                                            <br></br>Garanta um conjunto de
                                            serviços que permitem um rápido e
                                            cómodo acesso aos cuidados de saúde
                                            e os meios de tratamentos especiais
                                            sem sub-limite de capital.
                                        </span>
                                    </div>
                                    <div className="flex flex-col space-y-4 sm:space-y-6">
                                        <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                            Principais vantagens
                                            <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                                &nbsp;:
                                            </span>
                                        </span>
                                        <span className="mt-4 sm:mt-6 font-regular text-base sm:text-lg text-balance text-white">
                                            - Os Seguros de Saúde são uma
                                            alternativa às longas filas de
                                            espera e à complexidade em conseguir
                                            uma consulta de especialidade médica
                                            a curto prazo.<br></br>- Os Seguros
                                            de Saúde dão acesso a uma ampla Rede
                                            de Prestadores de Cuidados Médicos.
                                            <br></br>- Os Seguros de Saúde
                                            disponibilizam um serviço
                                            personalizado, com coberturas de
                                            assistência ao domicílio.
                                        </span>
                                    </div>
                                </div>
                            </div>
                            <div className="flex justify-center items-center px-4 md:px-0">
                                <div className="flex flex-col items-center">
                                    <GiHealthNormal
                                        color="white"
                                        className="size-48 sm:size-64 md:size-80 lg:size-96"
                                    ></GiHealthNormal>
                                    <div className="mt-6 sm:mt-8 md:mt-10">
                                        <Link href={route("simulate.health.rvs.public")}>
                                            <PrimaryButton>
                                            Simular
                                            </PrimaryButton>
                                        </Link>
                                    </div>
                                </div>
                            </div>
                        </section>
                        <section className="py-2 bg-white" />
                    </>
                )}

                {serviceToShow == "Acidentes Pessoais Global" && (
                    <>
                        <section
                            ref={acidentesPessoaisRef}
                            style={{
                                backgroundImage: "url(img/background.png)",
                                backgroundSize: "cover",
                                backgroundPosition: "center",
                                backgroundRepeat: "no-repeat"
                            }}
                            className="relative grid grid-cols-1 md:grid-cols-2 py-10 sm:py-16 md:py-20 px-4 sm:px-6 md:px-0 transition ease-out duration-500 gap-6 md:gap-0 bg-neutral-900"
                        >
                            <div className="flex justify-center">
                                <div className="flex flex-col w-full md:w-3/4 space-y-10 sm:space-y-16 md:space-y-20 px-4 md:px-0">
                                    <div className="flex flex-col space-y-4 sm:space-y-6">
                                        <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                            A quem se
                                            <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                                &nbsp;destina
                                            </span>
                                            ?
                                        </span>
                                        <span className="mt-4 sm:mt-6 font-regular text-base sm:text-lg text-balance text-white">
                                            A todas as pessoas que pretendem proteger-se contra as consequências financeiras de acidentes pessoais. Ideal para profissionais de diversas áreas, desportistas, estudantes e qualquer pessoa que queira garantir protecção adicional em caso de acidente que resulte em invalidez temporária ou permanente, despesas médicas ou morte acidental.
                                        </span>
                                    </div>
                                    <div className="flex flex-col space-y-4 sm:space-y-6">
                                        <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                            Descrição
                                            <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                                &nbsp;:
                                            </span>
                                        </span>
                                        <span className="mt-4 sm:mt-6 font-regular text-base sm:text-lg text-balance text-white">
                                            O Seguro de Acidentes Pessoais Global oferece uma cobertura abrangente que protege contra os riscos de acidentes pessoais, garantindo apoio financeiro em situações de invalidez, despesas médicas e morte acidental. Este seguro proporciona tranquilidade e segurança, permitindo que se concentre no que realmente importa, sabendo que está protegido contra imprevistos. <br></br>
                                            <br></br>Faça uma simulação e descubra a protecção adequada para si.
                                        </span>
                                    </div>
                                </div>
                            </div>
                            <div className="flex justify-center items-center px-4 md:px-0">
                                <div className="flex flex-col items-center">
                                    <FaPersonFalling
                                        color="white"
                                        className="size-48 sm:size-64 md:size-80 lg:size-96"
                                    ></FaPersonFalling>
                                    <div className="mt-6 sm:mt-8 md:mt-10">
                                        <Link href={route("simulate.personal-accidents.public")}>
                                            <PrimaryButton>
                                            Simular
                                            </PrimaryButton>
                                        </Link>
                                    </div>
                                </div>
                            </div>
                        </section>
                        <section className="py-2 bg-white" />
                    </>
                )}

                {serviceToShow == "Seguro Saúde Único" && (
                    <>
                        <section
                            className="grid grid-cols-1 md:grid-cols-2 bg-primary py-10 sm:py-16 md:py-20 px-4 sm:px-6 md:px-0 transition ease-out duration-500 gap-6 md:gap-0"
                        >
                            <div className="flex justify-center">
                                <div className="flex flex-col w-full md:w-3/4 space-y-10 sm:space-y-16 md:space-y-20 px-4 md:px-0">
                                    <div className="flex flex-col space-y-4 sm:space-y-6">
                                        <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                            A quem se
                                            <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                                &nbsp;destina
                                            </span>
                                            ?
                                        </span>
                                        <span className="mt-4 sm:mt-6 font-regular text-base sm:text-lg text-balance text-white">
                                            O Real Seguro de Saúde Único é uma
                                            solução bastante completa e também
                                            económica, que lhe garante o acesso
                                            a cuidados de Saúde numa vasta Rede
                                            Médica de Prestadores
                                            Convencionados.<br></br>
                                            <br></br>Com o Real Seguro de Saúde
                                            Único garanta serviços de Médico
                                            Online e Médico ao Domicílio, preços
                                            reduzidos no acesso a exames,
                                            tratamentos e consultas, bem como
                                            cuidados estomatológicos. Garanta
                                            ainda o pagamento de um subsídio
                                            diário em caso de internamento
                                            hospitalar.
                                        </span>
                                    </div>
                                    <div className="flex flex-col space-y-4 sm:space-y-6">
                                        <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                            Principais vantagens
                                            <span className="font-black uppercase text-2xl sm:text-3xl text-white">
                                                &nbsp;:
                                            </span>
                                        </span>
                                        <span className="mt-4 sm:mt-6 font-regular text-base sm:text-lg text-balance text-white">
                                            - Médico online;<br></br>- Serviços
                                            médicos e de enfermagem ao
                                            domicílio;<br></br>- Acesso à Rede
                                            Médica Convencionada;
                                            <br></br>- Subscrição sem limite de
                                            idade;<br></br>- Acesso à rede
                                            Estomatologia Dentinet;<br></br>-
                                            Subsídio Diário por Internamento
                                            Hospitalar.
                                        </span>
                                    </div>
                                </div>
                            </div>
                            <div className="flex justify-center items-center px-4 md:px-0">
                                <div className="flex flex-col items-center">
                                    <FaPills
                                        color="white"
                                        className="size-48 sm:size-64 md:size-80 lg:size-96"
                                    ></FaPills>
                                    <div className="mt-6 sm:mt-8 md:mt-10">
                                        <Link href={route("simulate.health.rvs.public")} className="inline-flex items-center rounded-full text-primary font-bold bg-white px-6 sm:px-[30px] py-2 sm:py-[10px] text-sm sm:text-base uppercase hover:px-8 sm:hover:px-[40px] transition-all duration-500 ease-in-out">
                                            Simular
                                        </Link>
                                    </div>
                                </div>
                            </div>
                        </section>
                        <section className="py-2 bg-white" />
                    </>
                )}

                <GuestFooter />
            </div>
        </>
    );
}
