import { useState, useEffect, useRef } from "react";
import ButtonStyle1 from "@/Components/Simulator/ButtonStyle1";
import TextInput from "@/Components/TextInput";
import NumberInput from "@/Components/NumberInput";
import DateInput from "@/Components/DateInput";
import CheckboxInput from "@/Components/CheckboxInput";
import NifInput from "@/Components/NifInput";
import PublicNifInput from "@/Components/Simulator/PublicNifInput";
import { validateNIF } from "@/Utils/nifValidation";
import { Button } from "@headlessui/react";
import GuestLayout from "@/Layouts/GuestLayout";
import SimulatorResultSkeleton from "./SimulatorResultSkeleton";
import SimulatorResultError from "./SimulatorResultError";
import { resultsSlotState, contactPromptToken } from "@/lib/simulatorResultsSlot";
import PaymentSplittingSelector from "./PaymentSplittingSelector";
import Loader from "../Loader";
import { handleToast } from "@/Components/toast";
import ContactPreferenceModal, { useContactPreference } from "./ContactPreferenceModal";
import InfoTip from "@/Components/InfoTip";
import { fetchWithCsrfRetry } from "@/lib/fetchWithCsrfRetry";
import { lifePeriodLabel, lifeFractionedPremium, lifeAdjustFractionation } from "@/lib/lifePremium";
import { useReactToPrint } from "react-to-print";
import PrintableVHResult from "./PrintableVHResult";

export default function SimulatorVH({ paymentSplittings, coverages, isPublic = false, defaultEuribor = "2.217", consultor = null }) {
    const [numPessoas, setNumPessoas] = useState(1);
    const [capitalAtualizado, setCapitalAtualizado] = useState(true);
    const [isResult, setIsResult] = useState(false);
    const [resultData, setResultData] = useState(null);
    const [loading, setLoading] = useState(false);
    const [simulationFailed, setSimulationFailed] = useState(false);
    // LF-1153 — the server's pt-PT reason stays on the page (results-slot
    // panel), not only in the toast. LF-1154 — the insurer's capital differs
    // from the requested one: shown above the result.
    const [simulationErrorMessage, setSimulationErrorMessage] = useState(null);
    const [capitalAdjustment, setCapitalAdjustment] = useState(null);
    const [paymentSplitting, setPaymentSplitting] = useState("");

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
    // own wrapper (`mt-4 md:mt-8`, `lg:px-40`) and heading spacing, so the
    // heading stays at the same pixel across the swap (measured 123 → 160 px
    // before). Keep in sync with the "results" block below.
    const resultsSlotProps = {
        align: "left",
        wrapperClassName: "pt-8 md:pt-16 lg:pt-32 mt-4 md:mt-8 pb-8 md:pb-12 px-4 md:px-8 lg:px-40 bg-gradient-to-br from-lf-blue to-lf-light-blue",
        headingClassName: "mt-4 md:mt-8 pl-2 md:pl-4",
    };
    // Skeleton and error panel get the SAME props (same footprint); the
    // skeleton ignores `message`, the error panel shows it (LF-1153).
    const slotProps = { ...resultsSlotProps, message: simulationErrorMessage || undefined };
    useEffect(() => {
        if (resultsSlot === "loading" && resultsRef.current) {
            resultsRef.current.scrollIntoView({ behavior: "smooth", block: "start" });
        }
    }, [resultsSlot]);

    // LF-285 — imprime SÓ o bloco de resultados (PrintableVHResult), como o
    // Vida Pleno; `window.print()` levava a página inteira para o papel.
    const printRef = useRef(null);
    const handlePrint = useReactToPrint({
        contentRef: printRef,
    });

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

    // Fracionamento (LF-1145): lógica pura em @/lib/lifePremium.js, testada
    // com os números reais da API. Estes nomes mantêm o resto do componente igual.
    const getPaymentPeriodLabel = lifePeriodLabel;
    const calculateFractionedPremium = lifeFractionedPremium;
    const validateAndAdjustFracionamento = lifeAdjustFractionation;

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
                                        onForeignChange={(v) => setFormData(prev => ({ ...prev, policyHolderNIFIsForeign: v }))}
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
                                            : "bg-gray-100 text-neutral-600"
                                    } p-2 md:p-3 px-4 md:pl-8 md:pr-8 rounded-3xl inline-block`}
                                >
                                    2 Pessoas Seguras
                                </span>
                            </p>
                            <div
                                className={`${
                                    numPessoas == 2
                                        ? "bg-primary  text-white"
                                        : "bg-gray-100 text-neutral-600"
                                } p-4 mt-8 rounded-3xl flex flex-col space-y-4`}
                            >
                                <DateInput
                                    name="dataNascimento2"
                                    title="Data de nascimento da 2º Pessoa Segura"
                                    titleColor={numPessoas == 2 ? "text-white" : "text-neutral-600"}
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
                                    titleColor={numPessoas == 2 ? "text-white" : "text-neutral-600"}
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
                                                        : "text-neutral-600"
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
                            <div className="w-full mt-4 pb-2 text-accent-ink flex justify-between ">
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
                                // LF-100257 — o quote público corre sem contacto;
                                // email/telefone/consentimento chegam depois, na
                                // caixa «contacte-me» (update-contact).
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

                                setSimulationErrorMessage(null);
                                setCapitalAdjustment(null);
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
                                        route(routeName, consultor ? { consultor: consultor.slug } : {}), // LF-100313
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
                                        // LF-1153 — `error` is always a pt-PT sentence now.
                                        const errorMessage = result.error || 'Não foi possível obter a simulação.';
                                        handleToast({
                                            type: 'error',
                                            message: response.status === 422 || response.status === 400 ? 'Verifique os dados' : 'Erro na simulação',
                                            description: errorMessage
                                        });
                                        setSimulationErrorMessage(errorMessage);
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
                                    
                                    setCapitalAdjustment(result.capital_adjustment || null);
                                    setResultData(resultDataWithId);
                                    setIsResult(true);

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
                                    console.error("Simulation error:", error?.message);
                                    handleToast({
                                        type: 'error',
                                        message: 'Erro ao enviar simulação',
                                        description: 'Não foi possível contactar a seguradora. Tente novamente.'
                                    });
                                    setSimulationErrorMessage('Não foi possível contactar a seguradora. Verifique a sua ligação e tente novamente.');
                                }

                                setLoading(false);
                            }}
                            className="bg-accent hover:bg-lf-blue text-accent-foreground p-3 md:p-4 text-lg md:text-2xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                        >
                            Simular
                        </Button>
                    </div>
                </div>
                <div ref={resultsRef}>
                {resultsSlot === "loading" && <SimulatorResultSkeleton {...slotProps} />}
                {resultsSlot === "error" && <SimulatorResultError {...slotProps} />}
                {resultsSlot === "results" && (
                    <PrintableVHResult
                        ref={printRef}
                        formData={formData}
                        resultData={resultData}
                        paymentSplittings={paymentSplittings}
                        numPessoas={numPessoas}
                        paymentCode={paymentSplitting || formData.parcel || ""}
                        capitalAdjustment={capitalAdjustment}
                        onPrint={handlePrint}
                        contact={contact}
                        onNewSimulation={() => {
                            setIsResult(false);
                            setResultData(null);
                            // Restore original URL for Google Analytics tracking (public simulator only)
                            if (isPublic) {
                                window.history.pushState({}, '', '/publico/simular/vida-habitacao');
                            }
                        }}
                    />
                )}
                </div>
            </GuestLayout>
            {contact.enabled && <ContactPreferenceModal {...contact.modalProps} />}
        </>
    );
}
