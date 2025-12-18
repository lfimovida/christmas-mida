import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';

export default function Show({ auth, quiz }) {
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
            <Head title={`Quiz: ${quiz.titulo}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">{quiz.titulo}</h2>
                        <div className="flex gap-2">
                            <Link href={route('academy.quizzes.assign-form', quiz.id)}>
                                <PrimaryButton>Atribuir a Formandos</PrimaryButton>
                            </Link>
                            <Link href={route('academy.quizzes.edit', quiz.id)}>
                                <SecondaryButton>Editar</SecondaryButton>
                            </Link>
                            <Link href={route('academy.quizzes.index')}>
                                <SecondaryButton>Voltar</SecondaryButton>
                            </Link>
                        </div>
                    </div>

                    {/* Quiz Info */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Informações do Quiz</h3>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <span className="text-sm text-gray-500">Módulo</span>
                                <p className="font-medium">{quiz.module?.nome || '-'}</p>
                            </div>
                            <div>
                                <span className="text-sm text-gray-500">Formador</span>
                                <p className="font-medium">{quiz.trainer?.user?.name || '-'}</p>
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

                    {/* Questions */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        <h3 className="text-lg font-semibold mb-4">Perguntas ({quiz.questions?.length || 0})</h3>
                        
                        {(!quiz.questions || quiz.questions.length === 0) ? (
                            <p className="text-gray-500 text-center py-8">Nenhuma pergunta adicionada a este quiz.</p>
                        ) : (
                            <div className="space-y-6">
                                {quiz.questions.map((question, index) => (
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
                                                        className={`flex items-center gap-2 p-2 rounded ${option.is_correct ? 'bg-green-50 border border-green-200' : 'bg-gray-50'}`}
                                                    >
                                                        <span className={`w-2 h-2 rounded-full ${option.is_correct ? 'bg-green-500' : 'bg-gray-300'}`}></span>
                                                        <span className={option.is_correct ? 'text-green-800 font-medium' : ''}>{option.opcao}</span>
                                                        {option.is_correct && (
                                                            <span className="text-xs text-green-600 ml-auto">Correta</span>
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
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

