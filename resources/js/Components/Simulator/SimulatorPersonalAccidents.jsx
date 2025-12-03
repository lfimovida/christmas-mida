import { useRef, useState, useEffect } from "react";
import { Button } from "@headlessui/react";
import GuestLayout from "@/Layouts/GuestLayout";
import NumberInput from "../NumberInput";
import TextInput from "../TextInput";
import { useReactToPrint } from "react-to-print";
import Loader from "../Loader";
import { handleToast } from "@/Components/toast";
import ContactPreferenceModal from "./ContactPreferenceModal";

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
    const [email, setEmail] = useState("");
    const [phone, setPhone] = useState("");
    
    const printRef = useRef(null);

    const handlePrint = useReactToPrint({
        contentRef: printRef,
    });

    // Fetch professions on component mount (only for authenticated users)
    useEffect(() => {
        // Only fetch if not in public mode (public mode doesn't need professions)
        if (!isPublic) {
            fetchProfessions();
        }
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
        setSelectedProfession(profession);
        setQuestions([]);
        setQuestionAnswers({});
        
        if (profession && profession.code) {
            await fetchQuestions(profession.code);
        }
    };

    const fetchQuestions = async (professionCode) => {
        setLoadingQuestions(true);
        try {
            const csrfToken = document
                .querySelector('meta[name="csrf-token"]')
                .getAttribute("content");

            const response = await fetch(
                route("simulate-personal-accidents-questions", { professionId: professionCode }),
                {
                    method: "GET",
                    headers: {
                        "Content-Type": "application/json",
                        "X-CSRF-TOKEN": csrfToken,
                    },
                }
            );

            const result = await response.json();

            if (response.ok && result.success) {
                setQuestions(result.data || []);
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
            if (!email || !phone) {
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
            policyHolderNIF: isPublic ? formData.policyHolderNIF : formData.policyHolderNIF,
            email: isPublic ? email : undefined,
            phone: isPublic ? phone : undefined,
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
                                            onChange={(e) => setFormData(prev => ({ ...prev, policyHolderNIF: e.target.value }))}
                                            maxLength={9}
                                        />
                                    </div>
                                    <div className="flex-1">
                                        <TextInput
                                            name="email"
                                            title="EMAIL"
                                            className={`bg-white text-primary p-4`}
                                            value={email}
                                            onChange={(e) => setEmail(e.target.value)}
                                            type="email"
                                            required
                                        />
                                    </div>
                                    <div className="flex-1">
                                        <TextInput
                                            name="phone"
                                            title="TELEFONE"
                                            className={`bg-white text-primary p-4`}
                                            value={phone}
                                            onChange={(e) => setPhone(e.target.value)}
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
                                <div className="w-full pb-4 uppercase text-primary">
                                    <div className="pt-2 md:pt-4 pb-2 md:pb-4 font-bold">PROFISSÃO</div>
                                    {loadingProfessions ? (
                                        <div className="text-center py-4">A carregar profissões...</div>
                                    ) : (
                                        <div className="grid grid-cols-1 gap-4">
                                            {professions.length === 0 ? (
                                                <div className="text-center py-4 text-gray-500">
                                                    Nenhuma profissão disponível
                                                </div>
                                            ) : (
                                                professions.map((profession) => {
                                                    const professionCode = profession.code || profession.Code;
                                                    const professionName = profession.name || profession.Name;
                                                    const professionRisk = profession.risk || profession.Risk;
                                                    
                                                    return (
                                                        <button
                                                            key={professionCode}
                                                            type="button"
                                                            onClick={() => handleProfessionChange(profession)}
                                                            className={`p-3 md:p-4 text-left rounded-lg border-2 transition-all ${
                                                                selectedProfession?.code === professionCode ||
                                                                selectedProfession?.Code === professionCode
                                                                    ? "border-lf-orange bg-lf-orange bg-opacity-10"
                                                                    : "border-gray-200 hover:border-lf-blue"
                                                            }`}
                                                        >
                                                            <div className="font-semibold text-primary">
                                                                {professionName}
                                                            </div>
                                                            <div className="text-sm text-gray-600 mt-1">
                                                                Código: {professionCode} | Risco: {professionRisk}
                                                            </div>
                                                        </button>
                                                    );
                                                })
                                            )}
                                        </div>
                                    )}
                                </div>
                            </div>
                        </section>

                        {/* Questions Section */}
                        {selectedProfession && (
                            <section className="mb-6 md:mb-8">
                                <div className="w-full p-4 md:p-8 bg-white rounded-3xl">
                                    <div className="w-full pb-4 uppercase text-primary">
                                        <div className="pt-2 md:pt-4 pb-2 md:pb-4 font-bold">QUESTÕES</div>
                                        {loadingQuestions ? (
                                            <div className="text-center py-4">A carregar questões...</div>
                                        ) : questions.length === 0 ? (
                                            <div className="text-center py-4 text-gray-500">
                                                Nenhuma questão disponível para esta profissão
                                            </div>
                                        ) : (
                                            <div className="space-y-6">
                                                {questions.map((question) => {
                                                    const questionNumber =
                                                        question.questionNumber || question.QuestionNumber;
                                                    const questionText =
                                                        question.question || question.Question;
                                                    const questionYes =
                                                        question.questionYes || question.QuestionYes;
                                                    const questionNo =
                                                        question.questionNo || question.QuestionNo;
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
                                                                    className={`px-4 md:px-6 py-2 rounded-lg font-semibold transition-all text-sm md:text-base ${
                                                                        currentAnswer === true
                                                                            ? "bg-lf-orange text-white"
                                                                            : "bg-gray-200 text-primary hover:bg-gray-300"
                                                                    }`}
                                                                >
                                                                    {questionYes || "Sim"}
                                                                </button>
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        handleQuestionAnswer(
                                                                            questionNumber,
                                                                            false
                                                                        )
                                                                    }
                                                                    className={`px-4 md:px-6 py-2 rounded-lg font-semibold transition-all text-sm md:text-base ${
                                                                        currentAnswer === false
                                                                            ? "bg-lf-orange text-white"
                                                                            : "bg-gray-200 text-primary hover:bg-gray-300"
                                                                    }`}
                                                                >
                                                                    {questionNo || "Não"}
                                                                </button>
                                                            </div>
                                                        </div>
                                                    );
                                                })}
                                            </div>
                                        )}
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
                            <h2 className="text-xl md:text-2xl font-bold text-primary mb-4">
                                Resultado da Simulação - Acidentes Pessoais
                            </h2>
                            <div className="text-primary text-sm md:text-base">
                                <pre className="whitespace-pre-wrap overflow-x-auto">
                                    {JSON.stringify(resultData, null, 2)}
                                </pre>
                            </div>
                        </div>
                        <div className="mt-4 pb-8 md:pb-12 text-center px-4">
                            <Button
                                type="button"
                                onClick={handlePrint}
                                className="m-2 md:m-8 bg-accent hover:bg-white hover:text-primary text-white p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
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
                                className="m-2 md:m-8 bg-accent hover:bg-white hover:text-primary text-white p-3 md:p-4 text-base md:text-1xl font-bold px-8 md:pl-12 md:pr-12 rounded-full w-full md:w-auto"
                            >
                                Nova Simulação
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
