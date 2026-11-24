import { useRef, useState, useEffect } from "react";
import { Button } from "@headlessui/react";
import GuestLayout from "@/Layouts/GuestLayout";
import SimulatorResultSkeleton from "./SimulatorResultSkeleton";
import SimulatorResultError from "./SimulatorResultError";
import { resultsSlotState, contactPromptToken } from "@/lib/simulatorResultsSlot";
import NumberInput from "../NumberInput";
import DateInput from "../DateInput";
import PublicNifInput from "@/Components/Simulator/PublicNifInput";
import { validateNIF } from "@/Utils/nifValidation";
import SelectInput from "../SelectInput";
import { useReactToPrint } from "react-to-print";
import { handleToast } from "@/Components/toast";
import ContactPreferenceModal, { useContactPreference, ContactRequestButton } from "./ContactPreferenceModal";
import ProfessionAutocomplete from "./ProfessionAutocomplete";
import InfoTip from "@/Components/InfoTip";
import { fetchWithCsrfRetry } from "@/lib/fetchWithCsrfRetry";
import { simulatorFailureContact } from "@/lib/simulatorFailureContact";
import { withHoneypot } from "@/lib/publicHoneypot";
import { pushUrlKeepingPage } from "@/lib/historyGuard";

// `ageLimits` ({ min, max }) comes from SimulateController (ProductLimits) —
// the same bounds the server enforces before calling Real Vida (LF-1153).
export default function SimulatorPersonalAccidents({ isPublic = false, ageLimits = null, consultor = null }) {
    const [isResult, setIsResult] = useState(false);
    const [resultData, setResultData] = useState(null);
    const [loading, setLoading] = useState(false);
    const [simulationFailed, setSimulationFailed] = useState(false);
    // LF-1153 — the server's pt-PT reason (a 422: age outside the product's
    // limits, or a field the insurer refused) stays on the page inside the
    // results-slot panel; the toast alone disappears before it is read.
    const [simulationErrorMessage, setSimulationErrorMessage] = useState(null);
    const [loadingProfessions, setLoadingProfessions] = useState(false);
    const [loadingQuestions, setLoadingQuestions] = useState(false);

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
    // Post-Chrome fix (05/09): the result here is a white card with a small h2
    // and four columns, not the blue «RESULTADOS DA SIMULAÇÃO» block — the
    // skeleton mirrors it (variant "card", same h2 text, 4 shapes) so the swap
    // is a content swap, not a theme swap. No full-page Loader overlay while
    // the slot is loading: the skeleton IS the loading indicator.
    const resultsSlotProps = { variant: "card", cards: 4, title: "Resultado da Simulação - Acidentes Pessoais" };
    // Skeleton and error panel get the SAME props (same footprint); the
    // skeleton ignores `message`, the error panel shows it (LF-1153).
    const slotProps = { ...resultsSlotProps, message: simulationErrorMessage || undefined };
    useEffect(() => {
        if (resultsSlot === "loading" && resultsRef.current) {
            resultsRef.current.scrollIntoView({ behavior: "smooth", block: "start" });
        }
    }, [resultsSlot]);

    const [professions, setProfessions] = useState([]);
    const [selectedProfession, setSelectedProfession] = useState(null);
    const [questions, setQuestions] = useState([]);
    const [questionAnswers, setQuestionAnswers] = useState({});
    const [formData, setFormData] = useState({
        policyHolderNIF: "",
        policyHolderNIFIsForeign: false,
        email: "",
        phone: "",
        // Never pre-checked — see MarketingConsentCheckbox.
        marketing_consent: false,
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
            const response = await window.axios.get(route("simulate-personal-accidents-professions"));

            const result = response.data;

            if (result.success) {
                setProfessions(result.data || []);
            } else {
                console.error("Failed to fetch professions:", result.error);
                handleToast({
                    type: 'error',
                    message: 'Erro ao carregar profissões',
                    description: result.error || "Erro desconhecido"
                });
            }
        } catch (error) {
            console.error("Error fetching professions:", error?.message, error?.response?.status);
            handleToast({
                type: 'error',
                message: 'Erro ao carregar profissões',
                description: error.response?.data?.error || error.message || 'Tente novamente dentro de instantes.'
            });
        } finally {
            setLoadingProfessions(false);
        }
    };

    const handleProfessionChange = async (profession) => {
        setSelectedProfession(profession);
        setQuestions([]);
        setQuestionAnswers({});

        if (profession) {
            const professionCode = profession.code || profession.Code;
            if (professionCode) {
                await fetchQuestions(professionCode);
            } else {
                console.warn("No profession code found in profession object");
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
            const url = route("simulate-personal-accidents-questions", { professionId: professionCode });

            const response = await window.axios.get(url);

            const result = response.data;

            if (result.success) {
                const questionsData = result.data || [];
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
            console.error("Error fetching questions:", error?.message, error?.response?.status);
            handleToast({
                type: 'error',
                message: 'Erro ao carregar questões',
                description: error.response?.data?.error || error.message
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

        // LF-100257 — o quote público corre sem contacto; email/telefone/
        // consentimento chegam depois, na caixa «contacte-me» (update-contact).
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
            marketing_consent: isPublic ? formData.marketing_consent : undefined,
        };

        setSimulationErrorMessage(null);
        setSimulationFailed(false);
        setLoading(true);

        try {
            const routeName = isPublic ? "simulate-personal-accidents-public" : "simulate-personal-accidents";
            const response = await fetchWithCsrfRetry(
                route(routeName, consultor ? { consultor: consultor.slug } : {}), // LF-100313
                {
                    method: "POST",
                    headers: {
                        "Content-Type": "application/json",
                    },
                    body: JSON.stringify(withHoneypot(payload, isPublic)),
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
                // LF-1153 — `error` is always a pt-PT sentence now (422: ours or the
                // insurer's, translated; otherwise the generic "seguradora indisponível").
                const errorMessage = result.error || 'Não foi possível obter a simulação. Tente novamente dentro de instantes.';
                setSimulationErrorMessage(errorMessage);
                handleToast({
                    type: 'error',
                    message: response.status === 422 ? 'Verifique os dados' : 'Erro na simulação',
                    description: errorMessage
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

            // Update URL for Google Analytics tracking (public simulator only)
            if (isPublic) {
                pushUrlKeepingPage('/simulacao-concluida-acidentes-pessoais');
            }

            // Track conversion for public simulator
            if (isPublic && typeof window.gtag_report_conversion === 'function') {
                window.gtag_report_conversion();
            }
        } catch (error) {
            setLoading(false);
            setSimulationFailed(true);
            console.error("Simulation error:", error?.message, error?.response?.status);
            setSimulationErrorMessage('Não foi possível contactar a seguradora. Verifique a sua ligação e tente novamente.');
            handleToast({
                type: 'error',
                message: 'Erro ao enviar simulação',
                description: 'Não foi possível contactar a seguradora. Tente novamente.'
            });
        }

        setLoading(false);
    };

    return (
        <>
            <GuestLayout title="Simulador Acidentes Pessoais">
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
                                            onForeignChange={(v) => setFormData(prev => ({ ...prev, policyHolderNIFIsForeign: v }))}
                                        />
                                    </div>
                                </div>
                            </section>
                        )}
                        {/* Required Fields Section */}
                        <section className="mb-6 md:mb-8">
                            <div className="w-full p-4 md:p-8 bg-white rounded-2xl">
                                <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                                    <div>
                                        <DateInput
                                            name="birthday"
                                            title="Data de Nascimento"
                                            className={`bg-neutral-100 text-primary p-4 ${
                                                formData.birthday !== "" && "font-semibold"
                                            }`}
                                            value={formData.birthday}
                                            onChange={handleInputChange}
                                            max={new Date().toISOString().split('T')[0]}
                                            required
                                            noUppercase={true}
                                        />
                                        {ageLimits && (
                                            <small className="text-neutral-600 text-xs mt-1 block">
                                                Idade entre {ageLimits.min} e {ageLimits.max} anos
                                            </small>
                                        )}
                                    </div>
                                    <div>
                                        <SelectInput
                                            name="payment"
                                            title="Tipo de Pagamento"
                                            value={formData.payment}
                                            onChange={handleInputChange}
                                            className="bg-neutral-100 text-primary p-4 font-semibold"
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
                                            className="bg-neutral-100 text-primary p-4 font-semibold"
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
                                <div className="w-full p-4 md:p-8 bg-white rounded-2xl">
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
                                <div className="w-full p-4 md:p-8 bg-white rounded-2xl">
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
                                                        className="p-3 md:p-4 border border-neutral-100 rounded-lg"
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
                                                                        ? "bg-primary text-white border-primary shadow-sm"
                                                                        : "bg-white text-primary border-neutral-200 hover:border-primary hover:bg-neutral-50"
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
                                                                        ? "bg-primary text-white border-primary shadow-sm"
                                                                        : "bg-white text-primary border-neutral-200 hover:border-primary hover:bg-neutral-50"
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
                                <div className="w-full p-4 md:p-8 bg-white rounded-2xl">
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
                                className="bg-accent hover:bg-accent-hover text-accent-foreground p-3 md:p-4 text-lg md:text-2xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto disabled:opacity-50 disabled:cursor-not-allowed"
                            >
                                Simular
                            </Button>
                        </div>
                    </form>
                </div>
                <div ref={resultsRef}>
                {resultsSlot === "loading" && <SimulatorResultSkeleton {...slotProps} />}
                {resultsSlot === "error" && <SimulatorResultError contact={simulatorFailureContact({ isPublic, consultor, aboutUrl: route("about") })} {...slotProps} />}
                {resultsSlot === "results" && (
                    <div className="mt-4 md:mt-8 pb-8 md:pb-12 px-4 md:px-8 lg:px-40">
                        <div ref={printRef} className="p-4 md:p-8 bg-white rounded-2xl">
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
                                                    className="border-2 border-neutral-100 rounded-lg p-4 hover:border-primary transition-colors"
                                                >
                                                    {/* Plan Name (S, M, L, XL) */}
                                                    <div className="text-center mb-4">
                                                        <h4 className="text-2xl md:text-3xl font-bold text-primary mb-2">
                                                            {plan.name}
                                                        </h4>
                                                        <div className="text-3xl md:text-4xl font-bold text-accent-ink">
                                                            {formatCurrency(plan.value)}
                                                            {paymentPeriodLabel && <span className="text-lg md:text-xl">{paymentPeriodLabel}</span>}
                                                        </div>
                                                        <div className="text-sm text-neutral-700 mt-1">Prémio Base</div>
                                                    </div>

                                                    {/* Optional Guarantees */}
                                                    {plan.options && plan.options.length > 0 && (
                                                        <div className="mt-4 pt-4 border-t border-neutral-100">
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
                                                                                <span className="text-neutral-800 font-semibold flex-1">
                                                                                    {option.name}
                                                                                </span>
                                                                                <span className="font-semibold text-primary ml-2">
                                                                                    {formatCurrency(option.value)}
                                                                                    {paymentPeriodLabel && <span className="text-xs">{paymentPeriodLabel}</span>}
                                                                                </span>
                                                                            </div>
                                                                            
                                                                            {/* Detailed Information */}
                                                                            {guaranteeDetails && guaranteeDetails.details && (
                                                                                <div className="ml-2 pl-2 border-l-2 border-neutral-200 space-y-1.5">
                                                                                    {guaranteeDetails.details.map((detail, detailIndex) => (
                                                                                        <div key={detailIndex} className="flex items-start gap-2 text-xs text-neutral-700">
                                                                                            <span className="font-medium">{detail.label}:</span>
                                                                                            <span className="flex-1">
                                                                                                {detail.value}
                                                                                                {detail.hasTooltip && (
                                                                                                    <InfoTip className="ml-1.5 text-primary hover:text-primary-dark transition-colors inline-flex items-center">
                                                                                                        A garantia do risco encontra-se limitada em cada uma das opções de subscrição, a 50% dos respectivos capitais seguros de Morte ou Invalidez Permanente.
                                                                                                    </InfoTip>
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
                                <div className="mt-6 pt-6 border-t border-neutral-100">
                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
                                        {selectedProfession && (
                                            <>
                                                <div>
                                                    <span className="font-semibold text-primary">Profissão:</span>
                                                    <span className="ml-2 text-neutral-800">
                                                        {selectedProfession.name || selectedProfession.Name}
                                                    </span>
                                                </div>
                                                <div>
                                                    <span className="font-semibold text-primary">Código da Profissão:</span>
                                                    <span className="ml-2 text-neutral-800">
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
                            {/* LF-100328 — em MAIÚSCULAS como os vizinhos deste
                                simulador («IMPRIMIR SIMULAÇÃO», «NOVA SIMULAÇÃO»),
                                que as escrevem no próprio texto; nos outros três
                                simuladores os vizinhos estão em «Título». */}
                            <ContactRequestButton contact={contact} className="uppercase" />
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
                                        pushUrlKeepingPage('/publico/simular/acidentes-pessoais');
                                    }
                                    window.scrollTo({ top: 0, behavior: 'smooth' });
                                }}
                                className="m-2 md:m-8 bg-accent hover:bg-accent-hover text-accent-foreground p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                            >
                                NOVA SIMULAÇÃO
                            </Button>
                        </div>
                    </div>
                )}
                </div>
            </GuestLayout>
            {contact.enabled && <ContactPreferenceModal {...contact.modalProps} />}
        </>
    );
}
