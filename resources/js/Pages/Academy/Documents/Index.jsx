import React, { useState, useEffect } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import DangerButton from '@/Components/DangerButton';
import SelectInput from '@/Components/SelectInput';
import Modal from '@/Components/Modal';
import { handleToast } from '@/Components/toast';

export default function Index({ auth, documents, categories, filters, academyUsers = [], isTrainer = false }) {
    const { flash } = usePage().props;
    const [category, setCategory] = useState(filters?.category || '');
    const [assignedRole, setAssignedRole] = useState(filters?.assigned_role || '');
    const [assignedUser, setAssignedUser] = useState(filters?.assigned_user || '');
    const [previewDoc, setPreviewDoc] = useState(null);
    const [deleteDoc, setDeleteDoc] = useState(null);

    // Check if user is AcademyDirector
    const isAcademyDirector = () => {
        const user = auth?.user;
        if (!user || !user.roles) return false;
        return user.roles.some((role) => {
            const roleName = typeof role === 'string' ? role : role?.name;
            return ['AcademyDirector', 'CEO', 'SuperAdmin'].includes(roleName);
        });
    };

    // Check if user can edit/delete a document
    const canEditDocument = (doc) => {
        if (isAcademyDirector()) return true;
        if (isTrainer && doc.created_by === auth?.user?.id) return true;
        return false;
    };

    // Show flash messages
    useEffect(() => {
        if (flash?.success) {
            handleToast({ type: 'success', message: flash.success });
        }
        if (flash?.error) {
            handleToast({ type: 'error', message: flash.error });
        }
    }, [flash]);

    const isExternalLink = (doc) => {
        // If there's no path, it's an external link
        return !doc.path && doc.url && (doc.url.startsWith('http://') || doc.url.startsWith('https://'));
    };

    const isPreviewable = (doc) => {
        // External links are not previewable
        if (isExternalLink(doc)) return false;
        const ext = doc.path?.split('.').pop()?.toLowerCase() || '';
        return ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf'].includes(ext);
    };

    const isPdfFile = (doc) => {
        if (isExternalLink(doc)) return false;
        const ext = doc.path?.split('.').pop()?.toLowerCase() || '';
        return ext === 'pdf';
    };

    const handleFilter = () => {
        const route_name = isTrainer ? 'academy.trainer.documents.index' : 'academy.documents.index';
        router.get(route(route_name), {
            category: category || undefined,
            assigned_role: assignedRole || undefined,
            assigned_user: assignedUser || undefined
        }, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const clearFilters = () => {
        setCategory('');
        setAssignedRole('');
        setAssignedUser('');
        const route_name = isTrainer ? 'academy.trainer.documents.index' : 'academy.documents.index';
        router.get(route(route_name), {}, { preserveState: true, preserveScroll: true });
    };

    const formatFileSize = (bytes) => {
        if (!bytes) return '-';
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
    };

    const formatDate = (date) => {
        if (!date) return '-';
        return new Date(date).toLocaleDateString('pt-PT');
    };

    const getAssignedUsersText = (doc) => {
        if (doc.assigned_role) {
            if (doc.assigned_role === 'Trainer') return 'Todos os Formadores';
            if (doc.assigned_role === 'Trainee') return 'Todos os Formandos';
            if (doc.assigned_role === 'AcademyDirector') return 'Todos os Diretores da Academia';
        }
        if (doc.assigned_users && doc.assigned_users.length > 0) {
            if (doc.assigned_users.length <= 2) {
                return doc.assigned_users.map(u => u.name).join(', ');
            }
            return `${doc.assigned_users[0].name} +${doc.assigned_users.length - 1}`;
        }
        return 'Todos da Academia';
    };

    const handleDelete = () => {
        if (deleteDoc) {
            const route_name = isTrainer ? 'academy.trainer.documents.destroy' : 'academy.documents.destroy';
            router.delete(route(route_name, deleteDoc.id), {
                onSuccess: () => setDeleteDoc(null),
            });
        }
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Documentos da Academia" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">Documentos da Academia</h2>
                        <Link href={isTrainer ? route('academy.trainer.documents.create') : route('academy.documents.create')}>
                            <PrimaryButton>+ Carregar Documento</PrimaryButton>
                        </Link>
                    </div>

                    {/* Filters */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                        <div className="flex flex-col sm:flex-row gap-4 items-end">
                            <div className="w-full sm:w-48">
                                <label className="block text-sm font-medium text-gray-700 mb-1">Categoria</label>
                                <SelectInput
                                    value={category}
                                    onChange={(e) => setCategory(e.target.value)}
                                    className="w-full"
                                >
                                    <option value="">Todas</option>
                                    {categories?.map((cat) => (
                                        <option key={cat} value={cat}>{cat}</option>
                                    ))}
                                </SelectInput>
                            </div>
                            <div className="w-full sm:w-48">
                                <label className="block text-sm font-medium text-gray-700 mb-1">Visível para</label>
                                <SelectInput
                                    value={assignedRole}
                                    onChange={(e) => setAssignedRole(e.target.value)}
                                    className="w-full"
                                >
                                    <option value="">Todos</option>
                                    <option value="AcademyDirector">Diretores da academia</option>
                                    <option value="Trainee">Formandos</option>
                                    <option value="Trainer">Formadores</option>
                                </SelectInput>
                            </div>
                            <div className="w-full sm:w-48">
                                <label className="block text-sm font-medium text-gray-700 mb-1">Utilizador</label>
                                <SelectInput
                                    value={assignedUser}
                                    onChange={(e) => setAssignedUser(e.target.value)}
                                    className="w-full"
                                >
                                    <option value="">Todos</option>
                                    {academyUsers?.map((user) => (
                                        <option key={user.id} value={user.id}>
                                            {user.name} ({user.type === 'trainee' ? 'Formando' : 'Formador'})
                                        </option>
                                    ))}
                                </SelectInput>
                            </div>
                            <div className="flex gap-2">
                                <PrimaryButton onClick={handleFilter}>Filtrar</PrimaryButton>
                                {(category || assignedRole || assignedUser) && (
                                    <SecondaryButton onClick={clearFilters}>Limpar</SecondaryButton>
                                )}
                            </div>
                        </div>
                    </div>

                    {/* Documents List */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                        {documents && documents.length > 0 ? (
                            <>
                                {/* Mobile cards */}
                                <div className="sm:hidden divide-y divide-gray-200">
                                    {documents.map((doc) => (
                                        <div key={doc.id} className="p-4">
                                            <div className="flex justify-between items-start mb-2">
                                                <div className="flex-1">
                                                    <h3 className="font-medium text-gray-900 truncate">{doc.name}</h3>
                                                    <p className="text-sm text-gray-500">{doc.category || '-'}</p>
                                                </div>
                                                <div className="flex flex-col sm:flex-row gap-2 w-full sm:w-auto">
                                                    {isPreviewable(doc) && (
                                                        <button
                                                            onClick={() => setPreviewDoc(doc)}
                                                            className="bg-gray-500 hover:bg-gray-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm w-full sm:w-auto"
                                                        >
                                                            Pré-visualizar
                                                        </button>
                                                    )}
                                                    {isExternalLink(doc) ? (
                                                        <a
                                                            href={doc.url}
                                                            target="_blank"
                                                            rel="noopener noreferrer"
                                                            className="bg-gray-500 hover:bg-gray-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm w-full sm:w-auto"
                                                        >
                                                            Abrir Link
                                                        </a>
                                                    ) : (
                                                        <a
                                                            href={route('academy.documents.download', doc.id)}
                                                            className="bg-green-500 hover:bg-green-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm w-full sm:w-auto"
                                                        >
                                                            Download
                                                        </a>
                                                    )}
                                                    {canEditDocument(doc) && (
                                                        <Link
                                                            href={isTrainer ? route('academy.trainer.documents.edit', doc.id) : route('academy.documents.edit', doc.id)}
                                                            className="bg-accent text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm w-full sm:w-auto"
                                                        >
                                                            Editar
                                                        </Link>
                                                    )}
                                                    {canEditDocument(doc) && (
                                                        <button
                                                            onClick={() => setDeleteDoc(doc)}
                                                            className="bg-red-500 hover:bg-red-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm w-full sm:w-auto"
                                                        >
                                                            Eliminar
                                                        </button>
                                                    )}
                                                </div>
                                            </div>
                                            <div className="flex flex-wrap gap-2 text-xs text-gray-500">
                                                {!isExternalLink(doc) && (
                                                    <>
                                                        <span>{formatFileSize(doc.size)}</span>
                                                        <span>•</span>
                                                    </>
                                                )}
                                                <span>{formatDate(doc.created_at)}</span>
                                                {isExternalLink(doc) && (
                                                    <>
                                                        <span>•</span>
                                                        <span className="px-2 py-0.5 bg-purple-100 text-purple-800 rounded text-xs">
                                                            Link Externo
                                                        </span>
                                                    </>
                                                )}
                                                {doc.assigned_role && (
                                                    <>
                                                        <span>•</span>
                                                        <span className="px-2 py-0.5 bg-blue-100 text-blue-800 rounded">
                                                            {doc.assigned_role === 'Trainee' ? 'Formandos' : doc.assigned_role === 'Trainer' ? 'Formadores' : 'Diretores da academia'}
                                                        </span>
                                                    </>
                                                )}
                                            </div>
                                            <p className="text-xs text-gray-500 mt-1">
                                                Atribuído a: {getAssignedUsersText(doc)}
                                            </p>
                                        </div>
                                    ))}
                                </div>

                                {/* Desktop table */}
                                <div className="hidden sm:block overflow-x-auto">
                                    <table className="min-w-full divide-y divide-gray-200">
                                        <thead className="bg-gray-50">
                                            <tr>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Nome</th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Categoria</th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Visível para</th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Atribuído a</th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Tamanho</th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Data</th>
                                                <th className="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase">Ações</th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-gray-200">
                                            {documents.map((doc) => (
                                                <tr key={doc.id} className="hover:bg-gray-50">
                                                    <td className="px-6 py-4">
                                                        <div className="flex items-center gap-2">
                                                            <svg className="w-5 h-5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                                            </svg>
                                                            <span className="font-medium truncate max-w-xs">{doc.name}</span>
                                                        </div>
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap">
                                                        {doc.category ? (
                                                            <span className="px-2 py-1 bg-gray-100 text-gray-800 rounded text-sm">
                                                                {doc.category}
                                                            </span>
                                                        ) : '-'}
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap">
                                                        {doc.assigned_role ? (
                                                            <span className={`px-2 py-1 rounded text-sm ${
                                                                doc.assigned_role === 'Trainee'
                                                                    ? 'bg-blue-100 text-blue-800'
                                                                    : doc.assigned_role === 'Trainer'
                                                                        ? 'bg-green-100 text-green-800'
                                                                        : 'bg-amber-100 text-amber-800'
                                                            }`}>
                                                                {doc.assigned_role === 'Trainee' ? 'Formandos' : doc.assigned_role === 'Trainer' ? 'Formadores' : 'Diretores da academia'}
                                                            </span>
                                                        ) : (
                                                            <span className="text-gray-500">Todos</span>
                                                        )}
                                                    </td>
                                                    <td className="px-6 py-4">
                                                        <span className="text-sm text-gray-600">{getAssignedUsersText(doc)}</span>
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                        {isExternalLink(doc) ? (
                                                            <span className="px-2 py-1 bg-purple-100 text-purple-800 rounded text-xs">
                                                                Link Externo
                                                            </span>
                                                        ) : (
                                                            formatFileSize(doc.size)
                                                        )}
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                        {formatDate(doc.created_at)}
                                                    </td>
                                                    <td className="px-6 py-4 whitespace-nowrap">
                                                        <div className="flex flex-col sm:flex-row gap-2">
                                                            {isPreviewable(doc) && (
                                                                <button
                                                                    onClick={() => setPreviewDoc(doc)}
                                                                    className="bg-gray-500 hover:bg-gray-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                                                >
                                                                    Pré-visualizar
                                                                </button>
                                                            )}
                                                            {isExternalLink(doc) ? (
                                                                <a
                                                                    href={doc.url}
                                                                    target="_blank"
                                                                    rel="noopener noreferrer"
                                                                    className="bg-gray-500 hover:bg-gray-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                                                >
                                                                    Abrir Link
                                                                </a>
                                                            ) : (
                                                                <a
                                                                    href={route('academy.documents.download', doc.id)}
                                                                    className="bg-green-500 hover:bg-green-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                                                >
                                                                    Download
                                                                </a>
                                                            )}
                                                            {canEditDocument(doc) && (
                                                                <Link
                                                                    href={isTrainer ? route('academy.trainer.documents.edit', doc.id) : route('academy.documents.edit', doc.id)}
                                                                    className="bg-accent text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                                                >
                                                                    Editar
                                                                </Link>
                                                            )}
                                                            {canEditDocument(doc) && (
                                                                <button
                                                                    onClick={() => setDeleteDoc(doc)}
                                                                    className="bg-red-500 hover:bg-red-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                                                >
                                                                    Eliminar
                                                                </button>
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </>
                        ) : (
                            <div className="p-8 text-center">
                                <svg className="mx-auto h-12 w-12 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                </svg>
                                <p className="text-gray-500 mt-4 mb-4">Não há documentos disponíveis.</p>
                                <p className="text-gray-400 text-sm mb-4">Os documentos da academia aparecerão aqui quando forem carregados.</p>
                                <Link href={isTrainer ? route('academy.trainer.documents.create') : route('academy.documents.create')}>
                                    <PrimaryButton>Carregar Primeiro Documento</PrimaryButton>
                                </Link>
                            </div>
                        )}
                    </div>
                </div>

                {/* Preview Modal */}
                <Modal show={!!previewDoc} onClose={() => setPreviewDoc(null)} maxWidth="2xl">
                    {previewDoc && (
                        <div className="p-6">
                            <div className="flex justify-between items-center mb-4">
                                <h3 className="text-lg font-semibold text-gray-900">{previewDoc.name}</h3>
                                <button
                                    onClick={() => setPreviewDoc(null)}
                                    className="text-gray-400 hover:text-gray-600"
                                >
                                    <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12" />
                                    </svg>
                                </button>
                            </div>
                            <div className="flex justify-center">
                                {isExternalLink(previewDoc) ? (
                                    <div className="w-full h-[70vh] flex items-center justify-center border rounded bg-gray-50">
                                        <div className="text-center">
                                            <p className="text-gray-600 mb-4">Este é um link externo</p>
                                            <a
                                                href={previewDoc.url}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="inline-flex items-center px-4 py-2 border border-transparent rounded-md font-semibold text-xs text-white uppercase tracking-widest bg-gray-600 hover:bg-gray-700"
                                            >
                                                Abrir Link
                                            </a>
                                        </div>
                                    </div>
                                ) : isPdfFile(previewDoc) ? (
                                    <iframe
                                        src={route('academy.documents.view', previewDoc.id)}
                                        className="w-full h-[70vh] border rounded"
                                        title={previewDoc.name}
                                    />
                                ) : (
                                    <img
                                        src={route('academy.documents.view', previewDoc.id)}
                                        alt={previewDoc.name}
                                        className="max-w-full max-h-[70vh] object-contain rounded"
                                    />
                                )}
                            </div>
                            <div className="mt-4 flex justify-end gap-2">
                                {isExternalLink(previewDoc) ? (
                                    <a
                                        href={previewDoc.url}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        className="bg-gray-500 hover:bg-gray-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                    >
                                        Abrir Link
                                    </a>
                                ) : (
                                    <a
                                        href={route('academy.documents.download', previewDoc.id)}
                                        className="bg-green-500 hover:bg-green-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                    >
                                        Download
                                    </a>
                                )}
                                <button
                                    onClick={() => setPreviewDoc(null)}
                                    className="bg-gray-500 hover:bg-gray-600 text-white px-4 py-2 rounded-full font-bold transition-colors text-center text-sm"
                                >
                                    Fechar
                                </button>
                            </div>
                        </div>
                    )}
                </Modal>

                {/* Delete Confirmation Modal */}
                <Modal show={!!deleteDoc} onClose={() => setDeleteDoc(null)} maxWidth="md">
                    {deleteDoc && (
                        <div className="p-6">
                            <h3 className="text-lg font-semibold text-gray-900 mb-4">Confirmar Eliminação</h3>
                            <p className="text-gray-600 mb-6">
                                Tem a certeza que pretende eliminar o documento <strong>"{deleteDoc.name}"</strong>?
                                Esta ação não pode ser revertida.
                            </p>
                            <div className="flex justify-end gap-4">
                                <SecondaryButton onClick={() => setDeleteDoc(null)}>
                                    Cancelar
                                </SecondaryButton>
                                <DangerButton onClick={handleDelete}>
                                    Eliminar
                                </DangerButton>
                            </div>
                        </div>
                    )}
                </Modal>
            </div>
        </AuthenticatedLayout>
    );
}
