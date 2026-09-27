import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import SecondaryButton from '@/Components/SecondaryButton';

export default function TrainerDashboard({ auth, stats = {}, trainer, myClasses = [], upcomingSchedule = [] }) {
    const formatDate = (date) => date ? new Date(date).toLocaleDateString('pt-PT') : '-';
    const formatDateTime = (date) => date ? new Date(date).toLocaleString('pt-PT', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' }) : '-';

    const statusBadge = (status) => {
        const colors = {
            scheduled: 'bg-yellow-100 text-yellow-800',
            in_progress: 'bg-blue-100 text-blue-800',
            completed: 'bg-green-100 text-green-800',
            cancelled: 'bg-red-100 text-red-800',
        };
        const labels = {
            scheduled: 'Agendada',
            in_progress: 'Em Curso',
            completed: 'Concluída',
            cancelled: 'Cancelada',
        };
        return (
            <span className={`px-2 py-1 rounded-full text-xs font-semibold ${colors[status] || 'bg-gray-100 text-gray-800'}`}>
                {labels[status] || status || '-'}
            </span>
        );
    };

    const tipoLabel = (tipo) => {
        const labels = {
            consultor: 'Consultor',
            diretor_equipa: 'Diretor de Equipa',
            diretor_distrito: 'Diretor de Distrito',
        };
        return labels[tipo] || tipo || '-';
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Dashboard - Formador" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-8">
                    {/* Header */}
                    <div className="flex flex-col gap-2">
                        <h1 className="text-3xl font-bold text-gray-900">Olá, {trainer?.user?.name || 'Formador'}</h1>
                        <p className="text-gray-600">Visão geral das tuas turmas, formandos e próximos eventos.</p>
                    </div>

                    {/* Stats */}
                    <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
                        <div className="bg-white rounded-lg shadow-sm p-4 border-l-4 border-blue-500">
                            <p className="text-sm text-gray-500">Minhas Turmas</p>
                            <p className="text-2xl font-bold text-blue-600">{stats.my_classes_count || 0}</p>
                        </div>
                        <div className="bg-white rounded-lg shadow-sm p-4 border-l-4 border-indigo-500">
                            <p className="text-sm text-gray-500">Turmas em Curso</p>
                            <p className="text-2xl font-bold text-indigo-600">{stats.my_classes_active || 0}</p>
                        </div>
                        <div className="bg-white rounded-lg shadow-sm p-4 border-l-4 border-green-500">
                            <p className="text-sm text-gray-500">Formandos</p>
                            <p className="text-2xl font-bold text-green-600">{stats.my_trainees_count || 0}</p>
                        </div>
                        <div className="bg-white rounded-lg shadow-sm p-4 border-l-4 border-pink-500">
                            <p className="text-sm text-gray-500">Testes de Avaliação</p>
                            <p className="text-2xl font-bold text-pink-600">{stats.my_quizzes_count || 0}</p>
                        </div>
                    </div>

                    {/* Quick links */}
                    <div className="bg-white rounded-lg shadow-sm p-6">
                        <h2 className="text-lg font-semibold text-gray-800 mb-4">Acesso Rápido</h2>
                        <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-6 gap-3">
                            <Link href={route('academy.trainer.classes.index')}>
                                <button className="w-full px-4 py-3 bg-purple-50 hover:bg-purple-100 text-purple-800 rounded-lg font-medium transition-colors">
                                    Turmas
                                </button>
                            </Link>
                            <Link href={route('academy.trainer.trainees.index')}>
                                <button className="w-full px-4 py-3 bg-blue-50 hover:bg-blue-100 text-blue-800 rounded-lg font-medium transition-colors">
                                    Formandos
                                </button>
                            </Link>
                            <Link href={route('academy.trainer.quizzes.index')}>
                                <button className="w-full px-4 py-3 bg-pink-50 hover:bg-pink-100 text-pink-800 rounded-lg font-medium transition-colors">
                                    Testes de Avaliação
                                </button>
                            </Link>
                            <Link href={route('academy.trainer.schedule.index')}>
                                <button className="w-full px-4 py-3 bg-indigo-50 hover:bg-indigo-100 text-indigo-800 rounded-lg font-medium transition-colors">
                                    Calendário
                                </button>
                            </Link>
                        </div>
                    </div>

                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        {/* My classes */}
                        <div className="bg-white rounded-lg shadow-sm p-6">
                            <div className="flex justify-between items-center mb-4">
                                <h3 className="text-lg font-semibold text-gray-800">As minhas turmas</h3>
                                <Link href={route('academy.trainer.classes.index')}>
                                    <SecondaryButton className="text-sm">Ver todas</SecondaryButton>
                                </Link>
                            </div>
                            {myClasses && myClasses.length > 0 ? (
                                <div className="space-y-3">
                                    {myClasses.map((cls) => (
                                        <Link
                                            key={cls.id}
                                            href={route('academy.trainer.classes.show', cls.id)}
                                            className="block p-3 rounded-lg border border-gray-100 hover:border-blue-200 hover:bg-blue-50 transition-colors"
                                        >
                                            <div className="flex justify-between items-start gap-2">
                                                <div className="flex-1">
                                                    <div className="flex items-center gap-2 flex-wrap mb-1">
                                                        <p className="font-semibold text-gray-900">{cls.nome}</p>
                                                        {cls.is_academy_director_class && !cls.is_created_by_current_user && (
                                                            <span className="inline-block px-2 py-0.5 rounded-full text-xs font-semibold bg-accent-light text-accent-ink">
                                                                Diretor Academia
                                                            </span>
                                                        )}
                                                    </div>
                                                    <p className="text-sm text-gray-600">Tipo: {tipoLabel(cls.tipo)}</p>
                                                    <p className="text-sm text-gray-600">Início: {formatDate(cls.start_date)}</p>
                                                    <p className="text-sm text-gray-600">Formandos: {cls.enrollments_count ?? 0}</p>
                                                </div>
                                                {statusBadge(cls.status)}
                                            </div>
                                        </Link>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-gray-500">Ainda não tem turmas atribuídas.</p>
                            )}
                        </div>

                        {/* Upcoming schedule */}
                        <div className="bg-white rounded-lg shadow-sm p-6">
                            <div className="flex justify-between items-center mb-4">
                                <h3 className="text-lg font-semibold text-gray-800">Próximos eventos</h3>
                                <Link href={route('academy.trainer.schedule.index')}>
                                    <SecondaryButton className="text-sm">Ver calendário</SecondaryButton>
                                </Link>
                            </div>
                            {upcomingSchedule && upcomingSchedule.length > 0 ? (
                                <div className="space-y-3">
                                    {upcomingSchedule.map((item) => (
                                        <div key={item.id} className="p-3 rounded-lg border border-gray-100 bg-gray-50">
                                            <div className="flex justify-between items-start">
                                                <div>
                                                    <p className="font-semibold text-gray-900">{item.title || 'Evento'}</p>
                                                    <p className="text-sm text-gray-600">
                                                        {item.academy_class?.nome || 'Turma'} • {formatDateTime(item.start_time)}
                                                    </p>
                                                    {item.module && (
                                                        <p className="text-xs text-gray-500">Módulo: {item.module?.nome}</p>
                                                    )}
                                                </div>
                                                {statusBadge(item.status)}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-gray-500">Sem eventos agendados.</p>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

