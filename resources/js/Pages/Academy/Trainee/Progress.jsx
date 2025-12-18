import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head } from '@inertiajs/react';

export default function Progress({ auth, trainee }) {
    return (
        <AuthenticatedLayout
            user={auth.user}
            header={<h2 className="font-semibold text-xl text-gray-800 leading-tight">Meu Progresso</h2>}
        >
            <Head title="Meu Progresso" />

            <div className="py-12">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Informações</h3>
                        <div className="grid grid-cols-2 gap-4">
                            <div>
                                <p className="text-sm text-gray-500">Nome</p>
                                <p className="font-medium">{trainee.candidate?.nome_completo || trainee.user?.name}</p>
                            </div>
                            <div>
                                <p className="text-sm text-gray-500">Data de Registo</p>
                                <p className="font-medium">
                                    {trainee.registration_date ? new Date(trainee.registration_date).toLocaleDateString('pt-PT') : '-'}
                                </p>
                            </div>
                        </div>
                    </div>

                    {/* Enrollments */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Minhas Turmas</h3>
                        {trainee.enrollments && trainee.enrollments.length > 0 ? (
                            <div className="space-y-4">
                                {trainee.enrollments.map((enrollment) => (
                                    <div key={enrollment.id} className="border rounded-lg p-4">
                                        <h4 className="font-medium mb-2">{enrollment.class?.nome}</h4>
                                        <p className="text-sm text-gray-600 mb-2">Módulo: {enrollment.class?.module?.nome}</p>
                                        <div className="flex gap-4 text-sm">
                                            <span>Presenças: {enrollment.attendance_count}</span>
                                            <span>Faltas: {enrollment.absences_count}</span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        ) : (
                            <p className="text-gray-500">Nenhuma turma inscrita</p>
                        )}
                    </div>

                    {/* Evaluations */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        <h3 className="text-lg font-semibold mb-4">Avaliações</h3>
                        {trainee.enrollments && trainee.enrollments.length > 0 ? (
                            <div className="space-y-4">
                                {trainee.enrollments.map((enrollment) => (
                                    <div key={enrollment.id} className="border-b pb-4">
                                        <h4 className="font-medium mb-2">{enrollment.class?.module?.nome}</h4>
                                        {enrollment.evaluations && enrollment.evaluations.length > 0 ? (
                                            <div className="ml-4">
                                                {enrollment.evaluations.map((evaluation) => (
                                                    <div key={evaluation.id} className="text-sm">
                                                        <span className="font-medium">Nota: {evaluation.grade ?? 'N/A'}</span>
                                                        {evaluation.notes && <p className="text-gray-600 mt-1">{evaluation.notes}</p>}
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




