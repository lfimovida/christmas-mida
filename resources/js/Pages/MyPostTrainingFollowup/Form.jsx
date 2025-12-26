import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router, useForm } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextAreaInput from '@/Components/TextAreaInput';

export default function Form({ auth, submission, questions }) {
    const [answers, setAnswers] = useState(() => {
        const initialAnswers = {};
        questions.forEach((q) => {
            initialAnswers[q.id] = q.answer?.answer_text || '';
        });
        return initialAnswers;
    });

    const { data, setData, post, put, processing, errors } = useForm({
        answers: questions.map((q) => ({
            question_id: q.id,
            answer_text: answers[q.id] || '',
        })),
    });

    const handleAnswerChange = (questionId, value) => {
        setAnswers((prev) => ({ ...prev, [questionId]: value }));
        setData('answers', questions.map((q) => ({
            question_id: q.id,
            answer_text: q.id === questionId ? value : (answers[q.id] || ''),
        })));
    };

    const handleSaveDraft = (e) => {
        e.preventDefault();
        put(route('my-post-training-followup.update', submission.id), {
            preserveScroll: true,
        });
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        post(route('my-post-training-followup.submit', submission.id), {
            preserveScroll: true,
        });
    };

    const canEdit = submission.status !== 'reviewed';

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`Formulário - ${submission.question_set.name}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight mb-2">
                            {submission.question_set.name}
                        </h2>
                        <p className="text-gray-600">
                            Versão {submission.version.version_number} - 
                            {submission.question_set.type === 'academy' ? ' Academia' : ' Marketing'}
                        </p>
                    </div>

                    <form onSubmit={handleSubmit} className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        <div className="space-y-6">
                            {questions.map((question, index) => (
                                <div key={question.id} className="border-b border-gray-200 pb-6 last:border-0">
                                    <label className="block text-sm font-medium text-gray-700 mb-2">
                                        Pergunta {index + 1}: {question.question_text}
                                    </label>
                                    <TextAreaInput
                                        value={answers[question.id] || ''}
                                        onChange={(e) => handleAnswerChange(question.id, e.target.value)}
                                        disabled={!canEdit}
                                        className="w-full"
                                        rows={4}
                                    />
                                    {errors[`answers.${index}.answer_text`] && (
                                        <p className="mt-1 text-sm text-red-600">{errors[`answers.${index}.answer_text`]}</p>
                                    )}
                                </div>
                            ))}
                        </div>

                        {canEdit && (
                            <div className="mt-6 flex gap-3 justify-end">
                                <SecondaryButton type="button" onClick={handleSaveDraft} disabled={processing}>
                                    Guardar Rascunho
                                </SecondaryButton>
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? 'A submeter...' : 'Submeter Formulário'}
                                </PrimaryButton>
                            </div>
                        )}

                        {!canEdit && (
                            <div className="mt-6 p-4 bg-yellow-50 border border-yellow-200 rounded-lg">
                                <p className="text-sm text-yellow-800">
                                    Este formulário já foi revisado e não pode ser editado.
                                </p>
                            </div>
                        )}
                    </form>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

