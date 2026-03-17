import { useRef, useState, useEffect } from "react";
import { Button } from "@headlessui/react";
import GuestLayout from "@/Layouts/GuestLayout";
import NumberInput from "../NumberInput";
import TextInput from "../TextInput";
import DateInput from "../DateInput";
import NifInput from "../NifInput";
import { validateNIF } from "@/Utils/nifValidation";
import SelectInput from "../SelectInput";
import { useReactToPrint } from "react-to-print";
import Loader from "../Loader";
import { handleToast } from "@/Components/toast";
import ContactPreferenceModal from "./ContactPreferenceModal";
import ProfessionAutocomplete from "./ProfessionAutocomplete";
import { Tooltip, TooltipTrigger, TooltipContent, TooltipProvider } from "../ui/tooltip";
import { FaInfoCircle } from "react-icons/fa";
import { fetchWithCsrfRetry } from "@/lib/fetchWithCsrfRetry";

export default function SimulatorPersonalAccidents({ isPublic = false }) {
    const [isResult, setIsResult] = useState(false);
    const [resultData, setResultData] = useState(null);
    const [loading, setLoading] = useState(false);
    const [loadingProfessions, setLoadingProfessions] = useState(false);
    const [loadingQuestions, setLoadingQuestions] = useState(false);

    const [professions, setProfessions] = useState([]);
    const [selectedProfession, setSelectedProfession] = useState(null);
    const [questions, setQuestions] = useState([]);
    const [questionAnswers, setQuestionAnswers] = useState({});
    const [formData, setFormData] = useState({
        policyHolderNIF: "",
        policyHolderNIFIsForeign: false,
        email: "",
        phone: "",
        birthday: "",
        payment: "",
        version: "",
    });

    const handleInputChange = (e) => {
        const { name, value } = e.target;
        setFormData(prev => ({
            ...prev,
            [name]: value
        }));
        
        // Clear profession when version changes to "29" (Extra Profissional)
        if (name === "version" && value === "29") {
            setSelectedProfession(null);
            setQuestions([]);
            setQuestionAnswers({});
        }
    };

    const printRef = useRef(null);

    const handlePrint = useReactToPrint({
        contentRef: printRef,
    });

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

    // Helper function to get plan-specific repatriation value
    const getRepatriationValue = (planName) => {
        const repatriationMap = {
            "S": "1.750€",
            "M": "2.500€",
            "L": "5.000€",
            "XL": "10.000€"
        };
        return repatriationMap[planName] || "";
    };

    // Helper function to get guarantee details
    const getGuaranteeDetails = (optionName, planName) => {
        const optionNameLower = optionName?.toLowerCase() || "";
        
        // Check for Garantia Complementar Internacional
        if (optionNameLower.includes("internacional") || optionNameLower.includes("complementar internacional")) {
            return {
                category: "Internacional",
                details: [
                    { label: "Despesas de Repatriamento", value: getRepatriationValue(planName) },
                    { label: "Assistência no Estrangeiro", value: "Incluído" },
                    { label: "Doença Súbita no Estrangeiro", value: "Incluído" }
                ]
            };
        }
        
        // Check for Garantia Complementar Integral
        if (optionNameLower.includes("integral") || optionNameLower.includes("complementar integral")) {
            return {
                category: "Integral",
                details: [
                    { label: "Desportos Radicais", value: "Incluído", hasTooltip: true },
                    { label: "Utilização de Veículos Motorizados de Duas Rodas", value: "Incluído" }
                ]
            };
        }
        
        // If we can't categorize, return null
        return null;
    };

    // Fetch professions on component mount (both public and authenticated users need professions)
    useEffect(() => {
        fetchProfessions();
    }, [isPublic]);

    const fetchProfessions = async () => {
        setLoadingProfessions(true);
        try {
            const csrfToken = document
                .querySelector('meta[name="csrf-token"]')
                .getAttribute("content");

            const response = await fetch(route("simulate-personal-accidents-professions"), {
                method: "GET",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-TOKEN": csrfToken,
                },
            });

            // Handle 401 errors silently (user might not be fully authenticated yet)
            if (response.status === 401) {
                console.warn("Not authenticated yet, skipping professions fetch");
                setLoadingProfessions(false);
                return;
            }

            const result = await response.json();

            if (response.ok && result.success) {
                setProfessions(result.data || []);
            } else {
                console.error("Failed to fetch professions:", result.error);
                // Only show error if it's not a 401 (authentication issue)
                if (response.status !== 401) {
                    handleToast({
                        type: 'error',
                        message: 'Erro ao carregar profissões',
                        description: result.error || "Erro desconhecido"
                    });
                }
            }
        } catch (error) {
            console.error("Error fetching professions:", error);
            // Don't show error toast for network/auth errors during login
            if (!error.message.includes('401') && !error.message.includes('Unauthorized')) {
                handleToast({
                    type: 'error',
                    message: 'Erro ao carregar profissões',
                    description: error.message
                });
            }
        } finally {
            setLoadingProfessions(false);
        }
    };

    const handleProfessionChange = async (profession) => {
        console.log("Profession selected:", profession);
        setSelectedProfession(profession);
        setQuestions([]);
        setQuestionAnswers({});

        if (profession) {
            const professionCode = profession.code || profession.Code;
            console.log("Extracted profession code:", professionCode);
            if (professionCode) {
                await fetchQuestions(professionCode);
            } else {
                console.warn("No profession code found in profession object:", profession);
            }
        }
    };

    const fetchQuestions = async (professionCode) => {
        if (!professionCode) {
            console.warn("No profession code provided to fetchQuestions");
            return;
        }

        setLoadingQuestions(true);
        try {
            const csrfToken = document
                .querySelector('meta[name="csrf-token"]')
                .getAttribute("content");

            const url = route("simulate-personal-accidents-questions", { professionId: professionCode });
            console.log("Fetching questions for profession:", professionCode, "URL:", url);

            const response = await fetch(url, {
                method: "GET",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-TOKEN": csrfToken,
                },
            });

            const result = await response.json();
            console.log("Questions response:", result);

            if (response.ok && result.success) {
                const questionsData = result.data || [];
                console.log("Questions received:", questionsData.length, "questions");
                setQuestions(questionsData);
                
                // Note: Empty array is valid - some professions may not have questions
                // According to documentation, only Risk 5 (R5) professions always have questions
            } else {
                console.error("Failed to fetch questions:", result.error);
                handleToast({
                    type: 'error',
                    message: 'Erro ao carregar questões',
                    description: result.error || "Erro desconhecido"
                });
            }
        } catch (error) {
            console.error("Error fetching questions:", error);
            handleToast({
                type: 'error',
                message: 'Erro ao carregar questões',
                description: error.message
            });
        } finally {
            setLoadingQuestions(false);
        }
    };

    const handleQuestionAnswer = (questionNumber, answer) => {
        setQuestionAnswers((prev) => ({
            ...prev,
            [questionNumber]: answer,
        }));
    };

    const handleSubmit = async (e) => {
        e.preventDefault();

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

        // Validate required fields
        if (!formData.birthday) {
            handleToast({
                type: 'warning',
                message: 'Campo obrigatório',
                description: 'Por favor, preencha a data de nascimento.'
            });
            return;
        }

        if (!formData.payment) {
            handleToast({
                type: 'warning',
                message: 'Campo obrigatório',
                description: 'Por favor, selecione o tipo de pagamento.'
            });
            return;
        }

        if (!formData.version) {
            handleToast({
                type: 'warning',
                message: 'Campo obrigatório',
                description: 'Por favor, selecione a versão do seguro.'
            });
            return;
        }

        // Only require profession when version is not "29" (Extra Profissional)
        if (formData.version !== "29" && !selectedProfession) {
            handleToast({
                type: 'warning',
                message: 'Selecione uma profissão',
                description: 'Por favor, selecione uma profissão antes de continuar.'
            });
            return;
        }

        // Build quoteQuestions array from questionAnswers
        const quoteQuestions = questions.map((question) => ({
            questionNumber: question.questionNumber || question.QuestionNumber,
            answer: questionAnswers[question.questionNumber || question.QuestionNumber] ?? false,
        }));

        // Convert birthday to ISO 8601 format
        const birthdayISO = new Date(formData.birthday).toISOString();

        const payload = {
            birthday: birthdayISO,
            payment: parseInt(formData.payment),
            version: parseInt(formData.version),
            professionCode: selectedProfession?.code,
            professionRisk: selectedProfession?.risk,
            quoteQuestions: quoteQuestions,
            policyHolderNIF: formData.policyHolderNIF || undefined,
            email: isPublic ? formData.email : undefined,
            phone: isPublic ? formData.phone : undefined,
        };

        setLoading(true);

        try {
            const routeName = isPublic ? "simulate-personal-accidents-public" : "simulate-personal-accidents";
            const response = await fetchWithCsrfRetry(
                route(routeName),
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                    },
                    body: JSON.stringify(payload),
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
                const errorMessage = result.error || `Error: ${response.statusText}`;
                handleToast({
                    type: 'error',
                    message: 'Erro na simulação',
                    description: errorMessage
                });
                return;
            }

            // Store result data with simulation_id
            const resultDataWithId = {
                ...result.data,
                simulation_id: result.simulation_id || null
            };
            setResultData(resultDataWithId);
            setIsResult(true);
            console.log("Form submitted successfully", result);

            // Update URL for Google Analytics tracking (public simulator only)
            if (isPublic) {
                window.history.pushState({}, '', '/simulacao-concluida-acidentes-pessoais');
            }

            // Track conversion for public simulator
            if (isPublic && typeof window.gtag_report_conversion === 'function') {
                window.gtag_report_conversion();
            }

            // Scroll to results
            setTimeout(() => {
                window.scrollTo({ top: document.body.scrollHeight, behavior: "smooth" });
            }, 100);
        } catch (error) {
            setLoading(false);
            console.error("Simulation error:", error);
            handleToast({
                type: 'error',
                message: 'Erro ao enviar simulação',
                description: error.message
            });
        }

        setLoading(false);
    };

    return (
        <>
            {loading && <Loader></Loader>}
            <GuestLayout title="Simulador Acidentes Pessoais">
                <div className="pt-16 sm:pt-20 md:pt-12 px-4 md:px-8 lg:px-40">
                    <section className="flex justify-center">
                        <div className="w-full flex justify-between items-center">
                            <span className="uppercase font-black text-2xl md:text-4xl lg:text-5xl text-primary">
                                SIMULADOR ACIDENTES PESSOAIS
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
                            </section>
                        )}
                        {/* Required Fields Section */}
                        <section className="mb-6 md:mb-8">
                            <div className="w-full p-4 md:p-8 bg-white rounded-3xl">
                                <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                                    <div>
                                        <DateInput
                                            name="birthday"
                                            title="Data de Nascimento"
                                            className={`bg-gray-200 text-primary p-4 ${
                                                formData.birthday !== "" && "font-semibold"
                                            }`}
                                            value={formData.birthday}
                                            onChange={handleInputChange}
                                            max={new Date().toISOString().split('T')[0]}
                                            required
                                            noUppercase={true}
                                        />
                                    </div>
                                    <div>
                                        <SelectInput
                                            name="payment"
                                            title="Tipo de Pagamento"
                                            value={formData.payment}
                                            onChange={handleInputChange}
                                            className="bg-gray-200 text-primary p-4 font-semibold"
                                            required
                                            noUppercase={true}
                                        >
                                            <option value="">Selecione...</option>
                                            <option value="65">Anual</option>
                                            <option value="77">Mensal</option>
                                            <option value="83">Semestral</option>
                                            <option value="84">Trimestral</option>
                                        </SelectInput>
                                    </div>
                                    <div>
                                        <SelectInput
                                            name="version"
                                            title="Versão"
                                            value={formData.version}
                                            onChange={handleInputChange}
                                            className="bg-gray-200 text-primary p-4 font-semibold"
                                            required
                                            noUppercase={true}
                                        >
                                            <option value="">Selecione...</option>
                                            <option value="30">Profissional e Extra Profissional</option>
                                            <option value="29">Extra Profissional</option>
                                        </SelectInput>
                                    </div>
                                </div>
                            </div>
                        </section>
                        {/* Profession Selection - Only show when version is not "29" (Extra Profissional) */}
                        {formData.version !== "29" && (
                            <section className="mb-6 md:mb-8">
                                <div className="w-full p-4 md:p-8 bg-white rounded-3xl">
                                    <ProfessionAutocomplete
                                        options={professions}
                                        value={selectedProfession}
                                        onChange={handleProfessionChange}
                                        title="Profissão"
                                        placeholder="Selecione ou pesquise uma profissão..."
                                        loading={loadingProfessions}
                                        optional={false}
                                    />
                                </div>
                            </section>
                        )}

                        {/* Questions Section - Only show if there are questions */}
                        {selectedProfession && questions.length > 0 && !loadingQuestions && (
                            <section className="mb-6 md:mb-8">
                                <div className="w-full p-4 md:p-8 bg-white rounded-3xl">
                                    <div className="w-full pb-4 text-primary">
                                        <div className="pt-2 md:pt-4 pb-2 md:pb-4 font-bold">Questões</div>
                                        <div className="space-y-6">
                                            {questions.map((question) => {
                                                const questionNumber =
                                                    question.questionNumber || question.QuestionNumber;
                                                const questionText =
                                                    question.question || question.Question;
                                                const currentAnswer = questionAnswers[questionNumber];

                                                return (
                                                    <div
                                                        key={questionNumber}
                                                        className="p-3 md:p-4 border border-gray-200 rounded-lg"
                                                    >
                                                        <div className="font-semibold text-primary mb-2 md:mb-3 text-sm md:text-base">
                                                            {questionNumber}: {questionText}
                                                        </div>
                                                        <div className="flex flex-col sm:flex-row gap-2 md:gap-4">
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    handleQuestionAnswer(
                                                                        questionNumber,
                                                                        true
                                                                    )
                                                                }
                                                                className={`px-4 md:px-6 py-2 rounded-lg font-semibold transition-all text-sm md:text-base border-2 ${
                                                                    currentAnswer === true
                                                                        ? "bg-primary text-white border-primary shadow-md"
                                                                        : "bg-white text-primary border-gray-300 hover:border-primary hover:bg-gray-50"
                                                                }`}
                                                            >
                                                                Sim
                                                            </button>
                                                            <button
                                                                type="button"
                                                                onClick={() =>
                                                                    handleQuestionAnswer(
                                                                        questionNumber,
                                                                        false
                                                                    )
                                                                }
                                                                className={`px-4 md:px-6 py-2 rounded-lg font-semibold transition-all text-sm md:text-base border-2 ${
                                                                    currentAnswer === false
                                                                        ? "bg-primary text-white border-primary shadow-md"
                                                                        : "bg-white text-primary border-gray-300 hover:border-primary hover:bg-gray-50"
                                                                }`}
                                                            >
                                                                Não
                                                            </button>
                                                        </div>
                                                    </div>
                                                );
                                            })}
                                        </div>
                                    </div>
                                </div>
                            </section>
                        )}

                        {/* Loading indicator for questions */}
                        {selectedProfession && loadingQuestions && (
                            <section className="mb-6 md:mb-8">
                                <div className="w-full p-4 md:p-8 bg-white rounded-3xl">
                                    <div className="w-full pb-4 text-primary">
                                        <div className="pt-2 md:pt-4 pb-2 md:pb-4 font-bold">Questões</div>
                                        <div className="text-center py-4">A carregar questões...</div>
                                    </div>
                                </div>
                            </section>
                        )}

                        <div className="w-full pb-8 md:pb-12 flex justify-center px-4">
                            <Button
                                type="submit"
                                disabled={(formData.version !== "29" && !selectedProfession) || !formData.birthday || !formData.payment || !formData.version || loadingQuestions}
                                className="bg-accent hover:bg-lf-blue text-white p-3 md:p-4 text-lg md:text-2xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto disabled:opacity-50 disabled:cursor-not-allowed"
                            >
                                Simular
                            </Button>
                        </div>
                    </form>
                </div>
                {isResult && resultData && (
                    <div className="mt-4 md:mt-8 pb-8 md:pb-12 px-4 md:px-8 lg:px-40">
                        <div ref={printRef} className="p-4 md:p-8 bg-white rounded-3xl">
                            <h2 className="text-xl md:text-2xl font-bold text-primary mb-6">
                                Resultado da Simulação - Acidentes Pessoais
                            </h2>
                            
                            {/* Message Display */}
                            {resultData.message && (
                                <div className="mb-6 p-4 bg-blue-50 border-l-4 border-blue-500 rounded-r-lg">
                                    <p className="text-primary text-sm md:text-base leading-relaxed">
                                        {resultData.message}
                                    </p>
                                </div>
                            )}

                            {/* Results Display - Plan Sizes */}
                            {resultData.results && resultData.results.length > 0 && (
                                <div className="space-y-6">
                                    <h3 className="text-lg md:text-xl font-bold text-primary mb-4">
                                        Planos Disponíveis
                                    </h3>
                                    <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                                        {resultData.results.map((plan, index) => {
                                            const formatCurrency = (value) => {
                                                return new Intl.NumberFormat("pt-PT", {
                                                    style: "currency",
                                                    currency: "EUR",
                                                    minimumFractionDigits: 2,
                                                    maximumFractionDigits: 2,
                                                }).format(value);
                                            };

                                            const paymentPeriodLabel = getPaymentPeriodLabel(formData.payment);

                                            return (
                                                <div
                                                    key={index}
                                                    className="border-2 border-gray-200 rounded-lg p-4 hover:border-primary transition-colors"
                                                >
                                                    {/* Plan Name (S, M, L, XL) */}
                                                    <div className="text-center mb-4">
                                                        <h4 className="text-2xl md:text-3xl font-bold text-primary mb-2">
                                                            {plan.name}
                                                        </h4>
                                                        <div className="text-3xl md:text-4xl font-bold text-accent">
                                                            {formatCurrency(plan.value)}
                                                            {paymentPeriodLabel && <span className="text-lg md:text-xl">{paymentPeriodLabel}</span>}
                                                        </div>
                                                        <div className="text-sm text-gray-600 mt-1">Prémio Base</div>
                                                    </div>

                                                    {/* Optional Guarantees */}
                                                    {plan.options && plan.options.length > 0 && (
                                                        <div className="mt-4 pt-4 border-t border-gray-200">
                                                            <div className="text-xs md:text-sm font-semibold text-primary mb-3">
                                                                Garantias Complementares:
                                                            </div>
                                                            <div className="space-y-4">
                                                                {plan.options.map((option, optIndex) => {
                                                                    const guaranteeDetails = getGuaranteeDetails(option.name, plan.name);
                                                                    
                                                                    return (
                                                                        <div key={optIndex} className="space-y-2">
                                                                            {/* Option Name and Price */}
                                                                            <div className="flex justify-between items-center text-sm">
                                                                                <span className="text-gray-700 font-semibold flex-1">
                                                                                    {option.name}
                                                                                </span>
                                                                                <span className="font-semibold text-primary ml-2">
                                                                                    {formatCurrency(option.value)}
                                                                                    {paymentPeriodLabel && <span className="text-xs">{paymentPeriodLabel}</span>}
                                                                                </span>
                                                                            </div>
                                                                            
                                                                            {/* Detailed Information */}
                                                                            {guaranteeDetails && guaranteeDetails.details && (
                                                                                <div className="ml-2 pl-2 border-l-2 border-gray-300 space-y-1.5">
                                                                                    {guaranteeDetails.details.map((detail, detailIndex) => (
                                                                                        <div key={detailIndex} className="flex items-start gap-2 text-xs text-gray-600">
                                                                                            <span className="font-medium">{detail.label}:</span>
                                                                                            <span className="flex-1">
                                                                                                {detail.value}
                                                                                                {detail.hasTooltip && (
                                                                                                    <TooltipProvider>
                                                                                                        <Tooltip>
                                                                                                            <TooltipTrigger asChild>
                                                                                                                <button
                                                                                                                    type="button"
                                                                                                                    className="ml-1.5 text-primary hover:text-primary-dark transition-colors inline-flex items-center"
                                                                                                                    onClick={(e) => e.preventDefault()}
                                                                                                                >
                                                                                                                    <FaInfoCircle size={12} />
                                                                                                                </button>
                                                                                                            </TooltipTrigger>
                                                                                                            <TooltipContent className="max-w-xs">
                                                                                                                <p className="text-xs">
                                                                                                                    A garantia do risco encontra-se limitada em cada uma das opções de subscrição, a 50% dos respectivos capitais seguros de Morte ou Invalidez Permanente.
                                                                                                                </p>
                                                                                                            </TooltipContent>
                                                                                                        </Tooltip>
                                                                                                    </TooltipProvider>
                                                                                                )}
                                                                                            </span>
                                                                                        </div>
                                                                                    ))}
                                                                                </div>
                                                                            )}
                                                                        </div>
                                                                    );
                                                                })}
                                                            </div>
                                                        </div>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                </div>
                            )}

                            {/* Additional Information */}
                            {selectedProfession && (
                                <div className="mt-6 pt-6 border-t border-gray-200">
                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
                                        {selectedProfession && (
                                            <>
                                                <div>
                                                    <span className="font-semibold text-primary">Profissão:</span>
                                                    <span className="ml-2 text-gray-700">
                                                        {selectedProfession.name || selectedProfession.Name}
                                                    </span>
                                                </div>
                                                <div>
                                                    <span className="font-semibold text-primary">Código da Profissão:</span>
                                                    <span className="ml-2 text-gray-700">
                                                        {selectedProfession.code || selectedProfession.Code}
                                                    </span>
                                                </div>
                                            </>
                                        )}
                                    </div>
                                </div>
                            )}
                        </div>
                        <div className="mt-4 pb-8 md:pb-12 text-center px-4">
                            <Button
                                type="button"
                                onClick={handlePrint}
                                className="m-2 md:m-8 bg-primary hover:bg-primary-hover text-white p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                                >
                                IMPRIMIR SIMULAÇÃO
                            </Button>
                            <Button
                                type="button"
                                onClick={() => {
                                    setIsResult(false);
                                    setResultData(null);
                                    // Restore original URL for Google Analytics tracking (public simulator only)
                                    if (isPublic) {
                                        window.history.pushState({}, '', '/simular/acidentes-pessoais');
                                    }
                                    window.scrollTo({ top: 0, behavior: 'smooth' });
                                }}
                                className="m-2 md:m-8 bg-accent hover:bg-accent-hover text-white p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                            >
                                NOVA SIMULAÇÃO
                            </Button>
                        </div>
                    </div>
                )}
            </GuestLayout>
            {isResult && resultData && resultData.simulation_id && isPublic && (
                <ContactPreferenceModal simulationId={resultData.simulation_id} />
            )}
        </>
    );
}
