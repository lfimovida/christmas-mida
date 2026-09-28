import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router } from '@inertiajs/react';
import { handleToast } from '@/Components/toast';
import { FaQuestionCircle, FaReply } from 'react-icons/fa';

/**
 * Academia (formador / Diretor da Academia) — perguntas dos formandos nos
 * vídeos da formação, com formulário de resposta. As respostas ficam visíveis
 * no separador "Perguntas e Respostas" da Área do Formando.
 */

function ReplyForm({ questionId }) {
    const [body, setBody] = useState('');
    const [busy, setBusy] = useState(false);

    const submit = (e) => {
        e.preventDefault();
        if (!body.trim() || busy) return;
        setBusy(true);
        router.post(route('academy.trainer.questions.reply', questionId), { body }, {
            preserveScroll: true,
            onSuccess: () => {
                setBody('');
                handleToast({ message: 'Resposta enviada', type: 'success' });
            },
            onError: (errs) => handleToast({ message: 'Não foi possível responder', description: Object.values(errs)[0], type: 'error' }),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <form onSubmit={submit} className="mt-3 flex items-end gap-2">
            <textarea
                value={body}
                onChange={(e) => setBody(e.target.value)}
                rows={2}
                maxLength={2000}
                placeholder="Escreve a resposta…"
                className="flex-1 rounded-2xl border border-neutral-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-accent"
            />
            <button
                type="submit"
                disabled={!body.trim() || busy}
                className="inline-flex items-center gap-2 rounded-full bg-accent hover:bg-accent-hover text-accent-foreground px-4 py-2 text-sm font-bold disabled:opacity-40 transition-colors"
            >
                <FaReply /> Responder
            </button>
        </form>
    );
}

export default function VideoQuestions({ auth, questions = [] }) {
    const formatDate = (iso) =>
        iso ? new Date(iso).toLocaleDateString('pt-PT', { day: '2-digit', month: '2-digit', year: 'numeric' }) : '';

    const pending = questions.filter((q) => q.replies.length === 0);
    const answered = questions.filter((q) => q.replies.length > 0);

    const QuestionCard = ({ q }) => (
        <div className="bg-white rounded-2xl shadow-sm p-5">
            <div className="flex items-center justify-between gap-2 mb-1">
                <p className="text-sm font-bold text-neutral-900">{q.author}</p>
                <span className="text-xs text-neutral-600">{formatDate(q.created_at)}</span>
            </div>
            <p className="text-xs text-neutral-600 mb-2">
                {q.module ? `${q.module} · ` : ''}Vídeo: <span className="font-semibold">{q.video || '-'}</span>
            </p>
            <p className="text-sm text-neutral-800 whitespace-pre-wrap">{q.body}</p>

            {q.replies.length > 0 && (
                <div className="mt-3 space-y-2 border-l-2 border-accent pl-3">
                    {q.replies.map((r) => (
                        <div key={r.id}>
                            <div className="flex items-center justify-between gap-2">
                                <p className="text-xs font-bold text-primary">{r.author}</p>
                                <span className="text-xs text-neutral-600">{formatDate(r.created_at)}</span>
                            </div>
                            <p className="text-sm text-neutral-800 whitespace-pre-wrap">{r.body}</p>
                        </div>
                    ))}
                </div>
            )}

            <ReplyForm questionId={q.id} />
        </div>
    );

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Perguntas dos Formandos" />

            <div className="py-6 sm:py-10">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    <h1 className="font-black text-2xl sm:text-3xl text-primary mb-6 flex items-center gap-3">
                        <FaQuestionCircle className="text-accent-ink" /> Perguntas dos Formandos
                    </h1>

                    {questions.length === 0 ? (
                        <div className="bg-white rounded-2xl shadow-sm p-10 text-center text-neutral-600">
                            Ainda não há perguntas de formandos nos vídeos da formação.
                        </div>
                    ) : (
                        <div className="space-y-6">
                            {pending.length > 0 && (
                                <section>
                                    <h2 className="font-extrabold text-lg text-primary mb-3">
                                        Por responder ({pending.length})
                                    </h2>
                                    <div className="space-y-4">
                                        {pending.map((q) => <QuestionCard key={q.id} q={q} />)}
                                    </div>
                                </section>
                            )}

                            {answered.length > 0 && (
                                <section>
                                    <h2 className="font-extrabold text-lg text-primary mb-3">
                                        Respondidas ({answered.length})
                                    </h2>
                                    <div className="space-y-4">
                                        {answered.map((q) => <QuestionCard key={q.id} q={q} />)}
                                    </div>
                                </section>
                            )}
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
