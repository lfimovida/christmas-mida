import React, { useMemo, useEffect } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import TextAreaInput from '@/Components/TextAreaInput';
import InputError from '@/Components/InputError';
import SessionEditor from '@/Components/Academy/SessionEditor';

export default function Create({ auth, classes, modules, trainers, trainees, documents, isTrainer, defaultTrainerId }) {
    const { data, setData, post, processing, errors } = useForm({
        schedule_type: 'other',
        class_id: '',
        module_id: '',
        document_id: '',
        formador_id: defaultTrainerId || '',
        trainee_id: '',
        title: '',
        description: '',
        sessions: [{ start_time: '', end_time: '' }],
        location: '',
    });

    const handleSubmit = (e) => {
        e.preventDefault();
        post(route(isTrainer ? 'academy.trainer.schedule.store' : 'academy.schedule.store'));
    };

    const handleClassChange = (e) => {
        const classId = e.target.value;
        // Only update class_id - don't reset module_id here to avoid state conflicts
        setData('class_id', classId);
    };

    // Filter modules based on selected Turma's tipo
    const filteredModules = useMemo(() => {
        // Only filter when schedule_type is 'aula' and a class is selected
        if (data.schedule_type !== 'aula' || !data.class_id) {
            return [];
        }
        
        // Find the selected class - ensure proper type comparison
        const selectedClass = classes?.find(c => {
            const classId = String(c.id);
            const selectedId = String(data.class_id);
            return classId === selectedId;
        });
        
        if (!selectedClass || !selectedClass.tipo) {
            return [];
        }
        
        const classTipo = selectedClass.tipo;
        
        // Filter modules by matching tipo - only include modules that have tipo and match
        return (modules || []).filter(module => {
            return module.tipo && module.tipo === classTipo;
        });
    }, [data.schedule_type, data.class_id, classes, modules]);

    // Reset module_id when class changes if the selected module doesn't match the new class tipo
    useEffect(() => {
        if (data.class_id && data.module_id) {
            const selectedClass = classes?.find(c => String(c.id) === String(data.class_id));
            if (selectedClass) {
                const selectedModule = modules?.find(m => String(m.id) === String(data.module_id));
                if (!selectedModule || selectedModule.tipo !== selectedClass.tipo) {
                    setData('module_id', '');
                }
            }
        } else if (!data.class_id && data.module_id) {
            setData('module_id', '');
        }
    }, [data.class_id]); // Only react to class changes — module_id is an output, not a trigger

    const getTraineeName = (trainee) => {
        if (trainee?.user?.name) return trainee.user.name;
        if (trainee?.candidate?.nome_completo) return trainee.candidate.nome_completo;
        return 'Formando #' + trainee?.id;
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Criar Agendamento" />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <h2 className="font-semibold text-2xl text-neutral-900 leading-tight">Criar Agendamento</h2>
                        <SecondaryButton href={route(isTrainer ? 'academy.trainer.schedule.index' : 'academy.schedule.index')}>Voltar</SecondaryButton>
                    </div>

                    {/* Form */}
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
                                        <span className="ml-2">Aula (para uma turma)</span>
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
                                        <span className="ml-2">Outro (reunião, etc.)</span>
                                    </label>
                                </div>
                                <InputError message={errors.schedule_type} />
                            </div>

                            {/* Title */}
                            <div>
                                <label className="block text-sm font-medium text-neutral-800 mb-2">
                                    Título *
                                </label>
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
                                        <label className="block text-sm font-medium text-neutral-800 mb-2">
                                            Turma *
                                        </label>
                                        <select
                                            value={String(data.class_id || '')}
                                            onChange={handleClassChange}
                                            required
                                            className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                        >
                                            <option value="">Selecionar Turma</option>
                                            {classes?.map((classItem) => (
                                                <option key={classItem.id} value={String(classItem.id)}>
                                                    {classItem.nome}
                                                </option>
                                            ))}
                                        </select>
                                        <InputError message={errors.class_id} />
                                    </div>
                                    <div>
                                        <label className="block text-sm font-medium text-neutral-800 mb-2">
                                            Módulo *
                                        </label>
                                        <select
                                            key={`module-select-${data.class_id}`}
                                            value={String(data.module_id || '')}
                                            onChange={(e) => {
                                                const moduleId = e.target.value;
                                                setData('module_id', moduleId);
                                            }}
                                            required
                                            disabled={!data.class_id}
                                            className={`w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500 ${!data.class_id ? 'bg-neutral-50 cursor-not-allowed' : ''}`}
                                        >
                                            <option value="">
                                                {!data.class_id ? 'Selecione uma Turma primeiro' : 'Selecionar Módulo'}
                                            </option>
                                            {filteredModules && filteredModules.length > 0 ? (
                                                filteredModules.map((module) => (
                                                    <option key={module.id} value={String(module.id)}>
                                                        {module.nome}
                                                    </option>
                                                ))
                                            ) : data.class_id ? (
                                                <option value="" disabled>Nenhum módulo disponível para este tipo de turma</option>
                                            ) : null}
                                        </select>
                                        <InputError message={errors.module_id} />
                                    </div>
                                    {/* Day's document (LF-258): issued to the trainee when they finish this day's test. */}
                                    <div className="md:col-span-2">
                                        <label className="block text-sm font-medium text-neutral-800 mb-2">
                                            Documento do dia (opcional)
                                        </label>
                                        <select
                                            value={String(data.document_id || '')}
                                            onChange={(e) => setData('document_id', e.target.value)}
                                            className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                        >
                                            <option value="">Sem documento</option>
                                            {documents?.map((doc) => (
                                                <option key={doc.id} value={String(doc.id)}>
                                                    {doc.name}
                                                </option>
                                            ))}
                                        </select>
                                        <p className="mt-1 text-xs text-neutral-600">
                                            Enviado automaticamente ao formando quando este concluir o teste deste dia.
                                        </p>
                                        <InputError message={errors.document_id} />
                                    </div>
                                </div>
                            )}

                            {/* Other-specific fields */}
                            {data.schedule_type === 'other' && (
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4 p-4 bg-green-50 rounded-lg">
                                    <div>
                                        <label className="block text-sm font-medium text-neutral-800 mb-2">
                                            Formador {isTrainer ? '(Eu)' : '(opcional)'}
                                        </label>
                                        {isTrainer ? (
                                            <>
                                                <div className="w-full rounded-lg border-neutral-200 shadow-sm bg-neutral-50 px-3 py-2 text-neutral-800">
                                                    {trainers?.[0]?.user?.name || 'Eu'}
                                                </div>
                                                {/* Hidden input to ensure formador_id is sent */}
                                                <input type="hidden" name="formador_id" value={data.formador_id} />
                                            </>
                                        ) : (
                                            <select
                                                value={data.formador_id}
                                                onChange={(e) => setData('formador_id', e.target.value)}
                                                className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                            >
                                                <option value="">Sem formador específico</option>
                                                {trainers?.map((trainer) => (
                                                    <option key={trainer.id} value={trainer.id}>
                                                        {trainer.user?.name}
                                                        {trainer.role_label ? ` (${trainer.role_label})` : ''}
                                                    </option>
                                                ))}
                                            </select>
                                        )}
                                        <InputError message={errors.formador_id} />
                                    </div>
                                    <div>
                                        <label className="block text-sm font-medium text-neutral-800 mb-2">
                                            Formando (opcional)
                                        </label>
                                        <select
                                            value={data.trainee_id}
                                            onChange={(e) => setData('trainee_id', e.target.value)}
                                            className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                        >
                                            <option value="">Sem formando específico</option>
                                            {trainees?.map((trainee) => (
                                                <option key={trainee.id} value={trainee.id}>
                                                    {getTraineeName(trainee)}
                                                </option>
                                            ))}
                                        </select>
                                        <InputError message={errors.trainee_id} />
                                    </div>
                                </div>
                            )}

                            {/* Description */}
                            <div>
                                <label className="block text-sm font-medium text-neutral-800 mb-2">
                                    Descrição
                                </label>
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
                                <label className="block text-sm font-medium text-neutral-800 mb-2">
                                    Sessões *
                                </label>
                                <SessionEditor
                                    sessions={data.sessions}
                                    onChange={(next) => setData('sessions', next)}
                                    errors={errors}
                                />
                                <InputError message={errors.sessions} />
                            </div>

                            {/* Location */}
                            <div>
                                <label className="block text-sm font-medium text-neutral-800 mb-2">
                                    Local
                                </label>
                                <TextInput
                                    value={data.location}
                                    onChange={(e) => setData('location', e.target.value)}
                                    className="w-full"
                                    placeholder="Ex: Sala 1, Online via Zoom, etc."
                                />
                                <InputError message={errors.location} />
                            </div>

                            {/* Info Box */}
                            <div className="bg-blue-50 border border-blue-200 rounded-lg p-4">
                                <p className="text-sm text-blue-800">
                                    <strong>Nota:</strong> Ao criar o agendamento, os formandos e formadores envolvidos receberão uma notificação por email.
                                </p>
                            </div>

                            {/* Submit */}
                            <div className="flex justify-end gap-4">
                                <Link href={route(isTrainer ? 'academy.trainer.schedule.index' : 'academy.schedule.index')}>
                                    <SecondaryButton type="button">Cancelar</SecondaryButton>
                                </Link>
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? 'A criar...' : 'Criar Agendamento'}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

