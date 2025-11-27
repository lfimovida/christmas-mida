import React from "react";
import { FaCheck, FaPlus, FaSortDown } from "react-icons/fa";
import Checkbox from "@/Components/Checkbox";
import { Button } from "@headlessui/react";

const CardResult = ({ name, mandatory, optional, optional2, simple, monthlyPremium, planType, onOptionalToggle }) => {
    // Format currency
    const formatCurrency = (value) => {
        if (!value) return "0,00";
        return new Intl.NumberFormat("pt-PT", {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        }).format(value);
    };

    const planKey = planType === 40 ? 'simples' : planType === 41 ? 'completo' : 'total';

    return (
        <div className="p-2">
            <div className="bg-lf-orange rounded-3xl">
                <div className="p-4 pl-6 relative">
                    <div className="flex justify-between">
                        <div className="flex flex-col space-y-2">
                            <p className="text-2xl uppercase">
                                <b>{name}</b>
                            </p>
                            <p>
                                <small className="cursor-pointer text-xs  bg-white p-2 rounded-full text-lf-blue">
                                    Saiba mais
                                </small>
                            </p>
                        </div>

                        <div className="flex flex-col space-y-2">
                            <span className="font-bold text-lf-blue bg-white p-1 px-2 text-lg rounded-lg">
                                <b>{formatCurrency(monthlyPremium)} €</b>
                            </span>
                            <div className=" cursor-pointer text-white flex justify-end text-xs rounded-full">
                                MENSAL <FaSortDown />
                            </div>
                        </div>
                    </div>
                </div>
                <div className="bg-white p-6 text-lf-blue rounded-3xl">
                    {mandatory.map((item, i) => {
                        return (
                            <div
                                key={i}
                                className="flex justify-between space-x-10 border-b-2 p-2 border-lf-blue"
                            >
                                <span className="font-light abs">
                                    {item.l}
                                </span>
                                <span className="font-bold whitespace-nowrap">{item.r}</span>
                            </div>
                        );
                    })}
                    <div className="w-full pb-4 mt-4">
                        <div className="bg-lf-blue text-white p-3 md:p-4 text-xs md:text-sm font-bold rounded-full w-full md:w-1/4 text-center">
                            Opcionais
                        </div>
                    </div>
                    <div className="bg-lf-blue p-4 text-lf-blue rounded-3xl">
                        <div className="uppercase text-lf-orange">
                            <span>Ambulatório</span>
                        </div>
                        <div className="w-full uppercase text-white ">
                            {optional.map((item, i) => {
                                return (
                                    <div
                                        key={i}
                                        className="p-2 pl-8 pr-0 relative"
                                    >
                                        <Checkbox 
                                            checked={item.isSelected}
                                            onChange={() => onOptionalToggle && onOptionalToggle(item.key, planKey)}
                                            className="left-0 top-4 absolute bg-gray-100 p-3 checked:bg-lf-orange text-lf-orange focus:ring-lf-orange"
                                        ></Checkbox>
                                        <p
                                            className={`font-light pt-1 ${
                                                !item.r && "pt-3"
                                            }`}
                                        >
                                            {item.l}
                                        </p>
                                        <p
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

                        <div className="uppercase text-lf-orange">
                            <span>Estomatologia / Rede Dentária</span>
                        </div>
                        <div className="w-full uppercase text-white ">
                            {optional2.map((item, i) => {
                                return (
                                    <div
                                        key={i}
                                        className="p-2 pl-8 pr-0 relative"
                                    >
                                        <Checkbox 
                                            checked={item.isSelected}
                                            onChange={() => onOptionalToggle && onOptionalToggle(item.key, planKey)}
                                            className="left-0 top-4 absolute bg-gray-100 p-3 checked:bg-lf-orange text-lf-orange focus:ring-lf-orange"
                                        ></Checkbox>
                                        <p
                                            className={`font-light pt-1 ${
                                                !item.r && "pt-3"
                                            }`}
                                        >
                                            {item.l}
                                        </p>
                                        <p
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

export default function SimulatorHealthResult({ data }) {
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

    // Initialize all optionals as selected by default (since API returns all with prices)
    const initializeSelectedOptionals = () => {
        if (!data || !data.opcoesPlano) {
            return { simples: new Set(), completo: new Set(), total: new Set() };
        }
        
        const selected = { simples: new Set(), completo: new Set(), total: new Set() };
        
        data.opcoesPlano.forEach(plan => {
            const planKey = plan.tipo === 40 ? 'simples' : plan.tipo === 41 ? 'completo' : 'total';
            plan.coberturasOpcionais?.forEach(cov => {
                const covKey = `${plan.tipo}-${cov.codigo}-${cov.capital || '0'}`;
                selected[planKey].add(covKey);
            });
        });
        
        return selected;
    };

    // State to track selected optional coverages for each plan
    const [selectedOptionals, setSelectedOptionals] = React.useState(initializeSelectedOptionals);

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
            
            // Map coverages
            const mandatory = plan.coberturasObrigatorias?.map(cov => ({
                l: cov.descricao || '',
                r: cov.capital ? formatCurrency(cov.capital) + ' €' : 'Sem limite'
            })) || [];

            const optional = [];
            const optional2 = [];

            plan.coberturasOpcionais?.forEach(cov => {
                const covKey = `${plan.tipo}-${cov.codigo}-${cov.capital || '0'}`;
                const isSelected = selectedOptionals[planKey].has(covKey);
                
                const coverage = {
                    l: cov.descricao || '',
                    r: cov.capital ? formatCurrency(cov.capital) + '€' : 'Sem limite',
                    key: covKey,
                    isSelected,
                    premium: cov.premioTotal || 0,
                    monthlyPremium: (cov.premioTotal || 0) / 12
                };

                // Group by category
                if (cov.descricao?.includes('AMBULATÓRIO') || 
                    cov.descricao?.includes('MORTE POR ACIDENTE') ||
                    cov.descricao?.includes('INTERNACIONAL') ||
                    cov.descricao?.includes('CONSULTAS') ||
                    cov.descricao?.includes('CMP SAUDE')) {
                    optional.push(coverage);
                } else if (cov.descricao?.includes('ESTOMATOLOGIA') || 
                          cov.descricao?.includes('DENTINET')) {
                    optional2.push(coverage);
                } else {
                    optional.push(coverage);
                }
            });

            const planData = {
                monthlyPremium,
                basePremium,
                mandatory,
                optional,
                optional2,
                planType: plan.tipo,
                rawPlan: plan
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

    // Handle optional coverage toggle
    const handleOptionalToggle = (coverageKey, planKey) => {
        setSelectedOptionals(prev => {
            const newSet = new Set(prev[planKey]);
            if (newSet.has(coverageKey)) {
                newSet.delete(coverageKey);
            } else {
                newSet.add(coverageKey);
            }
            return {
                ...prev,
                [planKey]: newSet
            };
        });
    };

    const processedPlans = processPlans();

    // Fallback to hardcoded data if API data is not available
    const simple = {
        mandatory: [
            { l: "Hospitalização", r: "20.000 €" },
            { l: "Acesso à rede", r: "Sem limite" },
            { l: "Médico Online", r: "Sem limite" },
            { l: "Médico ao Domicílio", r: "Sem limite" },
            { l: "MindCare", r: "Sem limite" },
            { l: "Nutrição Online", r: "Sem limite" },
            { l: "Criopreservação", r: "Sem limite" },
        ],
        optional: [
            { l: "Capital Ambulatório", r: "1.000€" },
            {
                l: "Ambulatório Consultas",
                r: "8 Consultas, 2 Exames e 2 Análises por Ano",
            },
            { l: "Morte por Acidente", r: "25.000€" },
            { l: "Ambulatório em Caso de Acidente", r: "2.500 €" },
            { l: "Segunda Opnião Médica Internacional", r: "Sem limite" },
            { l: "Acesso à Rede Ibérica", r: "Sem limite" },
            { l: "Acesso à Rede Bem-Estar", r: "Sem limite" },
            { l: "Programa de Acompanhamento do Doentes", r: "Sem limite" },
        ],
        optional2: [
            { l: "Acesso à Rede Dentinet", r: "Sem limite" },
            { l: "Estomatologia Capital", r: "250€" },
            { l: "Estomatologia Capital ", r: "500€" },
        ],
        benefit: [
            { l: "Hospitalização", r: "0%" },
            { l: "CO-pagamento (por sinistro)", r: "10% (min €200, máx €500)" },
            { l: "Parto", r: "(incluído na hospitalização)" },
            { l: "Médico ao Domíncilio", r: <FaCheck /> },
            {
                l: "Envio de Médico ao Domicilio em caso de urgencia",
                r: "15.00 €",
            },
            { l: "Co-Pagamento (Por sinistro)", r: "0%" },
            {
                l: "Envio de um profissional de enfermagem ao Dominílio",
                r: "15.00 €",
            },
            { l: "Co-Pagamento (por sinistro)", r: "10.00 € hora/serviço" },
            { l: "Ambulatório", r: "0%" },
            { l: "Consultas", r: "17.50%" },
            { l: "Consultas Ao Domicílio", r: "37.50%" },
            { l: "Tratamento e Exames de Diagnóstico", r: "15.00%" },
        ],
    };

    const complete = {
        mandatory: [
            { l: "Hospitalização", r: "50.000 €" },
            { l: "Parto", r: "Incl. na Hospitalização" },
            { l: "Acesso à rede", r: "Sem limite" },
            { l: "Médico Online", r: "Sem limite" },
            { l: "Médico ao Domicílio", r: "Sem limite" },
            { l: "MindCare", r: "Sem limite" },
            { l: "Nutrição Online", r: "Sem limite" },
            { l: "Criopreservação", r: "Sem limite" },
        ],
        optional: [
            { l: "Capital Ambulatório", r: "1.000€" },
            { l: "Capital Ambulatório", r: "2.000€" },
            {
                l: "Ambulatório Consultas",
                r: "8 Consultas, 2 Exames e 2 Análises por Ano",
            },
            { l: "Morte por Acidente", r: "25.000€" },
            { l: "Ambulatório em Caso de Acidente", r: "2.500 €" },
            {
                l: "Reforço de capital de Ambulatório por Doenças Graves5",
                r: "1.000€",
            },
            {
                l: "Reforço de capital de Hospitalização por Doenças Graves",
                r: "25.000€",
            },
            { l: "Segunda Opnião Médica Internacional", r: "Sem limite" },
            { l: "Acesso à Rede Ibérica", r: "Sem limite" },
            { l: "Acesso à Rede Bem-Estar", r: "Sem limite" },
            { l: "Programa de Acompanhamento do Doentes", r: "Sem limite" },
        ],
        optional2: [
            { l: "Acesso à Rede Dentinet", r: "Sem limite" },
            { l: "Estomatologia Capital", r: "250€" },
            { l: "Estomatologia Capital ", r: "500€" },
        ],
    };

    const total = {
        mandatory: [
            { l: "Hospitalização", r: "100.000 €" },
            { l: "Parto", r: "Incl. na Hospitalização" },
            { l: "Acesso à rede", r: "Sem limite" },
            { l: "Médico Online", r: "Sem limite" },
            { l: "Médico ao Domicílio", r: "Sem limite" },
            { l: "Ambulatório", r: "3.000€" },
            { l: "Morte por Acidente", r: "25.000€" },
            {
                l: "Reforço de Capital de Ambulatório por Doenças Graves",
                r: "1.500 €",
            },
            {
                l: "Reforço de Capital de Hospitalização por Doenças Graves",
                r: "50.000 €",
            },
            { l: "Segunda Opnião Médica Internacional", r: "Sem limite" },
            { l: "Acesso à Rede Ibérica", r: "Sem limite" },
            { l: "Acesso à Rede Bem-Estar", r: "Sem limite" },
            { l: "Programa de Acompanhamento de Doentes", r: "Sem limite" },
            { l: "MindCare", r: "Sem limite" },
            { l: "Nutrição Online", r: "Sem limite" },
            { l: "Criopreservação", r: "Sem limite" },
        ],
        optional: [],
        optional2: [
            { l: "Acesso à Rede Dentinet", r: "Sem limite" },
            { l: "Estomatologia Capital", r: "250€" },
            { l: "Estomatologia Capital", r: "500€" },
        ],
    };

    return (
        <>
            <section className="pt-8 md:pt-16 lg:pt-32 pb-8 md:pb-12 px-4 md:px-8 lg:px-20 bg-gradient-to-br from-lf-blue to-lf-light-blue">
                <section className="flex justify-center">
                    <div className="w-full text-center">
                        <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-white">
                            RESULTADOS DA SIMULAÇÃO
                        </span>
                    </div>
                </section>
                <section className="mb-8 md:mb-18 mt-2 uppercase text-center text-lf-orange text-lg md:text-xl lg:text-1xl">
                    SEGURO DE saúde para <b>1 pessoa</b>
                </section>
                <section className="text-white p-2 md:p-4 mt-4 w-full">
                    <div className="grid mb-4 grid-cols-1 md:grid-cols-3 gap-2 md:gap-1 font-bold">
                        <CardResult
                            name="Simples"
                            mandatory={processedPlans.simples?.mandatory || simple.mandatory}
                            optional={processedPlans.simples?.optional || simple.optional}
                            optional2={processedPlans.simples?.optional2 || simple.optional2}
                            simple={simple}
                            monthlyPremium={processedPlans.simples?.monthlyPremium || 20.23}
                            planType={processedPlans.simples?.planType || 40}
                            onOptionalToggle={handleOptionalToggle}
                        />

                        <CardResult
                            name="Completo"
                            mandatory={processedPlans.completo?.mandatory || complete.mandatory}
                            optional={processedPlans.completo?.optional || complete.optional}
                            optional2={processedPlans.completo?.optional2 || complete.optional2}
                            simple={simple}
                            monthlyPremium={processedPlans.completo?.monthlyPremium || 20.23}
                            planType={processedPlans.completo?.planType || 41}
                            onOptionalToggle={handleOptionalToggle}
                        />

                        <CardResult
                            name="TOTAL"
                            mandatory={processedPlans.total?.mandatory || total.mandatory}
                            optional={processedPlans.total?.optional || total.optional}
                            optional2={processedPlans.total?.optional2 || total.optional2}
                            simple={simple}
                            monthlyPremium={processedPlans.total?.monthlyPremium || 76.23}
                            planType={processedPlans.total?.planType || 42}
                            onOptionalToggle={handleOptionalToggle}
                        />
                    </div>
                </section>
                <div className="w-full pb-8 text-center uppercase px-4">
                    <Button
                        onClick={() => {}}
                        className="m-2 md:m-8 bg-lf-orange text-white p-3 md:p-4 text-base md:text-lg font-bold px-6 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                    >
                        IMPRIMIR
                    </Button>
                    <Button
                        onClick={() => {}}
                        className="m-2 md:m-8 bg-lf-orange text-white p-3 md:p-4 text-base md:text-lg font-bold px-6 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                    >
                        Nova Simulação
                    </Button>
                </div>
            </section>
        </>
    );
}
