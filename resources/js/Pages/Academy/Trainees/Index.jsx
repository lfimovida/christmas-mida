import React, { useEffect, useRef, useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';

export default function Index({ auth, trainees, classes, filters, isTrainer }) {
    const [search, setSearch] = useState(filters?.search || '');
    const [status, setStatus] = useState(filters?.status || '');
    const [classId, setClassId] = useState(filters?.class_id || '');
    const isFirstRender = useRef(true);

    // Helper function to get the correct route based on user role
    const getTraineesIndexRoute = () => {
        return isTrainer ? 'academy.trainer.trainees.index' : 'academy.trainees.index';
    };

    const getTraineeShowRoute = (traineeId) => {
        return isTrainer ? route('academy.trainer.trainees.show', traineeId) : route('academy.trainees.show', traineeId);
    };

    useEffect(() => {
        if (isFirstRender.current) {
            isFirstRender.current = false;
            return;
        }
        const handle = setTimeout(() => {
            router.get(route(getTraineesIndexRoute()), { search, status, class_id: classId }, {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            });
        }, 400);
        return () => clearTimeout(handle);
    }, [search, status, classId]);

    const getStatusBadge = (status) => {
        const colors = {
            registered: 'bg-blue-100 text-blue-800',
            in_training: 'bg-purple-100 text-purple-800',
            completed: 'bg-green-100 text-green-800',
            failed: 'bg-red-100 text-red-800',
        };
        const labels = {
            registered: 'Inscrito',
            in_training: 'Formando',
            completed: 'Fim da formação',
            failed: 'Reprovado',
        };
        return (
            <span className={`px-2 py-1 rounded-full text-xs font-semibold whitespace-nowrap ${colors[status] || 'bg-gray-100 text-gray-800'}`}>
                {labels[status] || status}
            </span>
        );
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Formandos" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <h2 className="font-semibold text-2xl text-gray-800 leading-tight mb-6">
                        Formandos
                    </h2>

                    {/* Filters */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                        <div className="flex flex-col sm:flex-row gap-3 sm:gap-4">
                            <TextInput
                                type="text"
                                placeholder="Pesquisar por nome ou email..."
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                className="flex-1"
                            />
                            <select
                                value={status}
                                onChange={(e) => {
                                    const newStatus = e.target.value;
                                    setStatus(newStatus);
                                    if (newStatus === 'registered') {
                                        setClassId('');
                                    }
                                }}
                                className="w-full sm:w-48 border-gray-300 focus:border-primary focus:ring-primary rounded-md shadow-sm"
                            >
                                <option value="">Todos os estados</option>
                                <option value="registered">Inscrito</option>
                                <option value="in_training">Formando</option>
                                <option value="completed">Fim da formação</option>
                                <option value="failed">Reprovado</option>
                            </select>
                            <select
                                value={classId}
                                onChange={(e) => setClassId(e.target.value)}
                                disabled={status === 'registered'}
                                title={status === 'registered' ? 'Formandos no estado Inscrito ainda não estão numa turma.' : undefined}
                                className="w-full sm:w-56 border-gray-300 focus:border-primary focus:ring-primary rounded-md shadow-sm disabled:bg-gray-100 disabled:text-gray-400 disabled:cursor-not-allowed"
                            >
                                <option value="">Todas as turmas</option>
                                {classes?.map((turma) => (
                                    <option key={turma.id} value={turma.id}>
                                        {turma.nome} — {turma.start_date ? new Date(turma.start_date).toLocaleDateString('pt-PT') : '-'}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>

                    {/* Legenda de estados */}
                    <div className="bg-white shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                        <h3 className="text-sm font-semibold text-gray-700 mb-3">Legenda dos estados</h3>
                        <ul className="flex flex-col sm:flex-row sm:flex-wrap gap-2 sm:gap-x-6 sm:gap-y-2 text-sm text-gray-600">
                            <li className="flex items-center gap-2">
                                {getStatusBadge('registered')}
                                <span>Registo concluído, pronto para ser inscrito numa turma.</span>
                            </li>
                            <li className="flex items-center gap-2">
                                {getStatusBadge('in_training')}
                                <span>Atualmente inscrito numa turma.</span>
                            </li>
                            <li className="flex items-center gap-2">
                                {getStatusBadge('completed')}
                                <span>Concluiu a formação com sucesso.</span>
                            </li>
                            <li className="flex items-center gap-2">
                                {getStatusBadge('failed')}
                                <span>Não concluiu a formação.</span>
                            </li>
                        </ul>
                    </div>

                    {/* Mobile Cards */}
                    <div className="block sm:hidden space-y-4">
                        {(!trainees || trainees.length === 0) ? (
                            <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                                <div className="p-8 sm:p-12 text-center">
                                    <div className="mx-auto w-16 h-16 bg-gray-100 rounded-full flex items-center justify-center mb-4">
                                        <svg className="w-8 h-8 text-neutral-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z" />
                                        </svg>
                                    </div>
                                    <h3 className="text-lg font-semibold text-gray-900 mb-2">Nenhum formando encontrado</h3>
                                    <p className="text-gray-500">
                                        {isTrainer
                                            ? "Ainda não tem formandos inscritos nas suas turmas."
                                            : "Ainda não há formandos registados no sistema."}
                                    </p>
                                </div>
                            </div>
                        ) : (
                            trainees.map((trainee) => (
                                <div key={trainee.id} className="bg-white rounded-lg shadow-sm p-4">
                                    <div className="flex justify-between items-start mb-2">
                                        <h3 className="font-semibold text-gray-900">
                                            {trainee.candidate?.nome_completo || trainee.user?.name}
                                        </h3>
                                        {getStatusBadge(trainee.status)}
                                    </div>
                                    <div className="text-sm text-gray-600 space-y-1 mb-3">
                                        <p><span className="font-medium">Email:</span> {trainee.candidate?.email || trainee.user?.email}</p>
                                        <p><span className="font-medium">Data Registo:</span> {trainee.registration_date ? new Date(trainee.registration_date).toLocaleDateString('pt-PT') : '-'}</p>
                                    </div>
                                    <Link href={getTraineeShowRoute(trainee.id)}>
                                        <SecondaryButton className="w-full text-sm">Ver Detalhes</SecondaryButton>
                                    </Link>
                                </div>
                            ))
                        )}
                    </div>

                    {/* Desktop Table */}
                    <div className="hidden sm:block bg-white overflow-hidden shadow-sm sm:rounded-lg">
                        <div className="p-6 overflow-x-auto">
                            <table className="min-w-full divide-y divide-gray-200">
                                <thead>
                                    <tr>
                                        <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Nome</th>
                                        <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Email</th>
                                        <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Data Registo</th>
                                        <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Estado</th>
                                        <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Ações</th>
                                    </tr>
                                </thead>
                                <tbody className="bg-white divide-y divide-gray-200">
                                    {(!trainees || trainees.length === 0) ? (
                                        <tr>
                                            <td colSpan="5" className="px-6 py-12">
                                                <div className="text-center">
                                                    <div className="mx-auto w-16 h-16 bg-gray-100 rounded-full flex items-center justify-center mb-4">
                                                        <svg className="w-8 h-8 text-neutral-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z" />
                                                        </svg>
                                                    </div>
                                                    <h3 className="text-lg font-semibold text-gray-900 mb-2">Nenhum formando encontrado</h3>
                                                    <p className="text-gray-500">
                                                        {isTrainer
                                                            ? "Ainda não tem formandos inscritos nas suas turmas."
                                                            : "Ainda não há formandos registados no sistema."}
                                                    </p>
                                                </div>
                                            </td>
                                        </tr>
                                    ) : (
                                        trainees.map((trainee) => (
                                            <tr key={trainee.id} className="hover:bg-gray-50">
                                                <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                    {trainee.candidate?.nome_completo || trainee.user?.name}
                                                </td>
                                                <td className="px-4 lg:px-6 py-4 whitespace-nowrap text-sm">
                                                    {trainee.candidate?.email || trainee.user?.email}
                                                </td>
                                                <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                    {trainee.registration_date ? new Date(trainee.registration_date).toLocaleDateString('pt-PT') : '-'}
                                                </td>
                                                <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                    {getStatusBadge(trainee.status)}
                                                </td>
                                                <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                    <Link href={getTraineeShowRoute(trainee.id)}>
                                                        <SecondaryButton className="text-sm">Ver Detalhes</SecondaryButton>
                                                    </Link>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
