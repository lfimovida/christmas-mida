import { useRef, useState, useEffect } from "react";
import { Button } from "@headlessui/react";
import GuestLayout from "@/Layouts/GuestLayout";
import NumberInput from "../NumberInput";
import TextInput from "../TextInput";
import { useReactToPrint } from "react-to-print";
import Loader from "../Loader";
import { handleToast } from "@/Components/toast";
import ContactPreferenceModal from "./ContactPreferenceModal";
import ProfessionAutocomplete from "./ProfessionAutocomplete";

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
        email: "",
        phone: "",
    });

    const handleInputChange = (e) => {
        const { name, value } = e.target;
        setFormData(prev => ({
            ...prev,
            [name]: value
        }));
    };

    const printRef = useRef(null);

    const handlePrint = useReactToPrint({
        contentRef: printRef,
    });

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
            if (!formData.policyHolderNIF || formData.policyHolderNIF.length !== 9) {
                handleToast({
                    type: 'warning',
                    message: 'NIF inválido',
                    description: 'O NIF deve ter exatamente 9 caracteres.'
                });
                return;
            }
        }

        if (!selectedProfession) {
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

        const payload = {
            professionCode: selectedProfession.code,
            professionRisk: selectedProfession.risk,
            quoteQuestions: quoteQuestions,
            policyHolderNIF: formData.policyHolderNIF || undefined,
            email: isPublic ? formData.email : undefined,
            phone: isPublic ? formData.phone : undefined,
        };

        setLoading(true);

        const csrfToken = document
            .querySelector('meta[name="csrf-token"]')
            .getAttribute("content");

        try {
            const routeName = isPublic ? "simulate-personal-accidents-public" : "simulate-personal-accidents";
            const response = await fetch(route(routeName), {
                method: "POST",
                headers: {
                    "Content-Type": "application/json",
                    "X-CSRF-TOKEN": csrfToken,
                },
                body: JSON.stringify(payload),
            });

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
                                        <NumberInput
                                            name="policyHolderNIF"
                                            title="NIF DO TOMADOR"
                                            className={`bg-white text-primary p-4`}
                                            value={formData.policyHolderNIF}
                                            onChange={handleInputChange}
                                            maxLength={9}
                                        />
                                    </div>
                                    <div className="flex-1">
                                        <TextInput
                                            name="email"
                                            title="EMAIL"
                                            className={`bg-white text-primary p-4`}
                                            value={formData.email}
                                            onChange={handleInputChange}
                                            type="email"
                                            required
                                        />
                                    </div>
                                    <div className="flex-1">
                                        <TextInput
                                            name="phone"
                                            title="TELEFONE"
                                            className={`bg-white text-primary p-4`}
                                            value={formData.phone}
                                            onChange={handleInputChange}
                                            type="tel"
                                            required
                                        />
                                    </div>
                                </div>
                            </section>
                        )}
                        {/* Profession Selection */}
                        <section className="mb-6 md:mb-8">
                            <div className="w-full p-4 md:p-8 bg-white rounded-3xl">
                                <ProfessionAutocomplete
                                    options={professions}
                                    value={selectedProfession}
                                    onChange={handleProfessionChange}
                                    title="PROFISSÃO"
                                    placeholder="Selecione ou pesquise uma profissão..."
                                    loading={loadingProfessions}
                                    optional={false}
                                />
                            </div>
                        </section>

                        {/* Questions Section - Only show if there are questions */}
                        {selectedProfession && questions.length > 0 && !loadingQuestions && (
                            <section className="mb-6 md:mb-8">
                                <div className="w-full p-4 md:p-8 bg-white rounded-3xl">
                                    <div className="w-full pb-4 uppercase text-primary">
                                        <div className="pt-2 md:pt-4 pb-2 md:pb-4 font-bold">QUESTÕES</div>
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
                                    <div className="w-full pb-4 uppercase text-primary">
                                        <div className="pt-2 md:pt-4 pb-2 md:pb-4 font-bold">QUESTÕES</div>
                                        <div className="text-center py-4">A carregar questões...</div>
                                    </div>
                                </div>
                            </section>
                        )}

                        <div className="w-full pb-8 md:pb-12 flex justify-center px-4">
                            <Button
                                type="submit"
                                disabled={!selectedProfession || loadingQuestions}
                                className="bg-accent hover:bg-lf-blue text-white p-3 md:p-4 text-lg md:text-2xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto disabled:opacity-50 disabled:cursor-not-allowed"
                            >
                                SIMULAR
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
                            
                            {/* Risk Level Display */}
                            {resultData.risk && (
                                <div className="mb-6">
                                    <div className="flex items-center gap-3 mb-2">
                                        <span className="text-sm md:text-base font-semibold text-primary uppercase">
                                            Nível de Risco:
                                        </span>
                                        <span className={`px-4 py-2 rounded-full font-bold text-white text-sm md:text-base ${
                                            resultData.risk === 'R1' ? 'bg-green-600' :
                                            resultData.risk === 'R2' ? 'bg-yellow-500' :
                                            resultData.risk === 'R3' ? 'bg-orange-500' :
                                            resultData.risk === 'R4' ? 'bg-orange-600' :
                                            resultData.risk === 'R5' ? 'bg-red-600' :
                                            'bg-gray-500'
                                        }`}>
                                            {resultData.risk}
                                        </span>
                                    </div>
                                    <div className="text-sm text-gray-600 mb-4">
                                        {resultData.risk === 'R1' && 'Risco Mínimo - Cobertura completa disponível'}
                                        {resultData.risk === 'R2' && 'Risco Baixo - Cobertura disponível com algumas condições'}
                                        {resultData.risk === 'R3' && 'Risco Médio - Cobertura disponível com condições específicas'}
                                        {resultData.risk === 'R4' && 'Risco Elevado - Cobertura disponível com exclusões'}
                                        {resultData.risk === 'R5' && 'Risco Muito Elevado - Cobertura limitada disponível'}
                                    </div>
                                </div>
                            )}

                            {/* Message Display */}
                            {resultData.message && (
                                <div className="mb-6 p-4 bg-blue-50 border-l-4 border-blue-500 rounded-r-lg">
                                    <p className="text-primary text-sm md:text-base leading-relaxed">
                                        {resultData.message}
                                    </p>
                                </div>
                            )}

                            {/* Additional Information */}
                            {resultData.professionCode && (
                                <div className="mt-6 pt-6 border-t border-gray-200">
                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
                                        {resultData.professionCode && (
                                            <div>
                                                <span className="font-semibold text-primary">Código da Profissão:</span>
                                                <span className="ml-2 text-gray-700">{resultData.professionCode}</span>
                                            </div>
                                        )}
                                        {selectedProfession && (
                                            <div>
                                                <span className="font-semibold text-primary">Profissão:</span>
                                                <span className="ml-2 text-gray-700">{selectedProfession.name || selectedProfession.Name}</span>
                                            </div>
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
