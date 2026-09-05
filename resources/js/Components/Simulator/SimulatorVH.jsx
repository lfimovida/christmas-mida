import { useState, useEffect, useRef } from "react";
import ButtonStyle1 from "@/Components/Simulator/ButtonStyle1";
import TextInput from "@/Components/TextInput";
import NumberInput from "@/Components/NumberInput";
import DateInput from "@/Components/DateInput";
import CheckboxInput from "@/Components/CheckboxInput";
import NifInput from "@/Components/NifInput";
import { validateNIF } from "@/Utils/nifValidation";
import { Button } from "@headlessui/react";
import GuestLayout from "@/Layouts/GuestLayout";
import SimulatorResultSkeleton from "./SimulatorResultSkeleton";
import SimulatorResultError from "./SimulatorResultError";
import { resultsSlotState } from "@/lib/simulatorResultsSlot";
import PaymentSplittingSelector from "./PaymentSplittingSelector";
import Loader from "../Loader";
import { handleToast } from "@/Components/toast";
import ContactPreferenceModal from "./ContactPreferenceModal";
import InfoTip from "@/Components/InfoTip";
import { fetchWithCsrfRetry } from "@/lib/fetchWithCsrfRetry";
import MarketingConsentCheckbox from "@/Components/MarketingConsentCheckbox";


