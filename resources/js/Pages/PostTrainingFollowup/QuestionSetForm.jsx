import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router, useForm } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';

export default function QuestionSetForm({ auth, questionSet, type }) {
    const typeLabel = type === 'academy' ? 'Academia' : 'Marketing';
    
    const initialQuestions = questionSet?.active_version?.questions || [];
    const [questions, setQuestions] = useState(
        initialQuestions.length > 0 
            ? initialQuestions.map((q, idx) => ({ id: q.id, question_text: q.question_text, order: q.order || idx }))
            : [{ question_text: '', order: 0 }]
    );

    const { data, setData, post, processing, errors } = useForm({
        name: questionSet?.name || `Acompanhamento Pós-Formação - ${typeLabel}`,
        description: questionSet?.description || '',
        questions: questions.map((q, idx) => ({
            question_text: q.question_text,
            order: q.order !== undefined ? q.order : idx,
        })),
    });

    const addQuestion = () => {
        setQuestions([...questions, { question_text: '', order: questions.length }]);
    };

    const removeQuestion = (index) => {
        setQuestions(questions.filter((_, i) => i !== index).map((q, idx) => ({ ...q, order: idx })));
    };

    const updateQuestion = (index, field, value) => {
        const updated = [...questions];
        updated[index] = { ...updated[index], [field]: value };
        setQuestions(updated);
        setData('questions', updated.map((q, idx) => ({
            question_text: q.question_text,
            order: q.order !== undefined ? q.order : idx,
        })));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        post(route('post-training-followup.store'), {
            preserveScroll: true,
        });
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`${questionSet ? 'Editar' : 'Criar'} Conjunto de Perguntas - ${typeLabel}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    <h2 className="font-semibold text-2xl text-gray-800 leading-tight mb-6">
                        {questionSet ? 'Editar' : 'Criar'} Conjunto de Perguntas - {typeLabel}
                    </h2>

                    <form onSubmit={handleSubmit} className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        <div className="space-y-6">
                            <div>
                                <label className="block text-sm font-medium text-gray-700 mb-2">
                                    Nome do Conjunto de Perguntas
                                </label>
                                <TextInput
                                    value={data.name}
                                    onChange={(e) => setData('name', e.target.value)}
                                    className="w-full"
                                />
                                {errors.name && <p className="mt-1 text-sm text-red-600">{errors.name}</p>}
                            </div>

                            <div>
                                <label className="block text-sm font-medium text-gray-700 mb-2">
                                    Descrição (Opcional)
                                </label>
                                <textarea
                                    value={data.description}
                                    onChange={(e) => setData('description', e.target.value)}
                                    className="w-full border-gray-300 focus:border-primary focus:ring-primary rounded-md shadow-sm"
                                    rows={3}
                                />
                            </div>

                            <div>
                                <div className="flex justify-between items-center mb-4">
                                    <label className="block text-sm font-medium text-gray-700">
                                        Perguntas
                                    </label>
                                    <SecondaryButton type="button" onClick={addQuestion}>
                                        + Adicionar Pergunta
                                    </SecondaryButton>
                                </div>

                                <div className="space-y-4">
                                    {questions.map((question, index) => (
                                        <div key={index} className="border border-gray-200 rounded-lg p-4">
                                            <div className="flex justify-between items-start mb-2">
                                                <span className="text-sm font-medium text-gray-700">
                                                    Pergunta {index + 1}
                                                </span>
                                                {questions.length > 1 && (
                                                    <button
                                                        type="button"
                                                        onClick={() => removeQuestion(index)}
                                                        className="text-red-600 hover:text-red-800 text-sm"
                                                    >
                                                        Remover
                                                    </button>
                                                )}
                                            </div>
                                            <textarea
                                                value={question.question_text}
                                                onChange={(e) => updateQuestion(index, 'question_text', e.target.value)}
                                                className="w-full border-gray-300 focus:border-primary focus:ring-primary rounded-md shadow-sm"
                                                rows={3}
                                                placeholder="Digite a pergunta aqui..."
                                            />
                                            {errors[`questions.${index}.question_text`] && (
                                                <p className="mt-1 text-sm text-red-600">
                                                    {errors[`questions.${index}.question_text`]}
                                                </p>
                                            )}
                                        </div>
                                    ))}
                                </div>
                                {errors.questions && (
                                    <p className="mt-2 text-sm text-red-600">{errors.questions}</p>
                                )}
                            </div>
                        </div>

                        <div className="mt-6 flex gap-3 justify-end">
                            <SecondaryButton
                                type="button"
                                onClick={() => router.visit(route('post-training-followup.index'))}
                            >
                                Cancelar
                            </SecondaryButton>
                            <PrimaryButton type="submit" disabled={processing}>
                                {processing ? 'A guardar...' : 'Guardar'}
                            </PrimaryButton>
                        </div>
                    </form>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

