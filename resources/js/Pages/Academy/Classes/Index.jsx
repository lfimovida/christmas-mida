import React, { useEffect, useRef, useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import { handleToast } from '@/Components/toast';

export default function Index({ auth, classes, isTrainer = false, isAcademyDirector = false, filters }) {
    const [tipo, setTipo] = useState(filters?.tipo || '');
    const [status, setStatus] = useState(filters?.status || '');
    const isFirstRender = useRef(true);

    const { flash } = usePage().props;
    useEffect(() => {
        if (flash?.success) {
            handleToast({ type: 'success', message: flash.success });
        }
        if (flash?.error) {
            handleToast({ type: 'error', message: flash.error });
        }
    }, [flash]);

    useEffect(() => {
        if (isFirstRender.current) {
            isFirstRender.current = false;
            return;
        }
        const routeName = isTrainer ? 'academy.trainer.classes.index' : 'academy.classes.index';
        const params = {};
        if (tipo) params.tipo = tipo;
        if (status) params.status = status;
        router.get(route(routeName), params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    }, [tipo, status]);
    const getStatusBadge = (status) => {
        const colors = {
            completed: 'bg-green-100 text-green-800',
            in_progress: 'bg-blue-100 text-blue-800',
            cancelled: 'bg-red-100 text-red-800',
            scheduled: 'bg-yellow-100 text-yellow-800',
        };
        const labels = {
            completed: 'Concluída',
            in_progress: 'Em Curso',
            cancelled: 'Cancelada',
            scheduled: 'Agendada',
        };
        return (
            <span className={`px-2 py-1 rounded-full text-xs font-semibold whitespace-nowrap ${colors[status] || 'bg-gray-100 text-gray-800'}`}>
                {labels[status] || status}
            </span>
        );
    };

    const getTipoLabel = (tipo) => {
        const labels = {
            consultor: 'Consultor',
            diretor_equipa: 'Diretor de Equipa',
            diretor_distrito: 'Diretor de Distrito',
        };
        return labels[tipo] || tipo;
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Turmas" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">Turmas</h2>
                        {(isAcademyDirector || isTrainer) && (
                            <Link href={isTrainer ? route('academy.trainer.classes.create') : route('academy.classes.create')}>
                                <PrimaryButton>+ Criar Turma</PrimaryButton>
                            </Link>
                        )}
                    </div>

                    {/* Filters */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                        <div className="flex flex-col sm:flex-row gap-3 sm:gap-4">
                            <select
                                value={status}
                                onChange={(e) => setStatus(e.target.value)}
                                className="w-full sm:w-48 border-gray-300 focus:border-primary focus:ring-primary rounded-md shadow-sm"
                            >
                                <option value="">Todos os estados</option>
                                <option value="scheduled">Agendada</option>
                                <option value="in_progress">Em Curso</option>
                                <option value="completed">Concluída</option>
                                <option value="cancelled">Cancelada</option>
                            </select>
                            <select
                                value={tipo}
                                onChange={(e) => setTipo(e.target.value)}
                                className="w-full sm:w-48 border-gray-300 focus:border-primary focus:ring-primary rounded-md shadow-sm"
                            >
                                <option value="">Todos os tipos</option>
                                <option value="consultor">Consultor</option>
                                <option value="diretor_equipa">Diretor de Equipa</option>
                                <option value="diretor_distrito">Diretor Distrito</option>
                            </select>
                        </div>
                    </div>

                    {/* Empty State */}
                    {(!classes || classes.length === 0) ? (
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <div className="p-8 sm:p-12 text-center">
                                <div className="mx-auto w-16 h-16 bg-gray-100 rounded-full flex items-center justify-center mb-4">
                                    <svg className="w-8 h-8 text-neutral-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253" />
                                    </svg>
                                </div>
                                <h3 className="text-lg font-semibold text-gray-900 mb-2">Nenhuma turma criada</h3>
                                <p className="text-gray-500 mb-6">Comece por criar a primeira turma de formação.</p>
                                {(isAcademyDirector || isTrainer) && (
                                    <Link href={isTrainer ? route('academy.trainer.classes.create') : route('academy.classes.create')}>
                                        <PrimaryButton>Criar Primeira Turma</PrimaryButton>
                                    </Link>
                                )}
                            </div>
                        </div>
                    ) : (
                        <>
                            {/* Mobile Cards */}
                            <div className="block sm:hidden space-y-4">
                                {classes.map((classItem) => (
                                    <div key={classItem.id} className="bg-white rounded-lg shadow-sm p-4">
                                        <div className="flex justify-between items-start mb-2">
                                            <div className="flex-1">
                                                <div className="flex items-center gap-2 flex-wrap">
                                                    <h3 className="font-semibold text-gray-900">{classItem.nome}</h3>
                                                    {classItem.is_academy_director_class && !classItem.is_created_by_current_user && (
                                                        <span className="inline-block px-2 py-0.5 rounded-full text-xs font-semibold bg-accent-light text-accent-ink">
                                                            Diretor Academia
                                                        </span>
                                                    )}
                                                </div>
                                            </div>
                                            {getStatusBadge(classItem.status)}
                                        </div>
                                        <div className="text-sm text-gray-600 space-y-1 mb-3">
                                            <p><span className="font-medium">Tipo:</span> {getTipoLabel(classItem.tipo)}</p>
                                            <p><span className="font-medium">Data Início:</span> {classItem.start_date ? new Date(classItem.start_date).toLocaleDateString('pt-PT') : '-'}</p>
                                        </div>
                                        <Link href={isTrainer ? route('academy.trainer.classes.show', classItem.id) : route('academy.classes.show', classItem.id)}>
                                            <SecondaryButton className="w-full text-sm">Ver Detalhes</SecondaryButton>
                                        </Link>
                                    </div>
                                ))}
                            </div>

                            {/* Desktop Table */}
                            <div className="hidden sm:block bg-white overflow-hidden shadow-sm sm:rounded-lg">
                                <div className="p-6 overflow-x-auto">
                                    <table className="min-w-full divide-y divide-gray-200">
                                        <thead>
                                            <tr>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Nome</th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Tipo</th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Data Início</th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Estado</th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Ações</th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-gray-200">
                                            {classes.map((classItem) => (
                                                <tr key={classItem.id} className="hover:bg-gray-50">
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                        <div className="flex items-center gap-2">
                                                            <span className="font-medium">{classItem.nome}</span>
                                                            {classItem.is_academy_director_class && !classItem.is_created_by_current_user && (
                                                                <span className="inline-block px-2 py-0.5 rounded-full text-xs font-semibold bg-accent-light text-accent-ink">
                                                                    Diretor Academia
                                                                </span>
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">{getTipoLabel(classItem.tipo)}</td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                        {classItem.start_date ? new Date(classItem.start_date).toLocaleDateString('pt-PT') : '-'}
                                                    </td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                        {getStatusBadge(classItem.status)}
                                                    </td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                        <Link href={isTrainer ? route('academy.trainer.classes.show', classItem.id) : route('academy.classes.show', classItem.id)}>
                                                            <SecondaryButton className="text-sm">Ver Detalhes</SecondaryButton>
                                                        </Link>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
