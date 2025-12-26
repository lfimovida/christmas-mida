import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import SecondaryButton from '@/Components/SecondaryButton';

export default function Index({ auth, submissions }) {
    const getStatusBadge = (status) => {
        const colors = {
            sent: 'bg-yellow-100 text-yellow-800',
            in_progress: 'bg-blue-100 text-blue-800',
            submitted: 'bg-green-100 text-green-800',
            reviewed: 'bg-purple-100 text-purple-800',
        };
        const labels = {
            sent: 'Pendente',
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

    const pendingSubmissions = submissions.filter(s => s.status === 'sent' || s.status === 'in_progress');
    const completedSubmissions = submissions.filter(s => s.status === 'submitted' || s.status === 'reviewed');

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Meu Acompanhamento Pós-Formação" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <h2 className="font-semibold text-2xl text-gray-800 leading-tight mb-6">
                        Meu Acompanhamento Pós-Formação
                    </h2>

                    {/* Pending Forms */}
                    {pendingSubmissions.length > 0 && (
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg mb-6">
                            <div className="p-6">
                                <h3 className="font-semibold text-lg mb-4">Formulários Pendentes</h3>
                                <div className="space-y-4">
                                    {pendingSubmissions.map((submission) => (
                                        <div key={submission.id} className="border border-gray-200 rounded-lg p-4">
                                            <div className="flex justify-between items-start">
                                                <div>
                                                    <h4 className="font-medium text-gray-900">{submission.question_set.name}</h4>
                                                    <p className="text-sm text-gray-500 mt-1">
                                                        {submission.question_set.type === 'academy' ? 'Academia' : 'Marketing'} - 
                                                        Versão {submission.version.version_number}
                                                    </p>
                                                    <p className="text-sm text-gray-500 mt-1">
                                                        Enviado em: {new Date(submission.sent_at).toLocaleDateString('pt-PT')}
                                                    </p>
                                                </div>
                                                <div className="flex items-center gap-3">
                                                    {getStatusBadge(submission.status)}
                                                    <Link href={route('my-post-training-followup.show', submission.id)}>
                                                        <SecondaryButton>
                                                            {submission.status === 'sent' ? 'Preencher' : 'Continuar'}
                                                        </SecondaryButton>
                                                    </Link>
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        </div>
                    )}

                    {/* Completed Forms */}
                    {completedSubmissions.length > 0 && (
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            <div className="p-6">
                                <h3 className="font-semibold text-lg mb-4">Formulários Completos</h3>
                                <div className="space-y-4">
                                    {completedSubmissions.map((submission) => (
                                        <div key={submission.id} className="border border-gray-200 rounded-lg p-4">
                                            <div className="flex justify-between items-start">
                                                <div>
                                                    <h4 className="font-medium text-gray-900">{submission.question_set.name}</h4>
                                                    <p className="text-sm text-gray-500 mt-1">
                                                        {submission.question_set.type === 'academy' ? 'Academia' : 'Marketing'} - 
                                                        Versão {submission.version.version_number}
                                                    </p>
                                                    <p className="text-sm text-gray-500 mt-1">
                                                        Submetido em: {submission.submitted_at ? new Date(submission.submitted_at).toLocaleDateString('pt-PT') : 'N/A'}
                                                    </p>
                                                </div>
                                                <div className="flex items-center gap-3">
                                                    {getStatusBadge(submission.status)}
                                                    {submission.status !== 'reviewed' && (
                                                        <Link href={route('my-post-training-followup.show', submission.id)}>
                                                            <SecondaryButton>Ver/Editar</SecondaryButton>
                                                        </Link>
                                                    )}
                                                </div>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        </div>
                    )}

                    {submissions.length === 0 && (
                        <div className="bg-white rounded-lg p-8 text-center text-gray-500">
                            Não tem formulários de acompanhamento pós-formação.
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

