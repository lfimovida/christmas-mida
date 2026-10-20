import React, { useEffect, useRef, useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import { BiX } from 'react-icons/bi';
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

export default function Index({ auth, candidates, filters, isReadOnly = false }) {
    const [search, setSearch] = useState(filters?.search || '');
    const [status, setStatus] = useState(filters?.status || 'pending');
    const isFirstRender = useRef(true);

    const hasActiveFilters = search || (status && status !== 'pending');

    useEffect(() => {
        if (isFirstRender.current) {
            isFirstRender.current = false;
            return;
        }
        const handle = setTimeout(() => {
            router.get(route('academy.candidates.index'), { search, status }, {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            });
        }, 400);
        return () => clearTimeout(handle);
    }, [search, status]);

    const handleClearFilters = () => {
        setSearch('');
        setStatus('pending');
    };

    const handleClearSearch = () => {
        setSearch('');
    };

    const getStatusBadge = (status) => {
        const colors = {
            pending: 'bg-yellow-100 text-yellow-800',
            registered: 'bg-blue-100 text-blue-800',
            rejected: 'bg-red-100 text-red-800',
            in_training: 'bg-purple-100 text-purple-800',
            completed: 'bg-green-100 text-green-800',
        };
        const labels = {
            pending: 'Candidato pendente',
            registered: 'Inscrito',
            rejected: 'Recusado',
            in_training: 'Formando',
            completed: 'Fim da formação',
        };
        return (
            <span className={`px-2 py-1 rounded-full text-xs font-semibold whitespace-nowrap ${colors[status] || 'bg-neutral-50 text-neutral-900'}`}>
                {labels[status] || status}
            </span>
        );
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Candidatos à Academia" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 mb-6">
                        <h2 className="font-semibold text-2xl text-neutral-900 leading-tight">
                            Candidatos à Academia
                        </h2>
                        {!isReadOnly && (
                            <PrimaryButton href={route('academy.candidates.create')}
                                className="inline-block">Criar Candidato</PrimaryButton>
                        )}
                    </div>

                    {/* Filters */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                        <div className="flex flex-col sm:flex-row gap-3 sm:gap-4">
                            <div className="flex-1 relative">
                                <TextInput
                                    type="text"
                                    placeholder="Pesquisar..."
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    className="w-full pr-10"
                                />
                                {search && (
                                    <button
                                        type="button"
                                        onClick={handleClearSearch}
                                        className="absolute right-3 top-1/2 -translate-y-1/2 text-neutral-600 hover:text-neutral-700 focus:outline-none"
                                        aria-label="Limpar pesquisa"
                                    >
                                        <BiX className="w-5 h-5" />
                                    </button>
                                )}
                            </div>
                            <select
                                value={status}
                                onChange={(e) => setStatus(e.target.value)}
                                className={cn(fieldClass(), "pr-10 w-full sm:w-48")}
                            >
                                <option value="">Todos os estados</option>
                                <option value="pending">Candidato pendente</option>
                                <option value="registered">Inscrito</option>
                                <option value="in_training">Formando</option>
                                <option value="completed">Fim da formação</option>
                                <option value="rejected">Recusado</option>
                            </select>
                            {hasActiveFilters && (
                                <SecondaryButton
                                    type="button"
                                    onClick={handleClearFilters}
                                    className="flex items-center gap-1.5 w-full sm:w-auto"
                                >
                                    <BiX className="w-4 h-4" />
                                    <span className="hidden sm:inline">Limpar</span>
                                </SecondaryButton>
                            )}
                        </div>
                    </div>

                    {/* Legenda de estados */}
                    <div className="bg-white shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                        <h3 className="text-sm font-semibold text-neutral-800 mb-3">Legenda dos estados</h3>
                        <ul className="flex flex-col sm:flex-row sm:flex-wrap gap-2 sm:gap-x-6 sm:gap-y-2 text-sm text-neutral-700">
                            <li className="flex items-center gap-2">
                                {getStatusBadge('pending')}
                                <span>Registo por rever pela Academia.</span>
                            </li>
                            <li className="flex items-center gap-2">
                                {getStatusBadge('registered')}
                                <span>Aprovado, pronto para ser inscrito numa turma.</span>
                            </li>
                            <li className="flex items-center gap-2">
                                {getStatusBadge('rejected')}
                                <span>Candidatura não aprovada.</span>
                            </li>
                            <li className="flex items-center gap-2">
                                {getStatusBadge('in_training')}
                                <span>Atualmente a frequentar uma turma.</span>
                            </li>
                            <li className="flex items-center gap-2">
                                {getStatusBadge('completed')}
                                <span>Concluiu a formação.</span>
                            </li>
                        </ul>
                    </div>

                    {/* Candidates List - Mobile Cards */}
                    <div className="block sm:hidden space-y-4">
                        {candidates.data?.length === 0 ? (
                            <div className="bg-white rounded-lg p-6 text-center text-neutral-600">
                                Nenhum candidato encontrado.
                            </div>
                        ) : (
                            candidates.data?.map((candidate) => (
                                <div key={candidate.id} className="bg-white rounded-lg shadow-sm p-4">
                                    <div className="flex justify-between items-start mb-2">
                                        <h3 className="font-semibold text-neutral-900">{candidate.nome_completo}</h3>
                                        {getStatusBadge(candidate.status)}
                                    </div>
                                    <div className="text-sm text-neutral-700 space-y-1 mb-3">
                                        <p><span className="font-medium">Email:</span> {candidate.email}</p>
                                        <p><span className="font-medium">Contacto:</span> {candidate.contacto}</p>
                                        <p><span className="font-medium">Data:</span> {new Date(candidate.created_at).toLocaleDateString('pt-PT')}</p>
                                    </div>
                                    <SecondaryButton href={route('academy.candidates.show', candidate.id)} className="w-full text-sm">Ver Detalhes</SecondaryButton>
                                </div>
                            ))
                        )}
                    </div>

                    {/* Candidates List - Desktop Table */}
                    <div className="hidden sm:block bg-white overflow-hidden shadow-sm sm:rounded-lg">
                        <div className="p-6 overflow-x-auto">
                            <table className="min-w-full divide-y divide-neutral-100">
                                <thead>
                                    <tr>
                                        <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Nome</th>
                                        <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Email</th>
                                        <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Contacto</th>
                                        <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Estado</th>
                                        <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Data</th>
                                        <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Ações</th>
                                    </tr>
                                </thead>
                                <tbody className="bg-white divide-y divide-neutral-100">
                                    {candidates.data?.length === 0 ? (
                                        <tr>
                                            <td colSpan="6" className="px-6 py-8 text-center text-neutral-600">
                                                Nenhum candidato encontrado.
                                            </td>
                                        </tr>
                                    ) : (
                                        candidates.data?.map((candidate) => (
                                            <tr key={candidate.id} className="hover:bg-neutral-50">
                                                <td className="px-4 lg:px-6 py-4 whitespace-nowrap">{candidate.nome_completo}</td>
                                                <td className="px-4 lg:px-6 py-4 whitespace-nowrap text-sm">{candidate.email}</td>
                                                <td className="px-4 lg:px-6 py-4 whitespace-nowrap">{candidate.contacto}</td>
                                                <td className="px-4 lg:px-6 py-4 whitespace-nowrap">{getStatusBadge(candidate.status)}</td>
                                                <td className="px-4 lg:px-6 py-4 whitespace-nowrap">{new Date(candidate.created_at).toLocaleDateString('pt-PT')}</td>
                                                <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                    <SecondaryButton href={route('academy.candidates.show', candidate.id)} className="text-sm">Ver Detalhes</SecondaryButton>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>

                            {/* Pagination */}
                            {candidates.links && candidates.links.length > 3 && (
                                <div className="mt-4 flex justify-center flex-wrap gap-1">
                                    {candidates.links.map((link, index) => (
                                        <Link
                                            key={index}
                                            href={link.url || '#'}
                                            className={`px-3 py-2 rounded-full text-sm ${
                                                link.active
                                                    ? 'bg-primary text-white'
                                                    : 'bg-neutral-100 text-neutral-800 hover:bg-neutral-200'
                                            } ${!link.url && 'opacity-50 cursor-not-allowed'}`}
                                            dangerouslySetInnerHTML={{ __html: link.label }}
                                        />
                                    ))}
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
