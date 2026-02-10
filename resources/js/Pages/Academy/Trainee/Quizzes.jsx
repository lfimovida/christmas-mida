import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, usePage } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';

export default function Quizzes({ auth, quizzes, attempts }) {
    const { flash } = usePage().props;
    // Helper function to get score badge color based on percentage
    const getScoreBadgeColor = (percentage) => {
        if (percentage >= 80) {
            return 'bg-green-100 text-green-800'; // 80-100% = Verde (boa nota)
        } else if (percentage >= 50) {
            return 'bg-yellow-100 text-yellow-800'; // 50-79% = Amarelo (nota média)
        } else {
            return 'bg-red-100 text-red-800'; // 0-49% = Vermelho (nota baixa)
        }
    };

    const getAttemptStatus = (quizId) => {
        const attempt = attempts?.[quizId];
        if (!attempt) return null;

        switch (attempt.status) {
            case 'completed':
                return { label: 'Submetido', color: 'bg-yellow-100 text-yellow-800' };
            case 'graded':
                const score = attempt.score || 0;
                return {
                    label: `Avaliado: ${score}%`,
                    color: getScoreBadgeColor(score)
                };
            case 'in_progress':
                return { label: 'Em progresso', color: 'bg-blue-100 text-blue-800' };
            default:
                return null;
        }
    };

    const formatDate = (date) => {
        if (!date) return null;
        return new Date(date).toLocaleDateString('pt-PT');
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Meus Testes de Avaliação" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Header */}
                    <div className="mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">Meus Testes de Avaliação</h2>
                        <p className="text-gray-600 mt-1">Testes de avaliação disponíveis para realizar</p>
                    </div>

                    {/* Flash Messages */}
                    {flash?.error && (
                        <div className="mb-4 p-4 bg-red-50 border border-red-200 rounded-lg text-red-700">
                            {flash.error}
                        </div>
                    )}
                    {flash?.success && (
                        <div className="mb-4 p-4 bg-green-50 border border-green-200 rounded-lg text-green-700">
                            {flash.success}
                        </div>
                    )}

                    {/* Quizzes Grid */}
                    {quizzes && quizzes.length > 0 ? (
                        <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                            {quizzes.map((item) => {
                                const quiz = item.quiz;
                                const assignment = item.assignment;
                                const attemptStatus = getAttemptStatus(quiz.id);

                                return (
                                    <div key={quiz.id} className="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden hover:shadow-md transition-shadow">
                                        {/* Card Header */}
                                        <div className="bg-gradient-to-r from-blue-500 to-blue-600 p-4">
                                            <h3 className="text-white font-semibold text-lg truncate">{quiz.titulo}</h3>
                                            {quiz.module && (
                                                <p className="text-blue-100 text-sm mt-1">Módulo: {quiz.module.nome}</p>
                                            )}
                                        </div>

                                        {/* Card Body */}
                                        <div className="p-4">
                                            {quiz.descricao && (
                                                <p className="text-gray-600 text-sm mb-3 line-clamp-2">{quiz.descricao}</p>
                                            )}

                                            {/* Sections Preview */}
                                            {quiz.sections && quiz.sections.length > 0 && (
                                                <div className="mb-3 p-2 bg-blue-50 rounded border border-blue-100">
                                                    <p className="text-xs font-semibold text-blue-800 mb-1">Estrutura:</p>
                                                    <div className="space-y-1">
                                                        {quiz.sections.slice(0, 3).map((section, idx) => {
                                                            const sectionQuestions = section.questions || [];
                                                            return (
                                                                <p key={section.id} className="text-xs text-blue-700">
                                                                    • {section.titulo || `Secção ${idx + 1}`} ({sectionQuestions.length} {sectionQuestions.length === 1 ? 'pergunta' : 'perguntas'})
                                                                </p>
                                                            );
                                                        })}
                                                        {quiz.sections.length > 3 && (
                                                            <p className="text-xs text-blue-600 italic">
                                                                + {quiz.sections.length - 3} {quiz.sections.length - 3 === 1 ? 'secção' : 'secções'} mais
                                                            </p>
                                                        )}
                                                    </div>
                                                </div>
                                            )}

                                            <div className="space-y-2 text-sm">
                                                {quiz.tempo_limite && (
                                                    <p className="flex items-center text-gray-500">
                                                        <svg className="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                        </svg>
                                                        Tempo limite: {quiz.tempo_limite} minutos
                                                    </p>
                                                )}
                                                {quiz.sections && quiz.sections.length > 0 ? (
                                                    <div className="flex items-center gap-2 flex-wrap">
                                                        <p className="text-gray-500">
                                                            {quiz.questions?.length || 0} {quiz.questions?.length === 1 ? 'pergunta' : 'perguntas'}
                                                        </p>
                                                        {quiz.pontuacao_maxima && (
                                                            <>
                                                                <span className="text-gray-400">•</span>
                                                                <p className="text-gray-500">
                                                                    {quiz.pontuacao_maxima} pontos
                                                                </p>
                                                            </>
                                                        )}
                                                    </div>
                                                ) : (
                                                    <p className="flex items-center text-gray-500">
                                                        <svg className="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                                                        </svg>
                                                        {quiz.questions?.length || 0} {quiz.questions?.length === 1 ? 'questão' : 'questões'}
                                                        {quiz.pontuacao_maxima && ` • ${quiz.pontuacao_maxima} pontos`}
                                                    </p>
                                                )}
                                                {item.available_until && (
                                                    <p className="flex items-center text-orange-600">
                                                        <svg className="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                                        </svg>
                                                        Prazo: {formatDate(item.available_until)}
                                                    </p>
                                                )}
                                            </div>

                                            {/* Status Badge */}
                                            {attemptStatus && (
                                                <div className="mt-3">
                                                    <span className={`inline-block px-3 py-1 rounded-full text-xs font-semibold ${attemptStatus.color}`}>
                                                        {attemptStatus.label}
                                                    </span>
                                                </div>
                                            )}
                                        </div>

                                        {/* Card Footer */}
                                        <div className="px-4 pb-4">
                                            {attemptStatus?.label.includes('Avaliado') ? (
                                                <Link
                                                    href={route('academy.trainee.quiz-attempts.show', attempts[quiz.id].id)}
                                                    className="inline-flex items-center justify-center w-full px-4 py-2 bg-accent hover:bg-accent-hover hover:scale-105 border border-transparent rounded-3xl font-semibold text-white focus:outline-none focus:ring-2 focus:ring-accent focus:ring-offset-2 transition-all duration-500 ease-in-out"
                                                >
                                                    Ver Resultado
                                                </Link>
                                            ) : attemptStatus?.label === 'Em progresso' ? (
                                                <Link
                                                    href={route('academy.trainee.quizzes.start', quiz.id)}
                                                    method="post"
                                                    as="button"
                                                    className="inline-flex items-center justify-center w-full px-4 py-2 bg-yellow-500 hover:bg-yellow-600 hover:scale-105 border border-transparent rounded-3xl font-semibold text-white focus:outline-none focus:ring-2 focus:ring-yellow-500 focus:ring-offset-2 transition-all duration-500 ease-in-out"
                                                >
                                                    Continuar Teste de Avaliação
                                                </Link>
                                            ) : attemptStatus?.label === 'Submetido' ? (
                                                <Link
                                                    href={route('academy.trainee.quiz-attempts.show', attempts[quiz.id].id)}
                                                    className="inline-flex items-center justify-center w-full px-4 py-2 bg-yellow-500 hover:bg-yellow-600 hover:scale-105 border border-transparent rounded-3xl font-semibold text-white focus:outline-none focus:ring-2 focus:ring-yellow-500 focus:ring-offset-2 transition-all duration-500 ease-in-out"
                                                >
                                                    Ver Submissão
                                                </Link>
                                            ) : (
                                                <Link
                                                    href={route('academy.trainee.quizzes.start', quiz.id)}
                                                    method="post"
                                                    as="button"
                                                    className="inline-flex items-center justify-center w-full px-4 py-2 bg-accent hover:bg-accent-hover hover:scale-105 border border-transparent rounded-3xl font-semibold text-white focus:outline-none focus:ring-2 focus:ring-accent focus:ring-offset-2 transition-all duration-500 ease-in-out"
                                                >
                                                    Iniciar Teste de Avaliação
                                                </Link>
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    ) : (
                        <div className="bg-white rounded-lg shadow-sm p-8 text-center">
                            <div className="mx-auto w-16 h-16 bg-gray-100 rounded-full flex items-center justify-center mb-4">
                                <svg className="w-8 h-8 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                                </svg>
                            </div>
                            <h3 className="text-lg font-semibold text-gray-900 mb-2">Nenhum teste de avaliação disponível</h3>
                            <p className="text-gray-500">
                                Ainda não tem testes de avaliação atribuídos. Quando um formador lhe atribuir um teste de avaliação, ele aparecerá aqui.
                            </p>
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

