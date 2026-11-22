import { Link, usePage, Head } from "@inertiajs/react";
import SimulatorHealth from "@/Components/Simulator/SimulatorHealth";
import SimulatorVP from "@/Components/Simulator/SimulatorVP";
import SimulatorVH from "@/Components/Simulator/SimulatorVH";
import SimulatorPersonalAccidents from "@/Components/Simulator/SimulatorPersonalAccidents";
import PublicHoneypot from "@/Components/Simulator/PublicHoneypot";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import SeoHead from "@/Components/SeoHead";
import { BsFillHouseFill } from "react-icons/bs";
import { FaCloudRain } from "react-icons/fa";
import { GiHealthNormal } from "react-icons/gi";
import { FaPersonFalling } from "react-icons/fa6";
import { FaEuroSign } from "react-icons/fa";
import { useEffect } from "react";
import { googleAdsSendTo } from "@/lib/tracking";
import LoginIconLink from "@/Components/Guest/LoginIconLink";

export default function Simulate({ title, type, creditSimulatorEnabled = false, canAccessInsurance = true, realVidaPortalUrl = null, ...props }) {
    const { auth } = usePage().props;
    const isAuthenticated = !!auth?.user;

    // Os tipos que esta página sabe renderizar. LF-100175 — antes daqui saía o
    // `'health-rvs'`, e a lista existe por causa disso: o render lá em baixo é
    // uma fila de `type === '…' &&`, sem ramo por omissão, por isso um tipo que
    // ninguém reconheça não dava erro nenhum — dava uma página EM BRANCO (só o
    // rodapé, no lado público; nada, no autenticado). Retirar um tipo da lista
    // sem isto transformava a morada antiga numa página vazia em vez de um 404,
    // que é pior: o cliente não percebe que se enganou e nós não vemos nada nos
    // registos. Um tipo desconhecido cai no selector, que é sempre uma página
    // inteira e diz ao visitante o que pode fazer a seguir.
    const KNOWN_TYPES = ['vh', 'vp', 'health', 'personal-accidents'];

    // If no type is provided — or it is not one we can render — show the
    // selection page.
    if (!type || !KNOWN_TYPES.includes(type)) {
        // Public layout (guest)
        if (!isAuthenticated) {
            return (
                <>
                    <SeoHead
                        title="Simuladores"
                        description="Simule o seu seguro personalizado. Escolha entre Seguro de Vida Habitação, Vida Pleno, Seguro de Saúde ou Acidentes Pessoais. Obtenha uma cotação rápida e sem compromisso."
                        canonical="/simular"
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
                                <h1 className="uppercase text-3xl sm:text-4xl md:text-5xl lg:text-6xl xl:text-7xl font-black text-white text-center px-4 break-words hyphens-auto" lang="pt-PT">
                                    Faz a tua simulação gratuita
                                </h1>
                            </div>
                        </section>

                        {/* Content */}
                        <section className="py-12 sm:py-16 md:py-20 px-4 sm:px-6 md:px-8 lg:px-12">
                            <div className="max-w-6xl mx-auto">

                                {/* Subtitle */}
                                <p className="text-lg sm:text-xl md:text-2xl font-bold text-neutral-900 mb-8 sm:mb-12 text-center">
                                    Qual é o seguro que queres simular?
                                </p>

                                {/* Insurance Cards */}
                                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 sm:gap-6">
                                    {/* Seguro de Vida Habitação */}
                                    <Link
                                        href={route("simulate.vh.public")}
                                        className="flex flex-col items-center p-6 sm:p-8 bg-secondary rounded-2xl hover:shadow-lg transition-all duration-300 transform hover:scale-105"
                                    >
                                        <BsFillHouseFill className="w-12 h-12 sm:w-16 sm:h-16 md:w-20 md:h-20 text-neutral-900 mb-4 sm:mb-6" />
                                        <h3 className="text-base sm:text-lg md:text-xl font-bold text-neutral-900 text-center">
                                            Seguro de Vida Habitação
                                        </h3>
                                    </Link>

                                    {/* Seguro de Vida Pleno */}
                                    <Link
                                        href={route("simulate.vp.public")}
                                        className="flex flex-col items-center p-6 sm:p-8 bg-secondary rounded-2xl hover:shadow-lg transition-all duration-300 transform hover:scale-105"
                                    >
                                        <FaCloudRain className="w-12 h-12 sm:w-16 sm:h-16 md:w-20 md:h-20 text-neutral-900 mb-4 sm:mb-6" />
                                        <h3 className="text-base sm:text-lg md:text-xl font-bold text-neutral-900 text-center">
                                            Seguro de Vida Pleno
                                        </h3>
                                    </Link>

                                    {/* Seguro de Saúde */}
                                    <Link
                                        href={route("simulate.health.public")}
                                        className="flex flex-col items-center p-6 sm:p-8 bg-secondary rounded-2xl hover:shadow-lg transition-all duration-300 transform hover:scale-105"
                                    >
                                        <GiHealthNormal className="w-12 h-12 sm:w-16 sm:h-16 md:w-20 md:h-20 text-neutral-900 mb-4 sm:mb-6" />
                                        <h3 className="text-base sm:text-lg md:text-xl font-bold text-neutral-900 text-center">
                                            Seguro de Saúde
                                        </h3>
                                    </Link>

                                {/* Seguro de Acidentes Pessoais */}
                                                <Link
                                                    href={route("simulate.personal-accidents.public")}
                                                    className="flex flex-col items-center p-6 sm:p-8 bg-secondary rounded-2xl hover:shadow-lg transition-all duration-300 transform hover:scale-105"
                                                >
                                                    <FaPersonFalling className="w-12 h-12 sm:w-16 sm:h-16 md:w-20 md:h-20 text-neutral-900 mb-4 sm:mb-6" />
                                                    <h3 className="text-base sm:text-lg md:text-xl font-bold text-neutral-900 text-center">
                                                        Seguro de Acidentes Pessoais
                                                    </h3>
                                                </Link>
                                            </div>

                                            {/* Credit Section */}
                                            <p className="text-lg sm:text-xl md:text-2xl font-bold text-neutral-900 mb-8 sm:mb-12 text-center mt-12 sm:mt-16">
                                                Qual o crédito que queres simular?
                                            </p>

                                            {/* Credit Cards */}
                                            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 sm:gap-6">
                                                {/* Crédito Habitação — LF-264. Com o simulador
                                                    público ligado leva mesmo a simular; desligado
                                                    (o valor de fábrica) mantém o caminho antigo,
                                                    o formulário de Financiamento. */}
                                                <Link
                                                    href={route(creditSimulatorEnabled ? "credit-simulator.public" : "financiamento")}
                                                    className="flex flex-col items-center p-6 sm:p-8 bg-secondary rounded-2xl hover:shadow-lg transition-all duration-300 transform hover:scale-105"
                                                >
                                                    <FaEuroSign className="w-12 h-12 sm:w-16 sm:h-16 md:w-20 md:h-20 text-neutral-900 mb-4 sm:mb-6" />
                                                    <h3 className="text-base sm:text-lg md:text-xl font-bold text-neutral-900 text-center">
                                                        Crédito Habitação
                                                    </h3>
                                                </Link>
                                            </div>
                                        </div>
                                    </section>
                                </div>
                                <GuestFooter />
                </>
            );
        }

        // Authenticated layout
        return (
            <>
                <Head title="Simuladores" />
                <AuthenticatedLayout
                    user={auth?.user}
                    header={
                        <h2 className="font-semibold text-xl text-neutral-900 leading-tight">
                            Simuladores
                        </h2>
                    }
                >
                    <div className="py-12 sm:py-16 md:py-20 px-4 sm:px-6 md:px-8 lg:px-12">
                        <div className="max-w-6xl mx-auto bg-white rounded-2xl p-6 sm:p-8 md:p-10 lg:p-12 shadow-sm">
                            {/* LF-100246 — credit-only users only get the credit
                                section: the insurance simulators 404 for them. */}
                            {canAccessInsurance && (
                                <>
                                {/* Subtitle */}
                                <p className="text-lg sm:text-xl md:text-2xl font-bold text-neutral-900 mb-8 sm:mb-12 text-center">
                                    Qual é o seguro que queres simular?
                                </p>

                                {/* Insurance Cards */}
                                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 sm:gap-6">
                                    {/* Seguro de Vida Habitação */}
                                    <Link
                                        href={route("simulate.vh")}
                                        className="flex flex-col items-center p-6 sm:p-8 bg-secondary rounded-2xl hover:shadow-lg transition-all duration-300 transform hover:scale-105"
                                    >
                                        <BsFillHouseFill className="w-12 h-12 sm:w-16 sm:h-16 md:w-20 md:h-20 text-neutral-900 mb-4 sm:mb-6" />
                                        <h3 className="text-base sm:text-lg md:text-xl font-bold text-neutral-900 text-center">
                                            Seguro de Vida Habitação
                                        </h3>
                                    </Link>

                                    {/* Seguro de Vida Pleno */}
                                    <Link
                                        href={route("simulate.vp")}
                                        className="flex flex-col items-center p-6 sm:p-8 bg-secondary rounded-2xl hover:shadow-lg transition-all duration-300 transform hover:scale-105"
                                    >
                                        <FaCloudRain className="w-12 h-12 sm:w-16 sm:h-16 md:w-20 md:h-20 text-neutral-900 mb-4 sm:mb-6" />
                                        <h3 className="text-base sm:text-lg md:text-xl font-bold text-neutral-900 text-center">
                                            Seguro de Vida Pleno
                                        </h3>
                                    </Link>

                                    {/* Seguro de Saúde */}
                                    <Link
                                        href={route("simulate.health")}
                                        className="flex flex-col items-center p-6 sm:p-8 bg-secondary rounded-2xl hover:shadow-lg transition-all duration-300 transform hover:scale-105"
                                    >
                                        <GiHealthNormal className="w-12 h-12 sm:w-16 sm:h-16 md:w-20 md:h-20 text-neutral-900 mb-4 sm:mb-6" />
                                        <h3 className="text-base sm:text-lg md:text-xl font-bold text-neutral-900 text-center">
                                            Seguro de Saúde
                                        </h3>
                                    </Link>

                                    {/* Seguro de Acidentes Pessoais */}
                                    <Link
                                        href={route("simulate.personal-accidents")}
                                        className="flex flex-col items-center p-6 sm:p-8 bg-secondary rounded-2xl hover:shadow-lg transition-all duration-300 transform hover:scale-105"
                                    >
                                        <FaPersonFalling className="w-12 h-12 sm:w-16 sm:h-16 md:w-20 md:h-20 text-neutral-900 mb-4 sm:mb-6" />
                                        <h3 className="text-base sm:text-lg md:text-xl font-bold text-neutral-900 text-center">
                                            Seguro de Acidentes Pessoais
                                        </h3>
                                    </Link>
                                </div>
                                </>
                            )}

                            {/* Credit Section */}
                            <p className={`text-lg sm:text-xl md:text-2xl font-bold text-neutral-900 mb-8 sm:mb-12 text-center ${canAccessInsurance ? "mt-12 sm:mt-16" : ""}`}>
                                Qual o crédito que queres simular?
                            </p>

                            {/* Credit Cards */}
                            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 sm:gap-6">
                                {/* Crédito Habitação — LF-264. O simulador INTERNO não
                                    tem interruptor: a equipa nunca perde a ferramenta
                                    por a página pública estar em pausa. */}
                                <Link
                                    href={route("credit-simulator.internal")}
                                    className="flex flex-col items-center p-6 sm:p-8 bg-secondary rounded-2xl hover:shadow-lg transition-all duration-300 transform hover:scale-105"
                                >
                                    <FaEuroSign className="w-12 h-12 sm:w-16 sm:h-16 md:w-20 md:h-20 text-neutral-900 mb-4 sm:mb-6" />
                                    <h3 className="text-base sm:text-lg md:text-xl font-bold text-neutral-900 text-center">
                                        Crédito Habitação
                                    </h3>
                                </Link>
                            </div>

                            {/* LF-100246 — the Real Vida agent portal, for when our
                                own simulators have problems. The homepage «Simular»
                                button used to redirect straight to it. */}
                            {realVidaPortalUrl && (
                                <div className="mt-12 sm:mt-16 pt-6 border-t border-neutral-100 text-center text-sm sm:text-base text-neutral-600">
                                    <p>Problemas com os simuladores?</p>
                                    <a
                                        href={realVidaPortalUrl}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="font-semibold text-primary underline hover:no-underline"
                                    >
                                        Simular no portal da Real Vida ↗
                                    </a>
                                </div>
                            )}
                        </div>
                    </div>
                </AuthenticatedLayout>
            </>
        );
    }

    // If type is provided, show the specific simulator
    const isPublic = props.isPublic === true;
    
    // Get SEO data based on simulator type
    const getSeoData = () => {
        const baseUrl = typeof window !== 'undefined' ? window.location.origin : '';
        const getBasePath = () => {
            if (typeof window === 'undefined') return '';
            const baseTag = document.querySelector('base');
            const baseHref = baseTag ? baseTag.getAttribute('href') : '/';
            if (baseHref && baseHref !== '/' && baseHref !== '') {
                return baseHref.replace(/\/$/, '');
            }
            return '';
        };
        const basePath = getBasePath();
        const fullBaseUrl = basePath ? `${baseUrl}${basePath}` : baseUrl;

        switch (type) {
            case 'vh':
                return {
                    title: 'Simular Seguro de Vida Habitação',
                    description: 'Simule o seu seguro de vida para crédito habitação. Proteja a sua família e o seu empréstimo com coberturas personalizadas. Obtenha uma cotação gratuita e sem compromisso.',
                    canonical: `${fullBaseUrl}/publico/simular/vida-habitacao`,
                };
            case 'vp':
                return {
                    title: 'Simular Seguro de Vida Pleno',
                    description: 'Simule o seu seguro de vida pleno com coberturas flexíveis para diferentes fases da vida. Inclui proteção contra doenças graves, invalidez e morte. Cotação gratuita.',
                    canonical: `${fullBaseUrl}/publico/simular/vida-pleno`,
                };
            case 'health':
                return {
                    title: 'Simular Seguro de Saúde',
                    description: 'Simule o seu seguro de saúde com acesso a uma ampla rede de prestadores médicos. Coberturas personalizadas para consultas, exames e tratamentos. Cotação sem compromisso.',
                    canonical: `${fullBaseUrl}/publico/simular/saude`,
                };
            case 'personal-accidents':
                return {
                    title: 'Simular Seguro de Acidentes Pessoais',
                    description: 'Simule o seu seguro de acidentes pessoais global. Proteção contra invalidez, despesas médicas e morte acidental. Cotação personalizada e gratuita.',
                    canonical: `${fullBaseUrl}/publico/simular/acidentes-pessoais`,
                };
            default:
                return {
                    title: title ?? 'Simular Seguro',
                    description: 'Simule o seu seguro personalizado com a Grupo L&F. Obtenha uma cotação rápida e sem compromisso.',
                    canonical: typeof window !== 'undefined' ? window.location.pathname : '/simular',
                };
        }
    };

    const seoData = getSeoData();
    
    // Add conversion tracking function for all public simulators
    useEffect(() => {
        if (isPublic) {
            // Define the conversion tracking function globally
            window.gtag_report_conversion = function(url) {
                var callback = function () {
                    if (typeof(url) != 'undefined') {
                        window.location = url;
                    }
                };
                const sendTo = googleAdsSendTo();
                if (typeof window.gtag === 'function' && sendTo) {
                    window.gtag('event', 'conversion', {
                        'send_to': sendTo,
                        'event_callback': callback
                    });
                }
                return false;
            };
        }
    }, [isPublic]);
    
    if (isPublic) {
        return (
            <>
                <SeoHead
                    title={seoData.title}
                    description={seoData.description}
                    canonical={seoData.canonical}
                />
                <div className="relative min-h-screen flex flex-col">
                    {/* LF-100313 — veio do microsite de um consultor: a
                        simulação fica no cesto dele, e o visitante sabe com
                        quem está a falar e como voltar à página. */}
                    {props.consultor && (
                        <div className="bg-neutral-900 text-white text-xs sm:text-sm px-4 py-2 text-center">
                            Simulação com o consultor{" "}
                            <span className="font-semibold">{props.consultor.name}</span>
                            {" · "}
                            <a
                                href={route("microsite.show", props.consultor.slug)}
                                className="underline hover:text-accent-ink"
                            >
                                Voltar à página do consultor
                            </a>
                        </div>
                    )}
                    {/* LF-100805 — o withHoneypot() de cada simulador lê este campo. */}
                    <PublicHoneypot />
                    {(type === 'vh') && <SimulatorVH {...props} />}
                    {(type === 'vp') && <SimulatorVP {...props} />}
                    {(type === 'health') && <SimulatorHealth {...props} />}
                    {(type === 'personal-accidents') && <SimulatorPersonalAccidents {...props} />}
                    <GuestFooter />
                </div>
            </>
        );
    }
    
    return (
        <>
            <SeoHead
                title={seoData.title}
                description={seoData.description}
                canonical={seoData.canonical}
                noindex={true}
            />

            {(type === 'vh') && <SimulatorVH {...props} />}
            {(type === 'vp') && <SimulatorVP {...props} />}
            {(type === 'health') && <SimulatorHealth {...props} />}
            {(type === 'personal-accidents') && <SimulatorPersonalAccidents {...props} />}
        </>
    );
}