export default function SimulatorVH({ paymentSplittings, coverages, isPublic = false, defaultEuribor = "2.217" }) {
    const [numPessoas, setNumPessoas] = useState(1);
    const [capitalAtualizado, setCapitalAtualizado] = useState(true);
    const [isResult, setIsResult] = useState(false);
    const [resultData, setResultData] = useState(null);
    const [loading, setLoading] = useState(false);
    const [simulationFailed, setSimulationFailed] = useState(false);
    const [paymentSplitting, setPaymentSplitting] = useState("");

    // LF-100176 — results slot (same rule as the health simulator, LF-100172).
    // While the API runs the slot holds a skeleton of the result's size and the
    // page scrolls ONCE to its top; the result then swaps into the same place,
    // so the footer never jumps and nothing scrolls past the results.
    const resultsRef = useRef(null);
    const resultsSlot = resultsSlotState({ loading, failed: simulationFailed, isResult, resultData });
    // Post-Chrome fix (05/09): skeleton and error panel take the result block's
    // own wrapper (`mt-4 md:mt-8`, `lg:px-40`) and heading spacing, so the
    // heading stays at the same pixel across the swap (measured 123 → 160 px
    // before). Keep in sync with the "results" block below.
    const resultsSlotProps = {
        align: "left",
        wrapperClassName: "pt-8 md:pt-16 lg:pt-32 mt-4 md:mt-8 pb-8 md:pb-12 px-4 md:px-8 lg:px-40 bg-gradient-to-br from-lf-blue to-lf-light-blue",
        headingClassName: "mt-4 md:mt-8 pl-2 md:pl-4",
    };
    useEffect(() => {
        if (resultsSlot === "loading" && resultsRef.current) {
            resultsRef.current.scrollIntoView({ behavior: "smooth", block: "start" });
        }
    }, [resultsSlot]);
    const [formData, setFormData] = useState({
        policyHolderNIF: "",
        policyHolderNIFIsForeign: false,
        numPessoas: 1,
        capitalEmDivida: "",
        prazo: "",
        projeccao: "",
        dataInicio: "",
        spread: "",
        euribor: defaultEuribor,
        capitalAtualizado: true,
        parcel: "",
        nome1: "",
        dataNascimento1: "",
        nome2: "",
        dataNascimento2: "",
        risks: [],
        email: "",
        phone: "",
        // Never pre-checked — see MarketingConsentCheckbox.
        marketing_consent: false,
    });

    const handleInputChange = (e) => {
        const { name, value } = e.target;
        setFormData((prev) => ({
            ...prev,
            [name]: value,
        }));
    };

    // Helper function to get payment period label
    const getPaymentPeriodLabel = (paymentCode) => {
        const periodMap = {
            "65": "/anual",
            "77": "/mensal",
            "83": "/semestral",
            "84": "/trimestral"
        };
        return periodMap[paymentCode] || "";
    };

    // Helper function to get splitting factor
    const getSplittingFactor = (paymentCode) => {
        const factorMap = {
            "65": 1,   // Anual
            "77": 12,  // Mensal
            "83": 2,   // Semestral
            "84": 4    // Trimestral
        };
        return factorMap[paymentCode] || 12;
    };

    // Calculate fractioned premium from annual
    const calculateFractionedPremium = (annualPremium, paymentCode) => {
        if (!annualPremium || annualPremium === 0) return 0;
        const factor = getSplittingFactor(paymentCode);
        return parseFloat(annualPremium) / factor;
    };

    // Validate and adjust fracionamento if premium is too low
    const validateAndAdjustFracionamento = (annualPremium, currentPaymentCode, paymentSplittings) => {
        const MINIMUM_PREMIUM = 10.00;
        
        // Order of fracionamentos to try: Mensal (77) → Trimestral (84) → Semestral (83) → Anual (65)
        const fracionamentoOrder = ["77", "84", "83", "65"];
        
        // Find current index
        const currentIndex = fracionamentoOrder.indexOf(String(currentPaymentCode));
        if (currentIndex === -1) {
            // If current code not found, start from beginning
            return { isValid: true, adjustedPaymentCode: currentPaymentCode, adjustedPremium: calculateFractionedPremium(annualPremium, currentPaymentCode), warning: null };
        }
        
        // Check current premium
        const currentPremium = calculateFractionedPremium(annualPremium, currentPaymentCode);
        if (currentPremium >= MINIMUM_PREMIUM) {
            return { isValid: true, adjustedPaymentCode: currentPaymentCode, adjustedPremium: currentPremium, warning: null };
        }
        
        // Try next fracionamentos
        for (let i = currentIndex + 1; i < fracionamentoOrder.length; i++) {
            const nextCode = fracionamentoOrder[i];
            const nextPremium = calculateFractionedPremium(annualPremium, nextCode);
            if (nextPremium >= MINIMUM_PREMIUM) {
                // Find the name of the fracionamento
                const fracionamento = paymentSplittings.find(ps => String(ps.rv_code) === nextCode);
                const fracionamentoName = fracionamento ? fracionamento.name : nextCode;
                
                return {
                    isValid: false,
                    adjustedPaymentCode: nextCode,
                    adjustedPremium: nextPremium,
                    warning: `O valor do prémio fraccionado não pode ser inferior a 10,00 €. O fracionamento foi alterado para ${fracionamentoName}.`
                };
            }
        }
        
        // If no valid fracionamento found, use the last one (Anual) and show warning
        const lastCode = fracionamentoOrder[fracionamentoOrder.length - 1];
        const lastPremium = calculateFractionedPremium(annualPremium, lastCode);
        const fracionamento = paymentSplittings.find(ps => String(ps.rv_code) === lastCode);
        const fracionamentoName = fracionamento ? fracionamento.name : lastCode;
        
        return {
            isValid: false,
            adjustedPaymentCode: lastCode,
            adjustedPremium: lastPremium,
            warning: `O valor do prémio fraccionado não pode ser inferior a 10,00 €. O fracionamento foi alterado para ${fracionamentoName}.`
        };
    };

    // Pre-select mandatory coverages
    useEffect(() => {
        if (coverages && coverages.length > 0) {
            const mandatoryCoverages = coverages
                .filter((item) => item.mandatory)
                .map((item) => item.name);

            setFormData((prev) => ({
                ...prev,
                risks: mandatoryCoverages,
            }));
        }
    }, []);

    return (
        <>
            <GuestLayout title="Simulador Vida Habitação">
                <div className="pt-16 sm:pt-20 md:pt-12 px-4 md:px-8 lg:px-40">
                    <section className="flex justify-center">
                        <div className="w-full flex justify-between items-center">
                            <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                                SIMULADOR VIDA HABITAÇÃO
                            </span>
                        </div>
                    </section>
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
                    <section className="mb-6 md:mb-8">
                        <span className="text-base md:text-xl lg:text-1xl font-bold text-primary flex flex-col md:flex-row items-start md:items-center gap-2 md:gap-4">
                            <span>Selecione o número de pessoas seguras</span>
                            <div className="flex gap-2">
                            <ButtonStyle1
                                click={(ref) => {
                                    setNumPessoas(ref);
                                }}
                                label="1 Pessoa"
                                value={1}
                                active={true}
                            ></ButtonStyle1>
                            <ButtonStyle1
                                click={(ref) => {
                                    setNumPessoas(ref);
                                }}
                                label="2 Pessoas"
                                value={2}
                                active={numPessoas == 2}
                            ></ButtonStyle1>
                            </div>
                        </span>
                    </section>
                    <div className="w-full flex flex-col md:flex-row p-4 md:p-8 mb-6 md:mb-8 bg-white rounded-3xl">
                        <div className="w-full md:w-1/2 p-2 md:p-4">
                            <p className="text-center">
                                <span className="cursor-pointer font-bold bg-primary text-white p-2 md:p-3 px-4 md:pl-8 md:pr-8 rounded-3xl inline-block">
                                    1 Pessoa Segura
                                </span>
                            </p>
                            <div className="flex flex-col space-y-4 bg-primary p-4 mt-8 rounded-3xl">
                                <DateInput
                                    name="dataNascimento1"
                                    title="Data de nascimento da 1º Pessoa Segura"
                                    titleColor="text-white"
                                    className={`!bg-white !text-primary p-4 border-2 border-white`}
                                    value={formData.dataNascimento1}
                                    onChange={handleInputChange}
                                    optional
                                ></DateInput>
                                <TextInput
                                    name="nome1"
                                    title="Nome da 1º Pessoa Segura"
                                    titleColor="text-white"
                                    className={`!bg-white !text-primary p-4 border-2 border-white`}
                                    value={formData.nome1}
                                    onChange={handleInputChange}
                                    optional
                                ></TextInput>
                            </div>
                        </div>
                        <div className="w-full md:w-1/2 p-2 md:p-4">
                            <p className="text-center">
                                <span
                                    className={`cursor-pointer font-bold ${
                                        numPessoas == 2
                                            ? "bg-primary text-white"
                                            : "bg-gray-100 text-gray-400"
                                    } p-2 md:p-3 px-4 md:pl-8 md:pr-8 rounded-3xl inline-block`}
                                >
                                    2 Pessoas Seguras
                                </span>
                            </p>
                            <div
                                className={`${
                                    numPessoas == 2
                                        ? "bg-primary  text-white"
                                        : "bg-gray-100 text-gray-400"
                                } p-4 mt-8 rounded-3xl flex flex-col space-y-4`}
                            >
                                <DateInput
                                    name="dataNascimento2"
                                    title="Data de nascimento da 2º Pessoa Segura"
                                    titleColor={numPessoas == 2 ? "text-white" : "text-gray-300"}
                                    className={`!bg-white !text-primary p-4 uppercase border-2 border-white ${
                                        formData.dataNascimento2 !== "" && "font-semibold"
                                    }`}
                                    value={formData.dataNascimento2}
                                    onChange={handleInputChange}
                                    disabled={numPessoas == 2 ? false : true}
                                    optional
                                ></DateInput>
                                <TextInput
                                    name="nome2"
                                    title="Nome da 2º Pessoa Segura"
                                    titleColor={numPessoas == 2 ? "text-white" : "text-gray-300"}
                                    className={`!bg-white !text-primary p-4 uppercase border-2 border-white font-semibold`}
                                    value={formData.nome2}
                                    onChange={handleInputChange}
                                    disabled={numPessoas == 2 ? false : true}
                                    optional
                                ></TextInput>
                            </div>
                        </div>
                    </div>
                    <div className="w-full flex flex-col md:flex-row p-4 md:p-8 bg-white rounded-3xl">
                        <div className="w-full md:w-1/2 p-2 md:p-4">
                            <div className="w-full pb-2 text-primary flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                <div>Atualização de Capitais</div>
                                <div className="flex gap-2">
                                    {["Sim", "Não"].map((label, index) => {
                                        const isActive =
                                            (label === "Sim" && capitalAtualizado) ||
                                            (label === "Não" && !capitalAtualizado);
                                        return (
                                            <ButtonStyle1
                                                key={label}
                                                styleDefault={`bg-gray-200 ${
                                                    isActive
                                                        ? "bg-lf-blue text-white"
                                                        : "text-gray-400"
                                                }`}
                                                label={label}
                                                value={label === "Sim"}
                                                active={isActive}
                                                click={() => {
                                                    setCapitalAtualizado(label === "Sim");
                                                    setFormData((prev) => ({
                                                        ...prev,
                                                        capitalAtualizado: label === "Sim"
                                                    }));
                                                }}
                                            />
                                        );
                                    })}
                                </div>
                            </div>
                            <div className="w-full mt-4 pb-2 text-primary flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                <div className="pt-2 md:pt-4 pb-2 md:pb-4">Spread</div>
                                <div className="w-full md:w-3/4 relative">
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-bold font-bold">
                                        %
                                    </span>
                                    <NumberInput
                                        name="spread"
                                        className={`bg-gray-200 text-primary font-semibold p-4 placeholder:text-primary placeholder:font-light`}
                                        placeholder="0"
                                        value={formData.spread}
                                        onChange={handleInputChange}
                                        min="0"
                                        max="2.5"
                                        step="0.01"
                                    ></NumberInput>
                                    <small className="text-gray-500 text-xs mt-1 block">Valor entre 0 e 2.5%</small>
                                </div>
                            </div>
                            <div className="w-full pb-2 text-primary flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                <div className="pt-2 md:pt-4 pb-2 md:pb-4">Euribor</div>
                                <div className="w-full md:w-3/4 relative">
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-bold font-bold">
                                        %
                                    </span>
                                    <NumberInput
                                        name="euribor"
                                        className={`bg-gray-200 text-primary p-4 font-semibold placeholder:font-light placeholder:text-primary`}
                                        placeholder="0"
                                        value={formData.euribor}
                                        onChange={handleInputChange}
                                        min="0"
                                        max="5"
                                        step="0.01"
                                    ></NumberInput>
                                    <small className="text-gray-500 text-xs mt-1 block">Valor entre 0 e 5%</small>
                                </div>
                            </div>
                            <div className="w-full pb-2 text-primary flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                <div className="pt-2 md:pt-4 pb-2 md:pb-4">
                                    Capital em Dívida
                                </div>
                                <div className="w-full md:w-2/4 relative">
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-lf-bold font-bold">
                                        €
                                    </span>
                                    <NumberInput
                                        name="capitalEmDivida"
                                        className={`bg-gray-200 text-primary p-4 font-semibold placeholder:font-light placeholder:text-primary`}
                                        placeholder="0"
                                        value={formData.capitalEmDivida}
                                        onChange={handleInputChange}
                                    ></NumberInput>
                                </div>
                            </div>
                        </div>
                        <div className="w-full md:w-1/2 p-2 md:p-4 pt-0">
                            <div className="w-full pb-2 text-primary flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                <div className="pt-2 md:pt-4 pb-2 md:pb-4">
                                    Data de Início do Contrato
                                </div>
                                <div className="w-full md:w-3/4">
                                    <DateInput
                                        name="dataInicio"
                                        className={`text-center bg-gray-200 text-primary p-4 font-semibold placeholder:font-light placeholder:text-primary`}
                                        placeholder="Data de início do contrato"
                                        value={formData.dataInicio}
                                        onChange={handleInputChange}
                                        min={(() => {
                                            const tomorrow = new Date();
                                            tomorrow.setDate(tomorrow.getDate() + 1);
                                            return tomorrow.toISOString().split('T')[0];
                                        })()}
                                    ></DateInput>
                                </div>
                            </div>
                            <div className="w-full pb-2 text-primary flex justify-between mt-4">
                                <PaymentSplittingSelector
                                    paymentSplittings={paymentSplittings}
                                    onChange={(option) =>
                                        setPaymentSplitting(option)
                                    }
                                />
                            </div>
                            <div className="w-full pb-2 text-primary flex flex-col md:flex-row justify-between gap-2 md:gap-0">
                                <div className="pt-2 md:pt-4 pb-2 md:pb-4 flex items-center gap-2">
                                    Prazo{" "}
                                    <span className="text-red-500">*</span>
                                    <InfoTip
                                        size={14}
                                        className="text-primary hover:text-primary-dark transition-colors"
                                        contentClassName="text-sm"
                                    >
                                        <p>Insira o periodo até termo do contrato de crédito habitação</p>
                                    </InfoTip>
                                </div>
                                <div className="w-full md:w-3/4 relative">
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-primary font-semibold">
                                        anos
                                    </span>
                                    <NumberInput
                                        name="prazo"
                                        className={`bg-gray-200 text-primary p-4 font-semibold placeholder:font-light placeholder:text-primary pr-12`}
                                        value={formData.prazo}
                                        onChange={handleInputChange}
                                    ></NumberInput>
                                </div>
                            </div>
                            <div className="w-full pb-2 text-primary flex flex-col md:flex-row justify-between gap-2 md:gap-0 mt-4">
                                <div className="pt-2 md:pt-4 pb-2 md:pb-4 flex items-center gap-2">
                                    Projeção{" "}
                                    <span className="text-red-500">*</span>
                                    <InfoTip
                                        size={14}
                                        className="text-primary hover:text-primary-dark transition-colors"
                                        contentClassName="text-sm"
                                    >
                                        <p>Número de anos do Seguro</p>
                                    </InfoTip>
                                </div>
                                <div className="w-full md:w-3/4 relative">
                                    <span className="absolute right-3 top-2/4 transform -translate-y-2/4 text-primary font-semibold">
                                        anos
                                    </span>
                                    <NumberInput
                                        name="projeccao"
                                        className={`bg-gray-200 text-primary p-4 font-semibold placeholder:font-light placeholder:text-primary pr-12`}
                                        value={formData.projeccao}
                                        onChange={handleInputChange}
                                    ></NumberInput>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div className="w-full flex p-2 pt-8 font-bold text-primary rounded-3xl">
                        <p>Coberturas</p>
                    </div>
                    <div className="w-full flex p-8 bg-white rounded-3xl">
                        <div className="w-full">
                            {coverages.map((item, index) => {
                                const isMandatory = item.mandatory === true;
                                const isChecked = formData.risks.includes(item.name);

                                return (
                                    <div
                                        key={index}
                                        className={`w-full mt-2 pb-2 flex justify-between ${isMandatory ? 'opacity-75' : ''}`}
                                    >
                                        <CheckboxInput
                                            name={isMandatory ? `${item.name} (Obrigatório)` : item.name}
                                            labelTextColor={isMandatory ? "text-gray-500" : "text-primary"}
                                            onChange={() => {
                                                if (isMandatory) return; // Prevent unchecking mandatory

                                                setFormData((prev) => {
                                                    let updatedRisks = [...prev.risks];
                                                    if (isChecked) {
                                                        updatedRisks = updatedRisks.filter(r => r !== item.name);
                                                    } else {
                                                        updatedRisks.push(item.name);
                                                    }
                                                    return {
                                                        ...prev,
                                                        risks: updatedRisks,
                                                    };
                                                });
                                            }}
                                            disabled={isMandatory}
                                            checked={isMandatory || isChecked}
                                            className={isMandatory ? 'opacity-60 cursor-not-allowed' : ''}
                                        />
                                    </div>
                                );
                            })}
                            <div className="w-full mt-4 pb-2 text-accent flex justify-between ">
                                <div>
                                    <span>
                                        Para uma maior proteção aconselhamos que subscreva a
                                        invalidez total e permanente.
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div className="p-4 md:p-10 flex justify-center">
                        {loading && <Loader></Loader>}
                        <Button
                            onClick={async () => {
                                // Validate email and phone for public simulators
                                if (isPublic) {
                                    if (!formData.email || !formData.phone) {
                                        handleToast({
                                            type: 'warning',
                                            message: 'Campos obrigatórios',
                                            description: 'Por favor, preencha o email e telefone.'
                                        });
                                        setIsResult(false);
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
                                if (formData.dataInicio) {
                                    const selectedDate = new Date(formData.dataInicio);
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
                                }

                                // Validate spread (0 to 2.5%)
                                const spreadValue = parseFloat(formData.spread);
                                if (formData.spread && (isNaN(spreadValue) || spreadValue < 0 || spreadValue > 2.5)) {
                                    handleToast({
                                        type: 'warning',
                                        message: 'Spread inválido',
                                        description: 'O valor de Spread deve estar entre 0 e 2.5%.'
                                    });
                                    return;
                                }

                                // Validate euribor (0 to 5%)
                                const euriborValue = parseFloat(formData.euribor);
                                if (formData.euribor && (isNaN(euriborValue) || euriborValue < 0 || euriborValue > 5)) {
                                    handleToast({
                                        type: 'warning',
                                        message: 'Euribor inválido',
                                        description: 'O valor da taxa Euribor deve estar entre 0 e 5%.'
                                    });
                                    return;
                                }

                                // Validate prazo (required)
                                if (!formData.prazo || formData.prazo === "") {
                                    handleToast({
                                        type: 'warning',
                                        message: 'Campo obrigatório',
                                        description: 'Por favor, preencha o campo Prazo.'
                                    });
                                    return;
                                }

                                // Validate projeccao (required)
                                if (!formData.projeccao || formData.projeccao === "") {
                                    handleToast({
                                        type: 'warning',
                                        message: 'Campo obrigatório',
                                        description: 'Por favor, preencha o campo Projeção.'
                                    });
                                    return;
                                }

                                setSimulationFailed(false);
                                setLoading(true);

                                const submitData = {
                                    ...formData,
                                    numPessoas: numPessoas,
                                    capitalAtualizado: capitalAtualizado,
                                    parcel: paymentSplitting,
                                };

                                try {
                                    const routeName = isPublic ? "simulate-vh-public" : "simulate-vh";
                                    const response = await fetchWithCsrfRetry(
                                        route(routeName),
                                        {
                                            method: "POST",
                                            headers: {
                                                "Content-Type": "application/json",
                                            },
                                            body: JSON.stringify(submitData),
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
                                        const errorMessage = result.error || `Error: ${response.statusText}`;
                                        handleToast({
                                            type: 'error',
                                            message: 'Erro na simulação',
                                            description: errorMessage
                                        });
                                        setIsResult(false);
                                        return;
                                    }

                                    // Store result data with simulation_id + public token (LF-100143: the
                                    // contact-preference call authenticates with the token, not the id).
                                    const resultDataWithId = {
                                        ...result.data,
                                        simulation_id: result.simulation_id || null,
                                        simulation_token: result.simulation_token || null
                                    };
                                    
                                    // Validate and adjust fracionamento if needed
                                    const annualPremium = parseFloat(resultDataWithId.premioTotalAnual || 0);
                                    const currentPaymentCode = paymentSplitting || formData.parcel || "";
                                    const validation = validateAndAdjustFracionamento(annualPremium, currentPaymentCode, paymentSplittings);
                                    
                                    // Update payment splitting if adjusted
                                    if (!validation.isValid && validation.adjustedPaymentCode) {
                                        setPaymentSplitting(validation.adjustedPaymentCode);
                                        setFormData(prev => ({
                                            ...prev,
                                            parcel: validation.adjustedPaymentCode
                                        }));
                                        
                                        // Show warning toast
                                        if (validation.warning) {
                                            handleToast({
                                                type: 'warning',
                                                message: 'Fracionamento ajustado',
                                                description: validation.warning
                                            });
                                        }
                                    }
                                    
                                    setResultData(resultDataWithId);
                                    setIsResult(true);
                                    console.log("Form submitted successfully", result);

                                    // Update URL for Google Analytics tracking (public simulator only)
                                    if (isPublic) {
                                        window.history.pushState({}, '', '/simulacao-concluida-vida-habitacao');
                                    }

                                    // Track conversion for public simulator
                                    if (isPublic && typeof window.gtag_report_conversion === 'function') {
                                        window.gtag_report_conversion();
                                    }
                                } catch (error) {
                                    setLoading(false);
                                    setSimulationFailed(true);
                                    console.error("Simulation error:", error);
                                    handleToast({
                                        type: 'error',
                                        message: 'Erro ao enviar simulação',
                                        description: error.message
                                    });
                                }

                                setLoading(false);
                            }}
                            className="bg-accent hover:bg-lf-blue text-white p-3 md:p-4 text-lg md:text-2xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                        >
                            Simular
                        </Button>
                    </div>
                </div>
                <div ref={resultsRef}>
                {resultsSlot === "loading" && <SimulatorResultSkeleton {...resultsSlotProps} />}
                {resultsSlot === "error" && <SimulatorResultError {...resultsSlotProps} />}
                {resultsSlot === "results" && (
                    <div className="pt-8 md:pt-16 lg:pt-32 mt-4 md:mt-8 pb-8 md:pb-12 px-4 md:px-8 lg:px-40 bg-gradient-to-br from-lf-blue to-lf-light-blue">
                        <section className="flex mt-4 md:mt-8 pl-2 md:pl-4 justify-center mb-8">
                            <div className="w-full flex justify-between items-center">
                                <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                                    RESULTADOS DA SIMULAÇÃO
                                </span>
                            </div>
                        </section>

                        <section className="mb-8 md:mb-18 pl-2 md:pl-4">
                            <span className="uppercase text-lg md:text-xl lg:text-1xl text-primary">
                                SEGURO DE VIDA HABITAÇÃO
                            </span>
                        </section>
                        <section className="mt-4 md:mt-8 w-full flex flex-col md:flex-row">
                            <div className="w-full md:w-1/2 p-2 md:pl-0">
                                <div className="p-4 md:p-8 bg-white rounded-3xl text-gray-900">
                                    <p className="text-gray-900">
                                        <b>Nome da 1º Pessoa</b>
                                    </p>
                                    <p className="text-gray-700">
                                        <small>
                                            {formData.nome1 || "Não fornecido"}
                                        </small>
                                    </p>
                                    <p className="text-gray-700">
                                        <small>
                                            {formData.dataNascimento1
                                                ? new Date(formData.dataNascimento1).toLocaleDateString("pt-PT")
                                                : "Data de nascimento não fornecida"}
                                        </small>
                                    </p>
                                    {numPessoas === 2 && (
                                        <>
                                            <br />
                                            <p className="text-gray-900">
                                                <b>Nome da 2º Pessoa</b>
                                            </p>
                                            <p className="text-gray-700">
                                                <small>
                                                    {formData.nome2 || "Não fornecido"}
                                                </small>
                                            </p>
                                            <p className="text-gray-700">
                                                <small>
                                                    {formData.dataNascimento2
                                                        ? new Date(formData.dataNascimento2).toLocaleDateString("pt-PT")
                                                        : "Data de nascimento não fornecida"}
                                                </small>
                                            </p>
                                        </>
                                    )}
                                </div>
                                <div className="p-4 md:p-8 mt-4 md:mt-8 bg-white rounded-3xl text-primary">
                                    <p>
                                        <b>Coberturas</b>
                                    </p>
                                    {formData.risks && formData.risks.length > 0 ? (
                                        formData.risks.map((item, index) => (
                                            <p key={index}>
                                                <small>{item}</small>
                                            </p>
                                        ))
                                    ) : (
                                        <p>
                                            <small>Nenhuma cobertura selecionada</small>
                                        </p>
                                    )}
                                </div>
                            </div>
                            <div className="w-full md:w-1/2 p-2 md:pr-0">
                                <div className="p-4 md:p-8 bg-white rounded-3xl text-primary">
                                    <p>
                                        <b>Data do Início do Contrato</b>
                                    </p>
                                    <p>
                                        <small>
                                            {formData.dataInicio
                                                ? new Date(formData.dataInicio).toLocaleDateString("pt-PT")
                                                : "Não especificada"}
                                        </small>
                                    </p>
                                    <br />
                                    <p>
                                        <b>Prazo do Contrato</b>
                                    </p>
                                    <p>
                                        <small>
                                            {formData.prazo || "Não especificado"}{" "}
                                            {formData.prazo === "1" ? "ano" : "anos"}
                                        </small>
                                    </p>
                                    <br />
                                    <p>
                                        <b>Fracionamento</b>
                                    </p>
                                    <p>
                                        <small>
                                            {(() => {
                                                const paymentCode = paymentSplitting || formData.parcel || "";
                                                // Check if it was adjusted due to minimum premium
                                                const annualPremium = parseFloat(resultData.premioTotalAnual || 0);
                                                const validation = validateAndAdjustFracionamento(annualPremium, paymentCode, paymentSplittings);
                                                const displayPaymentCode = validation.adjustedPaymentCode || paymentCode;
                                                
                                                const fracionamento = paymentSplittings.find(ps => String(ps.rv_code) === String(displayPaymentCode));
                                                return fracionamento ? fracionamento.name : "Não especificado";
                                            })()}
                                        </small>
                                    </p>
                                </div>
                                <div className="mt-8 md:mt-44 text-center md:text-end">
                                    <Button className="bg-accent hover:bg-accent-hover text-white p-3 md:p-4 text-base md:text-1xl font-bold px-6 md:pl-12 md:pr-12 rounded-full w-full md:w-auto">
                                        {(() => {
                                            const annualPremium = parseFloat(resultData.premioTotalAnual || 0);
                                            const paymentCode = paymentSplitting || formData.parcel || "";
                                            
                                            // Validate and get adjusted premium if needed
                                            const validation = validateAndAdjustFracionamento(annualPremium, paymentCode, paymentSplittings);
                                            const displayPaymentCode = validation.adjustedPaymentCode || paymentCode;
                                            const displayPremium = validation.adjustedPremium || calculateFractionedPremium(annualPremium, paymentCode);
                                            const periodLabel = getPaymentPeriodLabel(displayPaymentCode);
                                            
                                            if (annualPremium > 0) {
                                                return `Prémio: ${new Intl.NumberFormat("pt-PT", {
                                                    minimumFractionDigits: 2,
                                                    maximumFractionDigits: 2,
                                                }).format(displayPremium)} €${periodLabel}`;
                                            }
                                            return "N/A";
                                        })()}
                                    </Button>
                                </div>
                            </div>
                        </section>
                        <section className="text-white p-4 mt-4 w-full">
                            {/* Desktop Table Header - Hidden on mobile */}
                            <div className="hidden md:grid mb-4 grid-cols-3 text-center gap-1 font-bold">
                                <div className="bg-accent p-3">Anos</div>
                                <div className="bg-accent p-3">Capital</div>
                                <div className="bg-accent p-3">
                                    Prémio Total Fracionado
                                </div>
                            </div>
                            {resultData.detalheSimulacaoProjectado && resultData.detalheSimulacaoProjectado.length > 0 ? (
                                resultData.detalheSimulacaoProjectado.slice(0, parseInt(formData.prazo) || 10).map((item, index) => {
                                    const paymentCode = paymentSplitting || formData.parcel || "";
                                    const annualPremium = parseFloat(item.premioTotal || 0);
                                    
                                    // Validate and get adjusted premium if needed
                                    const validation = validateAndAdjustFracionamento(annualPremium, paymentCode, paymentSplittings);
                                    const fractionedPremium = validation.adjustedPremium || calculateFractionedPremium(annualPremium, paymentCode);
                                    
                                    return (
                                        <div key={index}>
                                            {/* Mobile Card Layout */}
                                            <div className="md:hidden bg-white rounded-lg p-4 mb-3 text-primary">
                                                <div className="flex justify-between items-center mb-2">
                                                    <span className="font-bold text-sm">Ano:</span>
                                                    <span className="font-semibold">{item.ano}</span>
                                                </div>
                                                <div className="flex justify-between items-center mb-2">
                                                    <span className="font-bold text-sm">Capital:</span>
                                                    <span className="font-semibold">
                                                        {new Intl.NumberFormat("pt-PT", {
                                                            minimumFractionDigits: 2,
                                                            maximumFractionDigits: 2,
                                                        }).format(item.capital)} €
                                                    </span>
                                                </div>
                                                <div className="flex justify-between items-center">
                                                    <span className="font-bold text-sm">Prémio Total Fracionado:</span>
                                                    <span className="font-semibold">
                                                        {new Intl.NumberFormat("pt-PT", {
                                                            minimumFractionDigits: 2,
                                                            maximumFractionDigits: 2,
                                                        }).format(fractionedPremium)} €
                                                    </span>
                                                </div>
                                            </div>
                                            
                                            {/* Desktop Table Row */}
                                            <div className="hidden md:grid mb-1 grid-cols-3 text-center gap-1 font-bold text-primary text-base">
                                                <div className="bg-white p-3">{item.ano}</div>
                                                <div className="bg-white p-3">
                                                    {new Intl.NumberFormat("pt-PT", {
                                                        minimumFractionDigits: 2,
                                                        maximumFractionDigits: 2,
                                                    }).format(item.capital)} €
                                                </div>
                                                <div className="bg-white p-3">
                                                    {new Intl.NumberFormat("pt-PT", {
                                                        minimumFractionDigits: 2,
                                                        maximumFractionDigits: 2,
                                                    }).format(fractionedPremium)} €
                                                </div>
                                            </div>
                                        </div>
                                    );
                                })
                            ) : (
                                <div className="bg-white p-2 md:p-3 text-center font-bold text-primary text-xs md:text-base rounded-lg">
                                    Sem dados disponíveis
                                </div>
                            )}
                        </section>
                        <section className="flex mt-4 md:mt-8 pl-2 md:pl-4 justify-center">
                            <div className="w-full flex justify-between items-center">
                                <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                                    DESCONTOS
                                </span>
                            </div>
                        </section>

                        <section className="mb-8 md:mb-18 pl-2 md:pl-4">
                            <span className="uppercase text-lg md:text-xl lg:text-1xl text-primary">
                                REAL VIDA
                            </span>
                        </section>

                        <section className="text-white p-2 md:p-4 mt-4 w-full">
                            {/* Desktop Table Header - Hidden on mobile */}
                            <div className="hidden md:grid mb-4 grid-cols-3 text-center gap-1 font-bold text-base">
                                <div className="bg-accent p-3">
                                    Opções Disponíveis
                                </div>
                                <div className="bg-accent p-3">
                                    Prémio Total Fracionado
                                </div>
                                <div className="bg-accent p-3">Desconto</div>
                            </div>
                            
                            {/* Discount Row 1 */}
                            <div>
                                {/* Mobile Card Layout */}
                                <div className="md:hidden bg-white rounded-lg p-4 mb-3 text-primary">
                                    <div className="mb-3">
                                        <span className="font-bold text-sm">Opção:</span>
                                        <p className="font-semibold mt-1">
                                            Caso subscreva 3 tipos de produtos
                                            <span className="text-red-400">*</span>
                                        </p>
                                    </div>
                                    <div className="flex justify-between items-center mb-2">
                                        <span className="font-bold text-sm">Prémio Total Fracionado:</span>
                                        <span className="font-semibold">15,37 €</span>
                                    </div>
                                    <div className="flex justify-between items-center">
                                        <span className="font-bold text-sm">Desconto:</span>
                                        <span className="font-semibold">7,50 €</span>
                                    </div>
                                </div>
                                
                                {/* Desktop Table Row */}
                                <div className="hidden md:grid mb-1 grid-cols-3 text-center gap-1 font-bold text-primary text-base">
                                    <div className="bg-white p-3">
                                        Caso subscreva 3 tipos de produtos
                                        <span className="text-red-400">*</span>
                                    </div>
                                    <div className="bg-white p-3">15,37 €</div>
                                    <div className="bg-white p-3">7,50 €</div>
                                </div>
                            </div>
                            
                            {/* Discount Row 2 */}
                            <div>
                                {/* Mobile Card Layout */}
                                <div className="md:hidden bg-white rounded-lg p-4 mb-3 text-primary">
                                    <div className="mb-3">
                                        <span className="font-bold text-sm">Opção:</span>
                                        <p className="font-semibold mt-1">
                                            Caso subscreva 4 tipos de produtos
                                            <span className="text-red-400">*</span>
                                        </p>
                                    </div>
                                    <div className="flex justify-between items-center mb-2">
                                        <span className="font-bold text-sm">Prémio Total Fracionado:</span>
                                        <span className="font-semibold">14,95 €</span>
                                    </div>
                                    <div className="flex justify-between items-center">
                                        <span className="font-bold text-sm">Desconto:</span>
                                        <span className="font-semibold">11,50 €</span>
                                    </div>
                                </div>
                                
                                {/* Desktop Table Row */}
                                <div className="hidden md:grid mb-1 grid-cols-3 text-center gap-1 font-bold text-primary text-base">
                                    <div className="bg-white p-3">
                                        Caso subscreva 4 tipos de produtos
                                        <span className="text-red-400">*</span>
                                    </div>
                                    <div className="bg-white p-3">14,95 €</div>
                                    <div className="bg-white p-3">11,50 €</div>
                                </div>
                            </div>
                        </section>
                        <div className="mt-4 pb-8 md:pb-12 text-center px-4">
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
                                    setIsResult(false);
                                    setResultData(null);
                                    // Restore original URL for Google Analytics tracking (public simulator only)
                                    if (isPublic) {
                                        window.history.pushState({}, '', '/simular/vida-habitacao');
                                    }
                                    window.scrollTo({ top: 0, behavior: 'smooth' });
                                }}
                                className="m-2 md:m-8 bg-accent hover:bg-accent-hover text-white p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                            >
                                Nova Simulação
                            </Button>
                        </div>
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
