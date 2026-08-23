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
export default function RecordForm({ auth, questionSet, users = [], preselectedUserId = null }) {
    const version = questionSet.active_version;
    const questions = version?.questions ?? [];

    const [step, setStep] = useState(1);

    const { data, setData, post, processing, errors, transform } = useForm({
        user_id: preselectedUserId ? String(preselectedUserId) : '',
        question_set_version_id: version?.id ?? '',
        atendeu: '', // '', 'sim', 'nao'
        consultor_nome: '',
        observacoes: '',
        answers: questions.map((q) => ({ question_id: q.id, answer_text: '' })),
    });

    const selectedUser = useMemo(
        () => users.find((u) => String(u.id) === String(data.user_id)) || null,
        [users, data.user_id]
    );

    const step1Valid = data.user_id && (data.atendeu === 'sim' || data.atendeu === 'nao') && data.observacoes.trim();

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
        const atendeu = data.atendeu === 'sim';
        transform((payload) => ({
            user_id: payload.user_id,
            question_set_version_id: payload.question_set_version_id,
            atendeu: atendeu ? 1 : 0,
            consultor_nome: selectedUser?.name || payload.consultor_nome || '',
            observacoes: payload.observacoes,
            answers: atendeu ? payload.answers : [],
        }));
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
                            className="inline-flex items-center text-sm text-gray-500 hover:text-gray-700 mb-4"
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
                            <div className="bg-white shadow-sm sm:rounded-3xl p-6 space-y-6">
                                <div>
                                    <InputLabel htmlFor="user_id" value="Nome do consultor ou diretor de equipa? *" />
                                    <select
                                        id="user_id"
                                        value={data.user_id}
                                        onChange={(e) => setData('user_id', e.target.value)}
                                        className="mt-1 block w-full border-none bg-primary-light rounded-3xl focus:ring-0 text-black"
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
                                        <label className="flex items-center gap-3 bg-primary-light rounded-3xl px-4 py-2 cursor-pointer">
                                            <input
                                                type="radio"
                                                name="atendeu"
                                                value="sim"
                                                checked={data.atendeu === 'sim'}
                                                onChange={(e) => setData('atendeu', e.target.value)}
                                                className="text-primary focus:ring-primary"
                                            />
                                            <span className="text-sm text-gray-800">Sim</span>
                                        </label>
                                        <label className="flex items-center gap-3 bg-primary-light rounded-3xl px-4 py-2 cursor-pointer">
                                            <input
                                                type="radio"
                                                name="atendeu"
                                                value="nao"
                                                checked={data.atendeu === 'nao'}
                                                onChange={(e) => setData('atendeu', e.target.value)}
                                                className="text-primary focus:ring-primary"
                                            />
                                            <span className="text-sm text-gray-800">Não</span>
                                        </label>
                                    </div>
                                    <InputError message={errors.atendeu} className="mt-2" />
                                </div>

                                <div>
                                    <TextAreaInput
                                        title="Observações *"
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
                        {step === 2 && data.atendeu === 'sim' && (
                            <div className="bg-white shadow-sm sm:rounded-3xl overflow-hidden">
                                <div className="bg-primary px-6 py-4">
                                    <h3 className="text-white font-bold uppercase tracking-wide">Questionário</h3>
                                </div>
                                <div className="p-6 space-y-5">
                                    {questions.map((q, index) => (
                                        <div key={q.id}>
                                            <TextAreaInput
                                                title={`${q.question_text} *`}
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
                        {step === 2 && data.atendeu === 'nao' && (
                            <div className="bg-white shadow-sm sm:rounded-3xl p-6">
                                <p className="text-gray-700 mb-4">Clique em Enviar para terminar.</p>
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
