import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';

export default function Dashboard({ 
    auth, 
    stats, 
    recentCandidates, 
    lastConsultorFormation, 
    lastDirectorFormation, 
    activeFormations,
    upcomingSchedule,
    recentTrainees,
    recentAcompanhamentos = [],
    canManageAcompanhamentos = false
}) {
    const atendeuBadge = (atendeu) => {
        if (atendeu === true) return { cls: 'bg-green-100 text-green-800', label: 'Atendeu' };
        if (atendeu === false) return { cls: 'bg-red-100 text-red-800', label: 'Não atendeu' };
        return { cls: 'bg-gray-100 text-gray-700', label: 'N/D' };
    };
    const formatDate = (date) => {
        if (!date) return '-';
        return new Date(date).toLocaleDateString('pt-PT');
    };

    const formatDateTime = (date) => {
        if (!date) return '-';
        return new Date(date).toLocaleString('pt-PT', { 
            day: '2-digit', 
            month: '2-digit', 
            hour: '2-digit', 
            minute: '2-digit' 
        });
    };

    const getStatusBadge = (status) => {
        const colors = {
            pending: 'bg-yellow-100 text-yellow-800',
            registered: 'bg-blue-100 text-blue-800',
            in_training: 'bg-purple-100 text-purple-800',
            completed: 'bg-green-100 text-green-800',
            failed: 'bg-red-100 text-red-800',
            scheduled: 'bg-yellow-100 text-yellow-800',
            in_progress: 'bg-blue-100 text-blue-800',
            cancelled: 'bg-red-100 text-red-800',
        };
        const labels = {
            pending: 'Candidato pendente',
            registered: 'Inscrito',
            in_training: 'Formando',
            completed: 'Fim da formação',
            failed: 'Reprovado',
            scheduled: 'Agendada',
            in_progress: 'Em Curso',
            cancelled: 'Cancelada',
        };
        return (
            <span className={`px-2 py-1 rounded-full text-xs font-semibold ${colors[status] || 'bg-gray-100 text-gray-800'}`}>
                {labels[status] || status}
            </span>
        );
    };

    const getScheduleTypeBadge = (type) => {
        return type === 'aula' 
            ? <span className="px-2 py-1 rounded text-xs font-semibold bg-blue-100 text-blue-800">Aula</span>
            : <span className="px-2 py-1 rounded text-xs font-semibold bg-green-100 text-green-800">Outro</span>;
    };

    const getTipoLabel = (tipo) => {
        const labels = {
            consultor: 'Consultor',
            diretor_equipa: 'Diretor de Equipa',
            diretor_distrito: 'Diretor de Distrito',
        };
        return labels[tipo] || tipo;
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Academia - Dashboard" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Header */}
                    <div className="mb-8">
                        <h1 className="text-3xl font-bold text-gray-900">Dashboard da Academia</h1>
                        <p className="text-gray-600 mt-1">Visão geral do estado da academia</p>
                    </div>

                    {/* Stats Cards */}
                    <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-4 mb-8">
                        <div className="bg-white rounded-lg shadow-sm p-4 border-l-4 border-blue-500">
                            <p className="text-sm text-gray-500">Formandos Ativos</p>
                            <p className="text-2xl font-bold text-blue-600">{stats?.trainees_active || 0}</p>
                        </div>
                        <div className="bg-white rounded-lg shadow-sm p-4 border-l-4 border-green-500">
                            <p className="text-sm text-gray-500">Formados</p>
                            <p className="text-2xl font-bold text-green-600">{stats?.trainees_completed || 0}</p>
                        </div>
                        <div className="bg-white rounded-lg shadow-sm p-4 border-l-4 border-gray-500">
                            <p className="text-sm text-gray-500">Total Formandos</p>
                            <p className="text-2xl font-bold text-gray-600">{stats?.trainees_count || 0}</p>
                        </div>
                        <div className="bg-white rounded-lg shadow-sm p-4 border-l-4 border-purple-500">
                            <p className="text-sm text-gray-500">Formadores</p>
                            <p className="text-2xl font-bold text-purple-600">{stats?.trainers_count || 0}</p>
                        </div>
                        <div className="bg-white rounded-lg shadow-sm p-4 border-l-4 border-yellow-500">
                            <p className="text-sm text-gray-500">Candidatos Pendentes</p>
                            <p className="text-2xl font-bold text-yellow-600">{stats?.pending_candidates || 0}</p>
                        </div>
                        <div className="bg-white rounded-lg shadow-sm p-4 border-l-4 border-indigo-500">
                            <p className="text-sm text-gray-500">Turmas Ativas</p>
                            <p className="text-2xl font-bold text-indigo-600">{stats?.classes_active || 0}</p>
                        </div>
                        <div className="bg-white rounded-lg shadow-sm p-4 border-l-4 border-teal-500">
                            <p className="text-sm text-gray-500">Total Turmas</p>
                            <p className="text-2xl font-bold text-teal-600">{stats?.classes_total || 0}</p>
                        </div>
                        <div className="bg-white rounded-lg shadow-sm p-4 border-l-4 border-pink-500">
                            <p className="text-sm text-gray-500">Testes de Avaliação</p>
                            <p className="text-2xl font-bold text-pink-600">{stats?.quizzes_count || 0}</p>
                        </div>
                        <div className="bg-white rounded-lg shadow-sm p-4 border-l-4 border-emerald-500">
                            <p className="text-sm text-gray-500">Módulos Ativos</p>
                            <p className="text-2xl font-bold text-emerald-600">{stats?.modules_count || 0}</p>
                        </div>
                        <div className="bg-white rounded-lg shadow-sm p-4 border-l-4 border-orange-500">
                            <p className="text-sm text-gray-500">Turmas Concluídas</p>
                            <p className="text-2xl font-bold text-orange-600">{stats?.classes_completed || 0}</p>
                        </div>
                    </div>

                    {/* Quick Links */}
                    <div className="bg-white rounded-lg shadow-sm p-6 mb-8">
                        <h2 className="text-lg font-semibold text-gray-800 mb-4">Acesso Rápido</h2>
                        <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-6 gap-3">
                            <Link href={route('academy.candidates.index')}>
                                <button className="w-full px-4 py-3 bg-yellow-50 hover:bg-yellow-100 text-yellow-800 rounded-lg font-medium transition-colors flex flex-col items-center gap-1">
                                    <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z" />
                                    </svg>
                                    <span className="text-sm">Candidatos</span>
                                    {stats?.pending_candidates > 0 && (
                                        <span className="bg-yellow-500 text-white text-xs px-2 py-0.5 rounded-full">{stats.pending_candidates}</span>
                                    )}
                                </button>
                            </Link>
                            <Link href={route('academy.trainees.index')}>
                                <button className="w-full px-4 py-3 bg-blue-50 hover:bg-blue-100 text-blue-800 rounded-lg font-medium transition-colors flex flex-col items-center gap-1">
                                    <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z" />
                                    </svg>
                                    <span className="text-sm">Formandos</span>
                                    {stats?.trainees_active > 0 && (
                                        <span className="bg-blue-500 text-white text-xs px-2 py-0.5 rounded-full">{stats.trainees_active}</span>
                                    )}
                                </button>
                            </Link>
                            <Link href={route('academy.classes.index')}>
                                <button className="w-full px-4 py-3 bg-purple-50 hover:bg-purple-100 text-purple-800 rounded-lg font-medium transition-colors flex flex-col items-center gap-1">
                                    <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4" />
                                    </svg>
                                    <span className="text-sm">Turmas</span>
                                    <span className="bg-purple-500 text-white text-xs px-2 py-0.5 rounded-full">{stats?.classes_active || 0}</span>
                                </button>
                            </Link>
                            <Link href={route('academy.modules.index')}>
                                <button className="w-full px-4 py-3 bg-green-50 hover:bg-green-100 text-green-800 rounded-lg font-medium transition-colors flex flex-col items-center gap-1">
                                    <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253" />
                                    </svg>
                                    <span className="text-sm">Módulos</span>
                                    {stats?.modules_count > 0 && (
                                        <span className="bg-green-500 text-white text-xs px-2 py-0.5 rounded-full">{stats.modules_count}</span>
                                    )}
                                </button>
                            </Link>
                            <Link href={route('academy.quizzes.index')}>
                                <button className="w-full px-4 py-3 bg-pink-50 hover:bg-pink-100 text-pink-800 rounded-lg font-medium transition-colors flex flex-col items-center gap-1">
                                    <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4" />
                                    </svg>
                                    <span className="text-sm">Testes de Avaliação</span>
                                    {stats?.quizzes_count > 0 && (
                                        <span className="bg-pink-500 text-white text-xs px-2 py-0.5 rounded-full">{stats.quizzes_count}</span>
                                    )}
                                </button>
                            </Link>
                            <Link href={route('academy.schedule.index')}>
                                <button className="w-full px-4 py-3 bg-indigo-50 hover:bg-indigo-100 text-indigo-800 rounded-lg font-medium transition-colors flex flex-col items-center gap-1">
                                    <svg className="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                    </svg>
                                    <span className="text-sm">Calendário</span>
                                    {stats?.upcoming_schedules_count > 0 && (
                                        <span className="bg-indigo-500 text-white text-xs px-2 py-0.5 rounded-full">{stats.upcoming_schedules_count}</span>
                                    )}
                                </button>
                            </Link>
                        </div>
                    </div>

                    {/* Main Content Grid */}
                    <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                        {/* Pending Candidates */}
                        {recentCandidates && recentCandidates.length > 0 && (
                            <div className="bg-white rounded-lg shadow-sm p-6">
                                <div className="flex justify-between items-center mb-4">
                                    <h3 className="text-lg font-semibold text-gray-800">Candidatos Pendentes</h3>
                                    <Link href={route('academy.candidates.index')}>
                                        <SecondaryButton className="text-sm">Ver Todos</SecondaryButton>
                                    </Link>
                                </div>
                                <div className="space-y-3">
                                    {recentCandidates.map((candidate) => (
                                        <Link 
                                            key={candidate.id} 
                                            href={route('academy.candidates.show', candidate.id)}
                                            className="block p-3 bg-yellow-50 hover:bg-yellow-100 rounded-lg transition-colors"
                                        >
                                            <div className="flex justify-between items-start">
                                                <div>
                                                    <p className="font-medium text-gray-900">{candidate.nome_completo}</p>
                                                    <p className="text-sm text-gray-600">{candidate.email}</p>
                                                </div>
                                                <span className="text-xs text-gray-500">{formatDate(candidate.created_at)}</span>
                                            </div>
                                        </Link>
                                    ))}
                                </div>
                            </div>
                        )}

                        {/* Active/Scheduled Formations */}
                        <div className="bg-white rounded-lg shadow-sm p-6">
                            <div className="flex justify-between items-center mb-4">
                                <h3 className="text-lg font-semibold text-gray-800">Turmas Ativas</h3>
                                <Link href={route('academy.classes.index')}>
                                    <SecondaryButton className="text-sm">Ver Todas</SecondaryButton>
                                </Link>
                            </div>
                            {activeFormations && activeFormations.length > 0 ? (
                                <div className="space-y-3">
                                    {activeFormations.map((formation) => (
                                        <Link 
                                            key={formation.id} 
                                            href={route('academy.classes.show', formation.id)}
                                            className="block p-3 bg-gray-50 hover:bg-gray-100 rounded-lg transition-colors"
                                        >
                                            <div className="flex justify-between items-start">
                                                <div className="flex-1">
                                                    <div className="flex items-center gap-2 flex-wrap mb-1">
                                                        <p className="font-medium text-gray-900">{formation.nome}</p>
                                                        {formation.is_academy_director_class && (
                                                            <span className="inline-block px-2 py-0.5 rounded-full text-xs font-semibold bg-accent-light text-accent-ink">
                                                                Turma Global
                                                            </span>
                                                        )}
                                                    </div>
                                                    <p className="text-sm text-gray-600">
                                                        {getTipoLabel(formation.tipo)} • {formation.enrollments_count || 0} formandos
                                                        {formation.trainer?.user?.name && (
                                                            <span> • Formador: {formation.trainer.user.name}</span>
                                                        )}
                                                    </p>
                                                </div>
                                                {getStatusBadge(formation.status)}
                                            </div>
                                            {formation.start_date && (
                                                <p className="text-xs text-gray-500 mt-1">Início: {formatDate(formation.start_date)}</p>
                                            )}
                                        </Link>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-gray-500 text-center py-4">Nenhuma turma ativa</p>
                            )}
                        </div>

                        {/* Upcoming Schedule */}
                        <div className="bg-white rounded-lg shadow-sm p-6">
                            <div className="flex justify-between items-center mb-4">
                                <h3 className="text-lg font-semibold text-gray-800">Próximos Agendamentos</h3>
                                <Link href={route('academy.schedule.index')}>
                                    <SecondaryButton className="text-sm">Ver Calendário</SecondaryButton>
                                </Link>
                            </div>
                            {upcomingSchedule && upcomingSchedule.length > 0 ? (
                                <div className="space-y-3">
                                    {upcomingSchedule.map((schedule) => (
                                        <div key={schedule.id} className="p-3 bg-gray-50 rounded-lg">
                                            <div className="flex justify-between items-start mb-1">
                                                <p className="font-medium text-gray-900">{schedule.title}</p>
                                                {getScheduleTypeBadge(schedule.schedule_type)}
                                            </div>
                                            <p className="text-sm text-gray-600">
                                                {formatDateTime(schedule.start_time)}
                                                {schedule.location && ` • ${schedule.location}`}
                                            </p>
                                            {schedule.module && (
                                                <p className="text-xs text-blue-600 mt-1">Módulo: {schedule.module.nome}</p>
                                            )}
                                            {schedule.academy_class && (
                                                <p className="text-xs text-purple-600 mt-1">Turma: {schedule.academy_class.nome}</p>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-gray-500 text-center py-4">Nenhum agendamento próximo</p>
                            )}
                        </div>

                        {/* Recent Trainees */}
                        <div className="bg-white rounded-lg shadow-sm p-6">
                            <div className="flex justify-between items-center mb-4">
                                <h3 className="text-lg font-semibold text-gray-800">Formandos Recentes</h3>
                                <Link href={route('academy.trainees.index')}>
                                    <SecondaryButton className="text-sm">Ver Todos</SecondaryButton>
                                </Link>
                            </div>
                            {recentTrainees && recentTrainees.length > 0 ? (
                                <div className="space-y-3">
                                    {recentTrainees.map((trainee) => (
                                        <Link 
                                            key={trainee.id} 
                                            href={route('academy.trainees.show', trainee.id)}
                                            className="block p-3 bg-gray-50 hover:bg-gray-100 rounded-lg transition-colors"
                                        >
                                            <div className="flex justify-between items-start">
                                                <div>
                                                    <p className="font-medium text-gray-900">
                                                        {trainee.user?.name || trainee.candidate?.nome_completo || 'N/A'}
                                                    </p>
                                                    <p className="text-sm text-gray-600">
                                                        {trainee.user?.email || trainee.candidate?.email}
                                                    </p>
                                                    {trainee.current_class && (
                                                        <p className="text-xs text-purple-600 mt-1">
                                                            Turma: {trainee.current_class.nome}
                                                        </p>
                                                    )}
                                                </div>
                                                {getStatusBadge(trainee.status)}
                                            </div>
                                        </Link>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-gray-500 text-center py-4">Nenhum formando registado</p>
                            )}
                        </div>
                    </div>

                    {/* Last Completed Formations */}
                    {(lastConsultorFormation || lastDirectorFormation) && (
                        <div className="grid grid-cols-1 md:grid-cols-2 gap-6 mt-6">
                            {lastConsultorFormation && (
                                <div className="bg-gradient-to-br from-blue-50 to-blue-100 rounded-lg shadow-sm p-6">
                                    <h3 className="text-lg font-semibold text-blue-800 mb-3">
                                        Última Formação de Consultores
                                    </h3>
                                    <div className="space-y-2">
                                        <p className="text-gray-700"><strong>Nome:</strong> {lastConsultorFormation.nome}</p>
                                        <p className="text-gray-700"><strong>Data Fim:</strong> {formatDate(lastConsultorFormation.end_date)}</p>
                                        <p className="text-gray-700"><strong>Formandos:</strong> {lastConsultorFormation.enrollments_count || 0}</p>
                                    </div>
                                    <Link href={route('academy.classes.show', lastConsultorFormation.id)} className="inline-block mt-3">
                                        <SecondaryButton className="text-sm">Ver Detalhes</SecondaryButton>
                                    </Link>
                                </div>
                            )}
                            {lastDirectorFormation && (
                                <div className="bg-gradient-to-br from-purple-50 to-purple-100 rounded-lg shadow-sm p-6">
                                    <h3 className="text-lg font-semibold text-purple-800 mb-3">
                                        Última Formação de Diretores
                                    </h3>
                                    <div className="space-y-2">
                                        <p className="text-gray-700"><strong>Nome:</strong> {lastDirectorFormation.nome}</p>
                                        <p className="text-gray-700"><strong>Tipo:</strong> {getTipoLabel(lastDirectorFormation.tipo)}</p>
                                        <p className="text-gray-700"><strong>Data Fim:</strong> {formatDate(lastDirectorFormation.end_date)}</p>
                                        <p className="text-gray-700"><strong>Formandos:</strong> {lastDirectorFormation.enrollments_count || 0}</p>
                                    </div>
                                    <Link href={route('academy.classes.show', lastDirectorFormation.id)} className="inline-block mt-3">
                                        <SecondaryButton className="text-sm">Ver Detalhes</SecondaryButton>
                                    </Link>
                                </div>
                            )}
                        </div>
                    )}

                    {/* Acompanhamentos recentes (LF-262) — DA-only; hidden from the
                        commercial coordinators who can reach this dashboard but are
                        denied the call records everywhere else. */}
                    {canManageAcompanhamentos && (
                        <div className="mt-6 bg-white rounded-lg shadow-sm p-6">
                            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-4">
                                <h3 className="text-lg font-semibold text-gray-800">Acompanhamentos Recentes</h3>
                                <div className="flex gap-2">
                                    <Link href={route('post-training-followup.record.create')}>
                                        <PrimaryButton className="text-sm">Registar Acompanhamento</PrimaryButton>
                                    </Link>
                                    <Link href={route('post-training-followup.index')}>
                                        <SecondaryButton className="text-sm">Ver Todos</SecondaryButton>
                                    </Link>
                                </div>
                            </div>
                            {recentAcompanhamentos && recentAcompanhamentos.length > 0 ? (
                                <div className="divide-y divide-gray-100">
                                    {recentAcompanhamentos.map((a) => {
                                        const badge = atendeuBadge(a.atendeu);
                                        return (
                                            <Link
                                                key={a.id}
                                                href={route('post-training-followup.submission.show', a.id)}
                                                className="flex items-center justify-between gap-3 py-3 hover:bg-gray-50 -mx-2 px-2 rounded transition"
                                            >
                                                <div className="min-w-0">
                                                    <p className="font-medium text-gray-800 truncate">{a.user_name || '—'}</p>
                                                    {a.filled_by && (
                                                        <p className="text-xs text-gray-500">Registado por {a.filled_by}</p>
                                                    )}
                                                </div>
                                                <div className="flex items-center gap-3 whitespace-nowrap">
                                                    <span className={`px-2 py-1 rounded-full text-xs font-semibold ${badge.cls}`}>
                                                        {badge.label}
                                                    </span>
                                                    <span className="text-xs text-neutral-600">{formatDate(a.created_at)}</span>
                                                </div>
                                            </Link>
                                        );
                                    })}
                                </div>
                            ) : (
                                <p className="text-gray-500">Nenhum acompanhamento registado ainda.</p>
                            )}
                        </div>
                    )}

                </div>
            </div>
        </AuthenticatedLayout>
    );
}
