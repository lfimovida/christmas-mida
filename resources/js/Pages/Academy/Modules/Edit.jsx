import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';

export default function Edit({ auth, module }) {
    const { data, setData, patch, processing, errors } = useForm({
        nome: module.nome || '',
        tipo: module.tipo || 'consultor',
        descricao: module.descricao || '',
        ordem: module.ordem || 0,
        is_active: module.is_active ?? true,
    });

    const handleSubmit = (e) => {
        e.preventDefault();
        patch(route('academy.modules.update', module.id));
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Editar Módulo" />

            <div className="py-6 sm:py-12">
                <div className="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">Editar Módulo</h2>
                        <Link href={route('academy.modules.index')}>
                            <SecondaryButton>Voltar</SecondaryButton>
                        </Link>
                    </div>

                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        <form onSubmit={handleSubmit} className="space-y-6">
                            <div>
                                <InputLabel htmlFor="nome" value="Nome *" />
                                <TextInput
                                    id="nome"
                                    value={data.nome}
                                    onChange={(e) => setData('nome', e.target.value)}
                                    className="mt-1 block w-full"
                                    required
                                />
                                <InputError message={errors.nome} className="mt-2" />
                            </div>

                            <div>
                                <InputLabel htmlFor="tipo" value="Tipo *" />
                                <select
                                    id="tipo"
                                    value={data.tipo}
                                    onChange={(e) => setData('tipo', e.target.value)}
                                    className="mt-1 block w-full border-gray-300 focus:border-primary focus:ring-primary rounded-md shadow-sm"
                                    required
                                >
                                    <option value="consultor">Consultor</option>
                                    <option value="diretor_equipa">Diretor de Equipa</option>
                                    <option value="diretor_distrito">Diretor Distrito</option>
                                </select>
                                <InputError message={errors.tipo} className="mt-2" />
                            </div>

                            <div>
                                <InputLabel htmlFor="descricao" value="Descrição" />
                                <textarea
                                    id="descricao"
                                    value={data.descricao}
                                    onChange={(e) => setData('descricao', e.target.value)}
                                    className="mt-1 block w-full border-gray-300 focus:border-primary focus:ring-primary rounded-md shadow-sm"
                                    rows={3}
                                />
                                <InputError message={errors.descricao} className="mt-2" />
                            </div>

                            <div>
                                <InputLabel htmlFor="ordem" value="Ordem *" />
                                <TextInput
                                    id="ordem"
                                    type="number"
                                    value={data.ordem}
                                    onChange={(e) => setData('ordem', parseInt(e.target.value) || 0)}
                                    className="mt-1 block w-full"
                                    min="0"
                                    required
                                />
                                <InputError message={errors.ordem} className="mt-2" />
                            </div>

                            <div className="flex items-center">
                                <input
                                    type="checkbox"
                                    id="is_active"
                                    checked={data.is_active}
                                    onChange={(e) => setData('is_active', e.target.checked)}
                                    className="rounded border-gray-300 text-primary focus:ring-primary"
                                />
                                <label htmlFor="is_active" className="ml-2 text-sm text-gray-700">
                                    Ativo (desmarcado = arquivado)
                                </label>
                            </div>

                            <div className="flex flex-col sm:flex-row justify-end gap-2 sm:gap-4 pt-4">
                                <Link href={route('academy.modules.index')}>
                                    <SecondaryButton type="button" className="w-full sm:w-auto">Cancelar</SecondaryButton>
                                </Link>
                                <PrimaryButton type="submit" disabled={processing} className="w-full sm:w-auto">
                                    {processing ? 'A atualizar...' : 'Atualizar Módulo'}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
