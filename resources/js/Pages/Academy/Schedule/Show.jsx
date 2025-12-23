import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import DangerButton from '@/Components/DangerButton';
import TextInput from '@/Components/TextInput';
import TextAreaInput from '@/Components/TextAreaInput';
import InputError from '@/Components/InputError';

export default function Show({ auth, schedule, classes, modules, trainers, trainees, isTrainer = false }) {
    const [isEditing, setIsEditing] = useState(false);
    const [markingComplete, setMarkingComplete] = useState(false);
    
    const { data, setData, patch, processing, errors, reset } = useForm({
        schedule_type: schedule.schedule_type || 'other',
        class_id: schedule.class_id || '',
        module_id: schedule.module_id || '',
        formador_id: schedule.formador_id || '',
        trainee_id: schedule.trainee_id || '',
        title: schedule.title || '',
        description: schedule.description || '',
        start_time: schedule.start_time ? schedule.start_time.slice(0, 16) : '',
        end_time: schedule.end_time ? schedule.end_time.slice(0, 16) : '',
        location: schedule.location || '',
    });

    const handleSubmit = (e) => {
        e.preventDefault();
        patch(route('academy.schedule.update', schedule.id), {
            onSuccess: () => setIsEditing(false),
        });
    };

    const handleDelete = () => {
        if (confirm('Tem certeza que deseja eliminar este agendamento?')) {
            router.delete(route('academy.schedule.destroy', schedule.id));
        }
    };

    const getTraineeName = (trainee) => {
        if (trainee?.user?.name) return trainee.user.name;
        if (trainee?.candidate?.nome_completo) return trainee.candidate.nome_completo;
        return 'Formando #' + trainee?.id;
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

    const handleMarkAsComplete = () => {
        if (!confirm('Tem certeza que deseja marcar esta aula como concluída? Os testes de avaliação do módulo serão automaticamente enviados aos formandos.')) {
            return;
        }
        setMarkingComplete(true);
        const routeName = isTrainer ? 'academy.trainer.schedule.complete' : 'academy.schedule.complete';
        router.post(route(routeName, schedule.id), {}, {
            onFinish: () => setMarkingComplete(false),
        });
    };

    const handleUpdateStatus = (newStatus) => {
        const routeName = isTrainer ? 'academy.trainer.schedule.update-status' : 'academy.schedule.update-status';
        router.patch(route(routeName, schedule.id), { status: newStatus });
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`Agendamento: ${schedule.title}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">
                            {isEditing ? 'Editar Agendamento' : 'Detalhes do Agendamento'}
                        </h2>
                        <div className="flex gap-2">
                            {!isEditing && (
                                <>
                                    <SecondaryButton onClick={() => setIsEditing(true)}>Editar</SecondaryButton>
                                    <DangerButton onClick={handleDelete}>Eliminar</DangerButton>
                                </>
                            )}
                            <Link href={route('academy.schedule.index')}>
                                <SecondaryButton>Voltar</SecondaryButton>
                            </Link>
                        </div>
                    </div>

                    {isEditing ? (
                        /* Edit Form */
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                            <form onSubmit={handleSubmit} className="space-y-6">
                                {/* Schedule Type */}
                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-2">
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
                                    <label className="block text-sm font-medium text-gray-700 mb-2">Título *</label>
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
                                            <label className="block text-sm font-medium text-gray-700 mb-2">Turma *</label>
                                            <select
                                                value={data.class_id}
                                                onChange={(e) => setData('class_id', e.target.value)}
                                                required
                                                className="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                            >
                                                <option value="">Selecionar Turma</option>
                                                {classes?.map((classItem) => (
                                                    <option key={classItem.id} value={classItem.id}>{classItem.nome}</option>
                                                ))}
                                            </select>
                                            <InputError message={errors.class_id} />
                                        </div>
                                        <div>
                                            <label className="block text-sm font-medium text-gray-700 mb-2">Módulo *</label>
                                            <select
                                                value={data.module_id}
                                                onChange={(e) => setData('module_id', e.target.value)}
                                                required
                                                className="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                            >
                                                <option value="">Selecionar Módulo</option>
                                                {modules?.map((module) => (
                                                    <option key={module.id} value={module.id}>{module.nome}</option>
                                                ))}
                                            </select>
                                            <InputError message={errors.module_id} />
                                        </div>
                                    </div>
                                )}

                                {/* Other-specific fields */}
                                {data.schedule_type === 'other' && (
                                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4 p-4 bg-green-50 rounded-lg">
                                        <div>
                                            <label className="block text-sm font-medium text-gray-700 mb-2">Formador</label>
                                            <select
                                                value={data.formador_id}
                                                onChange={(e) => setData('formador_id', e.target.value)}
                                                className="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                            >
                                                <option value="">Sem formador</option>
                                                {trainers?.map((trainer) => (
                                                    <option key={trainer.id} value={trainer.id}>{trainer.user?.name}</option>
                                                ))}
                                            </select>
                                            <InputError message={errors.formador_id} />
                                        </div>
                                        <div>
                                            <label className="block text-sm font-medium text-gray-700 mb-2">Formando</label>
                                            <select
                                                value={data.trainee_id}
                                                onChange={(e) => setData('trainee_id', e.target.value)}
                                                className="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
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
                                    <label className="block text-sm font-medium text-gray-700 mb-2">Descrição</label>
                                    <TextAreaInput
                                        value={data.description}
                                        onChange={(e) => setData('description', e.target.value)}
                                        className="w-full"
                                        rows={3}
                                    />
                                    <InputError message={errors.description} />
                                </div>

                                {/* Date/Time */}
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                    <div>
                                        <label className="block text-sm font-medium text-gray-700 mb-2">Data/Hora Início *</label>
                                        <input
                                            type="datetime-local"
                                            value={data.start_time}
                                            onChange={(e) => setData('start_time', e.target.value)}
                                            required
                                            className="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                        />
                                        <InputError message={errors.start_time} />
                                    </div>
                                    <div>
                                        <label className="block text-sm font-medium text-gray-700 mb-2">Data/Hora Fim</label>
                                        <input
                                            type="datetime-local"
                                            value={data.end_time}
                                            onChange={(e) => setData('end_time', e.target.value)}
                                            className="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                        />
                                        <InputError message={errors.end_time} />
                                    </div>
                                </div>

                                {/* Location */}
                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-2">Local</label>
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
                                        <h3 className={`text-xl font-semibold ${schedule.status === 'completed' ? 'text-green-700' : schedule.status === 'cancelled' ? 'text-gray-400 line-through' : 'text-gray-900'}`}>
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
                                        <p className="text-gray-600">{schedule.description}</p>
                                    )}
                                </div>

                                {/* Mark as Complete Section (for class sessions) */}
                                {schedule.schedule_type === 'aula' && schedule.status !== 'completed' && schedule.status !== 'cancelled' && (
                                    <div className="bg-blue-50 border border-blue-200 rounded-lg p-4">
                                        <div className="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
                                            <div>
                                                <h4 className="font-semibold text-blue-800">Marcar Aula como Concluída</h4>
                                                <p className="text-sm text-blue-700 mt-1">
                                                    Ao marcar como concluída, os testes de avaliação do módulo "{schedule.module?.nome}" serão automaticamente enviados aos formandos da turma.
                                                </p>
                                            </div>
                                            <PrimaryButton 
                                                onClick={handleMarkAsComplete}
                                                disabled={markingComplete}
                                                className="bg-green-600 hover:bg-green-700 whitespace-nowrap"
                                            >
                                                {markingComplete ? 'A processar...' : '✓ Concluir Aula'}
                                            </PrimaryButton>
                                        </div>
                                    </div>
                                )}

                                {/* Status Controls */}
                                {schedule.status !== 'completed' && (
                                    <div className="flex flex-wrap gap-2">
                                        <span className="text-sm text-gray-500 self-center mr-2">Alterar estado:</span>
                                        {schedule.status !== 'scheduled' && (
                                            <button
                                                onClick={() => handleUpdateStatus('scheduled')}
                                                className="px-3 py-1 text-sm rounded-md bg-gray-100 hover:bg-gray-200 text-gray-700"
                                            >
                                                Agendado
                                            </button>
                                        )}
                                        {schedule.status !== 'in_progress' && (
                                            <button
                                                onClick={() => handleUpdateStatus('in_progress')}
                                                className="px-3 py-1 text-sm rounded-md bg-yellow-100 hover:bg-yellow-200 text-yellow-800"
                                            >
                                                Em Progresso
                                            </button>
                                        )}
                                        {schedule.status !== 'cancelled' && (
                                            <button
                                                onClick={() => handleUpdateStatus('cancelled')}
                                                className="px-3 py-1 text-sm rounded-md bg-red-100 hover:bg-red-200 text-red-800"
                                            >
                                                Cancelar
                                            </button>
                                        )}
                                    </div>
                                )}

                                {/* Details Grid */}
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                                    <div>
                                        <p className="text-sm text-gray-500">Data/Hora Início</p>
                                        <p className="font-medium text-lg">{formatDateTime(schedule.start_time)}</p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-gray-500">Data/Hora Fim</p>
                                        <p className="font-medium text-lg">{formatDateTime(schedule.end_time)}</p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-gray-500">Local</p>
                                        <p className="font-medium">{schedule.location || 'Não especificado'}</p>
                                    </div>
                                    <div>
                                        <p className="text-sm text-gray-500">Estado</p>
                                        <p className={`font-medium inline-flex px-2 py-1 rounded-full text-sm ${getStatusStyle(schedule.status)}`}>
                                            {getStatusLabel(schedule.status)}
                                        </p>
                                    </div>
                                    
                                    {schedule.schedule_type === 'aula' && (
                                        <>
                                            <div>
                                                <p className="text-sm text-gray-500">Turma</p>
                                                <p className="font-medium">{schedule.academy_class?.nome || '-'}</p>
                                            </div>
                                            <div>
                                                <p className="text-sm text-gray-500">Módulo</p>
                                                <p className="font-medium">{schedule.module?.nome || '-'}</p>
                                            </div>
                                        </>
                                    )}
                                    
                                    {schedule.schedule_type === 'other' && (
                                        <>
                                            {schedule.trainer && (
                                                <div>
                                                    <p className="text-sm text-gray-500">Formador</p>
                                                    <p className="font-medium">{schedule.trainer.user?.name || '-'}</p>
                                                </div>
                                            )}
                                            {schedule.trainee && (
                                                <div>
                                                    <p className="text-sm text-gray-500">Formando</p>
                                                    <p className="font-medium">{getTraineeName(schedule.trainee)}</p>
                                                </div>
                                            )}
                                        </>
                                    )}
                                </div>
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

