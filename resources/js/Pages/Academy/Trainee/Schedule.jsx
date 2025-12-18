import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head } from '@inertiajs/react';

export default function Schedule({ auth, schedules }) {
    return (
        <AuthenticatedLayout
            user={auth.user}
            header={<h2 className="font-semibold text-xl text-gray-800 leading-tight">Meu Calendário</h2>}
        >
            <Head title="Meu Calendário" />

            <div className="py-12">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        {schedules && schedules.length > 0 ? (
                            <div className="space-y-4">
                                {schedules.map((schedule) => (
                                    <div key={schedule.id} className="border rounded-lg p-4">
                                        <h3 className="font-semibold text-lg mb-2">{schedule.title}</h3>
                                        {schedule.description && (
                                            <p className="text-gray-600 mb-2">{schedule.description}</p>
                                        )}
                                        <div className="text-sm text-gray-500 space-y-1">
                                            <p>
                                                <strong>Data/Hora:</strong>{' '}
                                                {new Date(schedule.start_time).toLocaleString('pt-PT')}
                                                {schedule.end_time && ` - ${new Date(schedule.end_time).toLocaleString('pt-PT')}`}
                                            </p>
                                            {schedule.location && (
                                                <p><strong>Local:</strong> {schedule.location}</p>
                                            )}
                                            {schedule.class?.module && (
                                                <p><strong>Módulo:</strong> {schedule.class.module.nome}</p>
                                            )}
                                            {schedule.trainer?.user && (
                                                <p><strong>Formador:</strong> {schedule.trainer.user.name}</p>
                                            )}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        ) : (
                            <p className="text-gray-500">Nenhum agendamento disponível</p>
                        )}
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}




