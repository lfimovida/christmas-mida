import React, { useState, useEffect } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import DangerButton from '@/Components/DangerButton';
import TextInput from '@/Components/TextInput';
import TextAreaInput from '@/Components/TextAreaInput';
import InputError from '@/Components/InputError';
import SessionEditor from '@/Components/Academy/SessionEditor';
import DeleteConfirmationDialog from '@/Components/DeleteConfirmationDialog';
import Modal from '@/Components/Modal';
import { handleToast } from '@/Components/toast';

export default function Show({ auth, schedule, classes, modules, trainers, trainees, documents = [], enrollments = [], isTrainer = false, isAcademyDirector = false }) {
    const [isEditing, setIsEditing] = useState(false);
    const [markingComplete, setMarkingComplete] = useState(false);
    const [showDeleteDialog, setShowDeleteDialog] = useState(false);
    const [isDeleting, setIsDeleting] = useState(false);
    // Confirmation modal state (replaces native confirm()): { title, message, confirmText, danger, onConfirm }
    const [confirmState, setConfirmState] = useState(null);
    const { flash } = usePage().props;

    useEffect(() => {
        if (flash?.success) {
            handleToast({ type: 'success', message: flash.success });
        }
        if (flash?.error) {
            handleToast({ type: 'error', message: flash.error });
        }
    }, [flash]);

    // Sessions of this agendamento — each day has its own responsible + attendance.
    const sessions = (schedule.sessions && schedule.sessions.length > 0) ? schedule.sessions : [];

    // Attendance per session: { [sessionId]: { [traineeId]: 'present'|'absent'|null } }
    const buildAttendanceBySession = () => {
        const bySession = {};
        sessions.forEach((s) => {
            const map = {};
            (enrollments || []).forEach((e) => {
                const existing = (s.attendances || []).find((a) => a.trainee_id === e.trainee_id);
                map[e.trainee_id] = existing ? existing.status : null;
            });
            bySession[s.id] = map;
        });
        return bySession;
    };
    const [attendanceBySession, setAttendanceBySession] = useState(buildAttendanceBySession);

    // Justification per session: { [sessionId]: { [traineeId]: { justified, justification } } }
    // A justified absence auto-moves the trainee to the next training (LF-261).
    const buildJustifyBySession = () => {
        const bySession = {};
        sessions.forEach((s) => {
            const map = {};
            (enrollments || []).forEach((e) => {
                const existing = (s.attendances || []).find((a) => a.trainee_id === e.trainee_id);
                map[e.trainee_id] = {
                    justified: existing ? !!existing.justified : false,
                    justification: existing?.justification || '',
                };
            });
            bySession[s.id] = map;
        });
        return bySession;
    };
    const [justifyBySession, setJustifyBySession] = useState(buildJustifyBySession);

    const setJustified = (sid, traineeId, justified) => {
        setJustifyBySession((prev) => ({
            ...prev,
            [sid]: {
                ...(prev[sid] || {}),
                [traineeId]: { ...((prev[sid] || {})[traineeId] || {}), justified },
            },
        }));
    };
    const setJustificationText = (sid, traineeId, justification) => {
        setJustifyBySession((prev) => ({
            ...prev,
            [sid]: {
                ...(prev[sid] || {}),
                [traineeId]: { ...((prev[sid] || {})[traineeId] || {}), justification },
            },
        }));
    };
    const justifyFor = (sid, traineeId) => (justifyBySession[sid] || {})[traineeId] || { justified: false, justification: '' };

    // Responsible formador per session.
    const [responsibleBySession, setResponsibleBySession] = useState(() => {
        const m = {};
        sessions.forEach((s) => {
            m[s.id] = s.responsible_trainer_id ? String(s.responsible_trainer_id) : '';
        });
        return m;
    });

    // Which per-session button is currently saving, e.g. 'att:12' or 'resp:12'.
    const [savingKey, setSavingKey] = useState(null);

    // Sessions render as a collapsible accordion (so many days don't mean endless
    // scrolling). Expand the deep-linked session, else the first one, by default.
    const [expandedSessions, setExpandedSessions] = useState(() => {
        const sid = new URLSearchParams(window.location.search).get('session');
        if (sid) return { [sid]: true };
        if (sessions[0]) return { [sessions[0].id]: true };
        return {};
    });
    const isExpanded = (sid) => !!expandedSessions[sid];
    const toggleSession = (sid) => setExpandedSessions((p) => ({ ...p, [sid]: !p[sid] }));
    const setAllSessions = (open) => setExpandedSessions(
        sessions.reduce((acc, s) => ({ ...acc, [s.id]: open }), {})
    );

    // Deep-link: when arriving with ?session=ID, scroll that session's card into view.
    useEffect(() => {
        const sid = new URLSearchParams(window.location.search).get('session');
        if (sid) {
            const el = document.getElementById(`session-${sid}`);
            if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }, []);

    const sliceForInput = (s) => (s ? s.slice(0, 16) : '');
    const initialSessions = (schedule.sessions && schedule.sessions.length > 0)
        ? schedule.sessions.map((s) => ({
            id: s.id,
            start_time: sliceForInput(s.start_time),
            end_time: sliceForInput(s.end_time),
        }))
        : [{
            start_time: sliceForInput(schedule.start_time),
            end_time: sliceForInput(schedule.end_time),
        }];

    const { data, setData, patch, processing, errors, reset } = useForm({
        schedule_type: schedule.schedule_type || 'other',
        class_id: schedule.class_id || '',
        module_id: schedule.module_id || '',
        document_id: schedule.document_id || '',
        formador_id: schedule.formador_id || '',
        trainee_id: schedule.trainee_id || '',
        title: schedule.title || '',
        description: schedule.description || '',
        sessions: initialSessions,
        location: schedule.location || '',
    });

    const handleSubmit = (e) => {
        e.preventDefault();
        patch(route(isTrainer ? 'academy.trainer.schedule.update' : 'academy.schedule.update', schedule.id), {
            onSuccess: () => setIsEditing(false),
        });
    };

    const handleDelete = () => setShowDeleteDialog(true);

    const confirmDelete = () => {
        setIsDeleting(true);
        router.delete(route(isTrainer ? 'academy.trainer.schedule.destroy' : 'academy.schedule.destroy', schedule.id), {
            onFinish: () => {
                setIsDeleting(false);
                setShowDeleteDialog(false);
            },
        });
    };

    const getTraineeName = (trainee) => {
        if (trainee?.user?.name) return trainee.user.name;
        if (trainee?.candidate?.nome_completo) return trainee.candidate.nome_completo;
        return 'Formando #' + trainee?.id;
    };

    const getTrainerName = (trainer) => trainer?.user?.name || ('Formador #' + trainer?.id);

    // Responsible formador per session: stored value, change detection, setter.
    const responsibleStoredFor = (s) => (s.responsible_trainer_id ? String(s.responsible_trainer_id) : '');
    const responsibleChangedFor = (s) => String(responsibleBySession[s.id] || '') !== responsibleStoredFor(s);
    const setResponsibleFor = (sid, value) => setResponsibleBySession((p) => ({ ...p, [sid]: value }));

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

    const performMarkAsComplete = () => {
        setMarkingComplete(true);
        const routeName = isTrainer ? 'academy.trainer.schedule.complete' : 'academy.schedule.complete';
        router.post(route(routeName, schedule.id), {}, {
            onFinish: () => setMarkingComplete(false),
        });
    };

    const handleMarkAsComplete = () => {
        const multi = sessions.length > 1;
        const subject = multi ? `esta formação (${sessions.length} sessões)` : 'esta aula';
        const attendanceNotRecorded = !hasExistingAttendance && enrollments.length > 0;
        const warning = attendanceNotRecorded ? 'Atenção: ainda não foram registadas presenças. ' : '';
        const message = `${warning}Tem a certeza que deseja concluir ${subject}? Os testes de avaliação do módulo serão automaticamente enviados aos formandos.`;
        setConfirmState({
            title: multi ? 'Concluir formação' : 'Marcar aula como concluída',
            message,
            confirmText: multi ? 'Concluir formação' : 'Marcar como concluída',
            danger: false,
            onConfirm: performMarkAsComplete,
        });
    };

    const handleUpdateStatus = (newStatus) => {
        const routeName = isTrainer ? 'academy.trainer.schedule.update-status' : 'academy.schedule.update-status';
        router.patch(route(routeName, schedule.id), { status: newStatus });
    };

    const toggleAttendance = (sid, traineeId, status) => {
        setAttendanceBySession((prev) => ({
            ...prev,
            [sid]: {
                ...(prev[sid] || {}),
                [traineeId]: (prev[sid] || {})[traineeId] === status ? null : status,
            },
        }));
    };

    const markAllAs = (sid, status) => {
        setAttendanceBySession((prev) => {
            const updated = { ...(prev[sid] || {}) };
            Object.keys(updated).forEach((id) => { updated[id] = status; });
            return { ...prev, [sid]: updated };
        });
    };

    const attendanceRouteName = () => (isTrainer ? 'academy.trainer.schedule.attendance' : 'academy.schedule.attendance');

    const handleSaveAttendance = (sid) => {
        const map = attendanceBySession[sid] || {};
        const attendances = Object.entries(map)
            .filter(([, status]) => status !== null)
            .map(([traineeId, status]) => {
                const row = { trainee_id: parseInt(traineeId), status };
                if (status === 'absent') {
                    const j = justifyFor(sid, traineeId);
                    row.justified = !!j.justified;
                    if (j.justified && j.justification) {
                        row.justification = j.justification;
                    }
                }
                return row;
            });

        if (attendances.length === 0) {
            return;
        }

        setSavingKey(`att:${sid}`);
        router.post(route(attendanceRouteName(), schedule.id), {
            session_id: sid,
            attendances,
        }, {
            preserveScroll: true,
            onFinish: () => setSavingKey(null),
        });
    };

    // The responsible formador is director-only and saved per session, independently
    // of attendance (so it works even before any trainee is enrolled).
    const handleSaveResponsible = (sid) => {
        const s = sessions.find((x) => x.id === sid);
        if (!s || !responsibleChangedFor(s)) {
            return;
        }
        setSavingKey(`resp:${sid}`);
        router.post(route('academy.schedule.attendance', schedule.id), {
            session_id: sid,
            responsible_trainer_id: responsibleBySession[sid] || null,
        }, {
            preserveScroll: true,
            onFinish: () => setSavingKey(null),
        });
    };

    const attendanceStatsFor = (sid) => {
        const vals = Object.values(attendanceBySession[sid] || {});
        return {
            total: vals.length,
            present: vals.filter((s) => s === 'present').length,
            absent: vals.filter((s) => s === 'absent').length,
            unmarked: vals.filter((s) => s === null).length,
        };
    };

    const sessionHasAttendance = (s) => (s.attendances || []).length > 0;
    const hasExistingAttendance = sessions.some(sessionHasAttendance);

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`Agendamento: ${schedule.title}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <h2 className="font-semibold text-2xl text-neutral-900 leading-tight">
                            {isEditing ? 'Editar Agendamento' : 'Detalhes do Agendamento'}
                        </h2>
                        <div className="flex gap-2">
                            {!isEditing && (isAcademyDirector || isTrainer) && (
                                <>
                                    <SecondaryButton onClick={() => setIsEditing(true)}>Editar</SecondaryButton>
                                    <DangerButton onClick={handleDelete}>Eliminar</DangerButton>
                                </>
                            )}
                            <SecondaryButton href={route(isTrainer ? 'academy.trainer.schedule.index' : 'academy.schedule.index')}>Voltar</SecondaryButton>
                        </div>
                    </div>

                    {isEditing ? (
                        /* Edit Form */
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                            <form onSubmit={handleSubmit} className="space-y-6">
                                {/* Schedule Type */}
                                <div>
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">
                                        Tipo de Agendamento *
                                    </label>
                                    <div className="flex items-center space-x-6">
                                        <label className="inline-flex items-center">
                                            <input
                                                type="radio"
                                                className="form-radio text-blue-600"
                                                name="schedule_type"
                                                value="aula"
                                                checked={data.schedule_type === 'aula'}
                                                onChange={(e) => setData('schedule_type', e.target.value)}
                                            />
                                            <span className="ml-2">Aula</span>
                                        </label>
                                        <label className="inline-flex items-center">
                                            <input
                                                type="radio"
                                                className="form-radio text-blue-600"
                                                name="schedule_type"
                                                value="other"
                                                checked={data.schedule_type === 'other'}
                                                onChange={(e) => setData('schedule_type', e.target.value)}
                                            />
                                            <span className="ml-2">Outro</span>
                                        </label>
                                    </div>
                                    <InputError message={errors.schedule_type} />
                                </div>

                                {/* Title */}
                                <div>
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">Título *</label>
                                    <TextInput
                                        value={data.title}
                                        onChange={(e) => setData('title', e.target.value)}
                                        className="w-full"
                                        required
                                    />
                                    <InputError message={errors.title} />
                                </div>

                                {/* Aula-specific fields */}
                                {data.schedule_type === 'aula' && (
                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4 p-4 bg-blue-50 rounded-lg">
                                        <div>
                                            <label className="block text-sm font-medium text-neutral-800 mb-2">Turma *</label>
                                            <select
                                                value={data.class_id}
                                                onChange={(e) => setData('class_id', e.target.value)}
                                                required
                                                className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                            >
                                                <option value="">Selecionar Turma</option>
                                                {classes?.map((classItem) => (
                                                    <option key={classItem.id} value={classItem.id}>{classItem.nome}</option>
                                                ))}
                                            </select>
                                            <InputError message={errors.class_id} />
                                        </div>
                                        <div>
                                            <label className="block text-sm font-medium text-neutral-800 mb-2">Módulo *</label>
                                            <select
                                                value={data.module_id}
                                                onChange={(e) => setData('module_id', e.target.value)}
                                                required
                                                className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                            >
                                                <option value="">Selecionar Módulo</option>
                                                {modules?.map((module) => (
                                                    <option key={module.id} value={module.id}>{module.nome}</option>
                                                ))}
                                            </select>
                                            <InputError message={errors.module_id} />
                                        </div>
                                        {/* Day's document (LF-258): issued to the trainee on finishing this day's test. */}
                                        <div className="md:col-span-2">
                                            <label className="block text-sm font-medium text-neutral-800 mb-2">Documento do dia (opcional)</label>
                                            <select
                                                value={String(data.document_id || '')}
                                                onChange={(e) => setData('document_id', e.target.value)}
                                                className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                            >
                                                <option value="">Sem documento</option>
                                                {documents?.map((doc) => (
                                                    <option key={doc.id} value={String(doc.id)}>{doc.name}</option>
                                                ))}
                                            </select>
                                            <p className="mt-1 text-xs text-neutral-600">Enviado ao formando quando concluir o teste deste dia.</p>
                                            <InputError message={errors.document_id} />
                                        </div>
                                    </div>
                                )}

                                {/* Other-specific fields */}
                                {data.schedule_type === 'other' && (
                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4 p-4 bg-green-50 rounded-lg">
                                        <div>
                                            <label className="block text-sm font-medium text-neutral-800 mb-2">Formador</label>
                                            <select
                                                value={data.formador_id}
                                                onChange={(e) => setData('formador_id', e.target.value)}
                                                className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                            >
                                                <option value="">Sem formador</option>
                                                {trainers?.map((trainer) => (
                                                    <option key={trainer.id} value={trainer.id}>
                                                        {trainer.user?.name}
                                                        {trainer.role_label ? ` (${trainer.role_label})` : ''}
                                                    </option>
                                                ))}
                                            </select>
                                            <InputError message={errors.formador_id} />
                                        </div>
                                        <div>
                                            <label className="block text-sm font-medium text-neutral-800 mb-2">Formando</label>
                                            <select
                                                value={data.trainee_id}
                                                onChange={(e) => setData('trainee_id', e.target.value)}
                                                className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                            >
                                                <option value="">Sem formando</option>
                                                {trainees?.map((trainee) => (
                                                    <option key={trainee.id} value={trainee.id}>{getTraineeName(trainee)}</option>
                                                ))}
                                            </select>
                                            <InputError message={errors.trainee_id} />
                                        </div>
                                    </div>
                                )}

                                {/* Description */}
                                <div>
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">Descrição</label>
                                    <TextAreaInput
                                        value={data.description}
                                        onChange={(e) => setData('description', e.target.value)}
                                        className="w-full"
                                        rows={3}
                                    />
                                    <InputError message={errors.description} />
                                </div>

                                {/* Sessions */}
                                <div>
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">Sessões *</label>
                                    <SessionEditor
                                        sessions={data.sessions}
                                        onChange={(next) => setData('sessions', next)}
                                        errors={errors}
                                    />
                                    <InputError message={errors.sessions} />
                                </div>

                                {/* Location */}
                                <div>
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">Local</label>
                                    <TextInput
                                        value={data.location}
                                        onChange={(e) => setData('location', e.target.value)}
                                        className="w-full"
                                    />
                                    <InputError message={errors.location} />
                                </div>

                                {/* Submit */}
                                <div className="flex justify-end gap-4">
                                    <SecondaryButton type="button" onClick={() => { reset(); setIsEditing(false); }}>
                                        Cancelar
                                    </SecondaryButton>
                                    <PrimaryButton type="submit" disabled={processing}>
                                        {processing ? 'A guardar...' : 'Guardar Alterações'}
                                    </PrimaryButton>
                                </div>
                            </form>
                        </div>
                    ) : (
                        /* View Mode */
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                            <div className="space-y-6">
                                {/* Title and Type */}
                                <div className="border-b pb-4">
                                    <div className="flex items-center gap-3 mb-2 flex-wrap">
                                        <h3 className={`text-xl font-semibold ${schedule.status === 'completed' ? 'text-green-700' : schedule.status === 'cancelled' ? 'text-neutral-600 line-through' : 'text-neutral-900'}`}>
                                            {schedule.title}
                                        </h3>
                                        <span className={`px-3 py-1 rounded-full text-sm font-medium ${
                                            schedule.schedule_type === 'aula' 
                                                ? 'bg-blue-100 text-blue-800' 
                                                : 'bg-purple-100 text-purple-800'
                                        }`}>
                                            {schedule.schedule_type === 'aula' ? 'Aula' : 'Outro'}
                                        </span>
                                        <span className={`px-3 py-1 rounded-full text-sm font-medium ${getStatusStyle(schedule.status)}`}>
                                            {getStatusLabel(schedule.status)}
                                        </span>
                                    </div>
                                    {schedule.description && (
                                        <p className="text-neutral-700">{schedule.description}</p>
                                    )}
                                </div>

                                {/* Mark as Complete Section (for class sessions) */}
                                {(isAcademyDirector || isTrainer) && schedule.schedule_type === 'aula' && schedule.status !== 'completed' && schedule.status !== 'cancelled' && (
                                    <div className="bg-blue-50 border border-blue-200 rounded-lg p-4">
                                        <div className="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
                                            <div>
                                                <h4 className="font-semibold text-blue-800">
                                                    {sessions.length > 1 ? 'Marcar formação como concluída' : 'Marcar aula como concluída'}
                                                </h4>
                                                <p className="text-sm text-blue-700 mt-1">
                                                    {sessions.length > 1
                                                        ? `Esta formação tem ${sessions.length} sessões. Ao concluir, a formação fica marcada como concluída e os testes de avaliação do módulo "${schedule.module?.nome}" são enviados (uma só vez) aos formandos da turma — conclua apenas depois da última sessão.`
                                                        : `Ao concluir, os testes de avaliação do módulo "${schedule.module?.nome}" são automaticamente enviados aos formandos da turma.`}
                                                </p>
                                            </div>
                                            <PrimaryButton
                                                onClick={handleMarkAsComplete}
                                                disabled={markingComplete}
                                                className="bg-green-600 hover:bg-green-700 whitespace-nowrap"
                                            >
                                                {markingComplete ? 'A processar...' : (sessions.length > 1 ? '✓ Concluir formação' : '✓ Concluir aula')}
                                            </PrimaryButton>
                                        </div>
                                    </div>
                                )}

                                {/* Status Controls */}
                                {(isAcademyDirector || isTrainer) && schedule.status !== 'completed' && (
                                    <div className="bg-neutral-50 border border-neutral-100 rounded-lg p-4">
                                        <p className="text-sm font-medium text-neutral-800 mb-3">Alterar estado para:</p>
                                        <div className="flex flex-wrap gap-2">
                                            {schedule.status !== 'scheduled' && (
                                                <button
                                                    onClick={() => handleUpdateStatus('scheduled')}
                                                    className="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-medium rounded-lg border border-neutral-200 bg-white text-neutral-800 shadow-sm hover:bg-neutral-50 hover:border-neutral-400 transition-colors"
                                                >
                                                    <span className="w-2 h-2 rounded-full bg-neutral-400"></span>
                                                    Agendado
                                                </button>
                                            )}
                                            {schedule.status !== 'in_progress' && (
                                                <button
                                                    onClick={() => handleUpdateStatus('in_progress')}
                                                    className="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-medium rounded-lg border border-yellow-300 bg-white text-yellow-800 shadow-sm hover:bg-yellow-50 hover:border-yellow-400 transition-colors"
                                                >
                                                    <span className="w-2 h-2 rounded-full bg-yellow-500"></span>
                                                    Em Progresso
                                                </button>
                                            )}
                                            {schedule.schedule_type === 'other' && (
                                                <button
                                                    onClick={() => handleUpdateStatus('completed')}
                                                    className="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-medium rounded-lg border border-green-300 bg-white text-green-700 shadow-sm hover:bg-green-50 hover:border-green-400 transition-colors"
                                                >
                                                    <span className="w-2 h-2 rounded-full bg-green-500"></span>
                                                    Concluído
                                                </button>
                                            )}
                                            {schedule.status !== 'cancelled' && (
                                                <button
                                                    onClick={() => handleUpdateStatus('cancelled')}
                                                    className="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-medium rounded-lg border border-red-300 bg-white text-red-700 shadow-sm hover:bg-red-50 hover:border-red-400 transition-colors"
                                                >
                                                    <span className="w-2 h-2 rounded-full bg-red-500"></span>
                                                    Cancelado
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                )}

                                {/* Sessions list */}
                                <div className="md:col-span-2">
                                    <p className="text-sm text-neutral-600 mb-2">
                                        {(schedule.sessions?.length || 0) > 1 ? 'Sessões' : 'Sessão'}
                                    </p>
                                    <div className="space-y-1">
                                        {(schedule.sessions && schedule.sessions.length > 0
                                            ? schedule.sessions
                                            : [{ start_time: schedule.start_time, end_time: schedule.end_time }]
                                        ).map((s, i) => (
                                            <div key={s.id || i} className="flex items-center gap-2 text-base">
                                                {schedule.sessions && schedule.sessions.length > 1 && (
                                                    <span className="text-xs font-medium text-neutral-600 bg-neutral-50 rounded-lg px-1.5 py-0.5">
                                                        {i + 1}
                                                    </span>
                                                )}
                                                <span className="font-medium">
                                                    {formatDateTime(s.start_time)}
                                                    {s.end_time ? ` — ${formatDateTime(s.end_time)}` : ''}
                                                </span>
                                            </div>
                                        ))}
                                    </div>
                                </div>

                                {/* Details Grid */}
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                    <div>
                                        <p className="text-sm text-neutral-600">Local</p>
                                        <p className="font-medium">{schedule.location || 'Não especificado'}</p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-neutral-600">Estado</p>
                                        <p className={`font-medium inline-flex px-2 py-1 rounded-full text-sm ${getStatusStyle(schedule.status)}`}>
                                            {getStatusLabel(schedule.status)}
                                        </p>
                                    </div>
                                    
                                    {schedule.schedule_type === 'aula' && (
                                        <>
                                            <div>
                                                <p className="text-sm text-neutral-600">Turma</p>
                                                <p className="font-medium">{schedule.academy_class?.nome || '-'}</p>
                                            </div>
                                            <div>
                                                <p className="text-sm text-neutral-600">Módulo</p>
                                                <p className="font-medium">{schedule.module?.nome || '-'}</p>
                                            </div>
                                        </>
                                    )}
                                    
                                    {schedule.schedule_type === 'other' && (
                                        <>
                                            {schedule.trainer && (
                                                <div>
                                                    <p className="text-sm text-neutral-600">Formador</p>
                                                    <p className="font-medium">{schedule.trainer.user?.name || '-'}</p>
                                                </div>
                                            )}
                                            {schedule.trainee && (
                                                <div>
                                                    <p className="text-sm text-neutral-600">Formando</p>
                                                    <p className="font-medium">{getTraineeName(schedule.trainee)}</p>
                                                </div>
                                            )}
                                        </>
                                    )}
                                </div>

                                {/* Per-session blocks: each day has its own responsible formador
                                    (director only) and its own attendance. */}
                                {schedule.schedule_type === 'aula' && schedule.class_id && schedule.status !== 'cancelled' && sessions.length > 1 && (
                                    <div className="border-t pt-4 flex justify-end gap-3 text-sm">
                                        <button type="button" onClick={() => setAllSessions(true)} className="text-primary hover:underline">Expandir todas</button>
                                        <span className="text-neutral-600">|</span>
                                        <button type="button" onClick={() => setAllSessions(false)} className="text-primary hover:underline">Recolher todas</button>
                                    </div>
                                )}

                                {/* Per-session blocks: each day has its own responsible formador
                                    (director only) and its own attendance. Collapsible to avoid
                                    endless scrolling when there are many sessions. */}
                                {schedule.schedule_type === 'aula' && schedule.class_id && schedule.status !== 'cancelled' && sessions.map((session) => {
                                    const stats = attendanceStatsFor(session.id);
                                    const responsibleName = session.responsible_trainer ? getTrainerName(session.responsible_trainer) : null;
                                    const open = isExpanded(session.id);
                                    return (
                                    <div key={session.id} id={`session-${session.id}`} className="border-t">
                                        <button
                                            type="button"
                                            onClick={() => toggleSession(session.id)}
                                            className="w-full flex items-center justify-between gap-3 text-left py-4 hover:bg-neutral-50/60 transition-colors"
                                            aria-expanded={open}
                                        >
                                            <div className="min-w-0">
                                                <h4 className="text-base sm:text-lg font-semibold text-neutral-900">
                                                    {sessions.length > 1 ? `Sessão ${(session.ordem ?? 0) + 1} — ` : ''}
                                                    {formatDateTime(session.start_time)}
                                                    {session.end_time ? ` — ${formatDateTime(session.end_time)}` : ''}
                                                </h4>
                                                <div className="flex flex-wrap items-center gap-x-3 gap-y-0.5 mt-0.5 text-sm text-neutral-600">
                                                    <span>Responsável: <span className="font-medium text-neutral-800">{responsibleName || '—'}</span></span>
                                                    {enrollments.length > 0 && (
                                                        <span className="inline-flex items-center gap-1">
                                                            {stats.present} presente{stats.present !== 1 ? 's' : ''} · {stats.absent} falta{stats.absent !== 1 ? 's' : ''}
                                                            {stats.unmarked > 0
                                                                ? <span className="text-amber-600"> · {stats.unmarked} por marcar</span>
                                                                : <span className="text-green-600"> · completas</span>}
                                                        </span>
                                                    )}
                                                </div>
                                            </div>
                                            <svg className={`w-5 h-5 text-neutral-600 flex-shrink-0 transition-transform ${open ? 'rotate-180' : ''}`} fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 9l-7 7-7-7" />
                                            </svg>
                                        </button>

                                        {open && (
                                        <div className="pb-6">

                                        {/* Responsible formador (director only) */}
                                        {isAcademyDirector && (
                                            <div className="mt-3">
                                                <p className="block text-sm font-semibold text-neutral-800 mb-1">Formador responsável pelo dia</p>
                                                <div className="flex flex-col sm:flex-row sm:items-end gap-3">
                                                    <div className="flex-1">
                                                        <select
                                                            value={responsibleBySession[session.id] || ''}
                                                            onChange={(e) => setResponsibleFor(session.id, e.target.value)}
                                                            className="block w-full sm:w-80 border-neutral-200 rounded-full shadow-sm focus:border-primary focus:ring-primary"
                                                        >
                                                            <option value="">— Sem responsável —</option>
                                                            {trainers.map((trainer) => (
                                                                <option key={trainer.id} value={trainer.id}>
                                                                    {getTrainerName(trainer)}{trainer.role_label ? ` (${trainer.role_label})` : ''}
                                                                </option>
                                                            ))}
                                                        </select>
                                                    </div>
                                                    <PrimaryButton
                                                        onClick={() => handleSaveResponsible(session.id)}
                                                        disabled={savingKey === `resp:${session.id}` || !responsibleChangedFor(session)}
                                                    >
                                                        {savingKey === `resp:${session.id}` ? 'A guardar...' : 'Guardar Formador'}
                                                    </PrimaryButton>
                                                </div>
                                                <p className="mt-2 text-xs text-neutral-600">
                                                    Nota: se o formador selecionado não pertencer à turma, passa a ser
                                                    automaticamente adicionado como formador da turma, com os mesmos acessos
                                                    do formador principal.
                                                </p>
                                            </div>
                                        )}

                                        {/* Attendance (director or trainer) */}
                                        {(isAcademyDirector || isTrainer) && (enrollments.length > 0 ? (
                                            <div className="mt-5">
                                                <div className="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-3 mb-3">
                                                    <div>
                                                        <h5 className="text-base font-semibold text-neutral-900">
                                                            Presenças
                                                            {sessionHasAttendance(session) && (
                                                                <span className="ml-2 text-sm font-normal text-green-600">(registadas)</span>
                                                            )}
                                                        </h5>
                                                        <div className="flex items-center gap-3 mt-1.5">
                                                            <span className="inline-flex items-center gap-1 text-sm text-neutral-700"><span className="w-2.5 h-2.5 rounded-full bg-green-500"></span>{stats.present} presente{stats.present !== 1 ? 's' : ''}</span>
                                                            <span className="inline-flex items-center gap-1 text-sm text-neutral-700"><span className="w-2.5 h-2.5 rounded-full bg-red-500"></span>{stats.absent} falta{stats.absent !== 1 ? 's' : ''}</span>
                                                            {stats.unmarked > 0 && (
                                                                <span className="inline-flex items-center gap-1 text-sm text-amber-600"><span className="w-2.5 h-2.5 rounded-full bg-amber-400"></span>{stats.unmarked} por marcar</span>
                                                            )}
                                                        </div>
                                                    </div>
                                                    <div className="flex rounded-lg border border-neutral-200 overflow-hidden shadow-sm">
                                                        <button type="button" onClick={() => markAllAs(session.id, 'present')} className="px-3 py-1.5 text-sm font-medium bg-white text-neutral-800 hover:bg-green-50 hover:text-green-800 transition-colors border-r border-neutral-200">Todos Presente</button>
                                                        <button type="button" onClick={() => markAllAs(session.id, 'absent')} className="px-3 py-1.5 text-sm font-medium bg-white text-neutral-800 hover:bg-red-50 hover:text-red-800 transition-colors">Todos Falta</button>
                                                    </div>
                                                </div>

                                                {/* Desktop table */}
                                                <div className="hidden sm:block overflow-hidden rounded-lg border border-neutral-100">
                                                    <table className="min-w-full divide-y divide-neutral-100">
                                                        <thead className="bg-neutral-50">
                                                            <tr>
                                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Formando</th>
                                                                <th className="px-4 py-3 text-center text-xs font-medium text-neutral-600 uppercase w-48">Presença</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody className="divide-y divide-neutral-100 bg-white">
                                                            {enrollments.map((enrollment) => {
                                                                const traineeId = enrollment.trainee_id;
                                                                const status = (attendanceBySession[session.id] || {})[traineeId];
                                                                return (
                                                                    <tr key={traineeId} className={status === null ? 'bg-amber-50/30' : ''}>
                                                                        <td className="px-4 py-3 text-sm text-neutral-900">{getTraineeName(enrollment.trainee)}</td>
                                                                        <td className="px-4 py-3">
                                                                            <div className="flex justify-center">
                                                                                <div className="inline-flex rounded-lg border border-neutral-200 overflow-hidden shadow-sm">
                                                                                    <button type="button" onClick={() => toggleAttendance(session.id, traineeId, 'present')} className={`px-4 py-1.5 text-sm font-medium transition-all border-r border-neutral-200 ${status === 'present' ? 'bg-green-600 text-white shadow-none' : 'bg-white text-neutral-600 hover:bg-green-50 hover:text-green-700'}`}>Presente</button>
                                                                                    <button type="button" onClick={() => toggleAttendance(session.id, traineeId, 'absent')} className={`px-4 py-1.5 text-sm font-medium transition-all ${status === 'absent' ? 'bg-red-600 text-white shadow-none' : 'bg-white text-neutral-600 hover:bg-red-50 hover:text-red-700'}`}>Falta</button>
                                                                                </div>
                                                                            </div>
                                                                            {status === 'absent' && (
                                                                                <div className="mt-2 flex flex-col items-center gap-1">
                                                                                    <label className="inline-flex items-center gap-2 text-sm text-neutral-800">
                                                                                        <input type="checkbox" className="rounded-none border-neutral-200 text-blue-600 focus:ring-blue-500" checked={justifyFor(session.id, traineeId).justified} onChange={(e) => setJustified(session.id, traineeId, e.target.checked)} />
                                                                                        Falta justificada
                                                                                    </label>
                                                                                    {justifyFor(session.id, traineeId).justified && (
                                                                                        <input type="text" value={justifyFor(session.id, traineeId).justification} onChange={(e) => setJustificationText(session.id, traineeId, e.target.value)} placeholder="Motivo (ex: atestado médico)" className="w-full max-w-xs rounded-full border-neutral-200 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500" />
                                                                                    )}
                                                                                    {justifyFor(session.id, traineeId).justified && (
                                                                                        <p className="text-xs text-neutral-600 text-center">Ao guardar, o formando é movido para a próxima formação.</p>
                                                                                    )}
                                                                                </div>
                                                                            )}
                                                                        </td>
                                                                    </tr>
                                                                );
                                                            })}
                                                        </tbody>
                                                    </table>
                                                </div>

                                                {/* Mobile cards */}
                                                <div className="sm:hidden space-y-2">
                                                    {enrollments.map((enrollment) => {
                                                        const traineeId = enrollment.trainee_id;
                                                        const status = (attendanceBySession[session.id] || {})[traineeId];
                                                        return (
                                                            <div key={traineeId} className={`rounded-lg p-3 border ${status === 'present' ? 'border-green-200 bg-green-50/50' : status === 'absent' ? 'border-red-200 bg-red-50/50' : 'border-neutral-100 bg-neutral-50'}`}>
                                                                <p className="text-sm font-medium text-neutral-900 mb-2">{getTraineeName(enrollment.trainee)}</p>
                                                                <div className="inline-flex rounded-lg border border-neutral-200 overflow-hidden shadow-sm w-full">
                                                                    <button type="button" onClick={() => toggleAttendance(session.id, traineeId, 'present')} className={`flex-1 px-3 py-2 text-sm font-medium transition-all border-r border-neutral-200 ${status === 'present' ? 'bg-green-600 text-white shadow-none' : 'bg-white text-neutral-600 hover:bg-green-50'}`}>Presente</button>
                                                                    <button type="button" onClick={() => toggleAttendance(session.id, traineeId, 'absent')} className={`flex-1 px-3 py-2 text-sm font-medium transition-all ${status === 'absent' ? 'bg-red-600 text-white shadow-none' : 'bg-white text-neutral-600 hover:bg-red-50'}`}>Falta</button>
                                                                </div>
                                                                {status === 'absent' && (
                                                                    <div className="mt-2 flex flex-col gap-1">
                                                                        <label className="inline-flex items-center gap-2 text-sm text-neutral-800">
                                                                            <input type="checkbox" className="rounded-none border-neutral-200 text-blue-600 focus:ring-blue-500" checked={justifyFor(session.id, traineeId).justified} onChange={(e) => setJustified(session.id, traineeId, e.target.checked)} />
                                                                            Falta justificada
                                                                        </label>
                                                                        {justifyFor(session.id, traineeId).justified && (
                                                                            <input type="text" value={justifyFor(session.id, traineeId).justification} onChange={(e) => setJustificationText(session.id, traineeId, e.target.value)} placeholder="Motivo (ex: atestado médico)" className="w-full rounded-full border-neutral-200 text-sm shadow-sm focus:border-blue-500 focus:ring-blue-500" />
                                                                        )}
                                                                        {justifyFor(session.id, traineeId).justified && (
                                                                            <p className="text-xs text-neutral-600">Ao guardar, o formando é movido para a próxima formação.</p>
                                                                        )}
                                                                    </div>
                                                                )}
                                                            </div>
                                                        );
                                                    })}
                                                </div>

                                                {/* Save button */}
                                                <div className="mt-4 flex items-center justify-end">
                                                    <PrimaryButton
                                                        onClick={() => handleSaveAttendance(session.id)}
                                                        disabled={savingKey === `att:${session.id}` || stats.unmarked === stats.total}
                                                    >
                                                        {savingKey === `att:${session.id}` ? 'A guardar...' : 'Guardar Presenças'}
                                                    </PrimaryButton>
                                                </div>
                                            </div>
                                        ) : (
                                            <p className="mt-4 text-sm text-neutral-600">
                                                Nenhum formando inscrito nesta turma. Inscreva formandos para poder registar presenças.
                                            </p>
                                        ))}
                                        </div>
                                        )}
                                    </div>
                                    );
                                })}

                            </div>
                        </div>
                    )}
                </div>
            </div>

            <DeleteConfirmationDialog
                isOpen={showDeleteDialog}
                onClose={() => !isDeleting && setShowDeleteDialog(false)}
                onConfirm={confirmDelete}
                itemName={schedule.title}
                itemType="agendamento"
                description={`Esta ação irá eliminar permanentemente o agendamento "${schedule.title}" e todas as suas sessões, presenças e notificações associadas. Esta ação não pode ser desfeita.`}
                loading={isDeleting}
            />

            {/* Confirmation modal (replaces native confirm()) */}
            <Modal show={!!confirmState} onClose={() => setConfirmState(null)} maxWidth="md">
                {confirmState && (
                    <div className="p-6">
                        <h3 className="text-lg font-semibold text-neutral-900 mb-4">{confirmState.title}</h3>
                        <p className="text-neutral-700 mb-6">{confirmState.message}</p>
                        <div className="flex justify-end gap-4">
                            <SecondaryButton onClick={() => setConfirmState(null)}>Cancelar</SecondaryButton>
                            <PrimaryButton
                                onClick={() => {
                                    const cb = confirmState.onConfirm;
                                    setConfirmState(null);
                                    cb && cb();
                                }}
                            >
                                {confirmState.confirmText || 'Continuar'}
                            </PrimaryButton>
                        </div>
                    </div>
                )}
            </Modal>
        </AuthenticatedLayout>
    );
}

