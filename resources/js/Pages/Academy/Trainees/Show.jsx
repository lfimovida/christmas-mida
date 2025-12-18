import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import SecondaryButton from '@/Components/SecondaryButton';

export default function Show({ auth, trainee }) {
    const getStatusBadge = (status) => {
        const colors = {
            registered: 'bg-blue-100 text-blue-800',
            in_training: 'bg-yellow-100 text-yellow-800',
            completed: 'bg-green-100 text-green-800',
            failed: 'bg-red-100 text-red-800',
            enrolled: 'bg-blue-100 text-blue-800',
            dropped: 'bg-gray-100 text-gray-800',
        };
        const labels = {
            registered: 'Registado',
            in_training: 'Em Formação',
            completed: 'Completo',
            failed: 'Reprovado',
            enrolled: 'Inscrito',
            dropped: 'Desistiu',
        };
        return (
            <span className={`px-2 py-1 rounded-full text-xs font-semibold whitespace-nowrap ${colors[status] || 'bg-gray-100 text-gray-800'}`}>
                {labels[status] || status}
            </span>
        );
    };

    const getEvaluationTypeLabel = (type) => {
        const labels = {
            quiz: 'Quiz',
            direct_grade: 'Nota Direta',
        };
        return labels[type] || type;
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Detalhes do Formando" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">Detalhes do Formando</h2>
                        <div className="flex gap-2">
                            {trainee.candidate?.id && (
                                <Link href={route('academy.candidates.show', trainee.candidate.id)}>
                                    <SecondaryButton>Ver Candidatura</SecondaryButton>
                                </Link>
                            )}
                            <Link href={route('academy.trainees.index')}>
                                <SecondaryButton>Voltar</SecondaryButton>
                            </Link>
                        </div>
                    </div>

                    {/* Basic Info */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Informações</h3>
                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                            <div>
                                <p className="text-sm text-gray-500">Nome</p>
                                <p className="font-medium">{trainee.candidate?.nome_completo || trainee.user?.name}</p>
                            </div>
                            <div>
                                <p className="text-sm text-gray-500">Email</p>
                                <p className="font-medium">{trainee.candidate?.email || trainee.user?.email}</p>
                            </div>
                            <div>
                                <p className="text-sm text-gray-500">Data de Registo</p>
                                <p className="font-medium">
                                    {trainee.registration_date ? new Date(trainee.registration_date).toLocaleDateString('pt-PT') : '-'}
                                </p>
                            </div>
                            <div>
                                <p className="text-sm text-gray-500">Status</p>
                                {getStatusBadge(trainee.status)}
                            </div>
                        </div>
                    </div>

                    {/* Enrollments */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Turmas Inscritas</h3>
                        {trainee.enrollments && trainee.enrollments.length > 0 ? (
                            <>
                                {/* Mobile Cards */}
                                <div className="block sm:hidden space-y-4">
                                    {trainee.enrollments.map((enrollment) => (
                                        <div key={enrollment.id} className="border rounded-lg p-4">
                                            <div className="flex justify-between items-start mb-2">
                                                <h4 className="font-medium">{enrollment.class?.nome}</h4>
                                                {getStatusBadge(enrollment.status)}
                                            </div>
                                            <div className="text-sm text-gray-600 space-y-1">
                                                <p><span className="font-medium">Módulo:</span> {enrollment.class?.module?.nome || '-'}</p>
                                                <p><span className="font-medium">Presenças:</span> {enrollment.attendance_count}</p>
                                                <p><span className="font-medium">Faltas:</span> {enrollment.absences_count}</p>
                                            </div>
                                        </div>
                                    ))}
                                </div>
                                
                                {/* Desktop Table */}
                                <div className="hidden sm:block overflow-x-auto">
                                    <table className="min-w-full divide-y divide-gray-200">
                                        <thead>
                                            <tr>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Turma</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Módulo</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Presenças</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Faltas</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Status</th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-gray-200">
                                            {trainee.enrollments.map((enrollment) => (
                                                <tr key={enrollment.id} className="hover:bg-gray-50">
                                                    <td className="px-4 py-4 whitespace-nowrap">{enrollment.class?.nome}</td>
                                                    <td className="px-4 py-4 whitespace-nowrap">{enrollment.class?.module?.nome || '-'}</td>
                                                    <td className="px-4 py-4 whitespace-nowrap">{enrollment.attendance_count}</td>
                                                    <td className="px-4 py-4 whitespace-nowrap">{enrollment.absences_count}</td>
                                                    <td className="px-4 py-4 whitespace-nowrap">{getStatusBadge(enrollment.status)}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </>
                        ) : (
                            <p className="text-gray-500">Nenhuma turma inscrita</p>
                        )}
                    </div>

                    {/* Evaluations */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6">
                        <h3 className="text-lg font-semibold mb-4">Avaliações por Módulo</h3>
                        {trainee.enrollments && trainee.enrollments.length > 0 ? (
                            <div className="space-y-4">
                                {trainee.enrollments.map((enrollment) => (
                                    <div key={enrollment.id} className="border-b pb-4 last:border-b-0">
                                        <h4 className="font-medium mb-2">{enrollment.class?.module?.nome || enrollment.class?.nome}</h4>
                                        {enrollment.evaluations && enrollment.evaluations.length > 0 ? (
                                            <div className="ml-4 space-y-2">
                                                {enrollment.evaluations.map((evaluation) => (
                                                    <div key={evaluation.id} className="text-sm text-gray-600 flex flex-col sm:flex-row sm:gap-4">
                                                        <span><strong>Tipo:</strong> {getEvaluationTypeLabel(evaluation.evaluation_type)}</span>
                                                        <span><strong>Nota:</strong> {evaluation.grade ?? 'N/A'}</span>
                                                        {evaluation.evaluation_date && (
                                                            <span><strong>Data:</strong> {new Date(evaluation.evaluation_date).toLocaleDateString('pt-PT')}</span>
                                                        )}
                                                    </div>
                                                ))}
                                            </div>
                                        ) : (
                                            <p className="text-sm text-gray-500 ml-4">Sem avaliações</p>
                                        )}
                                    </div>
                                ))}
                            </div>
                        ) : (
                            <p className="text-gray-500">Nenhuma avaliação disponível</p>
                        )}
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
