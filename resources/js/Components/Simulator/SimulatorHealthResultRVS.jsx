import React from "react";
import { FaSortDown } from "react-icons/fa";
import Checkbox from "@/Components/Checkbox";
import { Button } from "@headlessui/react";
import ContactPreferenceModal from "./ContactPreferenceModal";
import { healthPlanBasePremium } from "@/lib/healthPlanPremium";

const CardResultRVS = ({ name, mandatory, optional, optional2, monthlyPremium, planType, frequency, onFrequencyChange, melhorOpcao }) => {
    // Format currency
    const formatCurrency = (value) => {
        if (!value) return "0,00";
        return new Intl.NumberFormat("pt-PT", {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        }).format(value);
    };

    // Calculate premium based on frequency
    const getPremiumForFrequency = () => {
        switch (frequency) {
            case 'mensal':
                return monthlyPremium;
            case 'trimestral':
                return monthlyPremium * 3;
            case 'semestral':
                return monthlyPremium * 6;
            case 'anual':
                return monthlyPremium * 12;
            default:
                return monthlyPremium;
        }
    };

    const displayPremium = getPremiumForFrequency();

    return (
        <div className="p-2">
            <div className={`bg-accent rounded-3xl ${melhorOpcao ? 'ring-4 ring-lf-orange ring-offset-2' : ''}`}>
                <div className="p-4 pl-6 relative">
                    <div className="flex justify-between">
                        <div className="flex flex-col space-y-2">
                            <div className="flex items-center gap-2">
                                <p className="text-2xl">
                                    <b>{name}</b>
                                </p>
                                {melhorOpcao && (
                                    <span className="bg-lf-orange text-white text-xs px-2 py-1 rounded-full font-bold">
                                        Recomendado
                                    </span>
                                )}
                            </div>
                            <p>
                                <small className="cursor-pointer text-xs bg-white p-2 rounded-full text-primary">
                                    Saber Mais
                                </small>
                            </p>
                        </div>

                        <div className="flex flex-col space-y-2">
                            <span className="font-bold text-primary bg-white p-1 px-2 text-lg rounded-lg">
                                <b>Desde {formatCurrency(displayPremium)} €</b>
                            </span>
                            <div className="flex justify-end">
                                <select
                                    value={frequency}
                                    onChange={(e) => onFrequencyChange && onFrequencyChange(e.target.value)}
                                    className="text-xs rounded-full bg-white text-primary px-2 py-1 border border-primary cursor-pointer"
                                >
                                    <option value="mensal">Mensal</option>
                                    <option value="trimestral">Trimestral</option>
                                    <option value="semestral">Semestral</option>
                                    <option value="anual">Anual</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>
                <div className="bg-white p-6 text-primary rounded-3xl">
                    {mandatory.map((item, i) => {
                        return (
                            <div
                                key={i}
                                className="flex justify-between items-center gap-2 border-b-2 p-2 border-primary"
                            >
                                <span className="font-light flex-1 min-w-0 break-words">
                                    {item.l}
                                </span>
                                <span className="font-bold whitespace-nowrap flex-shrink-0">{item.r}</span>
                            </div>
                        );
                    })}
                    <div className="w-full pb-4 mt-4">
                        <div className="bg-lf-blue text-white p-3 md:p-4 text-xs md:text-sm font-bold rounded-full w-full md:w-1/4 text-center">
                            OPCIONAIS
                        </div>
                    </div>
                    <div className="bg-primary p-4 text-primary rounded-3xl">
                        <div className="text-accent">
                            <span>Ambulatório</span>
                        </div>
                        <div className="w-full text-white ">
                            {optional.map((item, i) => {
                                const isGrouped = item.isGrouped;
                                const isDisabled = item.isDisabled;
                                return (
                                    <div
                                        key={i}
                                        className={`p-2 ${isGrouped ? 'pl-4' : 'pl-4'} pr-2 relative`}
                                    >
                                        {isGrouped ? (
                                            <div className="flex flex-col gap-2">
                                                <p className="font-light pt-1 break-words flex items-start gap-2">
                                                    <span className="text-accent mt-1">•</span>
                                                    <span>{item.l}</span>
                                                </p>
                                                <div className="flex gap-4 pl-6">
                                                    {item.r.split(' / ').map((value, idx) => (
                                                        <div key={idx} className="flex items-center gap-2">
                                                            <span className="text-xs">{value}</span>
                                                        </div>
                                                    ))}
                                                </div>
                                            </div>
                                        ) : (
                                            <div className="flex items-start gap-2">
                                                <span className="text-accent mt-1">•</span>
                                                <div className="flex-1">
                                                    <p
                                                        className={`font-light pt-1 break-words ${
                                                            !item.r && "pt-3"
                                                        }`}
                                                    >
                                                        {item.l}
                                                    </p>
                                                    {item.r && (
                                                        <p
                                                            className="break-words"
                                                            style={{
                                                                fontSize: 10,
                                                            }}
                                                        >
                                                            {item.r}
                                                        </p>
                                                    )}
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </div>

                        <div className="text-accent mt-4">
                            <span>Estomatologia / Rede Dentária</span>
                        </div>
                        <div className="w-full text-white ">
                            {optional2.map((item, i) => {
                                const isGrouped = item.isGrouped;
                                return (
                                    <div
                                        key={i}
                                        className={`p-2 ${isGrouped ? 'pl-4' : 'pl-4'} pr-2 relative`}
                                    >
                                        {isGrouped ? (
                                            <div className="flex flex-col gap-2">
                                                <p className="font-light pt-1 break-words flex items-start gap-2">
                                                    <span className="text-accent mt-1">•</span>
                                                    <span>{item.l}</span>
                                                </p>
                                                <div className="flex gap-4 pl-6">
                                                    {item.r.split(' / ').map((value, idx) => (
                                                        <div key={idx} className="flex items-center gap-2">
                                                            <span className="text-xs">{value}</span>
                                                        </div>
                                                    ))}
                                                </div>
                                            </div>
                                        ) : (
                                            <div className="flex items-start gap-2">
                                                <span className="text-accent mt-1">•</span>
                                                <div className="flex-1">
                                                    <p
                                                        className={`font-light pt-1 break-words ${
                                                            !item.r && "pt-3"
                                                        }`}
                                                    >
                                                        {item.l}
                                                    </p>
                                                    {item.r && (
                                                        <p
                                                            className="break-words"
                                                            style={{
                                                                fontSize: 10,
                                                            }}
                                                        >
                                                            {item.r}
                                                        </p>
                                                    )}
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
};

export default function SimulatorHealthResultRVS({ data, simulationToken, isPublic = false, onNewSimulation }) {
    // Format currency
    const formatCurrency = (value) => {
        if (!value) return "0,00";
        return new Intl.NumberFormat("pt-PT", {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        }).format(value);
    };

    // Use API description directly - just clean up capitalization
    const mapCoverageDescription = (description) => {
        if (!description) return '';
        
        // Just capitalize the first letter of each word
        return description
            .split(' ')
            .map(word => word.charAt(0).toUpperCase() + word.slice(1).toLowerCase())
            .join(' ');
    };

    // State to track frequency (mensal, trimestral, semestral, anual)
    const [frequency, setFrequency] = React.useState('mensal');

    const handleFrequencyChange = (newFrequency) => {
        setFrequency(newFrequency);
    };

    // Get static RVS content structure (from RVS website)
    const getRVSPlanContent = (planType) => {
        // SIMPLES (40)
        if (planType === 40) {
            return {
                mandatory: [
                    { l: 'Hospitalização', r: '20.000€' },
                    { l: 'Acesso à Rede', r: 'Sem Limite' },
                    { l: 'Médico Online', r: 'Sem Limite' },
                    { l: 'Médico ao Domicílio', r: 'Sem Limite' },
                    { l: 'MindCare', r: 'Sem Limite' },
                    { l: 'Nutrição Online', r: 'Sem Limite' },
                    { l: 'Criopreservação', r: 'Sem Limite' }
                ],
                optional: [
                    { l: 'Ambulatório Capital', r: '1.000€' },
                    { l: 'Ambulatório Consultas', r: '8 Consultas, 2 Exames e 2 análises por ano' },
                    { l: 'Morte por Acidente', r: '25.000€' },
                    { l: 'Ambulatório em Caso de Acidente', r: '2.500€' },
                    { l: 'Segunda Opinião Médica Internacional', r: 'Sem Limite' },
                    { l: 'Acesso à Rede Ibérica', r: 'Sem Limite' },
                    { l: 'Acesso à Rede Bem-Estar', r: 'Sem Limite' },
                    { l: 'Programa de Acompanhamento de Doentes', r: 'Sem Limite' }
                ],
                optional2: [
                    { l: 'Acesso à Rede Dentinet', r: 'Sem Limite' },
                    { l: 'Capital Estomatologia', r: '250€ / 500€', isGrouped: true }
                ]
            };
        }
        
        // COMPLETO (41)
        if (planType === 41) {
            return {
                mandatory: [
                    { l: 'Hospitalização', r: '50.000€' },
                    { l: 'Parto', r: 'Incluído na Hospitalização' },
                    { l: 'Acesso à Rede', r: 'Sem Limite' },
                    { l: 'Médico Online', r: 'Sem Limite' },
                    { l: 'Médico ao Domicílio', r: 'Sem Limite' },
                    { l: 'MindCare', r: 'Sem Limite' },
                    { l: 'Nutrição Online', r: 'Sem Limite' },
                    { l: 'Criopreservação', r: 'Sem Limite' }
                ],
                optional: [
                    { l: 'Ambulatório Capital', r: '1.000€ / 2.000€', isGrouped: true },
                    { l: 'Ambulatório Consultas', r: '8 Consultas, 2 Exames e 2 análises por ano' },
                    { l: 'Morte por Acidente', r: '25.000€' },
                    { l: 'Ambulatório em Caso de Acidente', r: '2.500€' },
                    { l: 'Reforço de capital de Ambulatório por Doenças Graves', r: '1.000€', isDisabled: true },
                    { l: 'Reforço de capital de Hospitalização por Doenças Graves', r: '25.000€' },
                    { l: 'Segunda Opinião Médica Internacional', r: 'Sem Limite' },
                    { l: 'Acesso à Rede Ibérica', r: 'Sem Limite' },
                    { l: 'Acesso à Rede Bem-Estar', r: 'Sem Limite' },
                    { l: 'Programa de Acompanhamento de Doentes', r: 'Sem Limite' }
                ],
                optional2: [
                    { l: 'Acesso à Rede Dentinet', r: 'Sem Limite' },
                    { l: 'Capital Estomatologia', r: '250€ / 500€', isGrouped: true }
                ]
            };
        }
        
        // TOTAL (42)
        if (planType === 42) {
            return {
                mandatory: [
                    { l: 'Hospitalização', r: '100.000€' },
                    { l: 'Parto', r: 'Incluído na Hospitalização' },
                    { l: 'Acesso à Rede', r: 'Sem Limite' },
                    { l: 'Médico Online', r: 'Sem Limite' },
                    { l: 'Médico ao Domicílio', r: 'Sem Limite' },
                    { l: 'Ambulatório Capital', r: '3.000€' },
                    { l: 'Reforço de capital de Ambulatório por Doenças Graves', r: '1.500€' },
                    { l: 'Reforço de capital de Hospitalização por Doenças Graves', r: '50.000€' },
                    { l: 'Segunda Opinião Médica Internacional', r: 'Sem Limite' },
                    { l: 'Acesso à Rede Ibérica', r: 'Sem Limite' },
                    { l: 'Acesso à Rede Bem-Estar', r: 'Sem Limite' },
                    { l: 'Programa de Acompanhamento de Doentes', r: 'Sem Limite' },
                    { l: 'Morte por Acidente', r: '25.000€' },
                    { l: 'MindCare', r: 'Sem Limite' },
                    { l: 'Nutrição Online', r: 'Sem Limite' },
                    { l: 'Criopreservação', r: 'Sem Limite' }
                ],
                optional: [],
                optional2: [
                    { l: 'Acesso à Rede Dentinet', r: 'Sem Limite' },
                    { l: 'Capital Estomatologia', r: '250€ / 500€', isGrouped: true }
                ]
            };
        }
        
        return { mandatory: [], optional: [], optional2: [] };
    };

    // Process API data to extract pricing only, use static content structure
    const processPlans = () => {
        if (!data || !data.opcoesPlano) {
            return {
                simples: null,
                completo: null,
                total: null
            };
        }

        const plans = {
            simples: null,
            completo: null,
            total: null
        };

        data.opcoesPlano.forEach(plan => {
            // Prémio anual do plano sem opcionais: `premioTotal` — com o
            // desconto de agregado e com os encargos legais —, que é o que o
            // simulador da Real Vida mostra e o que o cliente paga.
            //
            // O `premioComercial` que estava aqui é ANTES do desconto de
            // agregado e SEM INEM/Selo. Numa pessoa só fica 7,5 % ABAIXO do que
            // o cliente paga; num agregado com descontos fica ACIMA. Era errado
            // nos dois sentidos, e o «Desde» não o salvava — um «desde» acima do
            // preço real não é um mínimo, é uma promessa que não se cumpre.
            const basePremium = healthPlanBasePremium(plan, data);
            const monthlyPremium = basePremium / 12;

            // Get static content structure for this plan type
            const staticContent = getRVSPlanContent(plan.tipo);

            const planData = {
                monthlyPremium,
                basePremium,
                mandatory: staticContent.mandatory,
                optional: staticContent.optional,
                optional2: staticContent.optional2,
                planType: plan.tipo,
                rawPlan: plan,
                melhorOpcao: plan.melhorOpcao || false,
                premioComercial: plan.premioComercial || 0,
                premioTotal: plan.premioTotal || 0
            };

            if (plan.tipo === 40) {
                plans.simples = planData;
            } else if (plan.tipo === 41) {
                plans.completo = planData;
            } else if (plan.tipo === 42) {
                plans.total = planData;
            }
        });

        return plans;
    };

    const processedPlans = processPlans();

    // Check if we have valid API data
    const hasValidData = data && data.opcoesPlano && data.opcoesPlano.length > 0;
    const hasAnyPlan = processedPlans.simples || processedPlans.completo || processedPlans.total;

    // If no valid data from API, show error message instead of dummy data
    if (!hasValidData || !hasAnyPlan) {
        return (
            <section className="pt-8 md:pt-16 lg:pt-32 pb-8 md:pb-12 px-4 md:px-8 lg:px-20 bg-gradient-to-br from-lf-blue to-lf-light-blue">
                <section className="flex justify-center">
                    <div className="w-full text-center mb-8">
                        <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                            RESULTADOS DA SIMULAÇÃO
                        </span>
                    </div>
                </section>
                <div className="bg-white rounded-3xl p-8 md:p-12 text-center max-w-2xl mx-auto">
                    <p className="text-primary text-xl md:text-2xl font-bold mb-4">
                        Dados não disponíveis
                    </p>
                    <p className="text-gray-600 text-base md:text-lg">
                        Não foi possível obter os dados da simulação. Por favor, tente novamente.
                    </p>
                </div>
            </section>
        );
    }

    return (
        <>
            <section className="pt-8 md:pt-16 lg:pt-32 pb-8 md:pb-12 px-4 md:px-8 lg:px-20 bg-gradient-to-br from-lf-blue to-lf-light-blue">
                <section className="flex justify-center mb-8">
                    <div className="w-full text-center">
                        <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                            RESULTADOS DA SIMULAÇÃO
                        </span>
                    </div>
                </section>
                <section className="mb-8 md:mb-18 mt-2 text-center text-accent text-lg md:text-xl lg:text-1xl">
                    Seguro de saúde para <b>{data?.numberOfPeople || 1} {data?.numberOfPeople === 1 ? 'pessoa' : 'pessoas'}</b>
                </section>
                <section className="text-white p-2 md:p-4 mt-4 w-full">
                    <div className="grid mb-4 grid-cols-1 md:grid-cols-3 gap-2 md:gap-1 font-bold">
                        {processedPlans.simples && (
                            <CardResultRVS
                                name="SIMPLES"
                                mandatory={processedPlans.simples.mandatory}
                                optional={processedPlans.simples.optional}
                                optional2={processedPlans.simples.optional2}
                                monthlyPremium={processedPlans.simples.monthlyPremium}
                                planType={processedPlans.simples.planType}
                                frequency={frequency}
                                onFrequencyChange={handleFrequencyChange}
                                melhorOpcao={processedPlans.simples.melhorOpcao}
                            />
                        )}

                        {processedPlans.completo && (
                            <CardResultRVS
                                name="COMPLETO"
                                mandatory={processedPlans.completo.mandatory}
                                optional={processedPlans.completo.optional}
                                optional2={processedPlans.completo.optional2}
                                monthlyPremium={processedPlans.completo.monthlyPremium}
                                planType={processedPlans.completo.planType}
                                frequency={frequency}
                                onFrequencyChange={handleFrequencyChange}
                                melhorOpcao={processedPlans.completo.melhorOpcao}
                            />
                        )}

                        {processedPlans.total && (
                            <CardResultRVS
                                name="TOTAL"
                                mandatory={processedPlans.total.mandatory}
                                optional={processedPlans.total.optional}
                                optional2={processedPlans.total.optional2}
                                monthlyPremium={processedPlans.total.monthlyPremium}
                                planType={processedPlans.total.planType}
                                frequency={frequency}
                                onFrequencyChange={handleFrequencyChange}
                                melhorOpcao={processedPlans.total.melhorOpcao}
                            />
                        )}
                    </div>
                </section>

                {/* Discounts Section */}
                {data?.descontos && data.descontos.length > 0 && (
                    <section className="mb-8 md:mb-12">
                        <div className="w-full text-center mb-4">
                            <span className="uppercase font-black text-xl md:text-2xl lg:text-3xl text-primary">
                                DESCONTOS DISPONÍVEIS
                            </span>
                        </div>
                        <div className="bg-white rounded-3xl p-4 md:p-8">
                            <div className="grid grid-cols-1 md:grid-cols-3 gap-4 text-center">
                                {data.descontos.map((desconto, index) => (
                                    <div key={index} className="bg-accent rounded-2xl p-4 text-white">
                                        <div className="text-2xl md:text-3xl font-bold mb-2">
                                            {(desconto.value * 100).toFixed(1)}%
                                        </div>
                                        <div className="text-sm md:text-base">
                                            {desconto.numberOfProducts === 2
                                                ? '2 Produtos'
                                                : desconto.numberOfProducts === 3
                                                ? '3 Produtos'
                                                : '4 Produtos'}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </section>
                )}

                <div className="w-full pb-8 text-center uppercase px-4">
                    <Button
                        onClick={() => {
                            window.print();
                        }}
                        className="m-2 md:m-8 bg-primary hover:bg-primary-hover text-white p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                    >
                        Imprimir Simulação
                    </Button>
                    <Button
                        onClick={() => {
                            if (onNewSimulation) {
                                onNewSimulation();
                            }
                            window.scrollTo({ top: 0, behavior: 'smooth' });
                        }}
                        className="m-2 md:m-8 bg-accent hover:bg-accent-hover text-white p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                    >
                        Nova Simulação
                    </Button>
                </div>
            </section>
            {isPublic && <ContactPreferenceModal simulationToken={simulationToken} />}
        </>
    );
}

