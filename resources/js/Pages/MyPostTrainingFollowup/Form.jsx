import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextAreaInput from '@/Components/TextAreaInput';
import { handleToast } from '@/Components/toast';

export default function Form({ auth, submission, questions, notes = [] }) {
    const { flash } = usePage().props;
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

    const [noteText, setNoteText] = useState('');
    const { data: noteData, setData: setNoteData, post: postNote, processing: noteProcessing, errors: noteErrors } = useForm({
        note: '',
    });

    const canEdit = submission.status !== 'reviewed' && !submission.has_director_notes;

    const handleAddNote = (e) => {
        e.preventDefault();
        postNote(route('my-post-training-followup.note.add', submission.id), {
            preserveScroll: true,
            onSuccess: () => {
                setNoteText('');
                handleToast('success', 'Nota adicionada com sucesso.');
            },
        });
    };

    React.useEffect(() => {
        if (flash?.success) {
            handleToast('success', flash.success);
        }
        if (flash?.error) {
            handleToast('error', flash.error);
        }
    }, [flash]);

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`Formulário - ${submission.question_set.name}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="mb-6">
                        <Link href={route('my-post-training-followup.index')} className="inline-flex items-center text-sm text-neutral-600 hover:text-neutral-800 mb-4">
                            ← Voltar
                        </Link>
                        <h2 className="font-semibold text-2xl text-neutral-900 leading-tight mb-2">
                            {submission.question_set.name}
                        </h2>
                    </div>

                    <form onSubmit={handleSubmit} className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        <div className="space-y-6">
                            {questions.map((question, index) => (
                                <div key={question.id} className="border-b border-neutral-100 pb-6 last:border-0">
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">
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
                                    {submission.has_director_notes 
                                        ? 'Não pode editar este formulário porque o diretor adicionou notas.'
                                        : 'Este formulário já foi revisado e não pode ser editado.'}
                                </p>
                            </div>
                        )}
                    </form>

                    {/* Notes Section */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mt-6">
                        <h3 className="font-semibold text-lg mb-4">Notas</h3>
                        
                        {/* Add Note Form */}
                        <form onSubmit={handleAddNote} className="mb-6">
                            <TextAreaInput
                                label="Adicionar Nota"
                                value={noteText}
                                onChange={(e) => {
                                    setNoteText(e.target.value);
                                    setNoteData('note', e.target.value);
                                }}
                                error={noteErrors.note}
                                rows={3}
                            />
                            <div className="mt-2">
                                <PrimaryButton type="submit" disabled={noteProcessing || !noteText.trim()}>
                                    Adicionar Nota
                                </PrimaryButton>
                            </div>
                        </form>

                        {/* Notes List */}
                        <div className="space-y-4">
                            {notes && notes.length > 0 ? (
                                notes.map((note) => (
                                    <div key={note.id} className={`border rounded-lg p-4 ${note.is_director ? 'border-blue-200 bg-blue-50' : 'border-neutral-100 bg-neutral-50'}`}>
                                        <div className="flex justify-between items-start mb-2">
                                            <div>
                                                <p className="text-sm font-medium text-neutral-900">
                                                    {note.user.name}
                                                    {note.is_director && (
                                                        <span className="ml-2 text-xs px-2 py-1 rounded-full bg-blue-100 text-blue-800">
                                                            Diretor
                                                        </span>
                                                    )}
                                                </p>
                                                <p className="text-xs text-neutral-600">
                                                    {new Date(note.created_at).toLocaleString('pt-PT')}
                                                </p>
                                            </div>
                                        </div>
                                        <p className="text-sm text-neutral-800 whitespace-pre-wrap">{note.note}</p>
                                    </div>
                                ))
                            ) : (
                                <p className="text-sm text-neutral-600 italic">Nenhuma nota adicionada ainda.</p>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

