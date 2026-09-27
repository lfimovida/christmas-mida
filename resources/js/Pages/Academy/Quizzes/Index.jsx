import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';

export default function Index({ auth, quizzes, isTrainer, isAcademyDirector = false }) {
    // Detect if we're in the trainer context based on URL
    const isTrainerContext = typeof window !== 'undefined' && window.location.pathname.includes('/academia/formador/');

    // Determine route prefix based on context
    const routePrefix = isTrainerContext ? 'academy.trainer.quizzes' : 'academy.quizzes';

    // Only show management buttons in the correct context
    const canManage = isTrainerContext ? isTrainer : isAcademyDirector;

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Testes de Avaliação" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">Testes de Avaliação</h2>
                        {canManage && (
                            <div className="flex gap-2">
                                <Link href={route(routePrefix.replace('.quizzes', '.drafts') + '.index')}>
                                    <SecondaryButton>Ver Rascunhos</SecondaryButton>
                                </Link>
                                <Link href={route(`${routePrefix}.create`)}>
                                    <PrimaryButton>+ Criar Teste de Avaliação</PrimaryButton>
                                </Link>
                            </div>
                        )}
                    </div>

                    {/* Empty State */}
                    {(!quizzes || quizzes.length === 0) ? (
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <div className="p-8 sm:p-12 text-center">
                                <div className="mx-auto w-16 h-16 bg-gray-100 rounded-full flex items-center justify-center mb-4">
                                    <svg className="w-8 h-8 text-neutral-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01" />
                                    </svg>
                                </div>
                                <h3 className="text-lg font-semibold text-gray-900 mb-2">Nenhum teste de avaliação criado</h3>
                                <p className="text-gray-500 mb-6">
                                    {isTrainer
                                        ? "Ainda não criou nenhum teste de avaliação."
                                        : "Crie o primeiro teste de avaliação para avaliar os formandos."}
                                </p>
                                {canManage && (
                                    <Link href={route(`${routePrefix}.create`)}>
                                        <PrimaryButton>Criar Primeiro Teste de Avaliação</PrimaryButton>
                                    </Link>
                                )}
                            </div>
                        </div>
                    ) : (
                        <>
                            {/* Mobile Cards */}
                            <div className="block sm:hidden space-y-4">
                                {quizzes.map((quiz) => (
                                    <div key={quiz.id} className="bg-white rounded-lg shadow-sm p-4">
                                        <div className="flex justify-between items-start mb-2">
                                            <div className="flex-1">
                                                <div className="flex items-center gap-2 flex-wrap">
                                                    <h3 className="font-semibold text-gray-900">{quiz.titulo}</h3>
                                                    {!quiz.is_created_by_current_user && (
                                                        <>
                                                            {quiz.is_academy_director_quiz && (
                                                                <span className="inline-block px-2 py-0.5 rounded-full text-xs font-semibold bg-accent-light text-accent-ink">
                                                                    Diretor Academia
                                                                </span>
                                                            )}
                                                            {!quiz.is_academy_director_quiz && quiz.trainer?.user?.name && (
                                                                <span className="inline-block px-2 py-0.5 rounded-full text-xs font-semibold bg-blue-100 text-blue-800">
                                                                    Formador: {quiz.trainer.user.name}
                                                                </span>
                                                            )}
                                                        </>
                                                    )}
                                                </div>
                                            </div>
                                            <span className={`px-2 py-1 rounded-full text-xs font-semibold ${quiz.is_active ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-800'}`}>
                                                {quiz.is_active ? 'Ativo' : 'Arquivado'}
                                            </span>
                                        </div>
                                        <div className="text-sm text-gray-600 space-y-1 mb-3">
                                            <p><span className="font-medium">Módulo:</span> {quiz.module?.nome || <span className="text-amber-600 italic">Não definido</span>}</p>
                                            <p><span className="font-medium">Pontuação Máxima:</span> {quiz.pontuacao_maxima}</p>
                                            {quiz.tempo_limite && (
                                                <p><span className="font-medium">Tempo Limite:</span> {quiz.tempo_limite} min</p>
                                            )}
                                        </div>
                                        <div className="flex gap-2">
                                            <Link href={route(`${routePrefix}.show`, quiz.id)} className="flex-1">
                                                <SecondaryButton className="w-full text-sm">Ver Detalhes</SecondaryButton>
                                            </Link>
                                        </div>
                                    </div>
                                ))}
                            </div>

                            {/* Desktop Table */}
                            <div className="hidden sm:block bg-white overflow-hidden shadow-sm sm:rounded-lg">
                                <div className="p-6 overflow-x-auto">
                                    <table className="min-w-full divide-y divide-gray-200">
                                        <thead>
                                            <tr>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Título</th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Módulo</th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Pontuação</th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Tempo</th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Estado</th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Ações</th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-gray-200">
                                            {quizzes.map((quiz) => (
                                                <tr key={quiz.id} className="hover:bg-gray-50">
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                        <div className="flex items-center gap-2">
                                                            <span className="font-medium">{quiz.titulo}</span>
                                                            {!quiz.is_created_by_current_user && (
                                                                <>
                                                                    {quiz.is_academy_director_quiz && (
                                                                        <span className="inline-block px-2 py-0.5 rounded-full text-xs font-semibold bg-accent-light text-accent-ink">
                                                                            Diretor Academia
                                                                        </span>
                                                                    )}
                                                                    {!quiz.is_academy_director_quiz && quiz.trainer?.user?.name && (
                                                                        <span className="inline-block px-2 py-0.5 rounded-full text-xs font-semibold bg-blue-100 text-blue-800">
                                                                            Formador: {quiz.trainer.user.name}
                                                                        </span>
                                                                    )}
                                                                </>
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                        {quiz.module?.nome || <span className="text-amber-600 italic text-sm">Não definido</span>}
                                                    </td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">{quiz.pontuacao_maxima}</td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                        {quiz.tempo_limite ? `${quiz.tempo_limite} min` : '-'}
                                                    </td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                        <span className={`px-2 py-1 rounded-full text-xs font-semibold ${quiz.is_active ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-800'}`}>
                                                            {quiz.is_active ? 'Ativo' : 'Inativo'}
                                                        </span>
                                                    </td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                        <Link href={route(`${routePrefix}.show`, quiz.id)}>
                                                            <SecondaryButton className="text-sm">Ver Detalhes</SecondaryButton>
                                                        </Link>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

