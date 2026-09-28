import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import InputError from '@/Components/InputError';

export default function Assign({ auth, quiz, classes, trainees }) {
    // Detect if we're in the trainer context based on URL
    const isTrainerContext = typeof window !== 'undefined' && window.location.pathname.includes('/academia/formador/');
    const routePrefix = isTrainerContext ? 'academy.trainer.quizzes' : 'academy.quizzes';
    
    // Determine creator display text
    const getCreatorDisplay = () => {
        if (quiz.is_created_by_current_user) {
            return <span className="text-neutral-800 font-medium">Eu</span>;
        }
        if (quiz.is_academy_director_quiz) {
            return <span className="text-accent-ink font-semibold">Diretor da Academia</span>;
        }
        return quiz.trainer?.user?.name || '-';
    };

    const [assignmentType, setAssignmentType] = useState('class'); // 'class' or 'trainees'

    const { data, setData, post, processing, errors, reset } = useForm({
        class_id: '',
        trainee_ids: [],
        available_from: '',
        available_until: '',
    });

    const handleSubmit = (e) => {
        e.preventDefault();
        post(route(`${routePrefix}.assign`, quiz.id), {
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
            <Head title={`Atribuir Teste de Avaliação - ${quiz.titulo}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <div>
                            <div className="flex items-center gap-3">
                                <h2 className="font-semibold text-2xl text-neutral-900 leading-tight">Atribuir Teste de Avaliação</h2>
                                {quiz.is_academy_director_quiz && !quiz.is_created_by_current_user && (
                                    <span className="inline-block px-3 py-1 rounded-full text-sm font-semibold bg-accent-light text-accent-ink">
                                        Diretor Academia
                                    </span>
                                )}
                            </div>
                            <p className="text-neutral-700 mt-1">{quiz.titulo}</p>
                        </div>
                        <SecondaryButton href={route(`${routePrefix}.show`, quiz.id)}>Voltar ao Teste de Avaliação</SecondaryButton>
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
                                    Os testes de avaliação são <strong>automaticamente enviados</strong> aos formandos quando uma aula do módulo correspondente é marcada como concluída.
                                </p>
                                <p className="text-sm text-amber-700 mt-2">
                                    Use esta opção de atribuição manual apenas para <strong>casos especiais</strong>, como:
                                </p>
                                <ul className="text-sm text-amber-700 mt-1 ml-4 list-disc">
                                    <li>Dar acesso antecipado a um teste de avaliação (antes da aula)</li>
                                    <li>Atribuir a formandos específicos com prazos diferentes</li>
                                    <li>Permitir nova tentativa a um formando</li>
                                </ul>
                            </div>
                        </div>
                    </div>

                    {/* Quiz Info */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Informações do Teste de Avaliação</h3>
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-4">
                            <div>
                                <p className="text-sm text-neutral-600">Módulo</p>
                                <p className="font-medium">{quiz.module?.nome || '-'}</p>
                            </div>
                            <div>
                                <p className="text-sm text-neutral-600">Criado por</p>
                                <p className="font-medium">
                                    {getCreatorDisplay()}
                                </p>
                            </div>
                            <div>
                                <p className="text-sm text-neutral-600">Pontuação Máxima</p>
                                <p className="font-medium">{quiz.pontuacao_maxima || 0} pontos</p>
                            </div>
                        </div>

                        {/* Sections and Questions Info */}
                        {quiz.sections && quiz.sections.length > 0 ? (
                            <div className="mt-6 pt-6 border-t border-neutral-100">
                                <div className="flex items-center gap-2 mb-4">
                                    <h4 className="text-md font-semibold text-neutral-900">Estrutura do Teste de Avaliação</h4>
                                    <span className="px-2 py-1 bg-blue-100 text-blue-800 rounded-lg text-xs font-medium">
                                        {quiz.sections.length} {quiz.sections.length === 1 ? 'secção' : 'secções'}
                                    </span>
                                    <span className="px-2 py-1 bg-neutral-50 text-neutral-900 rounded-lg text-xs font-medium">
                                        {quiz.questions?.length || 0} {quiz.questions?.length === 1 ? 'pergunta' : 'perguntas'}
                                    </span>
                                </div>
                                <div className="space-y-3">
                                    {quiz.sections.map((section, index) => {
                                        const sectionQuestions = section.questions || [];
                                        return (
                                            <div key={section.id} className="border border-blue-200 rounded-lg p-4 bg-blue-50">
                                                <div className="flex items-start justify-between">
                                                    <div className="flex-1">
                                                        <h5 className="font-semibold text-blue-900 mb-1">
                                                            {section.titulo || `Secção ${index + 1}`}
                                                        </h5>
                                                        {section.descricao && (
                                                            <p className="text-sm text-blue-700 mb-2">{section.descricao}</p>
                                                        )}
                                                        <div className="flex items-center gap-2">
                                                            <span className="text-xs text-blue-600">
                                                                {sectionQuestions.length} {sectionQuestions.length === 1 ? 'pergunta' : 'perguntas'}
                                                            </span>
                                                            {sectionQuestions.length > 0 && (
                                                                <span className="text-xs text-neutral-600">
                                                                    • {sectionQuestions.reduce((sum, q) => sum + (parseFloat(q.pontuacao) || 0), 0)} pontos
                                                                </span>
                                                            )}
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        );
                                    })}
                                </div>
                            </div>
                        ) : (
                            <div className="mt-4 pt-4 border-t border-neutral-100">
                                <p className="text-sm text-neutral-700">
                                    <strong>Questões:</strong> {quiz.questions?.length || 0} {quiz.questions?.length === 1 ? 'pergunta' : 'perguntas'} total
                                </p>
                            </div>
                        )}
                    </div>

                    {/* Existing Assignments */}
                    {quiz.assignments && quiz.assignments.length > 0 && (
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                            <h3 className="text-lg font-semibold mb-4">Atribuições Existentes</h3>
                            <div className="space-y-2">
                                {quiz.assignments.map((assignment) => (
                                    <div key={assignment.id} className="flex items-center justify-between p-3 bg-neutral-50 rounded-lg">
                                        <div>
                                            {assignment.academy_class ? (
                                                <span className="font-medium">Turma: {assignment.academy_class.nome}</span>
                                            ) : assignment.trainee ? (
                                                <span className="font-medium">Formando: {getTraineeName(assignment.trainee)}</span>
                                            ) : '-'}
                                        </div>
                                        <div className="text-sm text-neutral-600">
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
                                <label className="block text-sm font-medium text-neutral-800 mb-2">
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
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">
                                        Selecionar Turma *
                                    </label>
                                    <select
                                        value={data.class_id}
                                        onChange={(e) => setData('class_id', e.target.value)}
                                        required
                                        className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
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
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">
                                        Selecionar Formandos *
                                    </label>

                                    {(!trainees || trainees.length === 0) ? (
                                        <div className="bg-amber-50 border border-amber-200 rounded-lg p-4">
                                            <div className="flex items-start gap-3">
                                                <svg className="w-5 h-5 text-amber-600 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                                </svg>
                                                <div>
                                                    <h4 className="font-semibold text-amber-800">Nenhum formando disponível</h4>
                                                    <p className="text-sm text-amber-700 mt-1">
                                                        Não existem formandos inscritos nas suas turmas. Para atribuir este teste de avaliação a formandos específicos, primeiro precisa de ter formandos inscritos numa das suas turmas.
                                                    </p>
                                                </div>
                                            </div>
                                        </div>
                                    ) : (
                                        <>
                                            <select
                                                multiple
                                                value={data.trainee_ids.map(String)}
                                                onChange={(e) => {
                                                    const selected = Array.from(e.target.selectedOptions, option => parseInt(option.value));
                                                    // Remove duplicates
                                                    const uniqueSelected = [...new Set(selected)];
                                                    setData('trainee_ids', uniqueSelected);
                                                }}
                                                required
                                                className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500 min-h-[150px]"
                                            >
                                                {trainees.map((trainee) => {
                                            // Check if trainee is already assigned
                                            const isAlreadyAssigned = quiz.assignments?.some(
                                                assignment => assignment.trainee_id === trainee.id
                                            );
                                            return (
                                                <option 
                                                    key={trainee.id} 
                                                    value={trainee.id}
                                                    disabled={isAlreadyAssigned}
                                                    style={isAlreadyAssigned ? { color: '#9CA3AF', fontStyle: 'italic' } : {}}
                                                >
                                                    {getTraineeName(trainee)} - {trainee.user?.email || trainee.candidate?.email}
                                                    {isAlreadyAssigned && ' (já atribuído)'}
                                                </option>
                                            );
                                        })}
                                            </select>
                                            <p className="text-xs text-neutral-600 mt-1">Segure Ctrl (Cmd no Mac) para selecionar múltiplos. Formandos já atribuídos aparecem a cinzento.</p>
                                            <InputError message={errors.trainee_ids} />
                                        </>
                                    )}
                                </div>
                            )}

                            {/* Dates */}
                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div>
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">
                                        Disponível a partir de
                                    </label>
                                    <input
                                        type="date"
                                        value={data.available_from}
                                        onChange={(e) => setData('available_from', e.target.value)}
                                        className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                    />
                                    <p className="text-xs text-neutral-600 mt-1">Deixe vazio para disponibilizar imediatamente</p>
                                    <InputError message={errors.available_from} />
                                </div>

                                <div>
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">
                                        Prazo (opcional)
                                    </label>
                                    <input
                                        type="date"
                                        value={data.available_until}
                                        onChange={(e) => setData('available_until', e.target.value)}
                                        className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                    />
                                    <InputError message={errors.available_until} />
                                </div>
                            </div>

                            {/* Info Box */}
                            <div className="bg-blue-50 border border-blue-200 rounded-lg p-4">
                                <p className="text-sm text-blue-800">
                                    <strong>Nota:</strong> Ao atribuir o teste de avaliação, os formandos selecionados receberão uma notificação por email informando que têm um novo teste de avaliação disponível.
                                </p>
                            </div>

                            {/* Submit */}
                            <div className="flex justify-end gap-4">
                                <Link href={route(`${routePrefix}.show`, quiz.id)}>
                                    <SecondaryButton type="button">Cancelar</SecondaryButton>
                                </Link>
                                <PrimaryButton type="submit" disabled={processing}>
                                    {processing ? 'A atribuir...' : 'Atribuir Teste de Avaliação'}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

