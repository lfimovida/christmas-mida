import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';

export default function Quizzes({ auth, quizzes, attempts }) {
    const getAttemptStatus = (quizId) => {
        const attempt = attempts?.[quizId];
        if (!attempt) return null;
        
        switch (attempt.status) {
            case 'completed':
                return { label: 'Submetido', color: 'bg-yellow-100 text-yellow-800' };
            case 'graded':
                return { label: `Avaliado: ${attempt.score}%`, color: 'bg-green-100 text-green-800' };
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
            <Head title="Meus Quizzes" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Header */}
                    <div className="mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">Meus Quizzes</h2>
                        <p className="text-gray-600 mt-1">Quizzes disponíveis para realizar</p>
                    </div>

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

                                            <div className="space-y-2 text-sm">
                                                {quiz.tempo_limite && (
                                                    <p className="flex items-center text-gray-500">
                                                        <svg className="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                        </svg>
                                                        Tempo limite: {quiz.tempo_limite} minutos
                                                    </p>
                                                )}
                                                <p className="flex items-center text-gray-500">
                                                    <svg className="w-4 h-4 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2" />
                                                    </svg>
                                                    {quiz.questions?.length || '?'} questões
                                                </p>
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
                                                <Link href={route('academy.quiz-attempts.show', attempts[quiz.id].id)}>
                                                    <PrimaryButton className="w-full justify-center">
                                                        Ver Resultado
                                                    </PrimaryButton>
                                                </Link>
                                            ) : attemptStatus?.label === 'Em progresso' ? (
                                                <Link href={route('academy.quiz-attempts.show', attempts[quiz.id].id)}>
                                                    <PrimaryButton className="w-full justify-center bg-yellow-500 hover:bg-yellow-600">
                                                        Continuar Quiz
                                                    </PrimaryButton>
                                                </Link>
                                            ) : attemptStatus?.label === 'Submetido' ? (
                                                <PrimaryButton className="w-full justify-center" disabled>
                                                    A aguardar avaliação
                                                </PrimaryButton>
                                            ) : (
                                                <Link href={route('academy.quizzes.start', quiz.id)} method="post" as="button" className="w-full">
                                                    <PrimaryButton className="w-full justify-center">
                                                        Iniciar Quiz
                                                    </PrimaryButton>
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
                            <h3 className="text-lg font-semibold text-gray-900 mb-2">Nenhum quiz disponível</h3>
                            <p className="text-gray-500">
                                Ainda não tem quizzes atribuídos. Quando um formador lhe atribuir um quiz, ele aparecerá aqui.
                            </p>
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

