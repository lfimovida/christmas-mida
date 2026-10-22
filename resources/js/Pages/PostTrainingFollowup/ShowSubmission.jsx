import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextAreaInput from '@/Components/TextAreaInput';
import { handleToast } from '@/Components/toast';

export default function ShowSubmission({ auth, submission, questions, notes, isViewer }) {
    const { flash } = usePage().props;

    const [noteText, setNoteText] = useState('');

    const { data, setData, post, processing, errors } = useForm({
        note: '',
        submission_id: submission.id,
    });

    const getStatusBadge = (status) => {
        const colors = {
            sent: 'bg-yellow-100 text-yellow-800',
            in_progress: 'bg-blue-100 text-blue-800',
            submitted: 'bg-green-100 text-green-800',
            reviewed: 'bg-purple-100 text-purple-800',
        };
        const labels = {
            sent: 'Enviado',
            in_progress: 'Em Progresso',
            submitted: 'Submetido',
            reviewed: 'Revisado',
        };
        return (
            <span className={`px-2 py-1 rounded-full text-xs font-semibold ${colors[status] || 'bg-neutral-50 text-neutral-900'}`}>
                {labels[status] || status}
            </span>
        );
    };

    const handleAddNote = (e) => {
        e.preventDefault();
        post(route('post-training-followup.notes.store'), {
            preserveScroll: true,
            onSuccess: () => {
                setNoteText('');
                handleToast('success', 'Nota adicionada com sucesso.');
            },
        });
    };

    const handleMarkAsReviewed = () => {
        if (confirm('Tem certeza que deseja marcar esta submissão como revisada?')) {
            router.post(route('post-training-followup.mark-reviewed', submission.id), {}, {
                preserveScroll: true,
                onSuccess: () => {
                    handleToast('success', 'Submissão marcada como revisada.');
                },
            });
        }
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
            <Head title={`Submissão - ${submission.user.name}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="mb-6">
                        <SecondaryButton href={route('post-training-followup.index')} className="mb-4">← Voltar</SecondaryButton>
                        <div className="flex justify-between items-center">
                            <h2 className="font-semibold text-2xl text-neutral-900 leading-tight">
                                Submissão - {submission.user.name}
                            </h2>
                            {!isViewer && submission.status !== 'reviewed' && (
                                <PrimaryButton onClick={handleMarkAsReviewed}>
                                    Marcar como Revisado
                                </PrimaryButton>
                            )}
                        </div>
                    </div>

                    {/* Submission Info */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <div className="grid grid-cols-1 md:grid-cols-2 gap-4 mb-4">
                            <div>
                                <label className="block text-sm font-medium text-neutral-800">Utilizador</label>
                                <p className="text-sm text-neutral-900">{submission.user.name}</p>
                                <p className="text-sm text-neutral-600">{submission.user.email}</p>
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-neutral-800">Estado</label>
                                <div className="mt-1">{getStatusBadge(submission.status)}</div>
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-neutral-800">Data de Envio</label>
                                <p className="text-sm text-neutral-900">
                                    {submission.sent_at ? new Date(submission.sent_at).toLocaleString('pt-PT') : '-'}
                                </p>
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-neutral-800">Data de Submissão</label>
                                <p className="text-sm text-neutral-900">
                                    {submission.submitted_at ? new Date(submission.submitted_at).toLocaleString('pt-PT') : '-'}
                                </p>
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-neutral-800">Questionário</label>
                                <p className="text-sm text-neutral-900">{submission.question_set.name}</p>
                            </div>
                            <div>
                                <label className="block text-sm font-medium text-neutral-800">Versão</label>
                                <p className="text-sm text-neutral-900">Versão {submission.version.version_number}</p>
                            </div>
                            {submission.atendeu !== null && submission.atendeu !== undefined && (
                                <div>
                                    <label className="block text-sm font-medium text-neutral-800">Atendeu?</label>
                                    <div className="mt-1">
                                        <span className={`px-2 py-1 rounded-full text-xs font-semibold ${submission.atendeu ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800'}`}>
                                            {submission.atendeu ? 'Sim' : 'Não'}
                                        </span>
                                    </div>
                                </div>
                            )}
                            {submission.filled_by && (
                                <div>
                                    <label className="block text-sm font-medium text-neutral-800">Registado por</label>
                                    <p className="text-sm text-neutral-900">{submission.filled_by.name}</p>
                                </div>
                            )}
                        </div>
                        {submission.observacoes && (
                            <div className="mt-2">
                                <label className="block text-sm font-medium text-neutral-800">Observações</label>
                                <p className="text-sm text-neutral-900 bg-neutral-50 p-3 rounded-lg whitespace-pre-wrap">{submission.observacoes}</p>
                            </div>
                        )}
                    </div>

                    {/* Questions and Answers */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <h3 className="font-semibold text-lg mb-4">Perguntas e Respostas</h3>
                        <div className="space-y-6">
                            {questions.map((question, index) => (
                                <div key={question.id} className="border-b border-neutral-100 pb-4 last:border-b-0">
                                    <div className="mb-2">
                                        <span className="text-sm font-medium text-neutral-600">
                                            Pergunta {index + 1}:
                                        </span>
                                        <p className="text-base font-medium text-neutral-900 mt-1">
                                            {question.question_text}
                                        </p>
                                    </div>
                                    <div className="mt-3">
                                        <label className="block text-sm font-medium text-neutral-800 mb-1">
                                            Resposta:
                                        </label>
                                        {question.answer ? (
                                            <p className="text-sm text-neutral-900 bg-neutral-50 p-3 rounded-lg whitespace-pre-wrap">
                                                {question.answer.answer_text}
                                            </p>
                                        ) : (
                                            <p className="text-sm text-neutral-600 italic">Sem resposta</p>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>

                    {/* Notes Section */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        <h3 className="font-semibold text-lg mb-4">Notas</h3>
                        
                        {/* Add Note Form */}
                        {!isViewer && (
                            <form onSubmit={handleAddNote} className="mb-6">
                                <TextAreaInput
                                    label="Adicionar Nota"
                                    value={noteText}
                                    onChange={(e) => {
                                        setNoteText(e.target.value);
                                        setData('note', e.target.value);
                                    }}
                                    error={errors.note}
                                    rows={3}
                                />
                                <div className="mt-2">
                                    <PrimaryButton type="submit" disabled={processing || !noteText.trim()}>
                                        Adicionar Nota
                                    </PrimaryButton>
                                </div>
                            </form>
                        )}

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
                                                    {!note.is_director && (
                                                        <span className="ml-2 text-xs px-2 py-1 rounded-full bg-neutral-50 text-neutral-900">
                                                            Utilizador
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

