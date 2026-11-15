import { Link, useForm, usePage } from "@inertiajs/react";
import { useRef } from "react";

import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import PrimaryButton from "@/Components/PrimaryButton";
import RGPDConsentCheckbox from "@/Components/RGPDConsentCheckbox";
import SelectInput from "@/Components/SelectInput";
import SeoHead from "@/Components/SeoHead";
import TextAreaInput from "@/Components/TextAreaInput";
import TextInput from "@/Components/TextInput";
import UserAvatar from "@/Components/UserAvatar";
import MicrositeRecruitmentSection from "@/Components/Microsite/MicrositeRecruitmentSection";

import { FaWhatsapp, FaCloudRain, FaEuroSign, FaCheckCircle } from "react-icons/fa";
import { FaPersonFalling } from "react-icons/fa6";
import { BsFillHouseFill } from "react-icons/bs";
import { GiHealthNormal } from "react-icons/gi";

// The five XD product cards. `key` must match MicrositeController::PRODUCTS —
// the backend maps it to the CRM interest (crédito habitação cards →
// financiamento, remaining seguros → seguro).
const PRODUCTS = [
    {
        key: "seguro_credito_habitacao",
        label: "Seguro Crédito Habitação",
        Icon: BsFillHouseFill,
        highlight: true,
    },
    { key: "vida_pleno", label: "Seguro Vida Pleno", Icon: FaCloudRain },
    {
        key: "acidentes_pessoais",
        label: "Seguro de Acidentes Pessoais",
        Icon: FaPersonFalling,
    },
    { key: "saude", label: "Seguro Saúde", Icon: GiHealthNormal },
    {
        key: "intermediacao_credito",
        label: "Intermediação de Crédito Habitação",
        Icon: FaEuroSign,
    },
];

/**
 * Leads Fase 2 (LF-100053) — public per-agent microsite ("Rebranding -
 * Microsite" Adobe XD). Mobile-first: these pages are shared on social media
 * and WhatsApp. A product card with a public simulator opens it for this
 * agent (LF-100313); the others pre-select the interest and scroll to the
 * contact form. Both paths become CRM leads owned by the agent.
 */
