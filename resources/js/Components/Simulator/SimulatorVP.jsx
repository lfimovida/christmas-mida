import { useRef, useState, useEffect } from "react";
import ButtonStyle1 from "@/Components/Simulator/ButtonStyle1";
import Checkbox from "@/Components/Checkbox";
import { Button } from "@headlessui/react";
import GuestLayout from "@/Layouts/GuestLayout";
import SimulatorResultSkeleton from "./SimulatorResultSkeleton";
import SimulatorResultError from "./SimulatorResultError";
import { resultsSlotState } from "@/lib/simulatorResultsSlot";
import DateInput from "../DateInput";
import PaymentSplittingSelector from "./PaymentSplittingSelector";
import InsuredPeople from "./InsuredPeople";
import NumberInput from "../NumberInput";
import TextInput from "../TextInput";
import CheckboxInput from "../CheckboxInput";
import NifInput from "../NifInput";
import { validateNIF } from "@/Utils/nifValidation";
import { useReactToPrint } from "react-to-print";
import Loader from "../Loader";
import PrintableVPResult from "./PrintableVPResult";
import { handleToast } from "@/Components/toast";
import ContactPreferenceModal from "./ContactPreferenceModal";
import { fetchWithCsrfRetry } from "@/lib/fetchWithCsrfRetry";
import MarketingConsentCheckbox from "@/Components/MarketingConsentCheckbox";

