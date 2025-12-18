import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import InputError from '@/Components/InputError';

export default function Assign({ auth, quiz, classes, trainees }) {
    const [assignmentType, setAssignmentType] = useState('class'); // 'class' or 'trainees'
    
    const { data, setData, post, processing, errors, reset } = useForm({
        class_id: '',
        trainee_ids: [],
        available_from: '',
        available_until: '',
    });

    const handleSubmit = (e) => {
        e.preventDefault();
        post(route('academy.quizzes.assign', quiz.id), {
            onSuccess: () => reset(),
        });
    };

    const getTraineeName = (trainee) => {
        if (trainee?.user?.name) return trainee.user.name;
        if (trainee?.candidate?.nome_completo) return trainee.candidate.nome_completo;
        return 'Formando #' + trainee?.id;
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`Atribuir Quiz - ${quiz.titulo}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <div>
                            <h2 className="font-semibold text-2xl text-gray-800 leading-tight">Atribuir Quiz</h2>
                            <p className="text-gray-600 mt-1">{quiz.titulo}</p>
                        </div>
                        <Link href={route('academy.quizzes.show', quiz.id)}>
                            <SecondaryButton>Voltar ao Quiz</SecondaryButton>
                        </Link>
                    </div>

                    {/* Automatic Assignment Warning */}
                    <div className="bg-amber-50 border border-amber-200 rounded-lg p-4 mb-6">
                        <div className="flex items-start gap-3">
                            <svg className="w-6 h-6 text-amber-600 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                            </svg>
                            <div>
                                <h4 className="font-semibold text-amber-800">Atribuição Automática</h4>
                                <p className="text-sm text-amber-700 mt-1">
                                    Os quizzes são <strong>automaticamente enviados</strong> aos formandos quando uma aula do módulo correspondente é marcada como concluída.
                                </p>
                                <p className="text-sm text-amber-700 mt-2">
                                    Use esta opção de atribuição manual apenas para <strong>casos especiais</strong>, como:
                                </p>
                                <ul className="text-sm text-amber-700 mt-1 ml-4 list-disc">
                                    <li>Dar acesso antecipado a um quiz (antes da aula)</li>
                                    <li>Atribuir a formandos específicos com prazos diferentes</li>
                                    <li>Permitir nova tentativa a um formando</li>
                                </ul>
                            </div>
                        </div>
                    </div>

                    {/* Quiz Info */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Informações do Quiz</h3>
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                            <div>
                                <p className="text-sm text-gray-500">Módulo</p>
                                <p className="font-medium">{quiz.module?.nome || '-'}</p>
                            </div>
                            <div>
                                <p className="text-sm text-gray-500">Criado por</p>
                                <p className="font-medium">{quiz.trainer?.user?.name || '-'}</p>
                            </div>
                            <div>
                                <p className="text-sm text-gray-500">Questões</p>
                                <p className="font-medium">{quiz.questions?.length || 0}</p>
                            </div>
                        </div>
                    </div>

                    {/* Existing Assignments */}
                    {quiz.assignments && quiz.assignments.length > 0 && (
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                            <h3 className="text-lg font-semibold mb-4">Atribuições Existentes</h3>
                            <div className="space-y-2">
                                {quiz.assignments.map((assignment) => (
                                    <div key={assignment.id} className="flex items-center justify-between p-3 bg-gray-50 rounded-lg">
                                        <div>
                                            {assignment.academy_class ? (
                                                <span className="font-medium">Turma: {assignment.academy_class.nome}</span>
                                            ) : assignment.trainee ? (
                                                <span className="font-medium">Formando: {getTraineeName(assignment.trainee)}</span>
                                            ) : '-'}
                                        </div>
                                        <div className="text-sm text-gray-500">
                                            {assignment.available_from && `De: ${new Date(assignment.available_from).toLocaleDateString('pt-PT')}`}
                                            {assignment.available_until && ` - Até: ${new Date(assignment.available_until).toLocaleDateString('pt-PT')}`}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* Assignment Form */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        <h3 className="text-lg font-semibold mb-4">Nova Atribuição</h3>
                        
                        <form onSubmit={handleSubmit} className="space-y-6">
                            {/* Assignment Type */}
                            <div>
                                <label className="block text-sm font-medium text-gray-700 mb-2">
                                    Tipo de Atribuição
                                </label>
                                <div className="flex gap-4">
                                    <label className="flex items-center">
                                        <input
                                            type="radio"
                                            value="class"
                                            checked={assignmentType === 'class'}
                                            onChange={(e) => {
                                                setAssignmentType(e.target.value);
                                                setData({ ...data, class_id: '', trainee_ids: [] });
                                            }}
                                            className="mr-2"
                                        />
                                        <span>Turma Inteira</span>
                                    </label>
                                    <label className="flex items-center">
                                        <input
                                            type="radio"
                                            value="trainees"
                                            checked={assignmentType === 'trainees'}
                                            onChange={(e) => {
                                                setAssignmentType(e.target.value);
                                                setData({ ...data, class_id: '', trainee_ids: [] });
                                            }}
                                            className="mr-2"
                                        />
                                        <span>Formandos Específicos</span>
                                    </label>
                                </div>
                            </div>

                            {/* Class Selection */}
                            {assignmentType === 'class' && (
                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-2">
                                        Selecionar Turma *
                                    </label>
                                    <select
                                        value={data.class_id}
                                        onChange={(e) => setData('class_id', e.target.value)}
                                        required
                                        className="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                    >
                                        <option value="">Selecione uma turma</option>
                                        {classes?.map((classItem) => (
                                            <option key={classItem.id} value={classItem.id}>
                                                {classItem.nome}
                                            </option>
                                        ))}
                                    </select>
                                    <InputError message={errors.class_id} />
                                </div>
                            )}

                            {/* Trainees Selection */}
                            {assignmentType === 'trainees' && (
                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-2">
                                        Selecionar Formandos *
                                    </label>
                                    <select
                                        multiple
                                        value={data.trainee_ids.map(String)}
                                        onChange={(e) => {
                                            const selected = Array.from(e.target.selectedOptions, option => parseInt(option.value));
                                            setData('trainee_ids', selected);
                                        }}
                                        required
                                        className="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500 min-h-[150px]"
                                    >
                                        {trainees?.map((trainee) => (
                                            <option key={trainee.id} value={trainee.id}>
                                                {getTraineeName(trainee)} - {trainee.user?.email || trainee.candidate?.email}
                                            </option>
                                        ))}
                                    </select>
                                    <p className="text-xs text-gray-500 mt-1">Segure Ctrl (Cmd no Mac) para selecionar múltiplos</p>
                                    <InputError message={errors.trainee_ids} />
                                </div>
                            )}

                            {/* Dates */}
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-2">
                                        Disponível a partir de
                                    </label>
                                    <input
                                        type="date"
                                        value={data.available_from}
                                        onChange={(e) => setData('available_from', e.target.value)}
                                        className="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                    />
                                    <p className="text-xs text-gray-500 mt-1">Deixe vazio para disponibilizar imediatamente</p>
                                    <InputError message={errors.available_from} />
                                </div>

                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-2">
                                        Prazo (opcional)
                                    </label>
                                    <input
                                        type="date"
                                        value={data.available_until}
                                        onChange={(e) => setData('available_until', e.target.value)}
                                        className="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                    />
                                    <InputError message={errors.available_until} />
                                </div>
                            </div>

                            {/* Info Box */}
                            <div className="bg-blue-50 border border-blue-200 rounded-lg p-4">
                                <p className="text-sm text-blue-800">
                                    <strong>Nota:</strong> Ao atribuir o quiz, os formandos selecionados receberão uma notificação por email informando que têm um novo quiz disponível.
                                </p>
                            </div>

                            {/* Submit */}
                            <div className="flex justify-end gap-4">
                                <Link href={route('academy.quizzes.show', quiz.id)}>
                                    <SecondaryButton type="button">Cancelar</SecondaryButton>
                                </Link>
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? 'A atribuir...' : 'Atribuir Quiz'}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

