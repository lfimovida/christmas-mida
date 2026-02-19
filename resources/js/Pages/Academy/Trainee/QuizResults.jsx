import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';

export default function Results({ auth, attempt, isTrainee, isFormador }) {
    const quiz = attempt.quiz;
    const answers = attempt.answers || [];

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
        return 'bg-gray-100 text-gray-800';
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

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`Resultado: ${quiz.titulo}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Header */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-4">
                            <div>
                                <h2 className="font-semibold text-2xl text-gray-800 leading-tight">{quiz.titulo}</h2>
                                {quiz.module && (
                                    <p className="text-gray-600 mt-1">Módulo: {quiz.module.nome}</p>
                                )}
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

                        {attempt.status === 'completed' && (
                            <div className="bg-yellow-50 border border-yellow-200 rounded-lg p-4">
                                <p className="text-yellow-800">
                                    <strong>Quiz submetido com sucesso!</strong> A aguardar avaliação do formador.
                                </p>
                            </div>
                        )}

                        {attempt.completed_at && (
                            <p className="text-sm text-gray-500 mt-4">
                                Submetido em: {new Date(attempt.completed_at).toLocaleString('pt-PT')}
                            </p>
                        )}
                    </div>

                    {/* Questions and Answers by Section */}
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
                                                <div key={question.id} className="border border-gray-200 rounded-lg p-4 bg-white">
                                                    <div className="flex justify-between items-start mb-2">
                                                        <span className="text-sm text-gray-500">Pergunta {qIndex + 1}</span>
                                                        <div className="flex gap-2">
                                                            <span className="text-xs bg-blue-100 text-blue-800 px-2 py-1 rounded">
                                                                {getQuestionTypeLabel(question.tipo)}
                                                            </span>
                                                            <span className="text-xs bg-gray-100 text-gray-800 px-2 py-1 rounded">
                                                                {question.pontuacao} pts
                                                            </span>
                                                            {attempt.status === 'graded' && (
                                                                <span className={`text-xs px-2 py-1 rounded ${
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
                                                        {question.tipo === 'text' ? (
                                                            <div>
                                                                <p className="text-sm font-medium text-gray-700 mb-1">Sua Resposta:</p>
                                                                <div className="bg-gray-50 border border-gray-200 rounded p-3">
                                                                    <p className="text-gray-800">{answer?.text_answer || 'Sem resposta'}</p>
                                                                </div>
                                                                {attempt.status === 'graded' && (
                                                                    <p className="text-sm text-gray-600 mt-2">
                                                                        Pontuação obtida: {pointsObtained} / {question.pontuacao} pontos
                                                                    </p>
                                                                )}
                                                            </div>
                                                        ) : (
                                                            <div>
                                                                <p className="text-sm font-medium text-gray-700 mb-2">Sua Resposta:</p>
                                                                <div className="space-y-2 ml-4">
                                                                    {(() => {
                                                                        const isGraded = attempt.status === 'graded';
                                                                        return question.options && question.options.sort((a, b) => a.ordem - b.ordem).map((option) => {
                                                                            const isSelected = answer?.selected_option_id === option.id;
                                                                            const isCorrectOption = option.is_correct;

                                                                            // Skip rendering "Other" option in the list - will show below with text
                                                                            if (option.is_other_option && isSelected) {
                                                                                return null;
                                                                            }

                                                                            return (
                                                                                <div
                                                                                    key={option.id}
                                                                                    className={`flex items-center gap-2 p-2 rounded ${
                                                                                        // Only show colors when graded
                                                                                        isGraded && isSelected && isCorrectOption
                                                                                            ? 'bg-green-50 border border-green-200'
                                                                                            : isGraded && isSelected && !isCorrectOption
                                                                                            ? 'bg-red-50 border border-red-200'
                                                                                            : isGraded && isCorrectOption && !isSelected
                                                                                            ? 'bg-blue-50 border border-blue-200'
                                                                                            : isSelected
                                                                                            ? 'bg-blue-50 border border-blue-200'
                                                                                            : 'bg-gray-50'
                                                                                    }`}
                                                                                >
                                                                                    <span className={`w-2 h-2 rounded-full ${
                                                                                        isGraded && isCorrectOption ? 'bg-green-500' : isSelected ? 'bg-blue-500' : 'bg-gray-300'
                                                                                    }`}></span>
                                                                                    <span className={isSelected || (isGraded && isCorrectOption) ? 'font-medium' : ''}>
                                                                                        {option.opcao}
                                                                                    </span>
                                                                                    {isSelected && (
                                                                                        <span className="text-xs ml-auto">✓ Selecionada</span>
                                                                                    )}
                                                                                    {isGraded && isCorrectOption && (
                                                                                        <span className="text-xs text-green-600 ml-auto">Correta</span>
                                                                                    )}
                                                                                </div>
                                                                            );
                                                                        });
                                                                    })()}
                                                                    {/* Show text answer if "Other" option was selected */}
                                                                    {(() => {
                                                                        const selectedOption = question.options?.find(opt => opt.id === answer?.selected_option_id);
                                                                        return selectedOption?.is_other_option && (
                                                                            <div className="flex items-center gap-2 p-2 rounded bg-amber-50 border border-amber-300">
                                                                                <svg className="w-4 h-4 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                                                                </svg>
                                                                                <span className="text-amber-800 font-medium">{selectedOption.opcao}</span>
                                                                                <span className="text-xs text-amber-700 ml-auto">Avaliação manual</span>
                                                                            </div>
                                                                        );
                                                                    })()}
                                                                    {answer?.text_answer && answer?.selected_option?.is_other_option && (
                                                                        <div className="ml-6 p-2 bg-gray-50 rounded border border-gray-200">
                                                                            <p className="text-sm text-gray-800">{answer.text_answer}</p>
                                                                        </div>
                                                                    )}
                                                                </div>
                                                                {attempt.status === 'graded' && (() => {
                                                                    const selectedOption = question.options?.find(opt => opt.id === answer?.selected_option_id);
                                                                    const isOtherOption = selectedOption?.is_other_option;

                                                                    // For "Other" options, show points like text questions (no correct/incorrect label)
                                                                    if (isOtherOption) {
                                                                        return (
                                                                            <p className="text-sm text-gray-600 mt-2">
                                                                                Pontuação obtida: {pointsObtained} / {question.pontuacao} pontos
                                                                            </p>
                                                                        );
                                                                    }

                                                                    return (
                                                                        <p className={`text-sm font-medium mt-2 ${isCorrect ? 'text-green-600' : 'text-red-600'}`}>
                                                                            {(isCorrect ? '✓ Resposta Correta' : '✗ Resposta Incorreta') + ` - ${pointsObtained} / ${question.pontuacao} pontos`}
                                                                        </p>
                                                                    );
                                                                })()}
                                                            </div>
                                                        )}
                                                    </div>
                                                </div>
                                            );
                                        })}
                                    </div>
                                </div>
                            </div>
                        ))}
                    </div>

                    {/* Footer Actions */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mt-6">
                        <div className="flex flex-col sm:flex-row justify-between gap-4">
                            {isTrainee ? (
                                <Link href={route('academy.trainee.quizzes')}>
                                    <SecondaryButton>Voltar aos Meus Testes de Avaliação</SecondaryButton>
                                </Link>
                            ) : (
                                <Link href={route('academy.quizzes.show', quiz.id)}>
                                    <SecondaryButton>Voltar ao Teste de Avaliação</SecondaryButton>
                                </Link>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

