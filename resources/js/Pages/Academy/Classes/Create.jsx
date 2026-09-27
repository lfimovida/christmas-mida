import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import SelectInput from '@/Components/SelectInput';
import DateInput from '@/Components/DateInput';
import InputError from '@/Components/InputError';

export default function Create({ auth, trainers = [], isTrainer = false, trainer = null }) {
    const initialTrainerId = isTrainer ? (trainer?.id || '') : '';

    const { data, setData, post, processing, errors } = useForm({
        nome: '',
        tipo: 'consultor',
        formador_id: initialTrainerId,
        additional_trainer_ids: [],
        start_date: '',
        end_date: '',
        status: 'scheduled',
    });

    const toggleAdditionalTrainer = (id, checked) => {
        setData(
            'additional_trainer_ids',
            checked
                ? [...data.additional_trainer_ids, id]
                : data.additional_trainer_ids.filter((x) => x !== id)
        );
    };


    const handleSubmit = (e) => {
        e.preventDefault();
        const routeName = isTrainer ? 'academy.trainer.classes.store' : 'academy.classes.store';
        post(route(routeName));
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div className="flex justify-between items-center">
                    <h2 className="font-semibold text-xl text-gray-800 leading-tight">Criar Turma</h2>
                    <Link href={isTrainer ? route('academy.trainer.classes.index') : route('academy.classes.index')}>
                        <SecondaryButton>Voltar</SecondaryButton>
                    </Link>
                </div>
            }
        >
            <Head title="Criar Turma" />

            <div className="py-12">
                <div className="max-w-2xl mx-auto sm:px-6 lg:px-8">
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        <form onSubmit={handleSubmit} className="space-y-6">
                            <div>
                                <label className="block text-sm font-medium text-gray-700 mb-2">
                                    Nome *
                                </label>
                                <TextInput
                                    value={data.nome}
                                    onChange={(e) => setData('nome', e.target.value)}
                                    required
                                />
                                <InputError message={errors.nome} />
                            </div>

                            <div>
                                <label className="block text-sm font-medium text-gray-700 mb-2">
                                    Tipo *
                                </label>
                                <SelectInput
                                    value={data.tipo}
                                    onChange={(e) => setData('tipo', e.target.value)}
                                    required
                                >
                                    <option value="consultor">Consultor</option>
                                    <option value="diretor_equipa">Diretor de Equipa</option>
                                    <option value="diretor_distrito">Diretor Distrito</option>
                                </SelectInput>
                                <InputError message={errors.tipo} />
                            </div>

                            <div>
                                <label className="block text-sm font-medium text-gray-700 mb-2">
                                    Formador
                                </label>
                                {isTrainer ? (
                                    <div className="p-3 rounded border border-gray-200 bg-gray-50 text-sm text-gray-700">
                                        {trainer?.user?.name || 'Formador'}
                                    </div>
                                ) : (
                                    <SelectInput
                                        value={data.formador_id}
                                        onChange={(e) => setData('formador_id', e.target.value)}
                                    >
                                        <option value="">Sem formador</option>
                                        {trainers?.map((trainerItem) => (
                                            <option key={trainerItem.id} value={trainerItem.id}>
                                                {trainerItem.user?.name}
                                                {trainerItem.role_label ? ` (${trainerItem.role_label})` : ''}
                                            </option>
                                        ))}
                                    </SelectInput>
                                )}
                                <InputError message={errors.formador_id} />
                            </div>

                            {!isTrainer && data.formador_id && (
                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-2">
                                        Formadores adicionais
                                    </label>
                                    <div className="space-y-2 max-h-48 overflow-y-auto rounded border border-gray-200 p-3">
                                        {trainers
                                            ?.filter((t) => String(t.id) !== String(data.formador_id))
                                            .map((t) => (
                                                <label key={t.id} className="flex items-center gap-2 text-sm text-gray-700">
                                                    <input
                                                        type="checkbox"
                                                        className="rounded border-gray-300 text-primary focus:ring-primary"
                                                        checked={data.additional_trainer_ids.includes(t.id)}
                                                        onChange={(e) => toggleAdditionalTrainer(t.id, e.target.checked)}
                                                    />
                                                    <span>
                                                        {t.user?.name}
                                                        {t.role_label ? ` (${t.role_label})` : ''}
                                                    </span>
                                                </label>
                                            ))}
                                        {trainers?.filter((t) => String(t.id) !== String(data.formador_id)).length === 0 && (
                                            <p className="text-sm text-neutral-600">Sem outros formadores disponíveis.</p>
                                        )}
                                    </div>
                                    <p className="mt-1 text-xs text-gray-500">
                                        Formadores que também lecionam esta turma, além do formador principal.
                                    </p>
                                    <InputError message={errors.additional_trainer_ids} />
                                </div>
                            )}

                            <div className="grid grid-cols-2 gap-4">
                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-2">
                                        Data Início
                                    </label>
                                    <DateInput
                                        value={data.start_date}
                                        onChange={(e) => setData('start_date', e.target.value)}
                                    />
                                    <InputError message={errors.start_date} />
                                </div>

                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-2">
                                        Data Fim
                                    </label>
                                    <DateInput
                                        value={data.end_date}
                                        onChange={(e) => setData('end_date', e.target.value)}
                                    />
                                    <InputError message={errors.end_date} />
                                </div>
                            </div>

                            <div>
                                <label className="block text-sm font-medium text-gray-700 mb-2">
                                    Estados *
                                </label>
                                <SelectInput
                                    value={data.status}
                                    onChange={(e) => setData('status', e.target.value)}
                                    required
                                >
                                    <option value="scheduled">Agendada</option>
                                    <option value="in_progress">Em Curso</option>
                                    <option value="completed">Completa</option>
                                    <option value="cancelled">Cancelada</option>
                                </SelectInput>
                                <InputError message={errors.status} />
                            </div>

                            <div className="flex justify-end gap-4">
                                <Link href={isTrainer ? route('academy.trainer.classes.index') : route('academy.classes.index')}>
                                    <SecondaryButton>Cancelar</SecondaryButton>
                                </Link>
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? 'A criar...' : 'Criar Turma'}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

