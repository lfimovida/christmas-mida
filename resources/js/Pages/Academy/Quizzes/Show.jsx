import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';

export default function Show({ auth, quiz, isAcademyDirector = false, isTrainer = false }) {
    // Detect if we're in the trainer context based on URL
    const isTrainerContext = typeof window !== 'undefined' && window.location.pathname.includes('/academia/formador/');
    const routePrefix = isTrainerContext ? 'academy.trainer.quizzes' : 'academy.quizzes';
    
    // Determine creator display text
    const getCreatorDisplay = () => {
        if (quiz.is_created_by_current_user) {
            return <span className="text-gray-700 font-medium">Eu</span>;
        }
        if (quiz.is_academy_director_quiz) {
            return <span className="text-accent font-semibold">Diretor da Academia</span>;
        }
        return quiz.trainer?.user?.name || '-';
    };

    const getQuestionTypeLabel = (tipo) => {
        const labels = {
            multiple_choice: 'Escolha Múltipla',
            true_false: 'Verdadeiro/Falso',
            text: 'Texto',
        };
        return labels[tipo] || tipo;
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`Teste de Avaliação: ${quiz.titulo}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <div>
                            <h2 className="font-semibold text-2xl text-gray-800 leading-tight">{quiz.titulo}</h2>
                        </div>
                        <div className="flex gap-2">
                            {(isAcademyDirector || isTrainer) && (
                                <>
                                    <Link href={route(`${routePrefix}.assign-form`, quiz.id)}>
                                        <PrimaryButton>Atribuir a Formandos</PrimaryButton>
                                    </Link>
                                    <Link href={route(`${routePrefix}.edit`, quiz.id)}>
                                        <SecondaryButton>Editar</SecondaryButton>
                                    </Link>
                                </>
                            )}
                            <Link href={route(`${routePrefix}.index`)}>
                                <SecondaryButton>Voltar</SecondaryButton>
                            </Link>
                        </div>
                    </div>

                    {/* Quiz Info */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Informações do Teste de Avaliação</h3>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <span className="text-sm text-gray-500">Módulo</span>
                                <p className="font-medium">{quiz.module?.nome || '-'}</p>
                            </div>
                            <div>
                                <span className="text-sm text-gray-500">Formador</span>
                                <p className="font-medium">
                                    {getCreatorDisplay()}
                                </p>
                            </div>
                            <div>
                                <span className="text-sm text-gray-500">Pontuação Máxima</span>
                                <p className="font-medium">{quiz.pontuacao_maxima}</p>
                            </div>
                            <div>
                                <span className="text-sm text-gray-500">Tempo Limite</span>
                                <p className="font-medium">{quiz.tempo_limite ? `${quiz.tempo_limite} minutos` : 'Sem limite'}</p>
                            </div>
                            {quiz.descricao && (
                                <div className="sm:col-span-2">
                                    <span className="text-sm text-gray-500">Descrição</span>
                                    <p className="font-medium">{quiz.descricao}</p>
                                </div>
                            )}
                        </div>
                    </div>

                    {/* Sections and Questions */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        <h3 className="text-lg font-semibold mb-4">
                            Estrutura do Teste de Avaliação
                            {quiz.sections && quiz.sections.length > 0 && (
                                <span className="ml-2 px-2 py-1 rounded text-sm bg-blue-100 text-blue-800">
                                    {quiz.sections.length} {quiz.sections.length === 1 ? 'secção' : 'secções'}
                                </span>
                            )}
                        </h3>

                        {(!quiz.sections || quiz.sections.length === 0) && (!quiz.questions || quiz.questions.length === 0) ? (
                            <p className="text-gray-500 text-center py-8">Nenhuma secção ou pergunta adicionada a este teste de avaliação.</p>
                        ) : (
                            <div className="space-y-6">
                                {quiz.sections && quiz.sections.length > 0 ? (
                                    // Group questions by section
                                    quiz.sections
                                        .sort((a, b) => a.ordem - b.ordem)
                                        .map((section) => {
                                            const sectionQuestions = (section.questions || [])
                                                .sort((a, b) => a.ordem - b.ordem);

                                            return (
                                                <div key={section.id} className="border-2 border-blue-300 rounded-lg p-5 bg-blue-50">
                                                    <div className="mb-4">
                                                        <h4 className="text-lg font-semibold text-blue-900 mb-1">
                                                            {section.titulo || `Secção ${section.ordem + 1}`}
                                                        </h4>
                                                        {section.descricao && (
                                                            <p className="text-sm text-blue-700 mb-2">{section.descricao}</p>
                                                        )}
                                                        <span className="text-xs text-blue-600">
                                                            {sectionQuestions.length} {sectionQuestions.length === 1 ? 'pergunta' : 'perguntas'}
                                                        </span>
                                                    </div>

                                                    {sectionQuestions.length > 0 ? (
                                                        <div className="space-y-4 mt-4">
                                                            {sectionQuestions.map((question, qIndex) => (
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
                                                                        </div>
                                                                    </div>
                                                                    <p className="font-medium mb-3">{question.pergunta}</p>

                                                                    {question.options && question.options.length > 0 && (
                                                                        <div className="space-y-2 ml-4">
                                                                            {question.options.map((option) => (
                                                                                <div
                                                                                    key={option.id}
                                                                                    className={`flex items-center gap-2 p-2 rounded ${
                                                                                        option.is_other_option
                                                                                            ? 'bg-amber-50 border border-amber-300'
                                                                                            : option.is_correct
                                                                                                ? 'bg-green-50 border border-green-200'
                                                                                                : 'bg-gray-50'
                                                                                    }`}
                                                                                >
                                                                                    {option.is_other_option ? (
                                                                                        <>
                                                                                            <svg className="w-4 h-4 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                                                                            </svg>
                                                                                            <span className="text-amber-800 font-medium">{option.opcao}</span>
                                                                                            <span className="text-xs text-amber-700 ml-auto">Avaliação manual</span>
                                                                                        </>
                                                                                    ) : (
                                                                                        <>
                                                                                            <span className={`w-2 h-2 rounded-full ${option.is_correct ? 'bg-green-500' : 'bg-gray-300'}`}></span>
                                                                                            <span className={option.is_correct ? 'text-green-800 font-medium' : ''}>{option.opcao}</span>
                                                                                            {option.is_correct && (
                                                                                                <span className="text-xs text-green-600 ml-auto">Correta</span>
                                                                                            )}
                                                                                        </>
                                                                                    )}
                                                                                </div>
                                                                            ))}
                                                                        </div>
                                                                    )}
                                                                </div>
                                                            ))}
                                                        </div>
                                                    ) : (
                                                        <p className="text-sm text-blue-600 italic mt-2">Esta secção ainda não tem perguntas.</p>
                                                    )}
                                                </div>
                                            );
                                        })
                                ) : (
                                    // Fallback: show questions without sections (shouldn't happen with new logic, but keeping for safety)
                                    <div className="space-y-4">
                                        {quiz.questions && quiz.questions.map((question, index) => (
                                            <div key={question.id} className="border border-gray-200 rounded-lg p-4">
                                                <div className="flex justify-between items-start mb-2">
                                                    <span className="text-sm text-gray-500">Pergunta {index + 1}</span>
                                                    <div className="flex gap-2">
                                                        <span className="text-xs bg-blue-100 text-blue-800 px-2 py-1 rounded">
                                                            {getQuestionTypeLabel(question.tipo)}
                                                        </span>
                                                        <span className="text-xs bg-gray-100 text-gray-800 px-2 py-1 rounded">
                                                            {question.pontuacao} pts
                                                        </span>
                                                    </div>
                                                </div>
                                                <p className="font-medium mb-3">{question.pergunta}</p>

                                                {question.options && question.options.length > 0 && (
                                                    <div className="space-y-2 ml-4">
                                                        {question.options.map((option) => (
                                                            <div
                                                                key={option.id}
                                                                className={`flex items-center gap-2 p-2 rounded ${
                                                                    option.is_other_option
                                                                        ? 'bg-amber-50 border border-amber-300'
                                                                        : option.is_correct
                                                                            ? 'bg-green-50 border border-green-200'
                                                                            : 'bg-gray-50'
                                                                }`}
                                                            >
                                                                {option.is_other_option ? (
                                                                    <>
                                                                        <svg className="w-4 h-4 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                                                        </svg>
                                                                        <span className="text-amber-800 font-medium">{option.opcao}</span>
                                                                        <span className="text-xs text-amber-700 ml-auto">Avaliação manual</span>
                                                                    </>
                                                                ) : (
                                                                    <>
                                                                        <span className={`w-2 h-2 rounded-full ${option.is_correct ? 'bg-green-500' : 'bg-gray-300'}`}></span>
                                                                        <span className={option.is_correct ? 'text-green-800 font-medium' : ''}>{option.opcao}</span>
                                                                        {option.is_correct && (
                                                                            <span className="text-xs text-green-600 ml-auto">Correta</span>
                                                                        )}
                                                                    </>
                                                                )}
                                                            </div>
                                                        ))}
                                                    </div>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

