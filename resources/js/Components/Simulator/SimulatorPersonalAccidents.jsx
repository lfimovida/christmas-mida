import { useRef, useState, useEffect } from "react";
import { Button } from "@headlessui/react";
import GuestLayout from "@/Layouts/GuestLayout";
import NumberInput from "../NumberInput";
import { useReactToPrint } from "react-to-print";
import Loader from "../Loader";

export default function SimulatorPersonalAccidents() {
    const [isResult, setIsResult] = useState(false);
    const [resultData, setResultData] = useState(null);
    const [loading, setLoading] = useState(false);
    const [loadingProfessions, setLoadingProfessions] = useState(false);
    const [loadingQuestions, setLoadingQuestions] = useState(false);
    
    const [professions, setProfessions] = useState([]);
    const [selectedProfession, setSelectedProfession] = useState(null);
    const [questions, setQuestions] = useState([]);
    const [questionAnswers, setQuestionAnswers] = useState({});
    
    const printRef = useRef(null);

    const handlePrint = useReactToPrint({
        contentRef: printRef,
    });

    // Fetch professions on component mount
    useEffect(() => {
        fetchProfessions();
    }, []);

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

            const result = await response.json();

            if (response.ok && result.success) {
                setProfessions(result.data || []);
            } else {
                console.error("Failed to fetch professions:", result.error);
                alert("Erro ao carregar profissões: " + (result.error || "Erro desconhecido"));
            }
        } catch (error) {
            console.error("Error fetching professions:", error);
            alert("Erro ao carregar profissões: " + error.message);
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
                alert("Erro ao carregar questões: " + (result.error || "Erro desconhecido"));
            }
        } catch (error) {
            console.error("Error fetching questions:", error);
            alert("Erro ao carregar questões: " + error.message);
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
        
        if (!selectedProfession) {
            alert("Por favor, selecione uma profissão.");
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
        };

        setLoading(true);

        const csrfToken = document
            .querySelector('meta[name="csrf-token"]')
            .getAttribute("content");

        try {
            const response = await fetch(route("simulate-personal-accidents"), {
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
                alert("Erro na simulação: " + errorMessage);
                return;
            }

            setResultData(result.data);
            setIsResult(true);
            console.log("Form submitted successfully", result);

            // Scroll to results
            setTimeout(() => {
                window.scrollTo({ top: document.body.scrollHeight, behavior: "smooth" });
            }, 100);
        } catch (error) {
            setLoading(false);
            console.error("Simulation error:", error);
            alert("Erro ao enviar simulação: " + error.message);
        }

        setLoading(false);
    };

    return (
        <>
            {loading && <Loader></Loader>}
            <GuestLayout title="Simulador">
                <div className="pt-12 px-40">
                    <section className="flex justify-center">
                        <div className="w-full flex justify-between items-center">
                            <span className="uppercase font-black text-5xl text-lf-blue">
                                SIMULADOR
                            </span>
                        </div>
                    </section>
                    <section className="mb-8">
                        <span className="uppercase text-1xl text-lf-orange">
                            SEGURO DE ACIDENTES PESSOAIS
                        </span>
                    </section>

                    <form onSubmit={handleSubmit}>
                        {/* Profession Selection */}
                        <section className="mb-8">
                            <div className="w-full p-8 bg-white rounded-3xl">
                                <div className="w-full pb-4 uppercase text-lf-blue">
                                    <div className="pt-4 pb-4 font-bold">PROFISSÃO</div>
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
                                                            className={`p-4 text-left rounded-lg border-2 transition-all ${
                                                                selectedProfession?.code === professionCode ||
                                                                selectedProfession?.Code === professionCode
                                                                    ? "border-lf-orange bg-lf-orange bg-opacity-10"
                                                                    : "border-gray-200 hover:border-lf-blue"
                                                            }`}
                                                        >
                                                            <div className="font-semibold text-lf-blue">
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
                            <section className="mb-8">
                                <div className="w-full p-8 bg-white rounded-3xl">
                                    <div className="w-full pb-4 uppercase text-lf-blue">
                                        <div className="pt-4 pb-4 font-bold">QUESTÕES</div>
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
                                                            className="p-4 border border-gray-200 rounded-lg"
                                                        >
                                                            <div className="font-semibold text-lf-blue mb-3">
                                                                {questionNumber}: {questionText}
                                                            </div>
                                                            <div className="flex gap-4">
                                                                <button
                                                                    type="button"
                                                                    onClick={() =>
                                                                        handleQuestionAnswer(
                                                                            questionNumber,
                                                                            true
                                                                        )
                                                                    }
                                                                    className={`px-6 py-2 rounded-lg font-semibold transition-all ${
                                                                        currentAnswer === true
                                                                            ? "bg-lf-orange text-white"
                                                                            : "bg-gray-200 text-lf-blue hover:bg-gray-300"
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
                                                                    className={`px-6 py-2 rounded-lg font-semibold transition-all ${
                                                                        currentAnswer === false
                                                                            ? "bg-lf-orange text-white"
                                                                            : "bg-gray-200 text-lf-blue hover:bg-gray-300"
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

                        <div className="w-full pb-12 flex justify-center">
                            <Button
                                type="submit"
                                disabled={!selectedProfession || loadingQuestions}
                                className="bg-lf-orange hover:bg-lf-blue text-white p-4 text-2xl font-bold pl-12 pr-12 rounded-full disabled:opacity-50 disabled:cursor-not-allowed"
                            >
                                SIMULAR
                            </Button>
                        </div>
                    </form>
                </div>
                {isResult && resultData && (
                    <div className="mt-8 pb-12">
                        <div ref={printRef} className="p-8 bg-white rounded-3xl">
                            <h2 className="text-2xl font-bold text-lf-blue mb-4">
                                Resultado da Simulação - Acidentes Pessoais
                            </h2>
                            <div className="text-lf-blue">
                                <pre className="whitespace-pre-wrap">
                                    {JSON.stringify(resultData, null, 2)}
                                </pre>
                            </div>
                        </div>
                        <div className="mt-4 pb-12 text-center">
                            <Button
                                type="button"
                                onClick={handlePrint}
                                className="bg-lf-orange hover:bg-white hover:text-lf-blue text-white p-4 text-1xl font-bold pl-12 pr-12 rounded-full"
                            >
                                IMPRIMIR SIMULAÇÃO
                            </Button>
                        </div>
                    </div>
                )}
            </GuestLayout>
        </>
    );
}
