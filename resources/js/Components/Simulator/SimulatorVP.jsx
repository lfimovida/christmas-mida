import { useRef, useState, useEffect } from "react";
import ButtonStyle1 from "@/Components/Simulator/ButtonStyle1";
import Checkbox from "@/Components/Checkbox";
import { Button } from "@headlessui/react";
import GuestLayout from "@/Layouts/GuestLayout";
import SimulatorResultSkeleton from "./SimulatorResultSkeleton";
import SimulatorResultError from "./SimulatorResultError";
import { resultsSlotState, contactPromptToken } from "@/lib/simulatorResultsSlot";
import DateInput from "../DateInput";
import PaymentSplittingSelector from "./PaymentSplittingSelector";
import InsuredPeople from "./InsuredPeople";
import NumberInput from "../NumberInput";
import CheckboxInput from "../CheckboxInput";
import NifInput from "../NifInput";
import PublicNifInput from "@/Components/Simulator/PublicNifInput";
import { useReactToPrint } from "react-to-print";
import Loader from "../Loader";
import PrintableVPResult from "./PrintableVPResult";
import { handleToast } from "@/Components/toast";
import CapitalAdjustmentNotice from "./CapitalAdjustmentNotice";
import ContactPreferenceModal, { useContactPreference } from "./ContactPreferenceModal";
import { fetchWithCsrfRetry } from "@/lib/fetchWithCsrfRetry";
import InputError from "../InputError";
import { validateVpForm, erroredFieldLabels, serverFieldErrors } from "@/lib/vpFormRules";
import { simulatorFailureContact } from "@/lib/simulatorFailureContact";
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import { withHoneypot } from "@/lib/publicHoneypot";
import { pushUrlKeepingPage } from "@/lib/historyGuard";

