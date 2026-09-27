import { Link, useForm } from "@inertiajs/react";
import ApplicationLogo from "@/Components/ApplicationLogo";
import GuestFooter from "@/Components/Guest/GuestFooter";
import PrimaryButton from "@/Components/PrimaryButton";
import SeoHead from "@/Components/SeoHead";
import CreditIntermediationDisclosure from "@/Components/Guest/CreditIntermediationDisclosure";
import SimulationFields from "@/Components/CreditSimulator/SimulationFields";
import { FaUser, FaSpinner } from "react-icons/fa";

// LF-264 / LF-100171 — simulador de crédito público. Os resultados aparecem
// SEM pedir nome nem contactos (decisão do Francisco, 02/09: «os dados do
// cliente não devem ser obrigatórios … isso afasta as pessoas»). O formulário
// só leva os inputs da simulação; o passo de contacto é opcional e vive na
// página de resultados, depois de a pessoa ver os cenários
// (SimularCreditoResultados → ContactRequestCard).
export default function SimularCredito({ creditDisclosure = {}, limits = {} }) {
    const { data, setData, post, processing, errors } = useForm({
        // Campo-armadilha (M-7): invisível e não focável, fica sempre vazio para
        // uma pessoa. Preenchido = robô, e o servidor recusa a submissão.
        website: "",
        financing_type: "aquisicao",
        loan_amount: "",
        acquisition_value: "",
        term_years: "",
        birth_date_1: "",
        birth_date_2: "",
    });

    const handleSubmit = (e) => {
        e.preventDefault();
        post(route("credit-simulator.public.store"));
    };

    return (
        <>
            <SeoHead
                title="Simulador de Crédito"
                description="Simule o seu crédito habitação com a L&F: prestação, impostos de escritura e seguro de vida, em cenários de taxa variável, mista e fixa."
                canonical="/simular-credito"
                ogImage="/img/logo.png"
            />

            <div className="relative min-h-screen flex flex-col bg-white">
                {/* Header */}
                <section
                    style={{ backgroundPosition: "bottom" }}
                    className="bg-hero min-h-[300px] flex flex-col pt-6 sm:pt-8 md:pt-10 lg:pt-[50px] pb-6 sm:pb-8 md:pb-10 bg-neutral-900"
                >
                    <div className="flex justify-between px-4 sm:px-6 md:px-8 lg:px-[50px] items-center mb-8 sm:mb-12">
                        <Link href={route("welcome")}>
                            <ApplicationLogo src="img/logo.png" className="w-auto h-12 sm:h-16 md:h-20" />
                        </Link>
                        <div className="inline-flex items-center space-x-4 sm:space-x-6">
                            <Link href={route("login")}>
                                <FaUser className="w-6 h-6 sm:w-[30px] sm:h-[30px] text-white" />
                            </Link>
                        </div>
                    </div>
                    <div className="flex-1 flex items-center justify-center">
                        <h1 className="uppercase text-4xl sm:text-5xl md:text-6xl lg:text-7xl font-black text-white text-center">
                            Simulador de Crédito
                        </h1>
                    </div>
                </section>

                {/* Content */}
                <section className="py-12 sm:py-16 md:py-20 px-4 sm:px-6 md:px-8 lg:px-12">
                    <div className="max-w-4xl mx-auto">
                        <h2 className="text-3xl sm:text-4xl md:text-5xl font-black text-neutral-900 mb-4 text-center">
                            Simule o seu crédito
                        </h2>
                        <p className="text-neutral-600 text-center mb-3 max-w-2xl mx-auto">
                            Prestação, impostos de escritura e seguro de vida — em cenários de taxa variável, mista e
                            fixa, como os mapas que preparamos para os nossos clientes.
                        </p>
                        <p className="text-sm text-neutral-600 text-center mb-8 sm:mb-10 md:mb-12 max-w-2xl mx-auto">
                            Sem registo e sem deixar contactos: os resultados aparecem de imediato.
                        </p>

                        {errors?.error && (
                            <div className="mb-6 p-4 bg-red-100 border border-red-400 text-red-700 rounded-lg">
                                {errors.error}
                            </div>
                        )}

                        <form onSubmit={handleSubmit} className="space-y-6 sm:space-y-8">
                            {/* Honeypot — fora do fluxo visual e do tab order, e
                                escondido dos leitores de ecrã. */}
                            <div aria-hidden="true" className="absolute w-px h-px -left-[9999px] overflow-hidden">
                                <label htmlFor="website">Não preencher</label>
                                <input
                                    type="text"
                                    id="website"
                                    name="website"
                                    tabIndex={-1}
                                    autoComplete="off"
                                    value={data.website}
                                    onChange={(e) => setData("website", e.target.value)}
                                />
                            </div>

                            {/* Dados da simulação */}
                            <div className="bg-secondary rounded-2xl p-6 sm:p-8">
                                <h3 className="text-primary font-bold text-xl mb-6">Dados da Simulação</h3>
                                <SimulationFields data={data} setData={setData} errors={errors} limits={limits} />
                            </div>

                            <div className="flex justify-center pt-2">
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? (
                                        <>
                                            <FaSpinner className="animate-spin inline mr-2" />
                                            A simular...
                                        </>
                                    ) : (
                                        "Ver a minha simulação"
                                    )}
                                </PrimaryButton>
                            </div>

                            <p className="text-xs text-neutral-600 leading-relaxed text-center max-w-2xl mx-auto">
                                As datas de nascimento servem para cotar o seguro de vida. Só ficam guardadas se nos
                                pedir contacto.
                                Depois de ver os resultados pode, se quiser, pedir a simulação por email ou o contacto
                                de um gestor de crédito.
                            </p>
                        </form>

                        <CreditIntermediationDisclosure {...creditDisclosure} />
                    </div>
                </section>
            </div>
            <GuestFooter variant="credit" />
        </>
    );
}
