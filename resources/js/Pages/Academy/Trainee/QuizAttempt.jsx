import React, { useState, useEffect } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, useForm, router } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import Modal from '@/Components/Modal';
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

export default function Attempt({ auth, quiz, attempt }) {
    const { data, setData, post, processing, errors } = useForm({
        answers: [],
    });

    const [currentSectionIndex, setCurrentSectionIndex] = useState(0);
    const [timeRemaining, setTimeRemaining] = useState(null);
    // Confirmation modal state (replaces native confirm()): { title, message, confirmText, danger, onConfirm }
    const [confirmState, setConfirmState] = useState(null);

    // Initialize answers structure
    useEffect(() => {
        if (quiz.questions && quiz.questions.length > 0) {
            const initialAnswers = quiz.questions.map(question => ({
                question_id: question.id,
                selected_option_id: null,
                selected_option_ids: [],
                text_answer: '',
            }));
            setData('answers', initialAnswers);
        }
    }, [quiz]);

    // Timer logic if quiz has time limit
    useEffect(() => {
        if (quiz.tempo_limite && attempt.started_at) {
            const startTime = new Date(attempt.started_at).getTime();
            const timeLimitMs = quiz.tempo_limite * 60 * 1000;
            const endTime = startTime + timeLimitMs;

            const interval = setInterval(() => {
                const now = Date.now();
                const remaining = Math.max(0, endTime - now);
                
                if (remaining === 0) {
                    clearInterval(interval);
                    doSubmit(); // Time is up — auto-submit without confirmation.
                } else {
                    const minutes = Math.floor(remaining / 60000);
                    const seconds = Math.floor((remaining % 60000) / 1000);
                    setTimeRemaining(`${minutes}:${seconds.toString().padStart(2, '0')}`);
                }
            }, 1000);

            return () => clearInterval(interval);
        }
    }, [quiz.tempo_limite, attempt.started_at]);

    const handleAnswerChange = (questionId, field, value, question = null) => {
        const updatedAnswers = data.answers.map(answer => {
            if (answer.question_id === questionId) {
                // If changing selected_option_id, check if new option is "Other" option
                if (field === 'selected_option_id' && question) {
                    const selectedOption = question.options.find(opt => opt.id === value);
                    // If switching to a non-"Other" option, clear text_answer
                    if (selectedOption && !selectedOption.is_other_option) {
                        return { ...answer, [field]: value, text_answer: '' };
                    }
                }
                return { ...answer, [field]: value };
            }
            return answer;
        });
        setData('answers', updatedAnswers);
    };

    // LF-100225 — pergunta com várias respostas certas: caixas de seleção. Uma
    // caixa ligada/desligada atualiza o conjunto escolhido.
    const handleToggleOption = (questionId, optionId, checked) => {
        const updatedAnswers = data.answers.map(answer => {
            if (answer.question_id !== questionId) return answer;
            const current = answer.selected_option_ids || [];
            const next = checked
                ? Array.from(new Set([...current, optionId]))
                : current.filter(id => id !== optionId);
            return { ...answer, selected_option_ids: next };
        });
        setData('answers', updatedAnswers);
    };

    const doSubmit = () => {
        post(route('academy.trainee.quiz-attempts.submit', attempt.id));
    };

    const handleSubmit = (e) => {
        if (e) e.preventDefault();

        setConfirmState({
            title: 'Submeter teste',
            message: 'Tem a certeza que deseja submeter o teste de avaliação? Não poderá alterar as respostas depois.',
            confirmText: 'Submeter',
            danger: false,
            onConfirm: doSubmit,
        });
    };

    const getQuestionTypeLabel = (tipo) => {
        const labels = {
            multiple_choice: 'Escolha Múltipla',
            true_false: 'Verdadeiro/Falso',
            text: 'Texto',
        };
        return labels[tipo] || tipo;
    };

    // Organize questions by sections
    const sections = quiz.sections && quiz.sections.length > 0
        ? quiz.sections.map(section => ({
            ...section,
            questions: (section.questions || [])
                .sort((a, b) => a.ordem - b.ordem)
        }))
        : [{
            id: null,
            titulo: 'Perguntas Gerais',
            descricao: null,
            questions: quiz.questions?.sort((a, b) => a.ordem - b.ordem) || []
        }];

    const currentSection = sections[currentSectionIndex];
    const totalSections = sections.length;

    const goToNextSection = () => {
        if (currentSectionIndex < totalSections - 1) {
            setCurrentSectionIndex(currentSectionIndex + 1);
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
    };

    const goToPreviousSection = () => {
        if (currentSectionIndex > 0) {
            setCurrentSectionIndex(currentSectionIndex - 1);
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
    };

    const getAnswerForQuestion = (questionId) => {
        return data.answers.find(a => a.question_id === questionId) || {
            question_id: questionId,
            selected_option_id: null,
            selected_option_ids: [],
            text_answer: '',
        };
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`Teste de Avaliação: ${quiz.titulo}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Header */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4">
                            <div>
                                <h2 className="font-semibold text-2xl text-neutral-900 leading-tight">{quiz.titulo}</h2>
                                {quiz.descricao && (
                                    <p className="text-neutral-700 mt-1">{quiz.descricao}</p>
                                )}
                            </div>
                            {timeRemaining && (
                                <div className="bg-red-100 border-2 border-red-400 rounded-lg px-4 py-2">
                                    <p className="text-red-800 font-semibold text-lg">
                                        ⏱️ Tempo restante: {timeRemaining}
                                    </p>
                                </div>
                            )}
                        </div>

                        {/* Progress indicator for sections */}
                        {totalSections > 1 && (
                            <div className="mt-4">
                                <div className="flex items-center justify-between mb-2">
                                    <span className="text-sm text-neutral-700">
                                        Secção {currentSectionIndex + 1} de {totalSections}
                                    </span>
                                    <span className="text-sm text-neutral-700">
                                        {Math.round(((currentSectionIndex + 1) / totalSections) * 100)}% completo
                                    </span>
                                </div>
                                <div className="w-full bg-neutral-100 rounded-full h-2">
                                    <div
                                        className="bg-blue-600 h-2 rounded-full transition-all duration-300"
                                        style={{ width: `${((currentSectionIndex + 1) / totalSections) * 100}%` }}
                                    ></div>
                                </div>
                            </div>
                        )}
                    </div>

                    {/* Current Section */}
                    {currentSection && (
                        <form onSubmit={handleSubmit}>
                            <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                                <div className="border-2 border-blue-300 rounded-lg p-5 bg-blue-50">
                                    {/* Section Header */}
                                    <div className="mb-4">
                                        <h4 className="text-lg font-semibold text-blue-900 mb-1">
                                            {currentSection.titulo || `Secção ${currentSectionIndex + 1}`}
                                        </h4>
                                        {currentSection.descricao && (
                                            <p className="text-sm text-blue-700 mb-2">{currentSection.descricao}</p>
                                        )}
                                        <span className="text-xs text-blue-600">
                                            {currentSection.questions.length} {currentSection.questions.length === 1 ? 'pergunta' : 'perguntas'}
                                        </span>
                                    </div>

                                    {/* Questions */}
                                    <div className="space-y-4 mt-4">
                                        {currentSection.questions.map((question, qIndex) => {
                                            const answer = getAnswerForQuestion(question.id);

                                            return (
                                                <div key={question.id} className="border border-neutral-100 rounded-lg p-4 bg-white">
                                                    <div className="mb-3">
                                                        <div className="flex items-start justify-between mb-2">
                                                            <span className="text-sm text-neutral-600">Pergunta {qIndex + 1}</span>
                                                            <div className="flex gap-2">
                                                                <span className="text-xs bg-blue-100 text-blue-800 px-2 py-1 rounded-lg">
                                                                    {getQuestionTypeLabel(question.tipo)}
                                                                </span>
                                                                <span className="text-xs bg-neutral-50 text-neutral-900 px-2 py-1 rounded-lg">
                                                                    {question.pontuacao} pts
                                                                </span>
                                                            </div>
                                                        </div>
                                                        <p className="font-medium mb-3">{question.pergunta}</p>
                                                        {question.allows_multiple && (
                                                            <p className="text-sm text-neutral-700 mb-3">
                                                                Escolha todas as respostas certas.
                                                            </p>
                                                        )}
                                                    </div>

                                                    {/* Answer Input */}
                                                    {question.tipo === 'text' ? (
                                                        <div>
                                                            <textarea
                                                                value={answer.text_answer || ''}
                                                                onChange={(e) => handleAnswerChange(question.id, 'text_answer', e.target.value)}
                                                                className={cn(fieldClass({ multiline: true }), "w-full")}
                                                                rows={4}
                                                                placeholder="Escreva a sua resposta aqui..."
                                                            />
                                                        </div>
                                                    ) : (
                                                        <div className="space-y-2 ml-4">
                                                            {question.options && question.options.sort((a, b) => a.ordem - b.ordem).map((option) => {
                                                                const isMulti = !!question.allows_multiple;
                                                                const isChosen = isMulti
                                                                    ? (answer.selected_option_ids || []).includes(option.id)
                                                                    : answer.selected_option_id === option.id;
                                                                const isOtherOptionSelected = isChosen && option.is_other_option;

                                                                return (
                                                                    <div key={option.id} className="space-y-2">
                                                                        <label
                                                                            className="flex items-center p-3 border border-neutral-100 rounded-lg hover:bg-neutral-50 cursor-pointer"
                                                                        >
                                                                            <input
                                                                                type={isMulti ? 'checkbox' : 'radio'}
                                                                                name={`question_${question.id}`}
                                                                                value={option.id}
                                                                                checked={isChosen}
                                                                                onChange={(e) => isMulti
                                                                                    ? handleToggleOption(question.id, option.id, e.target.checked)
                                                                                    : handleAnswerChange(question.id, 'selected_option_id', parseInt(e.target.value), question)}
                                                                                className="mr-3 text-blue-600 focus:ring-blue-500"
                                                                            />
                                                                            <span className="flex-1">{option.opcao}</span>
                                                                        </label>

                                                                        {/* Show textarea if "Other" option is selected */}
                                                                        {isOtherOptionSelected && (
                                                                            <div className="ml-9">
                                                                                <textarea
                                                                                    value={answer.text_answer || ''}
                                                                                    onChange={(e) => handleAnswerChange(question.id, 'text_answer', e.target.value)}
                                                                                    className={cn(fieldClass({ multiline: true }), "w-full")}
                                                                                    rows={3}
                                                                                    placeholder="Por favor, especifique..."
                                                                                />
                                                                            </div>
                                                                        )}
                                                                    </div>
                                                                );
                                                            })}
                                                        </div>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                </div>
                            </div>

                            {/* Navigation and Submit */}
                            <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                                {/* LF-100401: a recusa do servidor (fora da janela, já submetido) tem de se ver. */}
                                {errors.error && (
                                    <div role="alert" className="mb-4 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700">
                                        {errors.error}
                                    </div>
                                )}
                                <div className="flex flex-col sm:flex-row justify-between gap-4">
                                    <div className="flex gap-2">
                                        {currentSectionIndex > 0 && (
                                            <SecondaryButton
                                                type="button"
                                                onClick={goToPreviousSection}
                                            >
                                                ← Secção Anterior
                                            </SecondaryButton>
                                        )}
                                        {currentSectionIndex < totalSections - 1 && (
                                            <PrimaryButton
                                                type="button"
                                                onClick={goToNextSection}
                                            >
                                                Próxima Secção →
                                            </PrimaryButton>
                                        )}
                                    </div>
                                    {currentSectionIndex === totalSections - 1 && (
                                        <PrimaryButton
                                            type="submit"
                                            disabled={processing}
                                            className="w-full sm:w-auto"
                                        >
                                            {processing ? 'A submeter...' : 'Submeter Teste de Avaliação'}
                                        </PrimaryButton>
                                    )}
                                </div>
                            </div>
                        </form>
                    )}
                </div>
            </div>

            {/* Confirmation modal (replaces native confirm()) */}
            <Modal show={!!confirmState} onClose={() => setConfirmState(null)} maxWidth="md">
                {confirmState && (
                    <div className="p-6">
                        <h3 className="text-lg font-semibold text-neutral-900 mb-4">{confirmState.title}</h3>
                        <p className="text-neutral-700 mb-6">{confirmState.message}</p>
                        <div className="flex justify-end gap-4">
                            <SecondaryButton onClick={() => setConfirmState(null)}>Cancelar</SecondaryButton>
                            <PrimaryButton
                                onClick={() => {
                                    const cb = confirmState.onConfirm;
                                    setConfirmState(null);
                                    cb && cb();
                                }}
                            >
                                {confirmState.confirmText || 'Continuar'}
                            </PrimaryButton>
                        </div>
                    </div>
                )}
            </Modal>
        </AuthenticatedLayout>
    );
}