export default function SimulatorVP({
    paymentSplittings,
    coverages,
    paymentOptions,
    isPublic = false,
    minCapital = null,
    ageLimits = null,
    consultor = null,
}) {
    const [isResult, setIsResult] = useState(false);
    const [resultData, setResultData] = useState(null);
    // LF-1154 — set when the insurer answered with a capital other than the
    // one requested; rendered above the result (CapitalAdjustmentNotice).
    const [capitalAdjustment, setCapitalAdjustment] = useState(null);
    const [formData, setFormData] = useState({
        policyHolderNIF: "",
        policyHolderNIFIsForeign: false,
        numberOfInsurances: 1,
        name1: "",
        birthDay1Insurance: "",
        birthDay2Insurance: "",
        name2: "",
        capital: "",
        deadLine: 1,
        parcel: "",
        date: "",
        paymentType: 68,
        risks: [],
        risk18value: 10,
        risk52Value: null,
        email: "",
        phone: "",
        // Never pre-checked — see MarketingConsentCheckbox.
        marketing_consent: false,
    });
    const [loading, setLoading] = useState(false);
    const [simulationFailed, setSimulationFailed] = useState(false);
    const [simulationError, setSimulationError] = useState(null); // { message, type }
    // LF-100259 — erros de validação POR CAMPO ({ campo: mensagem }), desenhados
    // debaixo de cada campo e resumidos junto ao botão «Simular». Antes cada
    // `return` do handleSubmit só disparava um toast e, em dev, «Simular» sem
    // Fracionamento não mostrava nada ao visitante.
    const [fieldErrors, setFieldErrors] = useState({});
    const fieldErrorLabels = erroredFieldLabels(fieldErrors);

    // O erro de um campo desaparece assim que o visitante lhe mexe.
    const clearFieldErrors = (...names) => {
        setFieldErrors((prev) => {
            if (!names.some((name) => prev[name])) return prev;
            const next = { ...prev };
            names.forEach((name) => delete next[name]);
            return next;
        });
    };

    // LF-100176 — results slot (same rule as the health simulator, LF-100172).
    // While the API runs the slot holds a skeleton of the result's size and the
    // page scrolls ONCE to its top; the result then swaps into the same place,
    // so the footer never jumps and nothing scrolls past the results.
    const resultsRef = useRef(null);
    const resultsSlot = resultsSlotState({ loading, failed: simulationFailed, isResult, resultData });
    // LF-100310 — o pedido de contacto (modal temporizado + botão dos
    // resultados) só existe no simulador público, com uma simulação gravada
    // E com o slot a mostrá-la: re-submeter (loading) ou falhar (erro) limpa o
    // temporizador — ver contactPromptToken.
    const contact = useContactPreference(contactPromptToken({ isPublic, slot: resultsSlot, resultData }));
    // Post-Chrome fix (05/09): skeleton and error panel take the result block's
    // own spacing — the `mt-8 pb-12` wrapper (pb as mb here: PrintableVPResult
    // has no bottom padding, the gradient ends where the content ends) plus
    // PrintableVPResult's `pt-8 md:pt-16 lg:pt-32 px-4 md:px-8 lg:px-40` — so
    // the heading stays at the same pixel across the swap (123 → 128 before).
    const resultsSlotProps = {
        align: "left",
        wrapperClassName: "mt-8 mb-12 pt-8 md:pt-16 lg:pt-32 px-4 md:px-8 lg:px-40 bg-gradient-to-br",
    };
    useEffect(() => {
        if (resultsSlot === "loading" && resultsRef.current) {
            resultsRef.current.scrollIntoView({ behavior: "smooth", block: "start" });
        }
    }, [resultsSlot]);

    const printRef = useRef(null);

    const handlePrint = useReactToPrint({
        contentRef: printRef,
    });

    const handleChange = (name, value) => {
        clearFieldErrors(name);
        setFormData((prevData) => ({
            ...prevData,
            [name]: value,
        }));
    };

    const handleInputChange = (e) => {
        const { name, value } = e.target;

        clearFieldErrors(name);
        setFormData((prevData) => ({
            ...prevData,
            [name]: value,
        }));
    };

    const handleInsuredPeopleChange = (updatedData) => {
        clearFieldErrors(
            ...["birthDay1Insurance", "birthDay2Insurance"].filter(
                (name) => updatedData[name] !== formData[name]
            ),
            // Com 1 pessoa a 2.ª data sai do ecrã — o erro dela sai também
            // (senão ficava no resumo junto ao botão até ao próximo «Simular»).
            ...(Number(updatedData.numberOfInsurances) === 2 ? [] : ["birthDay2Insurance"])
        );
        setFormData(updatedData);
    };

    const handleSubmit = async (e) => {
        e.preventDefault();
        setSimulationError(null);
        setCapitalAdjustment(null);

        // LF-100259 — as regras (campos obrigatórios, NIF, data de início,
        // riscos 18/52) vivem em @/lib/vpFormRules e devolvem um erro por campo.
        // ÚNICO `return` de validação: tudo o que falha fica visível debaixo do
        // campo e no resumo junto ao botão; o toast é só um reforço.
        const validation = validateVpForm(formData, { validRisk52Codes: getValidRisk52Codes() });
        setFieldErrors(validation.errors);
        if (!validation.isValid) {
            handleToast({ type: 'warning', ...validation.toast });
            // LF-100369 D15 — o foco ficava no «Simular»; vai para o primeiro
            // campo assinalado (os campos base marcam-se com aria-invalid).
            const form = e.currentTarget;
            setTimeout(() => {
                const el = form?.querySelector?.('[aria-invalid="true"]');
                el?.focus();
                el?.scrollIntoView?.({ block: "center", behavior: "smooth" });
            }, 0);
            return;
        }

        setSimulationFailed(false);
        setLoading(true);

        // Ensure mandatory coverages are always included
        const mandatoryCoverages = coverages
            .filter((item) => item.mandatory)
            .map((item) => `${item.rv_code}`);
        
        const updatedFormData = { 
            ...formData,
            risks: [...new Set([...mandatoryCoverages, ...formData.risks])]
        };

        // Convert numeric fields to numbers (API expects numbers, not strings)
        if (updatedFormData.capital) {
            updatedFormData.capital = Number(updatedFormData.capital);
        }
        // Always set deadLine to 1 since API only provides for one year
        updatedFormData.deadLine = 1;
        if (updatedFormData.parcel) {
            updatedFormData.parcel = Number(updatedFormData.parcel);
        }
        if (updatedFormData.paymentType) {
            updatedFormData.paymentType = Number(updatedFormData.paymentType);
        }
        if (updatedFormData.risks && Array.isArray(updatedFormData.risks)) {
            updatedFormData.risks = updatedFormData.risks.map(risk => Number(risk));
        }
        if (updatedFormData.risk18value) {
            updatedFormData.risk18value = Number(updatedFormData.risk18value);
        }
        if (updatedFormData.risk52Value) {
            updatedFormData.risk52Value = Number(updatedFormData.risk52Value);
        }

        // Convert the date field to ISO 8601 format
        if (updatedFormData.birthDay1Insurance) {
            updatedFormData.birthDay1Insurance = new Date(
                updatedFormData.birthDay1Insurance
            ).toISOString();
        }

        if (updatedFormData.birthDay2Insurance) {
            updatedFormData.birthDay2Insurance = new Date(
                updatedFormData.birthDay2Insurance
            ).toISOString();
        }

        if (updatedFormData.date) {
            updatedFormData.date = new Date(updatedFormData.date).toISOString();
        }

        try {
            const routeName = isPublic ? "simulate-vp-public" : "simulate-vp";
            const response = await fetchWithCsrfRetry(
                route(routeName, consultor ? { consultor: consultor.slug } : {}), // LF-100313
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                    },
                    body: JSON.stringify(withHoneypot(updatedFormData, isPublic))
                },
                {
                    onRetry: () => {
                        handleToast({
                            type: 'info',
                            message: 'A renovar sessão...',
                            description: 'A tentar novamente com um novo token de segurança.'
                        });
                    },
                    onRetryFailed: () => {
                        handleToast({
                            type: 'warning',
                            message: 'Sessão expirada',
                            description: 'A recarregar a página para renovar a sessão...'
                        });
                        setTimeout(() => window.location.reload(), 1500);
                    }
                }
            );

            const result = await response.json();

            if (isPublic && response.ok && result.success === true && result.data === null) {
                setLoading(false);
                return;
            }

            if (!response.ok || !result.success) {
                setLoading(false);
                setSimulationFailed(true);
                const errorType = result.error_type || null;
                const errorMessage = result.error || `Erro: ${response.statusText}`;
                setFieldErrors(serverFieldErrors(result.errors)); // LOW-1
                setSimulationError({ message: errorMessage, type: errorType });
                handleToast({
                    type: 'error',
                    message: 'Erro na simulação',
                    description: errorType === 'minimum_premium'
                        ? 'O prémio calculado é inferior ao mínimo permitido.'
                        : errorType === 'capital_invalid'
                        ? 'O capital inserido não é suportado pela seguradora.'
                        : 'Verifique os dados introduzidos e tente novamente.',
                });
                return;
            }

            // Store result data with simulation_id + public token (LF-100143: the
            // contact-preference call authenticates with the token, not the id).
            const resultDataWithId = {
                ...result.data,
                simulation_id: result.simulation_id || null,
                simulation_token: result.simulation_token || null
            };
            setCapitalAdjustment(result.capital_adjustment || null);
            setResultData(resultDataWithId);
            setIsResult(true);

            // Update URL for Google Analytics tracking (public simulator only)
            if (isPublic) {
                pushUrlKeepingPage('/simulacao-concluida-vida-pleno');
            }

            // Track conversion for public simulator
            if (isPublic && typeof window.gtag_report_conversion === 'function') {
                window.gtag_report_conversion();
            }
        } catch (error) {
            setLoading(false);
            setSimulationFailed(true);
            console.error("Simulation error:", error?.message);
            setSimulationError({ message: 'Não foi possível contactar a seguradora. Verifique a sua ligação e tente novamente.', type: null });
            handleToast({
                type: 'error',
                message: 'Erro ao enviar simulação',
                description: 'Não foi possível contactar a seguradora. Tente novamente.',
            });
        }

        setLoading(false);
    };

    const isMandatoryConverage = (searchName) => {
        const foundItem = coverages.find((item) => item.name === searchName);
        return foundItem && foundItem.mandatory === true;
    };

    useEffect(() => {
        const mandatoryCoverages = coverages
            .filter((item) => item.mandatory)
            .map((item) => `${item.rv_code}`);

        // Store mandatory coverages as an array in formData
        setFormData((prevFormData) => ({
            ...prevFormData,
            risks: mandatoryCoverages, // Assign the array directly
        }));
    }, []);
    
    // Remove coverages disabled by age when age changes
    useEffect(() => {
        const age = getActuarialAge();
        if (age === null) return;
        
        setFormData((prevFormData) => {
            let updatedRisks = [...prevFormData.risks];
            let changed = false;
            
            // Remove coverages disabled by age
            const disabledOver60 = [4, 5, 18, 52, 59, 62, 63, 19, 56, 55];
            const disabledOver66 = [26, 27];
            
            if (age > 60) {
                disabledOver60.forEach(code => {
                    if (updatedRisks.includes(String(code))) {
                        updatedRisks = updatedRisks.filter(r => r !== String(code));
                        changed = true;
                    }
                });
            }
            
            if (age > 66) {
                disabledOver66.forEach(code => {
                    if (updatedRisks.includes(String(code))) {
                        updatedRisks = updatedRisks.filter(r => r !== String(code));
                        changed = true;
                    }
                });
            }
            
            return changed ? { ...prevFormData, risks: updatedRisks } : prevFormData;
        });
    }, [formData.birthDay1Insurance]);

    const handleCoveragesChange = (value) => {
        // Check if this coverage is mandatory - if so, don't allow removal
        const coverageName = coverages.find(item => `${item.rv_code}` === value)?.name;
        const isMandatory = coverageName && isMandatoryConverage(coverageName);

        // LF-100259 — o valor do risco 18 e a percentagem do 52 só contam com o
        // risco marcado: ao (des)marcar, o erro desse campo deixa de fazer sentido.
        if (String(value) === "18") clearFieldErrors("risk18value");
        if (String(value) === "52") clearFieldErrors("risk52Value");

        setFormData((prevFormData) => {
            let updatedRisks = [...prevFormData.risks];
            if (!isCoverageChecked(value)) {
                updatedRisks.push(value);

                const disability60 = getValueFromCoverage(
                    "Invalidez Total e Permanente 60%"
                );
                const disability65 = getValueFromCoverage(
                    "Invalidez Total e Permanente 65%"
                );

                if (value == disability60) {
                    if (isCoverageChecked(disability65)) {
                        updatedRisks = updatedRisks.filter(
                            (item) => item !== disability65
                        );
                    }
                } else if (value == disability65) {
                    if (isCoverageChecked(disability60)) {
                        updatedRisks = updatedRisks.filter(
                            (item) => item !== disability60
                        );
                    }
                }
                
                // Risk 5 (Morte por Acidente de Circulação) requires Risk 4 (Morte por Acidente)
                // Documentation: Risk 5 can only be selected if Risk 4 is selected
                const risk4 = getValueFromCoverage("Morte por Acidente"); // Code 4
                const risk5 = getValueFromCoverage("Morte por Acidente de Circulação"); // Code 5
                
                if (value == risk5) {
                    // If selecting Risk 5, ensure Risk 4 is also selected
                    if (!isCoverageChecked(risk4)) {
                        updatedRisks.push(risk4);
                    }
                } else if (value == risk4) {
                    // If deselecting Risk 4, also deselect Risk 5
                    if (isCoverageChecked(risk5)) {
                        updatedRisks = updatedRisks.filter((item) => item !== risk5);
                    }
                }
            } else {
                // Prevent removal of mandatory coverages
                if (!isMandatory) {
                    updatedRisks = updatedRisks.filter((item) => item !== value);
                }
            }
            return {
                ...prevFormData,
                risks: updatedRisks,
            };
        });
    };

    const isCoverageChecked = (coverage) => {
        return formData.risks.includes(coverage);
    };

    const getValueFromCoverage = (coverage) => {
        const foundItem = coverages.find((item) => item.name === coverage);
        return foundItem ? foundItem.rv_code : null;
    };
    
    // Calculate age from birthdate
    const calculateAge = (birthDate) => {
        if (!birthDate) return null;
        try {
            const birth = new Date(birthDate);
            const today = new Date();
            let age = today.getFullYear() - birth.getFullYear();
            const monthDiff = today.getMonth() - birth.getMonth();
            if (monthDiff < 0 || (monthDiff === 0 && today.getDate() < birth.getDate())) {
                age--;
            }
            return age;
        } catch (e) {
            return null;
        }
    };
    
    // Get actuarial age (use first insured person's age)
    const getActuarialAge = () => {
        if (formData.birthDay1Insurance) {
            return calculateAge(formData.birthDay1Insurance);
        }
        return null;
    };
    
    // Check if coverage should be disabled based on age
    const isCoverageDisabledByAge = (coverageCode) => {
        const age = getActuarialAge();
        if (age === null) return false;
        
        // Coverages disabled if age > 60: 4, 5, 18, 52, 59, 62, 63, 19, 56, 55
        const disabledOver60 = [4, 5, 18, 52, 59, 62, 63, 19, 56, 55];
        if (disabledOver60.includes(coverageCode) && age > 60) {
            return true;
        }
        
        // Coverages disabled if age > 66: 26, 27
        const disabledOver66 = [26, 27];
        if (disabledOver66.includes(coverageCode) && age > 66) {
            return true;
        }
        
        return false;
    };
    
    // Map percentage to API code
    // API expects: 1=10%, 2=25%, 3=50%, 4=75%, 5=100%, 6=Máx. (150.000,00€)
    const getRisk52CodeFromPercentage = (percent) => {
        if (percent === 'max' || percent === 'Máx. (150.000,00€)') return 6;
        const percentNum = parseInt(percent);
        if (percentNum === 10) return 1;
        if (percentNum === 25) return 2;
        if (percentNum === 50) return 3;
        if (percentNum === 75) return 4;
        if (percentNum === 100) return 5;
        return null;
    };

    // Map API code to percentage for display
    const getRisk52PercentageFromCode = (code) => {
        const codeNum = parseInt(code);
        if (codeNum === 1) return 10;
        if (codeNum === 2) return 25;
        if (codeNum === 3) return 50;
        if (codeNum === 4) return 75;
        if (codeNum === 5) return 100;
        if (codeNum === 6) return 'max';
        return null;
    };

    // Get valid risk52Value codes based on capital
    // Returns array of valid API codes (1-6) that can be selected
    const getValidRisk52Codes = () => {
        const capital = parseFloat(formData.capital) || 0;
        const validCodes = [];
        
        // API codes: 1=10%, 2=25%, 3=50%, 4=75%, 5=100%, 6=Máx. (150.000,00€)
        // Based on capital, determine which codes are valid
        if (capital <= 150000) {
            validCodes.push(5); // 100%
        }
        if (capital <= 200000) {
            validCodes.push(4); // 75%
        }
        if (capital <= 300000) {
            validCodes.push(3); // 50%
        }
        if (capital <= 600000) {
            validCodes.push(2); // 25%
        }
        if (capital <= 1500000) {
            validCodes.push(1); // 10%
        }
        
        // "Máx. (150.000,00€)" só é válido quando nenhuma percentagem disponível
        // atinge os 150k. A API rejeita (901) em 200k/300k/600k/1.5M, onde
        // 75%/50%/25%/10% já dão exactamente 150.000€.
        if (capital > 150000 && ![200000, 300000, 600000, 1500000].includes(capital)) {
            validCodes.push(6); // Máx. (150.000,00€)
        }
        
        return validCodes.sort((a, b) => b - a); // Descending order
    };

    const CheckBoxItem = ({ item }) => {
        // Handle both string names and coverage objects
        const coverage = typeof item === 'string' 
            ? coverages.find(c => c.name === item)
            : item;
        
        if (!coverage) return null;
        
        const isMandatory = isMandatoryConverage(coverage.name);
        const coverageCode = coverage.rv_code;
        const isDisabledByAge = isCoverageDisabledByAge(coverageCode);
        const isDisabled = isMandatory || isDisabledByAge;
        
        // Check if it's an "Oferta" coverage (Médico Online, Médico ao Domicílio, Aconselhamento Médico Telefónico)
        const isOferta = ['Médico Online', 'Médico ao Domicílio', 'Aconselhamento Médico Telefónico'].includes(coverage.name);
        
        let labelText = coverage.name;
        if (isMandatory) {
            labelText = isOferta ? `${coverage.name} (Oferta)` : `${coverage.name} (Obrigatório)`;
        } else if (isDisabledByAge) {
            const age = getActuarialAge();
            labelText = `${coverage.name} (Idade > ${coverageCode === 26 || coverageCode === 27 ? 66 : 60})`;
        }
        
        // If disabled by age and currently checked, remove it
        if (isDisabledByAge && isCoverageChecked(String(coverageCode))) {
            // Use useEffect to handle this to avoid state update during render
            setTimeout(() => {
                handleCoveragesChange(String(coverageCode));
            }, 0);
        }
        
        return (
            <div className={`w-full mt-2 pb-2 flex justify-between ${isDisabled ? 'opacity-75' : ''}`}>
                <CheckboxInput
                    name={labelText}
                    labelTextColor={isDisabled ? "text-neutral-600" : "text-primary"}
                    onChange={() => {
                        if (!isDisabled) {
                            handleCoveragesChange(String(coverageCode));
                        }
                    }}
                    disabled={isDisabled}
                    checked={
                        isMandatory ||
                        isCoverageChecked(String(coverageCode))
                    }
                    className={isDisabled ? 'opacity-60 cursor-not-allowed' : ''}
                />
            </div>
        );
    };

    return (
        <>
            {loading && <Loader></Loader>}
            <GuestLayout title="Simulador Vida Pleno">
                <div className="pt-16 sm:pt-20 md:pt-12 px-4 md:px-8 lg:px-40">
                    {/* LF-100369 F2 — o título já é o <h1> do GuestLayout; o repetido saiu. */}

                    <form onSubmit={handleSubmit}>
                        {isPublic && (
                            // LF-100257 — o contacto (email/telefone + consentimento)
                            // saiu do formulário: aparece só na caixa «contacte-me»
                            // pós-resultados. Aqui fica só o NIF (opcional).
                            <section className="mb-8 space-y-4">
                                <div className="flex flex-col md:flex-row gap-4">
                                    <div className="flex-1">
                                        <PublicNifInput
                                            value={formData.policyHolderNIF}
                                            onChange={handleInputChange}
                                            isForeign={formData.policyHolderNIFIsForeign}
                                            onForeignChange={(v) => { clearFieldErrors("policyHolderNIF"); setFormData(prev => ({ ...prev, policyHolderNIFIsForeign: v })); }}
                                            errorMessage={fieldErrors.policyHolderNIF}
                                        />
                                    </div>
                                </div>
                            </section>
                        )}
                        {!isPublic && (
                            <section className="inline-flex mb-8">
                                <NifInput
                                    name="policyHolderNIF"
                                    title="NIF do Tomador"
                                    className={`bg-white text-primary p-4`}
                                    value={formData.policyHolderNIF}
                                    onChange={handleInputChange}
                                    isForeign={formData.policyHolderNIFIsForeign}
                                    onForeignChange={(v) => { clearFieldErrors("policyHolderNIF"); setFormData(prev => ({ ...prev, policyHolderNIFIsForeign: v })); }}
                                    errorMessage={fieldErrors.policyHolderNIF}
                                    optional
                                    noUppercase={true}
                                />
                            </section>
                        )}
                        <section className="mb-8">
                            {/* LOW-2: a prop chegava da página e nunca era desenhada. */}
                            <InsuredPeople
                                formData={formData}
                                onChange={handleInsuredPeopleChange}
                                errors={fieldErrors}
                                ageLimits={ageLimits}
                            />
                        </section>
                        <div className="w-full flex flex-col md:flex-row p-4 md:p-8 bg-white rounded-2xl">
                            <div className="w-full md:w-1/2 p-2 md:p-4">
                                <div className="w-full pb-2 text-primary flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                    <div className="pt-2 md:pt-4 pb-2 md:pb-4">
                                        Capital Seguro
                                    </div>
                                    <div className="w-full md:w-2/4 relative">
                                        <span className="absolute right-3 top-2/4 transform -translate-y-2/4 font-bold">
                                            €
                                        </span>
                                        <NumberInput
                                            name="capital"
                                            className={`bg-neutral-100 text-primary p-4 font-semibold placeholder:font-light placeholder:text-primary`}
                                            placeholder="0"
                                            onChange={handleInputChange}
                                            value={formData.capital}
                                            errorMessage={fieldErrors.capital}
                                            errorPositionBottom
                                        ></NumberInput>
                                        {minCapital && (
                                            <small className="text-neutral-600 text-xs mt-1 block">
                                                Mínimo: {new Intl.NumberFormat("pt-PT").format(minCapital)} €
                                            </small>
                                        )}
                                    </div>
                                </div>
                                <div className="w-full mt-4 pb-2 text-primary flex justify-between ">
                                    <PaymentSplittingSelector
                                        name={formData.parcel}
                                        paymentSplittings={paymentSplittings}
                                        onChange={(option) =>
                                            handleChange("parcel", option)
                                        }
                                        errorMessage={fieldErrors.parcel}
                                    />
                                </div>
                            </div>
                            <div className="w-full md:w-1/2 p-2 md:p-4">
                                <div className="w-full pb-2 text-primary flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                    <div className="pt-2 md:pt-4 pb-2 md:pb-4">
                                        Data de Início do Contrato
                                    </div>
                                    <div className="w-full md:w-2/4 relative">
                                        <DateInput
                                            name="date"
                                            className={`bg-neutral-100 text-primary p-4 ${
                                                formData.date !== "" &&
                                                "font-semibold"
                                            }`}
                                            value={formData.date}
                                            onChange={handleInputChange}
                                            min={(() => {
                                                const tomorrow = new Date();
                                                tomorrow.setDate(tomorrow.getDate() + 1);
                                                return tomorrow.toISOString().split('T')[0];
                                            })()}
                                            errorMessage={fieldErrors.date}
                                            errorPositionBottom
                                        ></DateInput>
                                    </div>
                                </div>
                                <div className="w-full mt-4 pb-2 text-primary flex flex-col md:flex-row justify-between items-start md:items-center gap-2 md:gap-0">
                                    <div>Pagamento</div>
                                    <div className="flex flex-wrap gap-2">
                                        {paymentOptions.map((option, index) => {
                                            const isActive =
                                                formData.paymentType ===
                                                option.rv_code;
                                            return (
                                                <ButtonStyle1
                                                    key={index}
                                                    styleDefault={`bg-neutral-100 ${
                                                        isActive
                                                            ? "bg-blue-500 text-white"
                                                            : "text-neutral-800 text-primary"
                                                    }`}
                                                    click={() =>
                                                        handleChange(
                                                            "paymentType",
                                                            option.rv_code
                                                        )
                                                    }
                                                    label={option.name}
                                                    value={option.rv_code}
                                                    active={isActive}
                                                />
                                            );
                                        })}
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div className="w-full flex p-2 pt-8 font-bold text-primary rounded-2xl">
                            <p>Coberturas</p>
                        </div>
                        <div className="w-full mb-12 flex flex-col md:flex-row bg-white rounded-2xl">
                            <div className="p-4 md:p-6 w-full md:w-1/2">
                                <div>
                                    {[
                                        "Morte",
                                        "Invalidez Absoluta e Definitiva",
                                    ].map((item) => {
                                        return (
                                            <CheckBoxItem
                                                key={item}
                                                item={item}
                                            />
                                        );
                                    })}
                                </div>
                                <div className="w-full mt-2 pb-2 text-primary flex flex-col gap-2">
                                    <div 
                                        className="flex items-center cursor-pointer"
                                        onClick={() =>
                                            handleCoveragesChange(
                                                getValueFromCoverage(
                                                    "Invalidez Total e Permanente 60%"
                                                )
                                            )
                                        }
                                    >
                                        <Checkbox
                                            className="bg-neutral-50 p-3 checked:bg-primary cursor-pointer"
                                            onChange={() =>
                                                handleCoveragesChange(
                                                    getValueFromCoverage(
                                                        "Invalidez Total e Permanente 60%"
                                                    )
                                                )
                                            }
                                            checked={isCoverageChecked(
                                                getValueFromCoverage(
                                                    "Invalidez Total e Permanente 60%"
                                                )
                                            )}
                                        />
                                        <span className="p-4 cursor-pointer">60%</span>
                                    </div>
                                    <div 
                                        className="flex items-center cursor-pointer"
                                        onClick={() =>
                                            handleCoveragesChange(
                                                getValueFromCoverage(
                                                    "Invalidez Total e Permanente 65%"
                                                )
                                            )
                                        }
                                    >
                                        <Checkbox
                                            className="bg-neutral-50 p-3 checked:bg-primary cursor-pointer"
                                            onChange={() =>
                                                handleCoveragesChange(
                                                    getValueFromCoverage(
                                                        "Invalidez Total e Permanente 65%"
                                                    )
                                                )
                                            }
                                            checked={isCoverageChecked(
                                                getValueFromCoverage(
                                                    "Invalidez Total e Permanente 65%"
                                                )
                                            )}
                                        />
                                        <span className="p-4 cursor-pointer">
                                            65% Invalidez total e permanente
                                        </span>
                                    </div>
                                </div>

                                <div>
                                    {[
                                        "Morte por Acidente",
                                        "Morte por Acidente de Circulação",
                                    ].map((item) => {
                                        const capital = parseFloat(formData.capital) || 0;
                                        const showMaxWarning = capital > 500000;
                                        return (
                                            <div key={item}>
                                                <CheckBoxItem item={item} />
                                                {showMaxWarning && (item === "Morte por Acidente" || item === "Morte por Acidente de Circulação") && (
                                                    <span className="text-xs text-orange-600 ml-2">
                                                        (Valor máximo aplicado)
                                                    </span>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>

                                <div className="text-primary pb-2 flex flex-col md:flex-row justify-between items-start md:items-center gap-2 md:gap-0">
                                    <CheckBoxItem item="Subsídio Diário por Hospitalização por Acidente" />
                                    <div className="relative w-full md:w-1/3 flex items-center">
                                        <span className="absolute right-3 top-2/4 transform -translate-y-2/4 font-bold">
                                            €
                                        </span>
                                        <NumberInput
                                            name={"risk18value"}
                                            className={`bg-neutral-100 text-primary p-4 font-semibold placeholder:font-light placeholder:text-primary`}
                                            placeholder="0"
                                            onChange={handleInputChange}
                                            value={formData.risk18value}
                                            min={10}
                                            max={50}
                                            errorMessage={fieldErrors.risk18value}
                                            errorPositionBottom
                                        ></NumberInput>
                                    </div>
                                </div>
                                
                                {/* Doenças Graves with percentage selector */}
                                <div className="text-primary pb-2 flex flex-col md:flex-row justify-between items-start md:items-center gap-2 md:gap-0">
                                    <CheckBoxItem item="Doenças Graves e Medicina de Precisão" />
                                    {(formData.risks.includes('52') || formData.risks.includes(52)) && (
                                        <div className="w-full md:w-1/3">
                                            <select
                                                name="risk52Value"
                                                value={formData.risk52Value || ''}
                                                onChange={handleInputChange}
                                                className={cn(fieldClass({ size: "lg" }), "pr-10 w-full")}
                                            >
                                                <option value="">Selecione %</option>
                                                {getValidRisk52Codes().map((code) => {
                                                    const percent = getRisk52PercentageFromCode(code);
                                                    const displayText = percent === 'max' ? 'Máx. (150.000,00€)' : `${percent}%`;
                                                    return (
                                                        <option key={code} value={code}>
                                                            {displayText}
                                                        </option>
                                                    );
                                                })}
                                            </select>
                                            <InputError message={fieldErrors.risk52Value} />
                                        </div>
                                    )}
                                </div>
                            </div>
                            <div className="w-full md:w-1/2 p-4 md:p-6">
                                {[
                                    "Filhos Menores a Cargo",
                                    "Lista de Espera",
                                    "Subsídio de Funeral",
                                    "Médico Online",
                                    "Médico ao Domicílio",
                                    "Aconselhamento Médico Telefónico",
                                ].map((item) => {
                                    const capital = parseFloat(formData.capital) || 0;
                                    const showMaxWarning = item === "Filhos Menores a Cargo" && capital > 100000;
                                    return (
                                        <div key={item}>
                                            <CheckBoxItem item={item} />
                                            {showMaxWarning && (
                                                <span className="text-xs text-orange-600 ml-2 block">
                                                    (Valor máximo aplicado)
                                                </span>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                        {simulationError && (
                            <div className="w-full mb-4 px-2 md:px-0">
                                <div className="rounded-lg border border-red-300 bg-red-50 p-4 text-sm text-red-800">
                                    <p className="font-semibold mb-1">
                                        {simulationError.type === 'minimum_premium'
                                            ? 'Prémio inferior ao mínimo permitido'
                                            : simulationError.type === 'capital_invalid'
                                            ? 'Capital não suportado'
                                            : 'Erro na simulação'}
                                    </p>
                                    <p>{simulationError.message}</p>
                                    {simulationError.type === 'minimum_premium' && (
                                        <p className="mt-2 text-xs text-red-600">
                                            Sugestão: desselecione algumas coberturas opcionais ou aumente o capital segurado.
                                        </p>
                                    )}
                                    {simulationError.type === 'capital_invalid' && (
                                        <p className="mt-2 text-xs text-red-600">
                                            Sugestão: experimente valores como 120.000€, 150.000€ ou 200.000€.
                                        </p>
                                    )}
                                </div>
                            </div>
                        )}
                        {fieldErrorLabels.length > 0 && (
                            // LF-100259 — resumo dos campos assinalados, ao pé do
                            // botão: o campo em falta pode estar fora do ecrã.
                            <div className="w-full mb-4 px-2 md:px-0" role="alert">
                                <InputError
                                    className="text-center"
                                    message={`Verifique os campos assinalados: ${fieldErrorLabels.join(", ")}.`}
                                />
                            </div>
                        )}
                        <div className="w-full pb-8 md:pb-12 flex justify-center">
                            <Button
                                type="submit"
                                className="bg-accent hover:bg-accent-hover text-accent-foreground p-3 md:p-4 text-lg md:text-2xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                            >
                                Simular
                            </Button>
                        </div>
                    </form>
                </div>
                <div ref={resultsRef}>
                {resultsSlot === "loading" && <SimulatorResultSkeleton {...resultsSlotProps} />}
                {/* LF-100369 D14 — a razão do servidor (ex.: recusa da seguradora)
                    no painel, como no Vida Habitação; antes era a genérica. */}
                {resultsSlot === "error" && <SimulatorResultError contact={simulatorFailureContact({ isPublic, consultor, aboutUrl: route("about") })} {...resultsSlotProps} message={simulationError?.message || undefined} />}
                {resultsSlot === "results" && (
                    <div className="mt-8 pb-12">
                        <CapitalAdjustmentNotice adjustment={capitalAdjustment} className="mx-4 md:mx-8 lg:mx-40 mb-4" />
                        <PrintableVPResult
                            formData={formData} 
                            resultData={resultData}
                            paymentOptions={paymentOptions}
                            onPrint={handlePrint}
                            contact={contact}
                            onNewSimulation={() => {
                                setIsResult(false);
                                setResultData(null);
                                // Restore original URL for Google Analytics tracking (public simulator only)
                                if (isPublic) {
                                    pushUrlKeepingPage('/publico/simular/vida-pleno');
                                }
                            }}
                            ref={printRef} 
                        />
                    </div>
                )}
                </div>
            </GuestLayout>
            {contact.enabled && <ContactPreferenceModal {...contact.modalProps} />}
        </>
    );
}
