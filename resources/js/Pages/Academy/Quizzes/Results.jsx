import React, { useState, useRef, useEffect } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm, router } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';

export default function Results({ auth, attempt, isTrainee, isFormador }) {
    const quiz = attempt.quiz;
    const answers = attempt.answers || [];
    const traineeId = attempt.trainee?.id;

    // Helper function to check if user has a specific role
    const hasRole = (roleName) => {
        const user = auth.user;
        if (!user || !user.roles) return false;
        return user.roles.some((role) => {
            const r = typeof role === 'string' ? role : role?.name;
            return r === roleName;
        });
    };

    // Helper function to check if user is AcademyDirector or other allowed roles
    const isAcademyDirector = () => {
        const user = auth.user;
        if (!user || !user.roles) return false;
        return user.roles.some((role) => {
            const roleName = typeof role === 'string' ? role : role?.name;
            return ['AcademyDirector', 'CEO', 'SuperAdmin'].includes(roleName);
        });
    };

    // Helper function to get the correct trainee show route based on user role
    const getTraineeShowRoute = () => {
        if (hasRole('Trainer')) {
            return route('academy.trainer.trainees.show', traineeId);
        } else if (isAcademyDirector()) {
            return route('academy.trainees.show', traineeId);
        }
        // Fallback to AcademyDirector route
        return route('academy.trainees.show', traineeId);
    };

    // Initialize local state for input values
    const [inputValues, setInputValues] = useState(() => {
        const initialValues = {};
        answers.forEach(answer => {
            // Find the question from quiz.questions to check type
            const question = quiz.questions?.find(q => q.id === answer.question_id);
            // Check if this is a text question OR an "Other" option that needs manual grading
            const isTextQuestion = question?.tipo === 'text';
            const isOtherOption = answer.selected_option?.is_other_option === true;

            if (isTextQuestion || isOtherOption) {
                // If attempt status is 'completed', start fresh with 0 (needs to be graded)
                // If status is 'graded', show the existing scores
                if (attempt.status === 'completed') {
                    initialValues[answer.id] = 0;
                } else {
                    initialValues[answer.id] = answer.pontuacao_obtida || 0;
                }
            }
        });
        return initialValues;
    });

    // Use a ref to always have the latest inputValues
    const inputValuesRef = useRef(inputValues);
    useEffect(() => {
        inputValuesRef.current = inputValues;
    }, [inputValues]);

    // Validation errors state
    const [validationErrors, setValidationErrors] = useState({});

    // LF-1147: router.post não liga o `processing` do useForm; sem isto um duplo
    // clique enviava duas avaliações em paralelo.
    const [grading, setGrading] = useState(false);
    const { data, setData, post, processing, errors } = useForm({
        answers: answers.map(answer => ({
            answer_id: answer.id,
            pontuacao_obtida: answer.pontuacao_obtida || 0,
        })),
        final_score: attempt.score ?? attempt.final_score ?? 0,
    });

    const getQuestionTypeLabel = (tipo) => {
        const labels = {
            multiple_choice: 'Escolha Múltipla',
            true_false: 'Verdadeiro/Falso',
            text: 'Texto',
        };
        return labels[tipo] || tipo;
    };

    const getAnswerForQuestion = (questionId) => {
        return answers.find(a => a.question_id === questionId);
    };

    const getStatusBadge = () => {
        switch (attempt.status) {
            case 'completed':
                return { label: 'Submetido', color: 'bg-yellow-100 text-yellow-800' };
            case 'graded':
                return { label: 'Avaliado', color: 'bg-green-100 text-green-800' };
            case 'in_progress':
                return { label: 'Em progresso', color: 'bg-blue-100 text-blue-800' };
            default:
                return null;
        }
    };

    // Helper function to get score badge color based on percentage
    const getScoreBadgeColor = (pointsObtained, maxPoints, questionType) => {
        // For text questions, use percentage-based colors
        if (questionType === 'text') {
            const percentage = maxPoints > 0 ? (pointsObtained / maxPoints) * 100 : 0;
            if (percentage >= 80) {
                return 'bg-green-100 text-green-800'; // 80-100% = Verde (boa nota)
            } else if (percentage >= 50) {
                return 'bg-yellow-100 text-yellow-800'; // 50-79% = Amarelo (nota média)
            } else {
                return 'bg-red-100 text-red-800'; // 0-49% = Vermelho (nota baixa)
            }
        }
        // For option-based questions, use isCorrect boolean
        // This will be handled separately where isCorrect is available
        return 'bg-neutral-50 text-neutral-900';
    };

    // Calculate total score from inputValues
    const calculateTotalScore = () => {
        let totalScore = 0;

        quiz.questions?.forEach(question => {
            const answer = getAnswerForQuestion(question.id);
            if (!answer) return;

            // Check if this needs manual grading (text questions or "Other" options)
            const isTextQuestion = question.tipo === 'text';
            const isOtherOption = answer.selected_option?.is_other_option === true;

            if (isTextQuestion || isOtherOption) {
                // Use inputValues for manually graded questions
                if (inputValues.hasOwnProperty(answer.id)) {
                    const score = parseFloat(inputValues[answer.id]) || 0;
                    totalScore += isNaN(score) ? 0 : score;
                }
            } else {
                // Use auto-calculated score for regular option questions
                const score = parseFloat(answer.pontuacao_obtida) || 0;
                totalScore += isNaN(score) ? 0 : score;
            }
        });

        return isNaN(totalScore) ? 0 : Number(totalScore);
    };

    const handleScoreChange = (answerId, score, maxScore) => {
        // Update local state immediately for responsive UI
        const numValue = score === '' || score === null || score === undefined ? 0 : parseFloat(score);
        let finalValue = isNaN(numValue) ? 0 : numValue;

        // Enforce maximum score - cap at maxScore if exceeded
        if (finalValue > maxScore) {
            finalValue = maxScore;
        }

        // Ensure minimum is 0
        if (finalValue < 0) {
            finalValue = 0;
        }

        // Update state and ref immediately
        setInputValues(prev => {
            const updated = {
                ...prev,
                [answerId]: finalValue
            };
            // Update ref immediately so it's available for submission
            inputValuesRef.current = updated;
            return updated;
        });

        // Update form data
        const updatedAnswers = data.answers.map(answer => {
            if (answer.answer_id === answerId) {
                return { ...answer, pontuacao_obtida: finalValue };
            }
            return answer;
        });
        setData('answers', updatedAnswers);

        // Update final score
        const totalScore = calculateTotalScore();
        setData('final_score', totalScore);
    };

    const validateForm = () => {
        const errors = {};

        // Validate all questions that need manual grading (text questions and "Other" options)
        quiz.questions?.forEach(question => {
            const answer = getAnswerForQuestion(question.id);
            if (!answer) return;

            const isTextQuestion = question.tipo === 'text';
            const isOtherOption = answer.selected_option?.is_other_option === true;

            if (isTextQuestion || isOtherOption) {
                const value = inputValues[answer.id];
                const maxScore = parseFloat(question.pontuacao) || 0;

                // Check if value is filled
                if (value === undefined || value === null || value === '') {
                    errors[answer.id] = 'Por favor, atribua uma pontuação a esta resposta.';
                } else {
                    // Check if value exceeds maximum
                    const numValue = parseFloat(value);
                    if (!isNaN(numValue) && numValue > maxScore) {
                        errors[answer.id] = `A pontuação não pode exceder ${maxScore} pontos.`;
                    }
                    // Check if value is negative
                    if (!isNaN(numValue) && numValue < 0) {
                        errors[answer.id] = 'A pontuação não pode ser negativa.';
                    }
                }
            }
        });

        setValidationErrors(errors);
        return Object.keys(errors).length === 0;
    };

    const handleSubmit = (e) => {
        e.preventDefault();

        // Validate all inputs are filled
        if (!validateForm()) {
            return;
        }

        // Ensure form data is synced with input values before submission
        // Only include text answers with their updated scores
        // Use ref to get the latest values
        const currentInputValues = inputValuesRef.current;

        const manuallyGradedAnswers = answers
            .filter(answer => {
                // Find the question from quiz.questions to check type
                const question = quiz.questions?.find(q => q.id === answer.question_id);
                const isTextQuestion = question?.tipo === 'text';
                const isOtherOption = answer.selected_option?.is_other_option === true;
                return isTextQuestion || isOtherOption;
            })
            .map(answer => {
                // Get the current value from inputValues ref (always latest)
                // Check if the key exists in the object (hasOwnProperty or in operator)
                const hasValue = answer.id in currentInputValues;
                const currentValue = currentInputValues[answer.id];

                // Use inputValues if the key exists (even if value is 0), otherwise fall back
                const score = hasValue
                    ? currentValue
                    : (answer.pontuacao_obtida || 0);

                const finalScore = parseFloat(score);

                return {
                    answer_id: answer.id,
                    pontuacao_obtida: isNaN(finalScore) ? 0 : finalScore,
                };
            });

        // Calculate final score before submission
        const totalScore = calculateTotalScore();

        const gradeRouteName = isFormador
            ? 'academy.trainer.quiz-attempts.grade'
            : 'academy.quiz-attempts.grade';

        // Use router.post with explicit data to ensure we send the correct values
        if (grading) return;
        router.post(route(gradeRouteName, attempt.id), {
            answers: manuallyGradedAnswers,
            final_score: totalScore,
        }, {
            onStart: () => setGrading(true),
            onFinish: () => setGrading(false),
            onSuccess: () => {
                // Page will refresh with updated data
            }
        });
    };

    const statusBadge = getStatusBadge();
    const maxScore = quiz.questions?.reduce((sum, q) => sum + parseFloat(q.pontuacao || 0), 0) || 0;
    const percentage = maxScore > 0 ? Math.round((attempt.score / maxScore) * 100) : 0;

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

    // Check if there are questions requiring manual grading (text questions or "Other" options)
    const questionsNeedingManualGrading = answers.filter(answer => {
        const question = quiz.questions?.find(q => q.id === answer.question_id);
        const isTextQuestion = question?.tipo === 'text';
        const isOtherOption = answer.selected_option?.is_other_option === true;
        return isTextQuestion || isOtherOption;
    });

    // Allow both trainers and academy directors to grade
    const canGrade = (isFormador || isAcademyDirector()) && attempt.status === 'completed' && questionsNeedingManualGrading.length > 0;

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`Resultado: ${quiz.titulo}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Header */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-4">
                            <div>
                                <h2 className="font-semibold text-2xl text-neutral-900 leading-tight">{quiz.titulo}</h2>
                                {quiz.module && (
                                    <p className="text-neutral-700 mt-1">Módulo: {quiz.module.nome}</p>
                                )}
                                <p className="text-sm text-neutral-600 mt-1">
                                    Formando: {attempt.trainee?.user?.name || attempt.trainee?.candidate?.nome_completo || 'N/A'}
                                </p>
                            </div>
                            {statusBadge && (
                                <span className={`px-4 py-2 rounded-full text-sm font-semibold ${statusBadge.color}`}>
                                    {statusBadge.label}
                                </span>
                            )}
                        </div>

                        {/* Score Summary */}
                        {attempt.status === 'graded' && (
                            <div className="bg-gradient-to-r from-blue-500 to-blue-600 rounded-lg p-6 text-white">
                                <div className="flex items-center justify-between">
                                    <div>
                                        <p className="text-blue-100 text-sm">Pontuação</p>
                                        <p className="text-3xl font-bold mt-1">
                                            {attempt.score} / {maxScore} pontos
                                        </p>
                                    </div>
                                    <div className="text-right">
                                        <p className="text-blue-100 text-sm">Percentagem</p>
                                        <p className="text-3xl font-bold mt-1">{percentage}%</p>
                                    </div>
                                </div>
                            </div>
                        )}

                        {attempt.status === 'completed' && canGrade && (
                            <div className="bg-amber-50 border border-amber-200 rounded-lg p-4">
                                <p className="text-amber-800 font-medium">
                                    Este quiz contém perguntas que precisam ser avaliadas manualmente.
                                </p>
                            </div>
                        )}

                        {attempt.completed_at && (
                            <p className="text-sm text-neutral-600 mt-4">
                                Submetido em: {new Date(attempt.completed_at).toLocaleString('pt-PT')}
                            </p>
                        )}
                    </div>

                    {/* Grading Form - Show all questions, with text questions editable */}
                    {canGrade && (
                        <form onSubmit={handleSubmit}>
                            <div className="space-y-6">
                                {sections.map((section, sectionIndex) => (
                                    <div key={section.id || sectionIndex} className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                                        <div className="border-2 border-blue-300 rounded-lg p-5 bg-blue-50">
                                            {/* Section Header */}
                                            <div className="mb-4">
                                                <h4 className="text-lg font-semibold text-blue-900 mb-1">
                                                    {section.titulo || `Secção ${sectionIndex + 1}`}
                                                </h4>
                                                {section.descricao && (
                                                    <p className="text-sm text-blue-700 mb-2">{section.descricao}</p>
                                                )}
                                                <span className="text-xs text-blue-600">
                                                    {section.questions.length} {section.questions.length === 1 ? 'pergunta' : 'perguntas'}
                                                </span>
                                            </div>

                                            {/* Questions */}
                                            <div className="space-y-4 mt-4">
                                            {section.questions.map((question, qIndex) => {
                                                const answer = getAnswerForQuestion(question.id);
                                                const isCorrect = answer?.is_correct;
                                                const pointsObtained = answer?.pontuacao_obtida || 0;

                                                // Text questions - show with editable score input
                                                if (question.tipo === 'text') {
                                                    if (!answer) return null;

                                                    const currentValue = inputValues[answer.id] ?? 0;
                                                    // Show "0.0" when value is 0, otherwise show the actual value
                                                    const displayValue = currentValue === 0 ? '0.0' : String(currentValue);

                                                    return (
                                                        <div key={question.id} className="border border-neutral-100 rounded-lg p-4 bg-white">
                                                            <div className="flex justify-between items-start mb-2">
                                                                <span className="text-sm text-neutral-600">Pergunta {qIndex + 1}</span>
                                                                <div className="flex gap-2">
                                                                    <span className="text-xs bg-blue-100 text-blue-800 px-2 py-1 rounded-lg">
                                                                        {getQuestionTypeLabel(question.tipo)}
                                                                    </span>
                                                                    <span className="text-xs bg-neutral-50 text-neutral-900 px-2 py-1 rounded-lg">
                                                                        {question.pontuacao} pts máx.
                                                                    </span>
                                                                </div>
                                                            </div>
                                                            <p className="font-medium mb-3">{question.pergunta}</p>

                                                            <div className="mt-3">
                                                                <p className="text-sm font-medium text-neutral-800 mb-1">Resposta do Formando:</p>
                                                                <div className="bg-white border border-neutral-100 rounded-lg p-3 mb-3">
                                                                    <p className="text-neutral-900">{answer?.text_answer || 'Sem resposta'}</p>
                                                                </div>
                                                                <div className="flex flex-col gap-2">
                                                                    <div className="flex items-center gap-2">
                                                                        <label className="text-sm font-medium text-neutral-800">
                                                                            Pontuação:
                                                                        </label>
                                                                        <TextInput
                                                                            type="number"
                                                                            value={displayValue}
                                                                            onChange={(e) => {
                                                                                // Clear validation error when user types
                                                                                if (validationErrors[answer.id]) {
                                                                                    setValidationErrors(prev => {
                                                                                        const newErrors = { ...prev };
                                                                                        delete newErrors[answer.id];
                                                                                        return newErrors;
                                                                                    });
                                                                                }
                                                                                handleScoreChange(answer.id, e.target.value, question.pontuacao);
                                                                            }}
                                                                            min="0"
                                                                            max={question.pontuacao}
                                                                            step="0.5"
                                                                            className={`w-24 ${validationErrors[answer.id] ? 'border-red-500' : ''}`}
                                                                            errorMessage={validationErrors[answer.id]}
                                                                        />
                                                                        <span className="text-sm text-neutral-600">/ {question.pontuacao} pontos</span>
                                                                    </div>
                                                                    {validationErrors[answer.id] && (
                                                                        <p className="text-sm text-red-600 mt-1">{validationErrors[answer.id]}</p>
                                                                    )}
                                                                </div>
                                                            </div>
                                                        </div>
                                                    );
                                                }

                                                // "Other" option questions - show with editable score input (similar to text questions)
                                                if (answer?.selected_option?.is_other_option) {
                                                    const currentValue = inputValues[answer.id] ?? 0;
                                                    const displayValue = currentValue === 0 ? '0.0' : String(currentValue);

                                                    return (
                                                        <div key={question.id} className="border border-neutral-100 rounded-lg p-4 bg-white">
                                                            <div className="flex justify-between items-start mb-2">
                                                                <span className="text-sm text-neutral-600">Pergunta {qIndex + 1}</span>
                                                                <div className="flex gap-2">
                                                                    <span className="text-xs bg-blue-100 text-blue-800 px-2 py-1 rounded-lg">
                                                                        {getQuestionTypeLabel(question.tipo)}
                                                                    </span>
                                                                    <span className="text-xs bg-neutral-50 text-neutral-900 px-2 py-1 rounded-lg">
                                                                        {question.pontuacao} pts máx.
                                                                    </span>
                                                                </div>
                                                            </div>
                                                            <p className="font-medium mb-3">{question.pergunta}</p>

                                                            <div className="mt-3">
                                                                <p className="text-sm font-medium text-neutral-800 mb-2">Opções da Pergunta:</p>
                                                                <div className="space-y-2 ml-4 mb-3">
                                                                    {question.options?.sort((a, b) => a.ordem - b.ordem).map((option) => {
                                                                        const isSelected = answer?.selected_option_ids?.length ? answer.selected_option_ids.includes(option.id) : answer?.selected_option_id === option.id;
                                                                        const isOtherOption = option.is_other_option;
                                                                        const isCorrectOption = option.is_correct;

                                                                        return (
                                                                            <div
                                                                                key={option.id}
                                                                                className={`flex items-center gap-2 p-2 rounded-lg ${
                                                                                    isSelected && isOtherOption
                                                                                        ? 'bg-amber-50 border border-amber-300'
                                                                                        : isSelected && isCorrectOption
                                                                                        ? 'bg-green-50 border border-green-200'
                                                                                        : isSelected
                                                                                        ? 'bg-blue-50 border border-blue-200'
                                                                                        : isCorrectOption
                                                                                        ? 'bg-green-50 border border-green-200'
                                                                                        : 'bg-neutral-50'
                                                                                }`}
                                                                            >
                                                                                {isOtherOption && isSelected ? (
                                                                                    <>
                                                                                        <svg className="w-4 h-4 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                                                                        </svg>
                                                                                        <span className="text-amber-800 font-medium">{option.opcao}</span>
                                                                                        <span className="text-xs text-amber-700 ml-auto">Avaliação manual</span>
                                                                                    </>
                                                                                ) : (
                                                                                    <>
                                                                                        <span className={`w-2 h-2 rounded-full ${
                                                                                            isCorrectOption ? 'bg-green-500' : isSelected ? 'bg-blue-500' : 'bg-neutral-200'
                                                                                        }`}></span>
                                                                                        <span className={isSelected || isCorrectOption ? 'font-medium' : ''}>
                                                                                            {option.opcao}
                                                                                        </span>
                                                                                        {isSelected && (
                                                                                            <span className="text-xs ml-auto">✓ Selecionada</span>
                                                                                        )}
                                                                                        {isCorrectOption && !isOtherOption && (
                                                                                            <span className="text-xs text-green-600 ml-auto">Correta</span>
                                                                                        )}
                                                                                    </>
                                                                                )}
                                                                            </div>
                                                                        );
                                                                    })}
                                                                </div>

                                                                {answer?.text_answer && (
                                                                    <>
                                                                        <p className="text-sm font-medium text-neutral-800 mb-1">Resposta Especificada pelo Formando:</p>
                                                                        <div className="bg-white border border-neutral-100 rounded-lg p-3 mb-3">
                                                                            <p className="text-neutral-900">{answer.text_answer}</p>
                                                                        </div>
                                                                    </>
                                                                )}

                                                                <div className="flex flex-col gap-2">
                                                                    <div className="flex items-center gap-2">
                                                                        <label className="text-sm font-medium text-neutral-800">
                                                                            Pontuação:
                                                                        </label>
                                                                        <TextInput
                                                                            type="number"
                                                                            value={displayValue}
                                                                            onChange={(e) => {
                                                                                if (validationErrors[answer.id]) {
                                                                                    setValidationErrors(prev => {
                                                                                        const newErrors = { ...prev };
                                                                                        delete newErrors[answer.id];
                                                                                        return newErrors;
                                                                                    });
                                                                                }
                                                                                handleScoreChange(answer.id, e.target.value, question.pontuacao);
                                                                            }}
                                                                            min="0"
                                                                            max={question.pontuacao}
                                                                            step="0.5"
                                                                            className={`w-24 ${validationErrors[answer.id] ? 'border-red-500' : ''}`}
                                                                            errorMessage={validationErrors[answer.id]}
                                                                        />
                                                                        <span className="text-sm text-neutral-600">/ {question.pontuacao} pontos</span>
                                                                    </div>
                                                                    {validationErrors[answer.id] && (
                                                                        <p className="text-sm text-red-600 mt-1">{validationErrors[answer.id]}</p>
                                                                    )}
                                                                </div>
                                                            </div>
                                                        </div>
                                                    );
                                                }

                                                // Other question types - show read-only for review
                                                return (
                                                    <div key={question.id} className="border border-neutral-100 rounded-lg p-4">
                                                        <div className="flex justify-between items-start mb-2">
                                                            <span className="text-sm text-neutral-600">Pergunta {qIndex + 1}</span>
                                                            <div className="flex gap-2">
                                                                <span className="text-xs bg-blue-100 text-blue-800 px-2 py-1 rounded-lg">
                                                                    {getQuestionTypeLabel(question.tipo)}
                                                                </span>
                                                                <span className="text-xs bg-neutral-50 text-neutral-900 px-2 py-1 rounded-lg">
                                                                    {question.pontuacao} pts
                                                                </span>
                                                                {attempt.status === 'completed' && (
                                                                    <span className={`text-xs px-2 py-1 rounded-lg ${
                                                                        question.tipo === 'text'
                                                                            ? getScoreBadgeColor(pointsObtained, question.pontuacao, question.tipo)
                                                                            : (isCorrect
                                                                                ? 'bg-green-100 text-green-800'
                                                                                : 'bg-red-100 text-red-800')
                                                                    }`}>
                                                                        {pointsObtained} / {question.pontuacao} pts
                                                                    </span>
                                                                )}
                                                            </div>
                                                        </div>
                                                        <p className="font-medium mb-3">{question.pergunta}</p>

                                                        {/* User's Answer */}
                                                        <div className="mt-3">
                                                            <p className="text-sm font-medium text-neutral-800 mb-2">Resposta do Formando:</p>
                                                            <div className="space-y-2 ml-4">
                                                                {question.options && question.options.sort((a, b) => a.ordem - b.ordem).map((option) => {
                                                                    const isSelected = answer?.selected_option_ids?.length ? answer.selected_option_ids.includes(option.id) : answer?.selected_option_id === option.id;
                                                                    const isCorrectOption = option.is_correct;

                                                                    return (
                                                                        <div
                                                                            key={option.id}
                                                                            className={`flex items-center gap-2 p-2 rounded-lg ${
                                                                                isSelected && isCorrectOption
                                                                                    ? 'bg-green-50 border border-green-200'
                                                                                    : isSelected && !isCorrectOption
                                                                                    ? 'bg-red-50 border border-red-200'
                                                                                    : isCorrectOption && attempt.status === 'completed'
                                                                                    ? 'bg-green-50 border border-green-200'
                                                                                    : isSelected
                                                                                    ? 'bg-blue-50 border border-blue-200'
                                                                                    : 'bg-neutral-50'
                                                                            }`}
                                                                        >
                                                                            <span className={`w-2 h-2 rounded-full ${
                                                                                isCorrectOption ? 'bg-green-500' : isSelected ? 'bg-blue-500' : 'bg-neutral-200'
                                                                            }`}></span>
                                                                            <span className={isSelected || isCorrectOption ? 'font-medium' : ''}>
                                                                                {option.opcao}
                                                                            </span>
                                                                            {isSelected && (
                                                                                <span className="text-xs ml-auto">✓ Selecionada</span>
                                                                            )}
                                                                            {isCorrectOption && attempt.status === 'completed' && (
                                                                                <span className="text-xs text-green-600 ml-auto">Correta</span>
                                                                            )}
                                                                        </div>
                                                                    );
                                                                })}
                                                            </div>
                                                            {/* Show text answer if "Other" option was selected */}
                                                            {answer?.selected_option?.is_other_option && answer?.text_answer && (
                                                                <div className="mt-3 ml-4">
                                                                    <p className="text-sm font-medium text-neutral-800 mb-1">Texto especificado pelo formando:</p>
                                                                    <div className="bg-neutral-50 border border-neutral-100 rounded-lg p-3">
                                                                        <p className="text-neutral-900">{answer.text_answer}</p>
                                                                    </div>
                                                                </div>
                                                            )}
                                                            {attempt.status === 'completed' && (
                                                                <p className={`text-sm font-medium mt-2 ml-4 ${
                                                                    isCorrect ? 'text-green-600' : 'text-red-600'
                                                                }`}>
                                                                    {isCorrect ? '✓ Resposta Correta' : '✗ Resposta Incorreta'} - {pointsObtained} / {question.pontuacao} pontos
                                                                </p>
                                                            )}
                                                        </div>
                                                    </div>
                                                );
                                            })}
                                            </div>
                                        </div>
                                    </div>
                                ))}

                                {/* Submit Section */}
                                <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                                    <div className="border-t border-neutral-100 pt-4">
                                        <div className="flex items-center justify-between mb-4">
                                            <span className="text-lg font-semibold">Pontuação Total:</span>
                                            <span className="text-2xl font-bold text-blue-600">
                                                {(Number(calculateTotalScore()) || 0).toFixed(2)} / {maxScore} pontos
                                            </span>
                                        </div>
                                        {Object.keys(validationErrors).length > 0 && (
                                            <div className="mb-4 p-3 bg-red-50 border border-red-200 rounded-lg">
                                                <p className="text-sm text-red-800 font-medium">
                                                    Por favor, preencha todas as pontuações antes de finalizar a avaliação.
                                                </p>
                                            </div>
                                        )}
                                        <PrimaryButton type="submit" disabled={processing || grading}>
                                            {(processing || grading) ? 'A avaliar...' : 'Finalizar Avaliação'}
                                        </PrimaryButton>
                                    </div>
                                </div>
                            </div>
                        </form>
                    )}

                    {/* Questions and Answers by Section - Only show when not grading */}
                    {!canGrade && (
                        <div className="space-y-6">
                            {sections.map((section, sectionIndex) => (
                            <div key={section.id || sectionIndex} className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                                <div className="border-2 border-blue-300 rounded-lg p-5 bg-blue-50">
                                    {/* Section Header */}
                                    <div className="mb-4">
                                        <h4 className="text-lg font-semibold text-blue-900 mb-1">
                                            {section.titulo || `Secção ${sectionIndex + 1}`}
                                        </h4>
                                        {section.descricao && (
                                            <p className="text-sm text-blue-700 mb-2">{section.descricao}</p>
                                        )}
                                        <span className="text-xs text-blue-600">
                                            {section.questions.length} {section.questions.length === 1 ? 'pergunta' : 'perguntas'}
                                        </span>
                                    </div>

                                    {/* Questions */}
                                    <div className="space-y-4 mt-4">
                                        {section.questions.map((question, qIndex) => {
                                            const answer = getAnswerForQuestion(question.id);
                                            const isCorrect = answer?.is_correct;
                                            const pointsObtained = answer?.pontuacao_obtida || 0;

                                            return (
                                                <div key={question.id} className="border border-neutral-100 rounded-lg p-4 bg-white">
                                                    <div className="flex justify-between items-start mb-2">
                                                        <span className="text-sm text-neutral-600">Pergunta {qIndex + 1}</span>
                                                    <div className="flex gap-2">
                                                        <span className="text-xs bg-blue-100 text-blue-800 px-2 py-1 rounded-lg">
                                                            {getQuestionTypeLabel(question.tipo)}
                                                        </span>
                                                        <span className="text-xs bg-neutral-50 text-neutral-900 px-2 py-1 rounded-lg">
                                                            {question.pontuacao} pts
                                                        </span>
                                                        {attempt.status === 'graded' && (
                                                            <span className={`text-xs px-2 py-1 rounded-lg ${
                                                                question.tipo === 'text'
                                                                    ? getScoreBadgeColor(pointsObtained, question.pontuacao, question.tipo)
                                                                    : (isCorrect
                                                                        ? 'bg-green-100 text-green-800'
                                                                        : 'bg-red-100 text-red-800')
                                                            }`}>
                                                                {pointsObtained} / {question.pontuacao} pts
                                                            </span>
                                                        )}
                                                    </div>
                                                </div>
                                                    <p className="font-medium mb-3">{question.pergunta}</p>

                                                    {/* User's Answer */}
                                                    {question.options && question.options.length > 0 && (
                                                        <div className="space-y-2 ml-4">
                                                            {question.options.sort((a, b) => a.ordem - b.ordem).map((option) => {
                                                                const isSelected = answer?.selected_option_ids?.length ? answer.selected_option_ids.includes(option.id) : answer?.selected_option_id === option.id;
                                                                const isCorrectOption = option.is_correct;

                                                                return (
                                                                    <div
                                                                        key={option.id}
                                                                        className={`flex items-center gap-2 p-2 rounded-lg ${
                                                                            option.is_other_option && isSelected
                                                                                ? 'bg-amber-50 border border-amber-300'
                                                                                : isSelected && isCorrectOption && attempt.status === 'graded'
                                                                                    ? 'bg-green-50 border border-green-200'
                                                                                    : isSelected && !isCorrectOption && attempt.status === 'graded'
                                                                                    ? 'bg-red-50 border border-red-200'
                                                                                    : isSelected
                                                                                    ? 'bg-blue-50 border border-blue-200'
                                                                                    : isCorrectOption && attempt.status === 'graded'
                                                                                    ? 'bg-green-50 border border-green-200'
                                                                                    : 'bg-neutral-50'
                                                                        }`}
                                                                    >
                                                                        {option.is_other_option && isSelected ? (
                                                                            <>
                                                                                <svg className="w-4 h-4 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                                                                </svg>
                                                                                <span className="text-amber-800 font-medium">{option.opcao}</span>
                                                                                <span className="text-xs text-amber-700 ml-auto">Avaliação manual</span>
                                                                            </>
                                                                        ) : (
                                                                            <>
                                                                                <span className={`w-2 h-2 rounded-full ${
                                                                                    isCorrectOption && attempt.status === 'graded' ? 'bg-green-500' : isSelected ? 'bg-blue-500' : 'bg-neutral-200'
                                                                                }`}></span>
                                                                                <span className={isSelected || (isCorrectOption && attempt.status === 'graded') ? 'font-medium' : ''}>{option.opcao}</span>
                                                                                {isSelected && (
                                                                                    <span className="text-xs ml-auto">✓ Selecionada</span>
                                                                                )}
                                                                                {isCorrectOption && attempt.status === 'graded' && (
                                                                                    <span className="text-xs text-green-600 ml-auto">Correta</span>
                                                                                )}
                                                                            </>
                                                                        )}
                                                                    </div>
                                                                );
                                                            })}
                                                        </div>
                                                    )}

                                                    {/* Show text answer if "Other" option was selected or if text question */}
                                                    {question.tipo === 'text' && (
                                                        <div className="ml-4 mt-3">
                                                            <p className="text-sm font-medium text-neutral-800 mb-1">Resposta do Formando:</p>
                                                            <div className="bg-neutral-50 border border-neutral-100 rounded-lg p-3">
                                                                <p className="text-neutral-900">{answer?.text_answer || 'Sem resposta'}</p>
                                                            </div>
                                                            {attempt.status === 'graded' && (
                                                                <p className="text-sm text-neutral-700 mt-2">
                                                                    Pontuação obtida: {pointsObtained} / {question.pontuacao} pontos
                                                                </p>
                                                            )}
                                                        </div>
                                                    )}

                                                    {answer?.selected_option?.is_other_option && answer?.text_answer && (
                                                        <div className="ml-4 mt-3">
                                                            <p className="text-sm font-medium text-neutral-800 mb-1">Texto especificado pelo formando:</p>
                                                            <div className="bg-neutral-50 border border-neutral-100 rounded-lg p-3">
                                                                <p className="text-neutral-900">{answer.text_answer}</p>
                                                            </div>
                                                            {attempt.status === 'graded' && (
                                                                <p className="text-sm text-amber-600 mt-2">
                                                                    ⚠ Avaliação Manual - {pointsObtained} / {question.pontuacao} pontos
                                                                </p>
                                                            )}
                                                        </div>
                                                    )}

                                                    {attempt.status === 'graded' && question.tipo !== 'text' && !answer?.selected_option?.is_other_option && (
                                                        <p className={`text-sm font-medium mt-2 ml-4 ${
                                                            isCorrect ? 'text-green-600' : 'text-red-600'
                                                        }`}>
                                                            {(isCorrect ? '✓ Resposta Correta' : '✗ Resposta Incorreta') + ` - ${pointsObtained} / ${question.pontuacao} pontos`}
                                                        </p>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                </div>
                            </div>
                        ))}
                        </div>
                    )}

                    {/* Footer Actions */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mt-6">
                        <div className="flex flex-col sm:flex-row justify-between gap-4">
                            {traineeId ? (
                                <SecondaryButton href={getTraineeShowRoute()}>Voltar ao Formando</SecondaryButton>
                            ) : (
                                <SecondaryButton href={route('academy.quizzes.show', quiz.id)}>Voltar ao Teste de Avaliação</SecondaryButton>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
