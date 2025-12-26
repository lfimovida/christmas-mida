import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';

export default function Index({ auth, questionSet, submissions, type }) {
    const typeLabel = type === 'academy' ? 'Academia' : 'Marketing';

    const getStatusBadge = (status) => {
        const colors = {
            sent: 'bg-yellow-100 text-yellow-800',
            in_progress: 'bg-blue-100 text-blue-800',
            submitted: 'bg-green-100 text-green-800',
            reviewed: 'bg-purple-100 text-purple-800',
        };
        const labels = {
            sent: 'Enviado',
            in_progress: 'Em Progresso',
            submitted: 'Submetido',
            reviewed: 'Revisado',
        };
        return (
            <span className={`px-2 py-1 rounded-full text-xs font-semibold ${colors[status] || 'bg-gray-100 text-gray-800'}`}>
                {labels[status] || status}
            </span>
        );
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`Acompanhamento Pós-Formação - ${typeLabel}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="flex justify-between items-center mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">
                            Acompanhamento Pós-Formação - {typeLabel}
                        </h2>
                        <Link href={route('post-training-followup.create')}>
                            <PrimaryButton>
                                {questionSet ? 'Editar Perguntas' : 'Criar Conjunto de Perguntas'}
                            </PrimaryButton>
                        </Link>
                    </div>

                    {/* Question Set Info */}
                    {questionSet && (
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                            <h3 className="font-semibold text-lg mb-2">{questionSet.name}</h3>
                            {questionSet.description && (
                                <p className="text-gray-600 mb-4">{questionSet.description}</p>
                            )}
                            {questionSet.active_version && (
                                <div className="text-sm text-gray-500">
                                    Versão {questionSet.active_version.version_number} - {questionSet.active_version.questions?.length || 0} perguntas
                                </div>
                            )}
                        </div>
                    )}

                    {/* Submissions List */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                        <div className="p-6">
                            <h3 className="font-semibold text-lg mb-4">Submissões</h3>
                            {submissions.data?.length === 0 ? (
                                <div className="text-center text-gray-500 py-8">
                                    Nenhuma submissão encontrada.
                                </div>
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="min-w-full divide-y divide-gray-200">
                                        <thead className="bg-gray-50">
                                            <tr>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Utilizador</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Data Envio</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Estado</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Ações</th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-gray-200">
                                            {submissions.data?.map((submission) => (
                                                <tr key={submission.id}>
                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                        <div className="text-sm font-medium text-gray-900">{submission.user?.name}</div>
                                                        <div className="text-sm text-gray-500">{submission.user?.email}</div>
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap text-sm text-gray-500">
                                                        {new Date(submission.sent_at).toLocaleDateString('pt-PT')}
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                        {getStatusBadge(submission.status)}
                                                    </td>
                                                    <td className="px-4 py-3 whitespace-nowrap text-sm">
                                                        <Link href={route('post-training-followup.show', submission.id)}>
                                                            <SecondaryButton className="text-xs">Ver Detalhes</SecondaryButton>
                                                        </Link>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

