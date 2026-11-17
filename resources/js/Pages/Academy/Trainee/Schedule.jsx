import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import { FaArrowLeft, FaCalendarAlt, FaMapMarkerAlt, FaChalkboardTeacher, FaBook, FaUserTie } from 'react-icons/fa';

export default function Schedule({ auth, schedules }) {
    const getStatusLabel = (status) => {
        const labels = {
            scheduled: 'Agendado',
            in_progress: 'Em Progresso',
            completed: 'Concluído',
            cancelled: 'Cancelado',
        };
        return labels[status] || status;
    };

    const getStatusStyle = (status) => {
        switch (status) {
            case 'completed':
                return 'bg-green-100 text-green-800';
            case 'in_progress':
                return 'bg-yellow-100 text-yellow-800';
            case 'cancelled':
                return 'bg-red-100 text-red-800';
            default:
                return 'bg-neutral-50 text-neutral-900';
        }
    };

    const formatDateTime = (dateStr) => {
        if (!dateStr) return '-';
        return new Date(dateStr).toLocaleString('pt-PT', {
            day: '2-digit',
            month: '2-digit',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
        });
    };

    return (
        <AuthenticatedLayout
            user={auth.user}
            header={<h2 className="font-semibold text-xl text-neutral-900 leading-tight">Meu Calendário</h2>}
        >
            <Head title="Meu Calendário" />

            <div className="py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* LF-11 — navegação de regresso ao início do formando. */}
                    <Link
                        href={route('homepage')}
                        className="inline-flex items-center gap-2 mb-4 text-sm font-semibold text-neutral-600 hover:text-primary transition-colors"
                    >
                        <FaArrowLeft /> Voltar ao Início
                    </Link>
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        {schedules && schedules.length > 0 ? (
                            <div className="space-y-4">
                                {schedules.map((schedule) => (
                                    <div key={schedule.id} className="border border-neutral-100 rounded-lg p-4 hover:bg-neutral-50 transition-colors">
                                        <div className="flex items-start justify-between mb-3">
                                            <div className="flex-1">
                                                <div className="flex items-center gap-2 mb-2 flex-wrap">
                                                    <h3 className={`font-semibold text-lg ${
                                                        schedule.status === 'completed' 
                                                            ? 'text-green-700' 
                                                            : schedule.status === 'cancelled' 
                                                            ? 'text-neutral-600 line-through' 
                                                            : 'text-neutral-900'
                                                    }`}>
                                                        {schedule.title}
                                                    </h3>
                                                    {schedule.schedule_type && (
                                                        <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${
                                                            schedule.schedule_type === 'aula' 
                                                                ? 'bg-blue-100 text-blue-800' 
                                                                : 'bg-purple-100 text-purple-800'
                                                        }`}>
                                                            {schedule.schedule_type === 'aula' ? 'Aula' : 'Outro'}
                                                        </span>
                                                    )}
                                                    {schedule.status && (
                                                        <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${getStatusStyle(schedule.status)}`}>
                                                            {getStatusLabel(schedule.status)}
                                                        </span>
                                                    )}
                                                </div>
                                                {schedule.description && (
                                                    <p className="text-neutral-700 mb-3 line-clamp-2">{schedule.description}</p>
                                                )}
                                            </div>
                                        </div>
                                        <div className="flex flex-wrap gap-4 text-sm text-neutral-700">
                                            <span className="flex items-start gap-1">
                                                <FaCalendarAlt className="w-4 h-4 mt-0.5 flex-shrink-0" />
                                                {schedule.sessions && schedule.sessions.length > 0 ? (
                                                    <span className="flex flex-col">
                                                        {schedule.sessions.length > 1 && (
                                                            <span className="text-xs text-neutral-600">
                                                                {schedule.sessions.length} sessões:
                                                            </span>
                                                        )}
                                                        {schedule.sessions.map((session, i) => (
                                                            <span key={session.id ?? i}>
                                                                {formatDateTime(session.start_time)}
                                                                {session.end_time && ` – ${formatDateTime(session.end_time)}`}
                                                            </span>
                                                        ))}
                                                    </span>
                                                ) : (
                                                    <span>
                                                        {formatDateTime(schedule.start_time)}
                                                        {schedule.end_time && ` – ${formatDateTime(schedule.end_time)}`}
                                                    </span>
                                                )}
                                            </span>
                                            {schedule.location && (
                                                <span className="flex items-center gap-1">
                                                    <FaMapMarkerAlt className="w-4 h-4" /> 
                                                    {schedule.location}
                                                </span>
                                            )}
                                            {schedule.academy_class && (
                                                <span className="flex items-center gap-1">
                                                    <FaChalkboardTeacher className="w-4 h-4" /> 
                                                    {schedule.academy_class.nome}
                                                </span>
                                            )}
                                            {schedule.module && (
                                                <span className="flex items-center gap-1">
                                                    <FaBook className="w-4 h-4" /> 
                                                    {schedule.module.nome}
                                                </span>
                                            )}
                                            {schedule.trainer?.user && (
                                                <span className="flex items-center gap-1">
                                                    <FaUserTie className="w-4 h-4" /> 
                                                    {schedule.trainer.user.name}
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        ) : (
                            <div className="text-center py-12">
                                <p className="text-neutral-600 text-lg mb-2">Nenhum agendamento disponível</p>
                                <p className="text-neutral-600 text-sm">Os seus agendamentos aparecerão aqui quando forem criados.</p>
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}




