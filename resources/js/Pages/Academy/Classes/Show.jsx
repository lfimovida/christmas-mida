import React, { useState, useEffect } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import SecondaryButton from '@/Components/SecondaryButton';
import PrimaryButton from '@/Components/PrimaryButton';
import DangerButton from '@/Components/DangerButton';
import Modal from '@/Components/Modal';
import { handleToast } from '@/Components/toast';
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

export default function Show({ auth, class: classItem, availableTrainees = [], isTrainer = false, isAcademyDirector = false, canEdit = false }) {
    const [showEnrollForm, setShowEnrollForm] = useState(false);
    // Confirmation modal state (replaces native confirm()): { title, message, confirmText, danger, onConfirm }
    const [confirmState, setConfirmState] = useState(null);
    const { data, setData, post, processing, reset } = useForm({
        trainee_ids: [],
    });

    // LF-8 — seleção de formandos: pesquisa + checkboxes (clicar alterna cada um,
    // sem Ctrl e sem perder a seleção), em vez da caixa de lista com Ctrl.
    const [traineeSearch, setTraineeSearch] = useState('');
    const traineeLabel = (t) => t.user?.name || t.candidate?.nome_completo || 'N/A';
    const traineeEmail = (t) => t.user?.email || t.candidate?.email || '';
    const filteredTrainees = availableTrainees.filter((t) => {
        const q = traineeSearch.trim().toLowerCase();
        return q === '' || `${traineeLabel(t)} ${traineeEmail(t)}`.toLowerCase().includes(q);
    });
    const toggleTrainee = (id) => {
        setData('trainee_ids', data.trainee_ids.includes(id)
            ? data.trainee_ids.filter((x) => x !== id)
            : [...data.trainee_ids, id]);
    };
    const selectAllFiltered = () => {
        const ids = filteredTrainees.map((t) => t.id);
        setData('trainee_ids', Array.from(new Set([...data.trainee_ids, ...ids])));
    };
    const clearSelection = () => setData('trainee_ids', []);

    const { flash } = usePage().props;
    useEffect(() => {
        if (flash?.success) {
            handleToast({ type: 'success', message: flash.success });
        }
        if (flash?.error) {
            handleToast({ type: 'error', message: flash.error });
        }
    }, [flash]);

    // Helper function to get creator display text
    const getCreatorDisplay = () => {
        if (classItem.is_created_by_current_user) {
            return <span className="text-neutral-800 font-medium">Eu</span>;
        }
        if (classItem.is_academy_director_class) {
            return <span className="text-accent-ink font-semibold">Diretor da Academia</span>;
        }
        return classItem.trainer?.user?.name || '-';
    };

    const getStatusBadge = (status) => {
        const colors = {
            completed: 'bg-green-100 text-green-800',
            in_progress: 'bg-blue-100 text-blue-800',
            cancelled: 'bg-red-100 text-red-800',
            scheduled: 'bg-yellow-100 text-yellow-800',
            enrolled: 'bg-blue-100 text-blue-800',
            dropped: 'bg-red-100 text-red-800',
        };
        const labels = {
            completed: 'Concluído',
            in_progress: 'Em Curso',
            cancelled: 'Cancelado',
            scheduled: 'Agendado',
            enrolled: 'Inscrito',
            dropped: 'Desistiu',
        };
        return (
            <span className={`px-2 py-1 rounded-full text-xs font-semibold ${colors[status] || 'bg-neutral-50 text-neutral-900'}`}>
                {labels[status] || status}
            </span>
        );
    };

    const getTipoLabel = (tipo) => {
        const labels = {
            consultor: 'Consultor',
            diretor_equipa: 'Diretor de Equipa',
            diretor_distrito: 'Diretor de Distrito',
        };
        return labels[tipo] || tipo;
    };

    const handleEnroll = (e) => {
        e.preventDefault();
        if (data.trainee_ids.length === 0) {
            handleToast({ message: 'Selecione pelo menos um formando.', type: 'warning' });
            return;
        }
        const enrollRoute = isTrainer ? 'academy.trainer.classes.enroll' : 'academy.classes.enroll';
        post(route(enrollRoute, classItem.id), {
            onSuccess: () => {
                reset();
                setTraineeSearch('');
                setShowEnrollForm(false);
            },
        });
    };

    const handleUnenroll = (enrollmentId) => {
        setConfirmState({
            title: 'Remover formando',
            message: 'Tem a certeza que deseja remover este formando da turma?',
            confirmText: 'Remover',
            danger: true,
            onConfirm: () => {
                const unenrollRoute = isTrainer ? 'academy.trainer.classes.unenroll' : 'academy.classes.unenroll';
                router.delete(route(unenrollRoute, { id: classItem.id, enrollmentId }));
            },
        });
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Detalhes da Turma" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <h2 className="font-semibold text-2xl text-neutral-900 leading-tight">{classItem.nome}</h2>
                        <div className="flex gap-2">
                            {canEdit && (
                                <SecondaryButton href={route(isTrainer ? 'academy.trainer.classes.edit' : 'academy.classes.edit', classItem.id)}>Editar</SecondaryButton>
                            )}
                            <SecondaryButton href={isTrainer ? route('academy.trainer.classes.index') : route('academy.classes.index')}>Voltar</SecondaryButton>
                        </div>
                    </div>

                    {/* Class Info */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Informações da Turma</h3>
                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                            <div>
                                <p className="text-sm text-neutral-600">Tipo</p>
                                <p className="font-medium">{getTipoLabel(classItem.tipo)}</p>
                            </div>
                            <div>
                                <p className="text-sm text-neutral-600">Formador</p>
                                <p className="font-medium">{getCreatorDisplay()}</p>
                                {classItem.additional_trainers?.length > 0 && (
                                    <p className="text-sm text-neutral-700 mt-1">
                                        Outros formadores:{' '}
                                        {classItem.additional_trainers
                                            .map((t) => t.user?.name)
                                            .filter(Boolean)
                                            .join(', ')}
                                    </p>
                                )}
                            </div>
                            <div>
                                <p className="text-sm text-neutral-600">Estado</p>
                                {getStatusBadge(classItem.status)}
                            </div>
                            <div>
                                <p className="text-sm text-neutral-600">Data Início</p>
                                <p className="font-medium">
                                    {classItem.start_date ? new Date(classItem.start_date).toLocaleDateString('pt-PT') : '-'}
                                </p>
                            </div>
                            <div>
                                <p className="text-sm text-neutral-600">Data Fim</p>
                                <p className="font-medium">
                                    {classItem.end_date ? new Date(classItem.end_date).toLocaleDateString('pt-PT') : '-'}
                                </p>
                            </div>
                            <div>
                                <p className="text-sm text-neutral-600">Total de Formandos</p>
                                <p className="font-medium">{classItem.enrollments?.length || 0}</p>
                            </div>
                        </div>
                    </div>

                    {/* Enrollments */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        <div className="flex justify-between items-center mb-4">
                            <h3 className="text-lg font-semibold">Formandos Inscritos</h3>
                            {(isAcademyDirector || isTrainer) && (
                                <PrimaryButton onClick={() => setShowEnrollForm(!showEnrollForm)}>
                                    {showEnrollForm ? 'Cancelar' : '+ Adicionar Formandos'}
                                </PrimaryButton>
                            )}
                        </div>

                        {/* Enroll Form */}
                        {showEnrollForm && (
                            <div className="mb-6 p-4 bg-neutral-50 rounded-lg">
                                <form onSubmit={handleEnroll}>
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">
                                        Selecionar Formandos para Inscrever
                                    </label>
                                    {availableTrainees.length > 0 ? (
                                        <>
                                            {/* Pesquisa */}
                                            <input
                                                type="text"
                                                value={traineeSearch}
                                                onChange={(e) => setTraineeSearch(e.target.value)}
                                                placeholder="Pesquisar por nome ou email..."
                                                className={cn(fieldClass(), "bg-white border-neutral-300 w-full mb-2")}
                                            />

                                            {/* Contador + atalhos */}
                                            <div className="flex justify-between items-center text-xs text-neutral-600 mb-1">
                                                <span>{data.trainee_ids.length} selecionado(s)</span>
                                                <div className="space-x-3">
                                                    <button
                                                        type="button"
                                                        onClick={selectAllFiltered}
                                                        className="text-blue-600 hover:underline"
                                                    >
                                                        Selecionar todos{traineeSearch.trim() !== '' ? ' (filtrados)' : ''}
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={clearSelection}
                                                        disabled={data.trainee_ids.length === 0}
                                                        className="text-neutral-700 hover:underline disabled:opacity-40 disabled:no-underline"
                                                    >
                                                        Limpar
                                                    </button>
                                                </div>
                                            </div>

                                            {/* Lista de checkboxes */}
                                            <div className="max-h-64 overflow-y-auto border border-neutral-200 rounded-lg divide-y divide-neutral-50 bg-white">
                                                {filteredTrainees.length > 0 ? (
                                                    filteredTrainees.map((trainee) => {
                                                        const checked = data.trainee_ids.includes(trainee.id);
                                                        return (
                                                            <label
                                                                key={trainee.id}
                                                                className={`flex items-center gap-3 px-3 py-2 cursor-pointer hover:bg-neutral-50 ${checked ? 'bg-blue-50' : ''}`}
                                                            >
                                                                <input
                                                                    type="checkbox"
                                                                    checked={checked}
                                                                    onChange={() => toggleTrainee(trainee.id)}
                                                                    className="rounded-none border-neutral-200 text-blue-600 focus:ring-blue-500"
                                                                />
                                                                <span className="min-w-0">
                                                                    <span className="block font-medium text-neutral-900 truncate">{traineeLabel(trainee)}</span>
                                                                    <span className="block text-xs text-neutral-600 truncate">{traineeEmail(trainee)}</span>
                                                                </span>
                                                            </label>
                                                        );
                                                    })
                                                ) : (
                                                    <p className="px-3 py-3 text-sm text-neutral-600">Nenhum formando corresponde à pesquisa.</p>
                                                )}
                                            </div>

                                            <PrimaryButton type="submit" disabled={processing || data.trainee_ids.length === 0} className="mt-3">
                                                {processing ? 'A inscrever...' : `Inscrever Selecionados${data.trainee_ids.length > 0 ? ` (${data.trainee_ids.length})` : ''}`}
                                            </PrimaryButton>
                                        </>
                                    ) : (
                                        <p className="text-neutral-600">Não há formandos disponíveis para inscrever.</p>
                                    )}
                                </form>
                            </div>
                        )}

                        {classItem.enrollments && classItem.enrollments.length > 0 ? (
                            <>
                                {/* Mobile Cards */}
                                <div className="block sm:hidden space-y-4">
                                    {classItem.enrollments.map((enrollment) => (
                                        <div key={enrollment.id} className="border border-neutral-100 rounded-lg p-4">
                                            <div className="flex justify-between items-start mb-2">
                                                <h4 className="font-semibold">
                                                    {enrollment.trainee?.user?.name || enrollment.trainee?.candidate?.nome_completo || 'N/A'}
                                                </h4>
                                                {getStatusBadge(enrollment.status)}
                                            </div>
                                            <p className="text-sm text-neutral-700 mb-1">
                                                {enrollment.trainee?.user?.email || enrollment.trainee?.candidate?.email}
                                            </p>
                                            <p className="text-sm text-neutral-700">
                                                Presenças: {enrollment.attendance_count} | Faltas: {enrollment.absences_count}
                                            </p>
                                            {isAcademyDirector && (
                                                <div className="mt-3">
                                                    <DangerButton
                                                        className="text-sm w-full"
                                                        onClick={() => handleUnenroll(enrollment.id)}
                                                    >
                                                        Remover
                                                    </DangerButton>
                                                </div>
                                            )}
                                        </div>
                                    ))}
                                </div>

                                {/* Desktop Table */}
                                <div className="hidden sm:block overflow-x-auto">
                                    <table className="min-w-full divide-y divide-neutral-100">
                                        <thead>
                                            <tr>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Nome</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Email</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Presenças</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Faltas</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Estado</th>
                                                {isAcademyDirector && (
                                                    <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Ações</th>
                                                )}
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-neutral-100">
                                            {classItem.enrollments.map((enrollment) => (
                                                <tr key={enrollment.id} className="hover:bg-neutral-50">
                                                    <td className="px-4 py-4 whitespace-nowrap">
                                                        {enrollment.trainee?.user?.name || enrollment.trainee?.candidate?.nome_completo || 'N/A'}
                                                    </td>
                                                    <td className="px-4 py-4 whitespace-nowrap">
                                                        {enrollment.trainee?.user?.email || enrollment.trainee?.candidate?.email}
                                                    </td>
                                                    <td className="px-4 py-4 whitespace-nowrap">{enrollment.attendance_count}</td>
                                                    <td className="px-4 py-4 whitespace-nowrap">{enrollment.absences_count}</td>
                                                    <td className="px-4 py-4 whitespace-nowrap">{getStatusBadge(enrollment.status)}</td>
                                                    {isAcademyDirector && (
                                                        <td className="px-4 py-4 whitespace-nowrap">
                                                            <DangerButton
                                                                className="text-sm"
                                                                onClick={() => handleUnenroll(enrollment.id)}
                                                            >
                                                                Remover
                                                            </DangerButton>
                                                        </td>
                                                    )}
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </>
                        ) : (
                            <p className="text-neutral-600 text-center py-8">Nenhum formando inscrito nesta turma.</p>
                        )}
                    </div>
                </div>
            </div>

            {/* Confirmation modal (replaces native confirm()) */}
            <Modal show={!!confirmState} onClose={() => setConfirmState(null)} maxWidth="md">
                {confirmState && (
                    <div className="p-6">
                        <h3 className="text-lg font-semibold text-neutral-900 mb-4">{confirmState.title}</h3>
                        <p className="text-neutral-700 mb-6">{confirmState.message}</p>
                        <div className="flex justify-end gap-4">
                            <SecondaryButton onClick={() => setConfirmState(null)}>Cancelar</SecondaryButton>
                            {confirmState.danger ? (
                                <DangerButton
                                    onClick={() => {
                                        const cb = confirmState.onConfirm;
                                        setConfirmState(null);
                                        cb && cb();
                                    }}
                                >
                                    {confirmState.confirmText || 'Continuar'}
                                </DangerButton>
                            ) : (
                                <PrimaryButton
                                    onClick={() => {
                                        const cb = confirmState.onConfirm;
                                        setConfirmState(null);
                                        cb && cb();
                                    }}
                                >
                                    {confirmState.confirmText || 'Continuar'}
                                </PrimaryButton>
                            )}
                        </div>
                    </div>
                )}
            </Modal>
        </AuthenticatedLayout>
    );
}




