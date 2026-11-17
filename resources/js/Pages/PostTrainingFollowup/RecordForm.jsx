import React, { useMemo, useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextAreaInput from '@/Components/TextAreaInput';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';

/**
 * LF-262 — "Formulário de Acompanhamento de 30 dias" recorded by the Diretor(a)
 * de Academia during a call. Reworked to the Adobe XD (academia-fase1 screens
 * 08 -> 05 "se sim" / 09 "se não").
 *
 * Step 1 (screen 08): quem, Atendeu? SIM/NÃO, Observações.
 * Step 2: SIM -> full questionnaire (screen 05); NÃO -> just confirm (screen 09).
 */
/**
 * Renders any server-side rejection of the step-1 fields on step 2, so a
 * failed submit is never invisible (the step-1 block is unmounted by then).
 */
function StepTwoErrors({ errors }) {
    const messages = [errors.atendeu, errors.user_id, errors.observacoes, errors.error].filter(Boolean);
    if (messages.length === 0) return null;
    return (
        <div className="mb-4 rounded-2xl bg-red-50 border border-red-200 p-4 space-y-1">
            {messages.map((message, i) => (
                <p key={i} className="text-sm text-red-700">{message}</p>
            ))}
        </div>
    );
}

export default function RecordForm({ auth, questionSet, users = [], preselectedUserId = null }) {
    const version = questionSet.active_version;
    const questions = version?.questions ?? [];

    const [step, setStep] = useState(1);

    // atendeu is stored as a NUMBER (1 = sim, 0 = não, '' = unset). Inertia's
    // useForm posts form state verbatim, so the gate must already be the
    // boolean-coercible value the server expects ('atendeu' => 'boolean') — a
    // submit-time transform() is dropped by useForm's memoized closure.
    const { data, setData, post, processing, errors } = useForm({
        user_id: preselectedUserId ? String(preselectedUserId) : '',
        question_set_version_id: version?.id ?? '',
        atendeu: '', // '', 1, 0
        consultor_nome: '',
        observacoes: '',
        answers: questions.map((q) => ({ question_id: q.id, answer_text: '' })),
    });

    const selectedUser = useMemo(
        () => users.find((u) => String(u.id) === String(data.user_id)) || null,
        [users, data.user_id]
    );

    const step1Valid = data.user_id && (data.atendeu === 1 || data.atendeu === 0) && data.observacoes.trim();

    const goToStep2 = () => {
        if (!step1Valid) return;
        setStep(2);
    };

    const setAnswer = (index, value) => {
        setData(
            'answers',
            data.answers.map((a, i) => (i === index ? { ...a, answer_text: value } : a))
        );
    };

    const submit = (e) => {
        e.preventDefault();
        // No transform(): form state already holds the exact payload (atendeu is
        // a number, consultor_nome is tracked on user change). recordStore
        // ignores the answers when atendeu is falsy, so posting them is harmless.
        post(route('post-training-followup.record.store'), {
            preserveScroll: true,
        });
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Registar Acompanhamento" />

            <div className="py-6 sm:py-12">
                <div className="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="mb-6">
                        <Link
                            href={route('post-training-followup.index')}
                            className="inline-flex items-center text-sm text-neutral-600 hover:text-neutral-800 mb-4"
                        >
                            ← Voltar
                        </Link>
                        <p className="text-xs font-semibold uppercase tracking-wide text-secondary">Formulário de</p>
                        <h2 className="font-bold text-2xl sm:text-3xl text-primary uppercase leading-tight">
                            Acompanhamento de 30 dias
                        </h2>
                    </div>

                    <form onSubmit={submit}>
                        {/* Step 1 — quem / atendeu / observações (XD screen 08) */}
                        {step === 1 && (
                            <div className="bg-white shadow-sm sm:rounded-2xl p-6 space-y-6">
                                <div>
                                    <InputLabel htmlFor="user_id" value="Nome do consultor ou diretor de equipa? *" />
                                    <select
                                        id="user_id"
                                        value={data.user_id}
                                        onChange={(e) => {
                                            const id = e.target.value;
                                            const u = users.find((x) => String(x.id) === String(id));
                                            setData((prev) => ({ ...prev, user_id: id, consultor_nome: u?.name || '' }));
                                        }}
                                        className="mt-1 block w-full border-none bg-primary-light rounded-full focus:ring-0 text-black"
                                        required
                                    >
                                        <option value="">Selecionar...</option>
                                        {users.map((u) => (
                                            <option key={u.id} value={u.id}>
                                                {u.name} ({u.email})
                                            </option>
                                        ))}
                                    </select>
                                    <InputError message={errors.user_id} className="mt-2" />
                                </div>

                                <div>
                                    <InputLabel value="Atendeu? *" />
                                    <div className="mt-2 space-y-2">
                                        <label className="flex items-center gap-3 bg-primary-light rounded-2xl px-4 py-2 cursor-pointer">
                                            <input
                                                type="radio"
                                                name="atendeu"
                                                value={1}
                                                checked={data.atendeu === 1}
                                                onChange={(e) => setData('atendeu', Number(e.target.value))}
                                                className="text-primary focus:ring-primary"
                                            />
                                            <span className="text-sm text-neutral-900">Sim</span>
                                        </label>
                                        <label className="flex items-center gap-3 bg-primary-light rounded-2xl px-4 py-2 cursor-pointer">
                                            <input
                                                type="radio"
                                                name="atendeu"
                                                value={0}
                                                checked={data.atendeu === 0}
                                                onChange={(e) => setData('atendeu', Number(e.target.value))}
                                                className="text-primary focus:ring-primary"
                                            />
                                            <span className="text-sm text-neutral-900">Não</span>
                                        </label>
                                    </div>
                                    <InputError message={errors.atendeu} className="mt-2" />
                                </div>

                                <div>
                                    <TextAreaInput
                                        title="Observações"
                                        value={data.observacoes}
                                        onChange={(e) => setData('observacoes', e.target.value)}
                                        errorMessage={errors.observacoes}
                                        rows={4}
                                    />
                                </div>

                                <div className="flex justify-start pt-2">
                                    <PrimaryButton type="button" onClick={goToStep2} disabled={!step1Valid}>
                                        Seguinte
                                    </PrimaryButton>
                                </div>
                            </div>
                        )}

                        {/* Step 2 SIM — questionário (XD screen 05) */}
                        {step === 2 && data.atendeu === 1 && (
                            <div className="bg-white shadow-sm sm:rounded-2xl overflow-hidden">
                                <div className="bg-primary px-6 py-4">
                                    <h3 className="text-white font-bold uppercase tracking-wide">Questionário</h3>
                                </div>
                                <div className="p-6 space-y-5">
                                    <StepTwoErrors errors={errors} />
                                    {questions.map((q, index) => (
                                        <div key={q.id}>
                                            <TextAreaInput
                                                title={q.question_text}
                                                value={data.answers[index]?.answer_text || ''}
                                                onChange={(e) => setAnswer(index, e.target.value)}
                                                rows={2}
                                            />
                                        </div>
                                    ))}
                                    {errors.answers && (
                                        <p className="text-sm text-red-600">{errors.answers}</p>
                                    )}
                                    <div className="flex flex-col sm:flex-row gap-3 pt-2">
                                        <SecondaryButton type="button" onClick={() => setStep(1)} disabled={processing}>
                                            Voltar
                                        </SecondaryButton>
                                        <PrimaryButton type="submit" disabled={processing}>
                                            {processing ? 'A enviar...' : 'Enviar'}
                                        </PrimaryButton>
                                    </div>
                                </div>
                            </div>
                        )}

                        {/* Step 2 NÃO — confirmar (XD screen 09) */}
                        {step === 2 && data.atendeu === 0 && (
                            <div className="bg-white shadow-sm sm:rounded-2xl p-6">
                                <StepTwoErrors errors={errors} />
                                <p className="text-neutral-800 mb-4">Clique em Enviar para terminar.</p>
                                <div className="flex flex-col sm:flex-row gap-3">
                                    <SecondaryButton type="button" onClick={() => setStep(1)} disabled={processing}>
                                        Voltar
                                    </SecondaryButton>
                                    <PrimaryButton type="submit" disabled={processing}>
                                        {processing ? 'A enviar...' : 'Enviar'}
                                    </PrimaryButton>
                                </div>
                            </div>
                        )}
                    </form>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
