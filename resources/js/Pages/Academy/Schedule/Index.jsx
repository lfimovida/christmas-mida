import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import { FaCalendarAlt, FaMapMarkerAlt, FaChalkboardTeacher, FaBook, FaUserTie, FaUser } from 'react-icons/fa';

export default function Index({ auth, schedules, classes, modules, trainers, trainees, isTrainer, isAcademyDirector = false }) {
    const [viewMode, setViewMode] = useState('list'); // 'list' or 'calendar'
    const [filterMonth, setFilterMonth] = useState(new Date().getMonth());
    const [filterYear, setFilterYear] = useState(new Date().getFullYear());

    const getTraineeName = (trainee) => {
        if (trainee?.user?.name) return trainee.user.name;
        if (trainee?.candidate?.nome_completo) return trainee.candidate.nome_completo;
        return 'Formando #' + trainee?.id;
    };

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
                return 'bg-gray-100 text-gray-800';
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

    const formatTime = (dateStr) => {
        if (!dateStr) return '-';
        return new Date(dateStr).toLocaleString('pt-PT', {
            hour: '2-digit',
            minute: '2-digit',
        });
    };

    const toLocalDateKey = (d) => {
        const y = d.getFullYear();
        const m = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        return `${y}-${m}-${day}`;
    };

    // Each session produces one or more calendar entries: if the session spans
    // multiple days (e.g. 4 May 09:00 → 7 May 17:00), it appears on every day
    // from start to end. For dispersed days the user adds N separate sessions,
    // one per day.
    const getSchedulesByDate = () => {
        const grouped = {};
        schedules?.forEach((schedule) => {
            const sessions = (schedule.sessions && schedule.sessions.length > 0)
                ? schedule.sessions
                : [{ start_time: schedule.start_time, end_time: schedule.end_time }];
            sessions.forEach((session) => {
                if (!session.start_time) return;
                const start = new Date(session.start_time);
                const end = session.end_time ? new Date(session.end_time) : start;
                const startDay = new Date(start.getFullYear(), start.getMonth(), start.getDate());
                const endDay = new Date(end.getFullYear(), end.getMonth(), end.getDate());
                for (const cursor = new Date(startDay); cursor <= endDay; cursor.setDate(cursor.getDate() + 1)) {
                    const key = toLocalDateKey(cursor);
                    if (!grouped[key]) grouped[key] = [];
                    grouped[key].push({ schedule, session, isStartDay: toLocalDateKey(cursor) === toLocalDateKey(start) });
                }
            });
        });
        return grouped;
    };

    // Generate calendar days
    const generateCalendarDays = () => {
        const firstDay = new Date(filterYear, filterMonth, 1);
        const lastDay = new Date(filterYear, filterMonth + 1, 0);
        const startDayOfWeek = firstDay.getDay();
        const daysInMonth = lastDay.getDate();
        
        const days = [];
        // Add empty cells for days before the first day
        for (let i = 0; i < startDayOfWeek; i++) {
            days.push(null);
        }
        // Add days of the month
        for (let i = 1; i <= daysInMonth; i++) {
            days.push(new Date(filterYear, filterMonth, i));
        }
        return days;
    };

    const schedulesByDate = getSchedulesByDate();
    const calendarDays = generateCalendarDays();
    const months = [
        'Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho',
        'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'
    ];
    const weekDays = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Calendário" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">Calendário</h2>
                        <div className="flex gap-2">
                            <div className="flex rounded-md shadow-sm">
                                <button
                                    type="button"
                                    onClick={() => setViewMode('list')}
                                    className={`relative inline-flex items-center px-4 py-2 rounded-l-md border border-gray-300 bg-white text-sm font-medium ${viewMode === 'list' ? 'text-blue-600 ring-1 ring-blue-500 border-blue-500 z-10' : 'text-gray-700 hover:bg-gray-50'}`}
                                >
                                    Lista
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setViewMode('calendar')}
                                    className={`relative -ml-px inline-flex items-center px-4 py-2 rounded-r-md border border-gray-300 bg-white text-sm font-medium ${viewMode === 'calendar' ? 'text-blue-600 ring-1 ring-blue-500 border-blue-500 z-10' : 'text-gray-700 hover:bg-gray-50'}`}
                                >
                                    Calendário
                                </button>
                            </div>
                            {(isAcademyDirector || isTrainer) && (
                                <Link href={route(isTrainer ? 'academy.trainer.schedule.create' : 'academy.schedule.create')}>
                                    <PrimaryButton>+ Criar Agendamento</PrimaryButton>
                                </Link>
                            )}
                        </div>
                    </div>

                    {viewMode === 'list' ? (
                        /* List View */
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                            {schedules && schedules.length > 0 ? (
                                <div className="divide-y divide-gray-200">
                                    {schedules.map((schedule) => (
                                        <Link
                                            key={schedule.id}
                                            href={route(isTrainer ? 'academy.trainer.schedule.show' : 'academy.schedule.show', schedule.id)}
                                            className="block p-4 hover:bg-gray-50 transition-colors"
                                        >
                                            <div className="flex flex-col sm:flex-row justify-between items-start gap-2">
                                                <div className="flex-1">
                                                    <div className="flex items-center gap-2 mb-1 flex-wrap">
                                                        <h3 className={`font-semibold text-lg ${schedule.status === 'completed' ? 'text-green-700' : schedule.status === 'cancelled' ? 'text-gray-400 line-through' : 'text-gray-900'}`}>
                                                            {schedule.title}
                                                        </h3>
                                                        <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${
                                                            schedule.schedule_type === 'aula' 
                                                                ? 'bg-blue-100 text-blue-800' 
                                                                : 'bg-purple-100 text-purple-800'
                                                        }`}>
                                                            {schedule.schedule_type === 'aula' ? 'Aula' : 'Outro'}
                                                        </span>
                                                        <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${getStatusStyle(schedule.status)}`}>
                                                            {getStatusLabel(schedule.status)}
                                                        </span>
                                                    </div>
                                                    {schedule.description && (
                                                        <p className="text-gray-600 text-sm mb-2 line-clamp-1">{schedule.description}</p>
                                                    )}
                                                    <div className="flex flex-wrap gap-4 text-sm text-gray-500">
                                                        <span className="flex items-center gap-1">
                                                            <FaCalendarAlt className="w-3 h-3" />
                                                            {schedule.sessions && schedule.sessions.length > 1
                                                                ? `${schedule.sessions.length} sessões · início ${formatDateTime(schedule.sessions[0].start_time)}`
                                                                : formatDateTime((schedule.sessions?.[0]?.start_time) || schedule.start_time)}
                                                        </span>
                                                        {schedule.location && <span className="flex items-center gap-1"><FaMapMarkerAlt className="w-3 h-3" /> {schedule.location}</span>}
                                                        {schedule.academy_class && <span className="flex items-center gap-1"><FaChalkboardTeacher className="w-3 h-3" /> {schedule.academy_class.nome}</span>}
                                                        {schedule.module && <span className="flex items-center gap-1"><FaBook className="w-3 h-3" /> {schedule.module.nome}</span>}
                                                        {schedule.trainer?.user && <span className="flex items-center gap-1"><FaUserTie className="w-3 h-3" /> {schedule.trainer.user.name}</span>}
                                                        {schedule.trainee && <span className="flex items-center gap-1"><FaUser className="w-3 h-3" /> {getTraineeName(schedule.trainee)}</span>}
                                                    </div>
                                                </div>
                                                <svg className="w-5 h-5 text-gray-400 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 5l7 7-7 7" />
                                                </svg>
                                            </div>
                                        </Link>
                                    ))}
                                </div>
                            ) : (
                                <div className="p-8 text-center">
                                    <p className="text-gray-500 mb-4">Nenhum agendamento disponível</p>
                                    {(isAcademyDirector || isTrainer) && (
                                        <Link href={route(isTrainer ? 'academy.trainer.schedule.create' : 'academy.schedule.create')}>
                                            <PrimaryButton>Criar Primeiro Agendamento</PrimaryButton>
                                        </Link>
                                    )}
                                </div>
                            )}
                        </div>
                    ) : (
                        /* Calendar View */
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6">
                            {/* Month Navigation */}
                            <div className="flex justify-between items-center mb-6">
                                <button
                                    onClick={() => {
                                        if (filterMonth === 0) {
                                            setFilterMonth(11);
                                            setFilterYear(filterYear - 1);
                                        } else {
                                            setFilterMonth(filterMonth - 1);
                                        }
                                    }}
                                    className="p-2 hover:bg-gray-100 rounded-lg"
                                >
                                    <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M15 19l-7-7 7-7" />
                                    </svg>
                                </button>
                                <h3 className="text-lg font-semibold">
                                    {months[filterMonth]} {filterYear}
                                </h3>
                                <button
                                    onClick={() => {
                                        if (filterMonth === 11) {
                                            setFilterMonth(0);
                                            setFilterYear(filterYear + 1);
                                        } else {
                                            setFilterMonth(filterMonth + 1);
                                        }
                                    }}
                                    className="p-2 hover:bg-gray-100 rounded-lg"
                                >
                                    <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 5l7 7-7 7" />
                                    </svg>
                                </button>
                            </div>

                            {/* Calendar Grid */}
                            <div className="grid grid-cols-7 gap-1">
                                {/* Week days header */}
                                {weekDays.map((day) => (
                                    <div key={day} className="p-2 text-center text-sm font-medium text-gray-500">
                                        {day}
                                    </div>
                                ))}
                                
                                {/* Calendar days */}
                                {calendarDays.map((day, index) => {
                                    if (!day) {
                                        return <div key={`empty-${index}`} className="p-2 min-h-[80px]" />;
                                    }

                                    const dateStr = toLocalDateKey(day);
                                    const daySchedules = schedulesByDate[dateStr] || [];
                                    const isToday = toLocalDateKey(new Date()) === dateStr;
                                    
                                    return (
                                        <div
                                            key={dateStr}
                                            className={`p-1 min-h-[80px] border rounded-lg ${
                                                isToday ? 'border-blue-500 bg-blue-50' : 'border-gray-200'
                                            }`}
                                        >
                                            <div className={`text-sm font-medium mb-1 ${isToday ? 'text-blue-600' : 'text-gray-700'}`}>
                                                {day.getDate()}
                                            </div>
                                            <div className="space-y-1">
                                                {daySchedules.slice(0, 2).map(({ schedule, session, isStartDay }, i) => {
                                                    // Hide the time prefix when it adds no signal: continuation
                                                    // days of a spanned session, OR sessions that start exactly
                                                    // at midnight (legacy auto-split "interior" day pieces).
                                                    const startDate = session.start_time ? new Date(session.start_time) : null;
                                                    const startsAtMidnight = startDate && startDate.getHours() === 0 && startDate.getMinutes() === 0;
                                                    const showTime = isStartDay && !startsAtMidnight;
                                                    return (
                                                        <Link
                                                            key={`${schedule.id}-${session.id ?? i}`}
                                                            href={route(isTrainer ? 'academy.trainer.schedule.show' : 'academy.schedule.show', schedule.id)}
                                                            className={`block px-1 py-0.5 rounded text-xs truncate ${
                                                                schedule.schedule_type === 'aula'
                                                                    ? 'bg-blue-100 text-blue-800 hover:bg-blue-200'
                                                                    : 'bg-green-100 text-green-800 hover:bg-green-200'
                                                            }`}
                                                        >
                                                            {showTime ? `${formatTime(session.start_time)} ${schedule.title}` : schedule.title}
                                                        </Link>
                                                    );
                                                })}
                                                {daySchedules.length > 2 && (
                                                    <div className="text-xs text-gray-500 px-1">
                                                        +{daySchedules.length - 2} mais
                                                    </div>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
