import { Link } from "@inertiajs/react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import SeoHead from "@/Components/SeoHead";
import CreditIntermediationDisclosure from "@/Components/Guest/CreditIntermediationDisclosure";
import { FaUser } from "react-icons/fa";

// LF-264 — a página que o simulador público serve quando o interruptor
// `simulador_publico_ativo` está desligado no backoffice.
//
// Deliberadamente NÃO é um 404: a página existe e volta. Um 404 diria ao
// visitante que se enganou no endereço e ao Google que a página desapareceu.
// Aqui diz-se o que se passa, em português, e dá-se o caminho para a equipa —
// que continua a fazer simulações à mão enquanto o simulador estiver em pausa.
//
// `noindex` enquanto durar a pausa: não queremos esta versão da página indexada
// no lugar do simulador.
export default function SimuladorIndisponivel({ creditDisclosure = {} }) {
    return (
        <>
            <SeoHead
                title="Simulador de crédito temporariamente indisponível"
                description="O simulador de crédito da Liberdade Financeira está temporariamente indisponível. Fale connosco para uma simulação personalizada."
                canonical="/simular-credito"
                ogImage="/img/logo.png"
                noindex
            />

            <div className="relative min-h-screen flex flex-col bg-white">
                <section
                    style={{ backgroundPosition: "bottom" }}
                    className="bg-hero min-h-[220px] flex flex-col pt-6 sm:pt-8 md:pt-10 lg:pt-[50px] pb-6 sm:pb-8 md:pb-10 bg-neutral-900"
                >
                    <div className="flex justify-between px-4 sm:px-6 md:px-8 lg:px-[50px] items-center mb-8 sm:mb-12">
                        <Link href={route("welcome")}>
                            <ApplicationLogo src="/img/logo.png" className="w-auto h-12 sm:h-16 md:h-20" />
                        </Link>
                        <div className="inline-flex items-center space-x-4 sm:space-x-6">
                            <Link href={route("login")}>
                                <FaUser className="w-6 h-6 sm:w-[30px] sm:h-[30px] text-white" />
                            </Link>
                        </div>
                    </div>
                    <div className="flex-1 flex items-center justify-center">
                        <h1 className="uppercase text-3xl sm:text-4xl md:text-5xl font-black text-white text-center px-4">
                            Simulador temporariamente indisponível
                        </h1>
                    </div>
                </section>

                <section className="py-12 sm:py-16 px-4 sm:px-6 md:px-8 lg:px-12">
                    <div className="max-w-2xl mx-auto space-y-8 text-center">
                        <p className="text-neutral-700 text-lg leading-relaxed">
                            O nosso simulador de crédito está em manutenção neste momento. Voltará a estar disponível em
                            breve — e, entretanto, não perde nada: a nossa equipa de crédito faz-lhe a simulação
                            diretamente, com as condições atualizadas de vários bancos.
                        </p>

                        <div className="bg-secondary rounded-2xl p-6 sm:p-8 space-y-4">
                            <h2 className="text-2xl font-black text-neutral-900">Falamos consigo?</h2>
                            <p className="text-neutral-600">
                                Deixe-nos o seu contacto e tratamos da sua simulação de crédito à habitação, sem custos e
                                sem compromisso.
                            </p>
                            <div className="flex flex-col sm:flex-row justify-center gap-3">
                                <Link
                                    href={route("financiamento")}
                                    className="inline-flex justify-center items-center bg-accent hover:bg-accent-dark text-accent-foreground px-6 py-3 rounded-full font-bold transition-colors"
                                >
                                    Pedir uma simulação
                                </Link>
                                <Link
                                    href={route("welcome")}
                                    className="inline-flex justify-center items-center border-2 border-primary text-primary hover:bg-primary hover:text-white px-6 py-3 rounded-full font-bold transition-colors"
                                >
                                    Voltar ao início
                                </Link>
                            </div>
                        </div>

                        <CreditIntermediationDisclosure {...creditDisclosure} />
                    </div>
                </section>
            </div>
            <GuestFooter variant="credit" />
        </>
    );
}