export default function SimulatorVP({
    paymentSplittings,
    coverages,
    paymentOptions,
    isPublic = false,
}) {
    const [isResult, setIsResult] = useState(false);
    const [resultData, setResultData] = useState(null);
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

    // LF-100176 — results slot (same rule as the health simulator, LF-100172).
    // While the API runs the slot holds a skeleton of the result's size and the
    // page scrolls ONCE to its top; the result then swaps into the same place,
    // so the footer never jumps and nothing scrolls past the results.
    const resultsRef = useRef(null);
    const resultsSlot = resultsSlotState({ loading, failed: simulationFailed, isResult, resultData });
    // Post-Chrome fix (05/09): skeleton and error panel take the result block's
    // own spacing — the `mt-8 pb-12` wrapper (pb as mb here: PrintableVPResult
    // has no bottom padding, the gradient ends where the content ends) plus
    // PrintableVPResult's `pt-8 md:pt-16 lg:pt-32 px-4 md:px-8 lg:px-40` — so
    // the heading stays at the same pixel across the swap (123 → 128 before).
    const resultsSlotProps = {
        align: "left",
        wrapperClassName: "mt-8 mb-12 pt-8 md:pt-16 lg:pt-32 px-4 md:px-8 lg:px-40 bg-gradient-to-br from-lf-blue to-lf-light-blue",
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
        setFormData((prevData) => ({
            ...prevData,
            [name]: value,
        }));
    };

    const handleInputChange = (e) => {
        const { name, value } = e.target;

        setFormData((prevData) => ({
            ...prevData,
            [name]: value,
        }));
    };

    const handleInsuredPeopleChange = (updatedData) => {
        setFormData(updatedData);
    };

    const handleSubmit = async (e) => {
        e.preventDefault();
        setSimulationError(null);

        // Validate required fields
        if (!formData.birthDay1Insurance) {
            handleToast({
                type: 'warning',
                message: 'Campo obrigatório',
                description: 'Por favor, preencha a data de nascimento do 1º titular.'
            });
            return;
        }
        
        if (formData.numberOfInsurances === 2 && !formData.birthDay2Insurance) {
            handleToast({
                type: 'warning',
                message: 'Campo obrigatório',
                description: 'Por favor, preencha a data de nascimento do 2º titular.'
            });
            return;
        }
        
        if (!formData.capital || formData.capital === '') {
            handleToast({
                type: 'warning',
                message: 'Campo obrigatório',
                description: 'Por favor, preencha o Capital Seguro.'
            });
            return;
        }
        
        if (!formData.parcel || formData.parcel === '') {
            handleToast({
                type: 'warning',
                message: 'Campo obrigatório',
                description: 'Por favor, selecione o Fraccionamento.'
            });
            return;
        }
        
        if (!formData.date || formData.date === '') {
            handleToast({
                type: 'warning',
                message: 'Campo obrigatório',
                description: 'Por favor, preencha a Data de Início do Contrato.'
            });
            return;
        }
        
        // Validate email and phone for public simulators
        if (isPublic) {
            if (!formData.email || !formData.phone) {
                handleToast({
                    type: 'warning',
                    message: 'Campos obrigatórios',
                    description: 'Por favor, preencha o email e telefone.'
                });
                return;
            }
        }
        
        // Validate NIF format if provided - optional field
        const nifError = validateNIF(formData.policyHolderNIF, formData.policyHolderNIFIsForeign, true);
        if (nifError) {
            handleToast({
                type: 'warning',
                message: 'NIF inválido',
                description: nifError
            });
            return;
        }
        
        // Validate contract start date must be tomorrow or later
        const selectedDate = new Date(formData.date);
        const tomorrow = new Date();
        tomorrow.setDate(tomorrow.getDate() + 1);
        tomorrow.setHours(0, 0, 0, 0);
        selectedDate.setHours(0, 0, 0, 0);
        
        if (selectedDate < tomorrow) {
            handleToast({
                type: 'warning',
                message: 'Data inválida',
                description: 'A data de início do contrato deve ser amanhã ou uma data futura.'
            });
            return;
        }
        
        // Validate risk18value if risk 18 is selected (must be between 10-50 euros)
        if (formData.risks.includes('18') || formData.risks.includes(18)) {
            const risk18value = parseFloat(formData.risk18value);
            if (isNaN(risk18value) || risk18value < 10 || risk18value > 50) {
                handleToast({
                    type: 'warning',
                    message: 'Valor inválido',
                    description: 'O valor do Subsídio Diário por Hospitalização por Acidente deve estar entre 10 e 50 euros.'
                });
                return;
            }
        }
        
        // Validate risk52Value if risk 52 is selected
        // API expects codes 1-6, not percentage values
        if (formData.risks.includes('52') || formData.risks.includes(52)) {
            if (!formData.risk52Value) {
                handleToast({
                    type: 'warning',
                    message: 'Percentagem obrigatória',
                    description: 'Deve selecionar a percentagem do Capital Seguro para Doenças Graves.'
                });
                return;
            }
            const validCodes = getValidRisk52Codes();
            const risk52Code = parseInt(formData.risk52Value);
            if (!validCodes.includes(risk52Code)) {
                handleToast({
                    type: 'warning',
                    message: 'Percentagem inválida',
                    description: 'A percentagem selecionada não é válida para o capital indicado.'
                });
                return;
            }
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
                route(routeName),
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                    },
                    body: JSON.stringify(updatedFormData)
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

            if (!response.ok || !result.success) {
                setLoading(false);
                setSimulationFailed(true);
                const errorType = result.error_type || null;
                const errorMessage = result.error || `Erro: ${response.statusText}`;
                // Show inline error for specific cases so the user sees actionable guidance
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
            setResultData(resultDataWithId);
            setIsResult(true);
            console.log("Form submitted successfully", result);

            // Update URL for Google Analytics tracking (public simulator only)
            if (isPublic) {
                window.history.pushState({}, '', '/simulacao-concluida-vida-pleno');
            }

            // Track conversion for public simulator
            if (isPublic && typeof window.gtag_report_conversion === 'function') {
                window.gtag_report_conversion();
            }
        } catch (error) {
            setLoading(false);
            setSimulationFailed(true);
            console.error("Simulation error:", error);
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
                    labelTextColor={isDisabled ? "text-gray-500" : "text-primary"}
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
                    <section className="flex justify-center">
                        <div className="w-full flex justify-between items-center">
                            <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                                SIMULADOR VIDA PLENO
                            </span>
                        </div>
                    </section>

                    <form onSubmit={handleSubmit}>
                        {isPublic && (
                            <section className="mb-8 space-y-4">
                                <div className="flex flex-col md:flex-row gap-4">
                                    <div className="flex-1">
                                        <NifInput
                                            name="policyHolderNIF"
                                            title="NIF do Tomador"
                                            className={`bg-white text-primary p-4`}
                                            value={formData.policyHolderNIF}
                                            onChange={handleInputChange}
                                            isForeign={formData.policyHolderNIFIsForeign}
                                            onForeignChange={(v) => setFormData(prev => ({ ...prev, policyHolderNIFIsForeign: v }))}
                                            optional
                                            noUppercase={true}
                                        />
                                    </div>
                                    <div className="flex-1">
                                        <TextInput
                                            name="email"
                                            title="Email"
                                            className={`bg-white text-primary p-4`}
                                            value={formData.email}
                                            onChange={handleInputChange}
                                            type="email"
                                            required
                                            noUppercase={true}
                                        />
                                    </div>
                                    <div className="flex-1">
                                        <TextInput
                                            name="phone"
                                            title="Telefone"
                                            className={`bg-white text-primary p-4`}
                                            value={formData.phone}
                                            onChange={handleInputChange}
                                            type="tel"
                                            required
                                            noUppercase={true}
                                        />
                                    </div>
                                </div>
                                <MarketingConsentCheckbox
                                    checked={formData.marketing_consent}
                                    onChange={(value) => setFormData(prev => ({ ...prev, marketing_consent: value }))}
                                />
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
                                    onForeignChange={(v) => setFormData(prev => ({ ...prev, policyHolderNIFIsForeign: v }))}
                                    optional
                                    noUppercase={true}
                                />
                            </section>
                        )}
                        <section className="mb-8">
                            <InsuredPeople
                                formData={formData}
                                onChange={handleInsuredPeopleChange}
                            />
                        </section>
                        <div className="w-full flex flex-col md:flex-row p-4 md:p-8 bg-white rounded-3xl">
                            <div className="w-full md:w-1/2 p-2 md:p-4">
                                <div className="w-full pb-2 text-primary flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                    <div className="pt-2 md:pt-4 pb-2 md:pb-4">
                                        Capital Seguro
                                    </div>
                                    <div className="w-full md:w-2/4 relative">
                                        <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-bold font-bold">
                                            €
                                        </span>
                                        <NumberInput
                                            name="capital"
                                            className={`bg-gray-200 text-primary p-4 font-semibold placeholder:font-light placeholder:text-primary`}
                                            placeholder="0"
                                            onChange={handleInputChange}
                                            value={formData.capital}
                                        ></NumberInput>
                                    </div>
                                </div>
                                <div className="w-full pb-2 text-primary flex justify-between ">
                                    <PaymentSplittingSelector
                                        name={formData.parcel}
                                        paymentSplittings={paymentSplittings}
                                        onChange={(option) =>
                                            handleChange("parcel", option)
                                        }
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
                                            className={`bg-gray-200 text-primary p-4 ${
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
                                                    styleDefault={`bg-gray-200 ${
                                                        isActive
                                                            ? "bg-blue-500 text-white"
                                                            : "text-gray-700 text-primary"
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
                        <div className="w-full flex p-2 pt-8 font-bold text-primary rounded-3xl">
                            <p>Coberturas</p>
                        </div>
                        <div className="w-full mb-12 flex flex-col md:flex-row bg-white rounded-3xl">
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
                                            className="bg-gray-100 p-3 checked:bg-primary cursor-pointer"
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
                                            className="bg-gray-100 p-3 checked:bg-primary cursor-pointer"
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
                                        <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-bold font-bold">
                                            €
                                        </span>
                                        <NumberInput
                                            name={"risk18value"}
                                            className={`bg-gray-200 text-primary p-4 font-semibold placeholder:font-light placeholder:text-primary`}
                                            placeholder="0"
                                            onChange={handleInputChange}
                                            value={formData.risk18value}
                                            min={10}
                                            max={50}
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
                                                className="bg-gray-200 text-primary p-4 font-semibold w-full rounded-lg"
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
                        <div className="w-full pb-8 md:pb-12 flex justify-center">
                            <Button
                                type="submit"
                                className="bg-accent hover:bg-lf-blue text-white p-3 md:p-4 text-lg md:text-2xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                            >
                                Simular
                            </Button>
                        </div>
                    </form>
                </div>
                <div ref={resultsRef}>
                {resultsSlot === "loading" && <SimulatorResultSkeleton {...resultsSlotProps} />}
                {resultsSlot === "error" && <SimulatorResultError {...resultsSlotProps} />}
                {resultsSlot === "results" && (
                    <div className="mt-8 pb-12">
                        <PrintableVPResult 
                            formData={formData} 
                            resultData={resultData}
                            paymentOptions={paymentOptions}
                            onPrint={handlePrint}
                            onNewSimulation={() => {
                                setIsResult(false);
                                setResultData(null);
                                // Restore original URL for Google Analytics tracking (public simulator only)
                                if (isPublic) {
                                    window.history.pushState({}, '', '/simular/vida-pleno');
                                }
                            }}
                            ref={printRef} 
                        />
                    </div>
                )}
                </div>
            </GuestLayout>
            {isResult && resultData && resultData.simulation_token && isPublic && (
                <ContactPreferenceModal simulationToken={resultData.simulation_token} />
            )}
        </>
    );
}
