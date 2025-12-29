import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import SelectInput from '@/Components/SelectInput';
import DateInput from '@/Components/DateInput';
import InputError from '@/Components/InputError';

export default function Edit({ auth, class: classItem, trainers }) {
    const { data, setData, patch, processing, errors } = useForm({
        nome: classItem.nome || '',
        tipo: classItem.tipo || 'consultor',
        formador_id: classItem.formador_id || '',
        start_date: classItem.start_date || '',
        end_date: classItem.end_date || '',
        status: classItem.status || 'scheduled',
    });

    const handleSubmit = (e) => {
        e.preventDefault();
        patch(route('academy.classes.update', classItem.id));
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={
                <div className="flex justify-between items-center">
                    <h2 className="font-semibold text-xl text-gray-800 leading-tight">Editar Turma</h2>
                    <Link href={route('academy.classes.show', classItem.id)}>
                        <SecondaryButton>Voltar</SecondaryButton>
                    </Link>
                </div>
            }
        >
            <Head title="Editar Turma" />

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
                                <SelectInput
                                    value={data.formador_id}
                                    onChange={(e) => setData('formador_id', e.target.value)}
                                >
                                    <option value="">Sem formador</option>
                                    {trainers?.map((trainer) => (
                                        <option key={trainer.id} value={trainer.id}>
                                            {trainer.user?.name}
                                        </option>
                                    ))}
                                </SelectInput>
                                <InputError message={errors.formador_id} />
                            </div>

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
                                <Link href={route('academy.classes.show', classItem.id)}>
                                    <SecondaryButton>Cancelar</SecondaryButton>
                                </Link>
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? 'A atualizar...' : 'Atualizar Turma'}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}