export default function Microsite({ agent, simulatorUrls = {}, recruitment = null }) {
    const { flash } = usePage().props;
    const formRef = useRef(null);
    // LF-1138 — «Junta-te à minha equipa», só no microsite de um diretor.
    const recruitmentRef = useRef(null);

    const form = useForm({
        name: "",
        phone: "",
        email: "",
        product: PRODUCTS[0].key,
        message: "",
        rgpd: false,
    });

    const firstName = (agent.name || "").trim().split(/\s+/)[0] || agent.name;

    const scrollToForm = () =>
        formRef.current?.scrollIntoView({ behavior: "smooth" });

    const scrollToRecruitment = () =>
        recruitmentRef.current?.scrollIntoView({ behavior: "smooth" });

    const pickProduct = (key) => {
        form.setData("product", key);
        scrollToForm();
    };

    const submit = (e) => {
        e.preventDefault();
        form.post(route("microsite.store", agent.slug), {
            preserveScroll: true,
            onSuccess: () =>
                form.reset("name", "phone", "email", "message", "rgpd"),
        });
    };

    return (
        <>
            <SeoHead
                title={`Consultor(a) ${agent.name}`}
                description={`Fale com ${agent.name}, consultor exclusivo do Grupo L&F: seguros de vida, saúde, acidentes pessoais e intermediação de crédito habitação.`}
                canonical={`/consultor/${agent.slug}`}
            />

            <div className="min-h-screen flex flex-col bg-white overflow-x-hidden">
                {/* Header — logo + agent identity + nav (XD: GRUPO L&F | CONTACTE-ME) */}
                {/* LF-100369 E6 — com texto grande a navegação passa para a linha de
                    baixo em vez de esmagar o nome do consultor (min-w de 60 %). */}
                <header className="px-4 sm:px-6 md:px-8 lg:px-12 py-4 sm:py-5 flex flex-wrap items-center justify-between gap-4">
                    <div className="flex items-center gap-3 sm:gap-4 min-w-[60%] flex-1">
                        <ApplicationLogo className="h-10 sm:h-14 w-auto flex-shrink-0" />
                        <div className="min-w-0">
                            <p className="text-neutral-700 text-xs sm:text-sm uppercase tracking-wide break-words">
                                {agent.name}
                            </p>
                            <p className="font-black text-neutral-900 uppercase text-sm sm:text-lg leading-tight">
                                {agent.roleLabel || "Consultor Exclusivo"}
                            </p>
                        </div>
                    </div>
                    <nav className="flex items-center gap-4 sm:gap-6 text-xs sm:text-sm font-semibold uppercase tracking-wide text-neutral-800 flex-shrink-0">
                        <a
                            href="/inicio"
                            className="hover:text-accent-ink transition-colors hidden sm:inline"
                        >
                            Grupo L&F
                        </a>
                        {recruitment && (
                            <button
                                type="button"
                                onClick={scrollToRecruitment}
                                className="hover:text-accent-ink transition-colors uppercase font-semibold py-3"
                            >
                                Junta-te à equipa
                            </button>
                        )}
                        <button
                            type="button"
                            onClick={scrollToForm}
                            className="hover:text-accent-ink transition-colors uppercase font-semibold py-3"
                        >
                            Contacte-me
                        </button>
                    </nav>
                </header>

                {/* Hero — "Olá, eu sou o [nome] / Vamos falar?" + photo */}
                <section className="px-4 sm:px-6 md:px-8 lg:px-12">
                    <div className="relative bg-neutral-50 rounded-lg max-w-6xl mx-auto grid grid-cols-1 md:grid-cols-5 overflow-visible">
                        <div className="md:col-span-3 px-6 sm:px-10 py-8 sm:py-12 flex flex-col justify-center">
                            <p className="text-neutral-800 text-base sm:text-lg">
                                Olá, eu sou o{" "}
                                <span className="font-semibold">{firstName}</span>
                            </p>
                            <h1 className="font-black text-neutral-900 text-4xl sm:text-5xl lg:text-6xl mt-1">
                                Vamos falar?
                            </h1>
                            <p className="mt-4 sm:mt-6 text-neutral-700 text-sm sm:text-base leading-relaxed max-w-xl">
                                Contacte-me para explorarmos juntos as soluções
                                mais adequadas às suas necessidades de seguro e
                                crédito. Quer procure proteger o seu futuro ou
                                realizar os seus projetos com segurança, estou
                                aqui para o ajudar a encontrar as melhores
                                opções disponíveis no mercado. Confie na minha
                                experiência e no suporte da L&F para obter as
                                coberturas mais completas e personalizadas para
                                si.
                            </p>
                        </div>
                        <div className="md:col-span-2 flex items-end justify-center px-6 pb-0 pt-2 md:pt-6">
                            {agent.photo ? (
                                <img
                                    src={
                                        agent.photo.startsWith("/storage/") ||
                                        agent.photo.startsWith("http")
                                            ? agent.photo
                                            : `/storage/${agent.photo}`
                                    }
                                    alt={agent.name}
                                    className="max-h-72 sm:max-h-80 md:max-h-96 w-auto object-contain object-bottom grayscale"
                                />
                            ) : (
                                <div className="pb-8 pt-4">
                                    <UserAvatar
                                        name={agent.name}
                                        size="xl"
                                        textClass="text-4xl"
                                    />
                                </div>
                            )}
                        </div>

                        {/* WhatsApp CTA bubble (XD "DESCOMPLIQUE!") */}
                        <a
                            // LF-100313 — o WhatsApp do dono da página (o
                            // telefone do perfil); o servidor já o manda só em
                            // dígitos e cai no número da empresa quando o
                            // perfil não tem um. Substitui o antigo número fixo
                            // da empresa («deliberately NOT the agent's
                            // personal number») por decisão do André, 23/09/2026,
                            // a pedido do Francisco: o número passa a ser público.
                            href={`https://wa.me/${agent.whatsapp}`}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="absolute -bottom-6 right-2 sm:right-6 md:right-10 flex items-center gap-3 bg-white rounded-full shadow-lg pl-2 pr-4 sm:pr-5 py-2 max-w-[calc(100%-1rem)] sm:max-w-[85%] hover:shadow-lg transition-shadow"
                        >
                            <span className="bg-brand-whatsapp rounded-full p-2.5 sm:p-3 flex-shrink-0">
                                <FaWhatsapp className="w-5 h-5 sm:w-6 sm:h-6 text-white" />
                            </span>
                            <span className="leading-tight">
                                <span className="block font-black text-neutral-900 text-xs sm:text-sm uppercase">
                                    Descomplique!
                                </span>
                                <span className="block text-neutral-600 text-xs">
                                    Basta uma chamada para encontrar a solução
                                    que procura
                                </span>
                            </span>
                        </a>
                    </div>
                </section>

                {/* Product cards — LF-100313: um produto com simulador
                    público abre-o com ?consultor={slug} (a lead fica no cesto
                    deste consultor); os restantes pré-seleccionam o interesse
                    no formulário, como antes. */}
                <section className="px-4 sm:px-6 md:px-8 lg:px-12 mt-12 sm:mt-14">
                    <div className="max-w-6xl mx-auto grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-3 sm:gap-4">
                        {PRODUCTS.map(({ key, label, Icon, highlight }) => {
                            const simulatorUrl = simulatorUrls[key];
                            // Um cartão que leva ao simulador não selecciona nada
                            // no formulário, por isso não acende com ele.
                            const selected = !simulatorUrl && form.data.product === key;
                            const Card = simulatorUrl ? Link : "button";
                            const cardProps = simulatorUrl
                                ? { href: simulatorUrl }
                                : {
                                      type: "button",
                                      onClick: () => pickProduct(key),
                                      "aria-pressed": selected,
                                  };
                            return (
                                <Card
                                    key={key}
                                    {...cardProps}
                                    className={`flex flex-col items-center justify-center gap-3 rounded-lg px-3 py-6 sm:py-8 text-center transition-all duration-300 hover:scale-105 focus:outline-none focus:ring-2 focus:ring-accent ${
                                        highlight || selected
                                            ? "bg-accent text-accent-foreground shadow-sm"
                                            : "bg-neutral-100 text-neutral-800 hover:bg-neutral-200"
                                    }`}
                                >
                                    <Icon
                                        className={`size-8 sm:size-10 ${
                                            highlight || selected
                                                ? "text-accent-foreground"
                                                : "text-accent-ink"
                                        }`}
                                    />
                                    <span className="text-xs sm:text-sm font-semibold leading-snug">
                                        {label}
                                    </span>
                                </Card>
                            );
                        })}
                    </div>
                </section>

                {/* Contact / lead-capture form */}
                <section
                    ref={formRef}
                    id="contacto"
                    className="px-4 sm:px-6 md:px-8 lg:px-12 py-12 sm:py-16 scroll-mt-6"
                >
                    <div className="max-w-3xl mx-auto">
                        <h2 className="font-black uppercase text-neutral-900 text-2xl sm:text-3xl text-center">
                            Contacte-me
                        </h2>
                        <div className="w-24 h-1.5 bg-accent mx-auto mt-3" />
                        <p className="text-neutral-600 text-sm sm:text-base text-center mt-4">
                            Deixe os seus dados e entrarei em contacto consigo
                            o mais breve possível.
                        </p>

                        {flash?.success && (
                            <div className="mt-6 flex items-start gap-3 rounded-lg bg-green-50 border border-green-200 px-4 py-3 text-green-800">
                                <FaCheckCircle className="w-5 h-5 flex-shrink-0 mt-0.5 text-green-600" />
                                <p className="text-sm sm:text-base">
                                    {flash.success}
                                </p>
                            </div>
                        )}

                        <form
                            onSubmit={submit}
                            className="mt-8 grid grid-cols-1 sm:grid-cols-2 gap-4 sm:gap-5"
                        >
                            <TextInput
                                title="Nome"
                                name="name"
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData("name", e.target.value)
                                }
                                errorMessage={form.errors.name}
                                autoComplete="name"
                                required
                            />
                            <TextInput
                                title="Telefone"
                                name="phone"
                                type="tel"
                                value={form.data.phone}
                                onChange={(e) =>
                                    form.setData("phone", e.target.value)
                                }
                                errorMessage={form.errors.phone}
                                autoComplete="tel"
                                required
                            />
                            <TextInput
                                title="Email"
                                name="email"
                                type="email"
                                value={form.data.email}
                                onChange={(e) =>
                                    form.setData("email", e.target.value)
                                }
                                errorMessage={form.errors.email}
                                autoComplete="email"
                                required
                                className="sm:col-span-1"
                            />
                            <SelectInput
                                title="Interesse"
                                name="product"
                                value={form.data.product}
                                onChange={(e) =>
                                    form.setData("product", e.target.value)
                                }
                                errorMessage={form.errors.product}
                                options={PRODUCTS.map(({ key, label }) => ({
                                    id: key,
                                    name: label,
                                }))}
                                placeholder="Selecione o produto..."
                                required
                            />
                            <div className="sm:col-span-2">
                                <TextAreaInput
                                    title="Mensagem"
                                    optional
                                    name="message"
                                    rows={4}
                                    value={form.data.message}
                                    onChange={(e) =>
                                        form.setData("message", e.target.value)
                                    }
                                    errorMessage={form.errors.message}
                                />
                            </div>
                            <div className="sm:col-span-2">
                                <RGPDConsentCheckbox
                                    checked={form.data.rgpd}
                                    onChange={(checked) =>
                                        form.setData("rgpd", checked)
                                    }
                                    error={form.errors.rgpd}
                                />
                            </div>
                            <div className="sm:col-span-2 flex justify-center mt-2">
                                <PrimaryButton
                                    type="submit"
                                    disabled={form.processing}
                                    className="uppercase px-8"
                                >
                                    {form.processing
                                        ? "A enviar..."
                                        : "Enviar pedido"}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </section>

                {recruitment && (
                    <MicrositeRecruitmentSection
                        ref={recruitmentRef}
                        agent={agent}
                        recruitment={recruitment}
                    />
                )}

                <GuestFooter />
            </div>
        </>
    );
}
