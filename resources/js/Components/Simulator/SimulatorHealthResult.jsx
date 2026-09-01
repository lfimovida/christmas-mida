import React from "react";
import { FaCheck, FaPlus, FaSortDown } from "react-icons/fa";
import Checkbox from "@/Components/Checkbox";
import { Button } from "@headlessui/react";
import ContactPreferenceModal from "./ContactPreferenceModal";
import { toggleHealthOption } from "@/lib/healthOptionSelection";

const CardResult = ({ name, mandatory, optional, optional2, monthlyPremium, planType, onOptionalToggle, frequency, onFrequencyChange, melhorOpcao }) => {
    // Format currency
    const formatCurrency = (value) => {
        if (!value) return "0,00";
        return new Intl.NumberFormat("pt-PT", {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        }).format(value);
    };

    const planKey = planType === 40 ? 'simples' : planType === 41 ? 'completo' : 'total';
    const displayPremium = frequency === 'annual' ? monthlyPremium * 12 : monthlyPremium;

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
                                <small className="cursor-pointer text-xs  bg-white p-2 rounded-full text-primary">
                                    Saiba mais
                                </small>
                            </p>
                        </div>

                        <div className="flex flex-col space-y-2">
                            <span className="font-bold text-primary bg-white p-1 px-2 text-lg rounded-lg">
                                <b>{formatCurrency(displayPremium)} €</b>
                            </span>
                            <div
                                className="cursor-pointer text-white flex justify-end text-xs rounded-full"
                                onClick={() => onFrequencyChange && onFrequencyChange(frequency === 'monthly' ? 'annual' : 'monthly')}
                            >
                                {frequency === 'monthly' ? 'Mensal' : 'Anual'} <FaSortDown />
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
                            Opcionais
                        </div>
                    </div>
                    <div className="bg-primary p-4 text-primary rounded-3xl">
                        <div className="text-accent">
                            <span>Ambulatório</span>
                        </div>
                        <div className="w-full text-white ">
                            {optional.map((item, i) => {
                                return (
                                    <div
                                        key={i}
                                        className="p-2 pl-8 pr-2 relative"
                                    >
                                        <Checkbox
                                            checked={item.isSelected}
                                            onChange={() => onOptionalToggle && onOptionalToggle(item.key, planKey)}
                                            className="left-0 top-4 absolute bg-gray-100 p-3 checked:bg-lf-orange text-accent focus:ring-lf-orange"
                                        ></Checkbox>
                                        <p
                                            className={`font-light pt-1 break-words ${
                                                !item.r && "pt-3"
                                            }`}
                                        >
                                            {item.l}
                                        </p>
                                        <p
                                            className="break-words"
                                            style={{
                                                fontSize: 10,
                                            }}
                                        >
                                            {item.r}
                                        </p>
                                    </div>
                                );
                            })}
                        </div>

                        <div className="text-accent">
                            <span>Estomatologia / Rede Dentária</span>
                        </div>
                        <div className="w-full text-white ">
                            {optional2.map((item, i) => {
                                return (
                                    <div
                                        key={i}
                                        className="p-2 pl-8 pr-2 relative"
                                    >
                                        <Checkbox
                                            checked={item.isSelected}
                                            onChange={() => onOptionalToggle && onOptionalToggle(item.key, planKey)}
                                            className="left-0 top-4 absolute bg-gray-100 p-3 checked:bg-lf-orange text-accent focus:ring-lf-orange"
                                        ></Checkbox>
                                        <p
                                            className={`font-light pt-1 break-words ${
                                                !item.r && "pt-3"
                                            }`}
                                        >
                                            {item.l}
                                        </p>
                                        <p
                                            className="break-words"
                                            style={{
                                                fontSize: 10,
                                            }}
                                        >
                                            {item.r}
                                        </p>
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

export default function SimulatorHealthResult({ data, simulationToken, isPublic = false, onNewSimulation }) {
    // Format currency
    const formatCurrency = (value) => {
        if (!value) return "0,00";
        return new Intl.NumberFormat("pt-PT", {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        }).format(value);
    };

    // Map API plan types to display names
    const planTypeMap = {
        40: 'SIMPLES',
        41: 'COMPLETO',
        42: 'TOTAL'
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

    // Initialize all optionals as unselected by default (no optionals selected)
    const initializeSelectedOptionals = () => {
        return { simples: new Set(), completo: new Set(), total: new Set() };
    };

    // State to track selected optional coverages for each plan
    const [selectedOptionals, setSelectedOptionals] = React.useState(initializeSelectedOptionals);

    // State to track frequency (monthly or annual)
    const [frequency, setFrequency] = React.useState('monthly');

    const handleFrequencyChange = (newFrequency) => {
        setFrequency(newFrequency);
    };

    // Process API data to extract plans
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
            // Calculate base premium from mandatory coverages only
            const basePremium = plan.coberturasObrigatorias?.reduce((sum, cov) => sum + (cov.premioTotal || 0), 0) || 0;

            // Get plan type key
            const planKey = plan.tipo === 40 ? 'simples' : plan.tipo === 41 ? 'completo' : 'total';

            // Calculate current premium: base + selected optionals
            const selectedOptionalsPremium = plan.coberturasOpcionais?.reduce((sum, cov) => {
                const covKey = `${plan.tipo}-${cov.codigo}-${cov.capital || '0'}`;
                if (selectedOptionals[planKey].has(covKey)) {
                    return sum + (cov.premioTotal || 0);
                }
                return sum;
            }, 0) || 0;

            const currentPremium = basePremium + selectedOptionalsPremium;
            const monthlyPremium = currentPremium / 12;

            // Helper function to format coverage value - use API data directly
            const formatCoverageValue = (cov) => {
                if (cov.capital && cov.capital > 0) {
                    return formatCurrency(cov.capital) + ' €';
                }
                return 'Sem limite';
            };

            // Map mandatory coverages - use API description directly
            const mandatory = plan.coberturasObrigatorias?.map(cov => ({
                l: mapCoverageDescription(cov.descricao),
                r: formatCoverageValue(cov),
                code: cov.codigo,
                capital: cov.capital || 0
            })) || [];

            const optional = [];
            const optional2 = [];

            plan.coberturasOpcionais?.forEach(cov => {
                const desc = (cov.descricao || '').toUpperCase();
                const code = cov.codigo;
                const capital = cov.capital || 0;
                const covKey = `${plan.tipo}-${code}-${capital}`;
                const isSelected = selectedOptionals[planKey].has(covKey);

                const coverage = {
                    l: mapCoverageDescription(cov.descricao),
                    r: capital ? formatCurrency(capital) + '€' : 'Sem limite',
                    key: covKey,
                    isSelected,
                    premium: cov.premioTotal || 0,
                    monthlyPremium: (cov.premioTotal || 0) / 12
                };

                // Group by category: Ambulatório vs Estomatologia / Rede Dentária
                // Use API description to determine category
                if (desc.includes('ESTOMATOLOGIA') ||
                    desc.includes('DENTINET') ||
                    code === 43 || // ESTOMATOLOGIA
                    code === 45) { // DENTINET
                    optional2.push(coverage);
                } else {
                    // All other optionals go in Ambulatório section
                    optional.push(coverage);
                }
            });

            // Remove code and capital from mandatory objects before passing to component
            // (they were only needed for duplicate checking)
            const mandatoryForDisplay = mandatory.map(({ code, capital, ...rest }) => rest);

            const planData = {
                monthlyPremium,
                basePremium,
                mandatory: mandatoryForDisplay,
                optional,
                optional2,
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

    // Handle optional coverage toggle. Mutual exclusion within a category is
    // enforced by toggleHealthOption: a coverage offered at several capital
    // values is one category, and choosing one value clears any other already
    // selected in it (LF-213).
    const handleOptionalToggle = (coverageKey, planKey) => {
        setSelectedOptionals(prev => ({
            ...prev,
            [planKey]: toggleHealthOption(prev[planKey], coverageKey)
        }));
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
                            <CardResult
                                name="Simples"
                                mandatory={processedPlans.simples.mandatory}
                                optional={processedPlans.simples.optional}
                                optional2={processedPlans.simples.optional2}
                                monthlyPremium={processedPlans.simples.monthlyPremium}
                                planType={processedPlans.simples.planType}
                                onOptionalToggle={handleOptionalToggle}
                                frequency={frequency}
                                onFrequencyChange={handleFrequencyChange}
                                melhorOpcao={processedPlans.simples.melhorOpcao}
                            />
                        )}

                        {processedPlans.completo && (
                            <CardResult
                                name="Completo"
                                mandatory={processedPlans.completo.mandatory}
                                optional={processedPlans.completo.optional}
                                optional2={processedPlans.completo.optional2}
                                monthlyPremium={processedPlans.completo.monthlyPremium}
                                planType={processedPlans.completo.planType}
                                onOptionalToggle={handleOptionalToggle}
                                frequency={frequency}
                                onFrequencyChange={handleFrequencyChange}
                                melhorOpcao={processedPlans.completo.melhorOpcao}
                            />
                        )}

                        {processedPlans.total && (
                            <CardResult
                                name="TOTAL"
                                mandatory={processedPlans.total.mandatory}
                                optional={processedPlans.total.optional}
                                optional2={processedPlans.total.optional2}
                                monthlyPremium={processedPlans.total.monthlyPremium}
                                planType={processedPlans.total.planType}
                                onOptionalToggle={handleOptionalToggle}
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
