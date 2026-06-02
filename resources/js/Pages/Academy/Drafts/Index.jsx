import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import DangerButton from '@/Components/DangerButton';
import Modal from '@/Components/Modal';
import { router } from '@inertiajs/react';

export default function Index({ auth, drafts, isTrainer }) {
    // Confirmation modal state (replaces native confirm()): { title, message, confirmText, danger, onConfirm }
    const [confirmState, setConfirmState] = useState(null);

    // Helper function to check if user has a specific role
    const hasRole = (roleName) => {
        const user = auth.user;
        if (!user || !user.roles) return false;
        return user.roles.some((role) => {
            const name = typeof role === 'string' ? role : role?.name;
            return name === roleName;
        });
    };

    // Determine route prefix based on user role
    const routePrefix = hasRole('Trainer') ? 'academy.trainer.drafts' : 'academy.drafts';
    const quizzesPrefix = hasRole('Trainer') ? 'academy.trainer.quizzes' : 'academy.quizzes';

    const handleDelete = (draftId) => {
        setConfirmState({
            title: 'Eliminar rascunho',
            message: 'Tem a certeza que deseja eliminar este rascunho?',
            confirmText: 'Eliminar',
            danger: true,
            onConfirm: () => router.delete(route(`${routePrefix}.destroy`, draftId)),
        });
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Rascunhos de Testes" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">Rascunhos de Testes</h2>
                        <div className="flex gap-2">
                            <Link href={route(`${quizzesPrefix}.index`)}>
                                <SecondaryButton>Ver Testes Finalizados</SecondaryButton>
                            </Link>
                            <Link href={route(`${routePrefix}.create`)}>
                                <PrimaryButton>+ Criar Rascunho</PrimaryButton>
                            </Link>
                        </div>
                    </div>

                    {/* Empty State */}
                    {(!drafts || drafts.length === 0) ? (
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <div className="p-8 sm:p-12 text-center">
                                <div className="mx-auto w-16 h-16 bg-amber-100 rounded-full flex items-center justify-center mb-4">
                                    <svg className="w-8 h-8 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                    </svg>
                                </div>
                                <h3 className="text-lg font-semibold text-gray-900 mb-2">Nenhum rascunho</h3>
                                <p className="text-gray-500 mb-6">
                                    {isTrainer
                                        ? "Ainda não criou nenhum rascunho."
                                        : "Crie o primeiro rascunho para começar a preparar um teste de avaliação."}
                                </p>
                                <Link href={route(`${routePrefix}.create`)}>
                                    <PrimaryButton>Criar Primeiro Rascunho</PrimaryButton>
                                </Link>
                            </div>
                        </div>
                    ) : (
                        <>
                            {/* Mobile Cards */}
                            <div className="block sm:hidden space-y-4">
                                {drafts.map((draft) => (
                                    <div key={draft.id} className="bg-amber-50 border border-amber-200 rounded-lg shadow-sm p-4">
                                        <div className="flex justify-between items-start mb-2">
                                            <div className="flex-1">
                                                <h3 className="font-semibold text-gray-900">{draft.titulo}</h3>
                                                <span className="inline-block mt-1 px-2 py-0.5 rounded-full text-xs font-semibold bg-amber-200 text-amber-900">
                                                    Rascunho
                                                </span>
                                            </div>
                                        </div>
                                        <div className="text-sm text-gray-600 space-y-1 mb-3">
                                            <p><span className="font-medium">Módulo:</span> {draft.module?.nome || <span className="text-amber-600 italic">Não definido</span>}</p>
                                            <p><span className="font-medium">Pontuação Máxima:</span> {draft.pontuacao_maxima}</p>
                                            <p className="text-xs text-gray-500">
                                                Última edição: {new Date(draft.last_edited_at).toLocaleDateString('pt-PT')}
                                            </p>
                                        </div>
                                        <div className="flex gap-2">
                                            <Link href={route(`${routePrefix}.edit`, draft.id)} className="flex-1">
                                                <PrimaryButton className="w-full text-sm">Continuar Edição</PrimaryButton>
                                            </Link>
                                            <button
                                                onClick={() => handleDelete(draft.id)}
                                                className="px-3 py-2 bg-red-600 hover:bg-red-700 text-white text-sm rounded-md"
                                            >
                                                Eliminar
                                            </button>
                                        </div>
                                    </div>
                                ))}
                            </div>

                            {/* Desktop Table */}
                            <div className="hidden sm:block bg-white overflow-hidden shadow-sm sm:rounded-lg">
                                <div className="overflow-x-auto">
                                    <table className="min-w-full divide-y divide-gray-200">
                                        <thead className="bg-gray-50">
                                            <tr>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                                    Título
                                                </th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                                    Módulo
                                                </th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                                    Pontuação Máx.
                                                </th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                                    Última Edição
                                                </th>
                                                <th className="px-4 lg:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">
                                                    Ações
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-gray-200">
                                            {drafts.map((draft) => (
                                                <tr key={draft.id} className="hover:bg-amber-50 bg-amber-50/50">
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                        <div className="flex items-center gap-2">
                                                            <div className="font-medium text-gray-900">{draft.titulo}</div>
                                                            <span className="px-2 py-0.5 rounded-full text-xs font-semibold bg-amber-200 text-amber-900">
                                                                Rascunho
                                                            </span>
                                                        </div>
                                                    </td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                        {draft.module?.nome || <span className="text-amber-600 italic text-sm">Não definido</span>}
                                                    </td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">{draft.pontuacao_maxima}</td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                                        {new Date(draft.last_edited_at).toLocaleDateString('pt-PT', {
                                                            year: 'numeric',
                                                            month: 'short',
                                                            day: 'numeric',
                                                            hour: '2-digit',
                                                            minute: '2-digit'
                                                        })}
                                                    </td>
                                                    <td className="px-4 lg:px-6 py-4 whitespace-nowrap">
                                                        <div className="flex gap-2">
                                                            <Link href={route(`${routePrefix}.edit`, draft.id)}>
                                                                <PrimaryButton className="text-sm">Continuar</PrimaryButton>
                                                            </Link>
                                                            <button
                                                                onClick={() => handleDelete(draft.id)}
                                                                className="px-3 py-2 bg-red-600 hover:bg-red-700 text-white text-sm rounded-md"
                                                            >
                                                                Eliminar
                                                            </button>
                                                        </div>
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

            {/* Confirmation modal (replaces native confirm()) */}
            <Modal show={!!confirmState} onClose={() => setConfirmState(null)} maxWidth="md">
                {confirmState && (
                    <div className="p-6">
                        <h3 className="text-lg font-semibold text-gray-900 mb-4">{confirmState.title}</h3>
                        <p className="text-gray-600 mb-6">{confirmState.message}</p>
                        <div className="flex justify-end gap-4">
                            <SecondaryButton onClick={() => setConfirmState(null)}>Cancelar</SecondaryButton>
                            <DangerButton
                                onClick={() => {
                                    const cb = confirmState.onConfirm;
                                    setConfirmState(null);
                                    cb && cb();
                                }}
                            >
                                {confirmState.confirmText || 'Continuar'}
                            </DangerButton>
                        </div>
                    </div>
                )}
            </Modal>
        </AuthenticatedLayout>
    );
}
