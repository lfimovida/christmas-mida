import { Link } from "@inertiajs/react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import SeoHead from "@/Components/SeoHead";
import CreditIntermediationDisclosure from "@/Components/Guest/CreditIntermediationDisclosure";
import SimulationResults from "@/Components/CreditSimulator/SimulationResults";
import ContactRequestCard from "@/Components/CreditSimulator/ContactRequestCard";
import { FaUser } from "react-icons/fa";

// LF-264 / LF-100171 — resultados do simulador de crédito público. Esta
// página é servida a partir da simulação em sessão, SEM lead: os cenários
// vêm primeiro, e só depois deles aparece o passo opcional de contacto
// (ContactRequestCard) — receber a simulação por email e/ou o contacto de um
// gestor de crédito. É esse passo, e só ele, que grava uma lead.
export default function SimularCreditoResultados({
    inputs = {},
    scenarios = [],
    insuranceUnavailable = false,
    creditDisclosure = {},
    display = {},
    marketingConsentText = "",
    contactRequest = {},
    flash = {},
}) {
    return (
        <>
            <SeoHead title="A sua simulação de crédito" canonical="/simular-credito" ogImage="/img/logo.png" />

            <div className="relative min-h-screen flex flex-col bg-white">
                {/* Header */}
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
                        <h1 className="uppercase text-3xl sm:text-4xl md:text-5xl font-black text-white text-center">
                            A sua simulação
                        </h1>
                    </div>
                </section>

                <section className="py-12 sm:py-16 px-4 sm:px-6 md:px-8 lg:px-12">
                    <div className="max-w-4xl mx-auto space-y-8">
                        <p className="text-neutral-600 text-center max-w-2xl mx-auto">
                            Preparámos {scenarios.length} cenários para um empréstimo de{" "}
                            <span className="font-semibold">{Number(inputs.loan_amount || 0).toLocaleString("pt-PT")} €</span> a{" "}
                            <span className="font-semibold">{inputs.term_years} anos</span>. Compare a estrutura de taxa
                            de cada cenário — e fale connosco para negociarmos as melhores condições junto dos bancos.
                        </p>

                        <div className="bg-white border border-neutral-200 rounded-2xl p-6 sm:p-8 shadow-sm">
                            <SimulationResults
                                scenarios={scenarios}
                                insuranceUnavailable={insuranceUnavailable}
                                display={display}
                            />
                        </div>

                        {/* LF-100171 — o passo opcional de contacto, DEPOIS dos resultados. */}
                        <ContactRequestCard
                            contactRequest={contactRequest}
                            marketingConsentText={marketingConsentText}
                            flash={flash}
                        />

                        {/* Outros caminhos */}
                        <div className="text-center space-y-4">
                            <p className="text-neutral-600 max-w-xl mx-auto">
                                Prefere avançar já com um pedido de financiamento? A nossa equipa de crédito compara as
                                propostas de vários bancos por si, sem custos.
                            </p>
                            <div className="flex flex-col sm:flex-row justify-center gap-3">
                                <Link
                                    href={route("financiamento")}
                                    className="inline-flex justify-center items-center border-2 border-primary text-primary hover:bg-primary hover:text-white px-6 py-3 rounded-full font-bold transition-colors"
                                >
                                    Falar com a L&F
                                </Link>
                                <Link
                                    href={route("credit-simulator.public")}
                                    className="inline-flex justify-center items-center border-2 border-neutral-300 text-neutral-700 hover:bg-neutral-100 px-6 py-3 rounded-full font-bold transition-colors"
                                >
                                    Nova simulação
                                </Link>
                            </div>
                        </div>

                        <CreditIntermediationDisclosure {...creditDisclosure} />
                    </div>
                </section>
            </div>
            <GuestFooter />
        </>
    );
}
