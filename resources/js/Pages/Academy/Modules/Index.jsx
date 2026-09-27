import React, { useEffect, useRef, useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import Modal from '@/Components/Modal';
import { handleToast } from '@/Components/toast';

export default function Index({ auth, modules, isAcademyDirector = false, filters }) {
    const { flash } = usePage().props;
    const [tipo, setTipo] = useState(filters?.tipo || '');
    const [viewingModule, setViewingModule] = useState(null);
    const [estado, setEstado] = useState(filters?.estado || 'ativos');
    const isFirstRender = useRef(true);

    // Flash messages from create/edit/archive (controller redirects here).
    useEffect(() => {
        if (flash?.success) {
            handleToast({ message: flash.success, type: 'success' });
        }
        if (flash?.error) {
            handleToast({ message: flash.error, type: 'error' });
        }
    }, [flash]);

    const VideoCount = ({ module }) => {
        const count = module.videos?.length || 0;
        if (count === 0) {
            return <span className="text-gray-500">0</span>;
        }
        return (
            <button
                type="button"
                onClick={() => setViewingModule(module)}
                className="font-medium text-primary hover:underline"
            >
                {count} {count === 1 ? 'vídeo' : 'vídeos'}
            </button>
        );
    };

    useEffect(() => {
        if (isFirstRender.current) {
            isFirstRender.current = false;
            return;
        }
        router.get(route('academy.modules.index'), { tipo: tipo || null, estado }, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    }, [tipo, estado]);

    const [archiveModule, setArchiveModule] = useState(null);

    const handleToggleArchive = (module) => {
        setArchiveModule(module);
    };

    const confirmToggleArchive = () => {
        if (!archiveModule) return;
        router.patch(route('academy.modules.toggle-archive', archiveModule.id), {}, {
            preserveScroll: true,
            onFinish: () => setArchiveModule(null),
        });
    };

    // A filter is narrowing the list whenever a tipo is chosen or the estado
    // isn't "Todos" (the default "Ativos" already hides archived modules).
    const hasActiveFilters = tipo !== '' || estado !== 'todos';
    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Módulos" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">Módulos</h2>
                        {isAcademyDirector && (
                            <Link href={route('academy.modules.create')}>
                                <PrimaryButton>+ Criar Módulo</PrimaryButton>
                            </Link>
                        )}
                    </div>

                    {/* Filters */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                        <div className="flex flex-col sm:flex-row gap-3 sm:gap-4">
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
                            <select
                                value={estado}
                                onChange={(e) => setEstado(e.target.value)}
                                className="w-full sm:w-48 border-gray-300 focus:border-primary focus:ring-primary rounded-md shadow-sm"
                            >
                                <option value="ativos">Ativos</option>
                                <option value="arquivados">Arquivados</option>
                                <option value="todos">Todos</option>
                            </select>
                        </div>
                    </div>

                    {/* Empty State */}
                    {(!modules || modules.length === 0) ? (
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <div className="p-8 sm:p-12 text-center">
                                <div className="mx-auto w-16 h-16 bg-gray-100 rounded-full flex items-center justify-center mb-4">
                                    <svg className="w-8 h-8 text-neutral-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253" />
                                    </svg>
                                </div>
                                <h3 className="text-lg font-semibold text-gray-900 mb-2">
                                    {hasActiveFilters ? 'Nenhum módulo encontrado' : 'Nenhum módulo criado'}
                                </h3>
                                <p className="text-gray-500 mb-6">
                                    {hasActiveFilters
                                        ? 'Não existem módulos que correspondam aos filtros selecionados.'
                                        : 'Comece por criar o primeiro módulo de formação.'}
                                </p>
                                {isAcademyDirector && !hasActiveFilters && (
                                    <Link href={route('academy.modules.create')}>
                                        <PrimaryButton>Criar Primeiro Módulo</PrimaryButton>
                                    </Link>
                                )}
                            </div>
                        </div>
                    ) : (
                        <>
                            {/* Mobile Cards */}
                            <div className="block sm:hidden space-y-4">
                                {modules.map((module) => (
                                    <div key={module.id} className="bg-white rounded-lg shadow-sm p-4">
                                        <div className="flex justify-between items-start mb-2">
                                            <h3 className="font-semibold text-gray-900">{module.nome}</h3>
                                            {module.is_active ? (
                                                <span className="px-2 py-1 rounded-full text-xs font-semibold bg-green-100 text-green-800">
                                                    Ativo
                                                </span>
                                            ) : (
                                                <span className="px-2 py-1 rounded-full text-xs font-semibold bg-gray-100 text-gray-800">
                                                    Arquivado
                                                </span>
                                            )}
                                        </div>
                                        <div className="text-sm text-gray-600 space-y-1 mb-3">
                                            <p><span className="font-medium">Tipo:</span> {
                                                module.tipo === 'consultor' ? 'Consultor' :
                                                module.tipo === 'diretor_equipa' ? 'Diretor de Equipa' :
                                                module.tipo === 'diretor_distrito' ? 'Diretor Distrito' : module.tipo
                                            }</p>
                                            <p><span className="font-medium">Descrição:</span> {module.descricao || '-'}</p>
                                            <p><span className="font-medium">Vídeos:</span> <VideoCount module={module} /></p>
                                            <p><span className="font-medium">Ordem:</span> {module.ordem}</p>
                                        </div>
                                        {isAcademyDirector && (
                                            <div className="space-y-2">
                                                <Link href={route('academy.modules.edit', module.id)}>
                                                    <SecondaryButton className="w-full text-sm">Editar</SecondaryButton>
                                                </Link>
                                                <SecondaryButton
                                                    className={`w-full text-sm ${module.is_active ? 'text-orange-600' : 'text-green-600'}`}
                                                    onClick={() => handleToggleArchive(module)}
                                                >
                                                    {module.is_active ? 'Arquivar' : 'Desarquivar'}
                                                </SecondaryButton>
                                            </div>
                                        )}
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
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Descrição</th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Vídeos</th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Ordem</th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Estado</th>
                                                {isAcademyDirector && (
                                                    <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Ações</th>
                                                )}
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-gray-200">
                                            {modules.map((module) => (
                                                <tr key={module.id} className="hover:bg-gray-50">
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap font-medium">{module.nome}</td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                        {module.tipo === 'consultor' ? 'Consultor' :
                                                         module.tipo === 'diretor_equipa' ? 'Diretor de Equipa' :
                                                         module.tipo === 'diretor_distrito' ? 'Diretor Distrito' : module.tipo}
                                                    </td>
                                                    <td className="px-4 lg:px-6 py-4 max-w-xs truncate">{module.descricao || '-'}</td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap"><VideoCount module={module} /></td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">{module.ordem}</td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                        {module.is_active ? (
                                                            <span className="px-2 py-1 rounded-full text-xs font-semibold bg-green-100 text-green-800">
                                                                Ativo
                                                            </span>
                                                        ) : (
                                                            <span className="px-2 py-1 rounded-full text-xs font-semibold bg-gray-100 text-gray-800">
                                                                Arquivado
                                                            </span>
                                                        )}
                                                    </td>
                                                    {isAcademyDirector && (
                                                        <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                            <div className="flex gap-2">
                                                                <Link href={route('academy.modules.edit', module.id)}>
                                                                    <SecondaryButton className="text-sm">Editar</SecondaryButton>
                                                                </Link>
                                                                <SecondaryButton
                                                                    className={`text-sm ${module.is_active ? 'text-orange-600' : 'text-green-600'}`}
                                                                    onClick={() => handleToggleArchive(module)}
                                                                >
                                                                    {module.is_active ? 'Arquivar' : 'Desarquivar'}
                                                                </SecondaryButton>
                                                            </div>
                                                        </td>
                                                    )}
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </>
                    )}
                </div>

                {/* Archive/Unarchive Confirmation Modal */}
                <Modal show={!!archiveModule} onClose={() => setArchiveModule(null)} maxWidth="md">
                    {archiveModule && (
                        <div className="p-6">
                            <h3 className="text-lg font-semibold text-gray-900 mb-4">
                                {archiveModule.is_active ? 'Arquivar Módulo' : 'Desarquivar Módulo'}
                            </h3>
                            <p className="text-gray-600 mb-6">
                                Tem a certeza que deseja {archiveModule.is_active ? 'arquivar' : 'desarquivar'} o módulo <strong>"{archiveModule.nome}"</strong>?
                                {archiveModule.is_active && ' Módulos arquivados deixam de estar disponíveis no calendário e nos quizzes.'}
                            </p>
                            <div className="flex justify-end gap-4">
                                <SecondaryButton onClick={() => setArchiveModule(null)}>
                                    Cancelar
                                </SecondaryButton>
                                <PrimaryButton onClick={confirmToggleArchive}>
                                    {archiveModule.is_active ? 'Arquivar' : 'Desarquivar'}
                                </PrimaryButton>
                            </div>
                        </div>
                    )}
                </Modal>
            </div>

            {/* Video viewer modal */}
            {viewingModule && (
                <div
                    className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4"
                    onClick={() => setViewingModule(null)}
                >
                    <div
                        className="bg-white rounded-lg shadow-xl w-full max-w-3xl max-h-[90vh] overflow-y-auto"
                        onClick={(e) => e.stopPropagation()}
                    >
                        <div className="flex items-center justify-between border-b border-gray-200 p-4">
                            <h3 className="font-semibold text-lg text-gray-800">
                                Vídeos — {viewingModule.nome}
                            </h3>
                            <button
                                type="button"
                                onClick={() => setViewingModule(null)}
                                className="text-neutral-600 hover:text-gray-600 text-2xl leading-none"
                                aria-label="Fechar"
                            >
                                &times;
                            </button>
                        </div>
                        <div className="p-4 space-y-6">
                            {(viewingModule.videos || []).map((video, index) => (
                                <div key={video.id ?? index}>
                                    <p className="text-sm font-medium text-gray-700 mb-2">
                                        {video.titulo || video.original_name || `Vídeo ${index + 1}`}
                                    </p>
                                    {video.url && (
                                        <video
                                            controls
                                            preload="metadata"
                                            src={video.url}
                                            className="w-full max-h-[60vh] rounded-md border border-gray-200 bg-black"
                                        >
                                            O seu navegador não suporta a reprodução de vídeo.{' '}
                                            <a href={video.url} target="_blank" rel="noreferrer" className="text-primary underline">
                                                Abrir vídeo
                                            </a>
                                        </video>
                                    )}
                                </div>
                            ))}
                        </div>
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}
