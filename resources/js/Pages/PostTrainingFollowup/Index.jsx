import React, { useState, useMemo, useEffect } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import { handleToast } from '@/Components/toast';

export default function Index({ auth, questionSet, submissions, users, type }) {
    const { flash } = usePage().props;
    const typeLabel = type === 'academy' ? 'Academia' : 'Marketing';
    const [activeTab, setActiveTab] = useState('users'); // 'users' or 'submissions'
    const [selectedUsers, setSelectedUsers] = useState([]);
    const [userFilterType, setUserFilterType] = useState('all'); // 'all', 'Consultant', 'Trainee'
    const [userFilterStatus, setUserFilterStatus] = useState('all'); // 'all', 'sent', 'not_sent'
    const [userFilterTurmaStatus, setUserFilterTurmaStatus] = useState('all'); // 'all', 'scheduled', 'in_progress', 'completed', 'cancelled'
    const [processing, setProcessing] = useState(false);

    // Get submission user IDs to check who already received the form
    const submissionUserIds = useMemo(() => {
        return submissions.data?.map(s => s.user?.id).filter(Boolean) || [];
    }, [submissions]);

    // Get user submission status map (user_id -> status)
    const userSubmissionStatus = useMemo(() => {
        const statusMap = {};
        submissions.data?.forEach(submission => {
            if (submission.user?.id) {
                statusMap[submission.user.id] = submission.status;
            }
        });
        return statusMap;
    }, [submissions]);

    // Helper function to get turma status label
    const getTurmaStatusLabel = (status) => {
        const labels = {
            scheduled: 'Agendada',
            in_progress: 'Em Curso',
            completed: 'Concluída',
            cancelled: 'Cancelada',
        };
        return labels[status] || status || '-';
    };

    // Filter users based on selected filters
    const filteredUsers = useMemo(() => {
        let filtered = users || [];

        // Filter by user type
        if (userFilterType !== 'all') {
            filtered = filtered.filter(u => u.role_name === userFilterType);
        }

        // Filter by status (sent/not sent)
        if (userFilterStatus === 'sent') {
            filtered = filtered.filter(u => submissionUserIds.includes(u.id));
        } else if (userFilterStatus === 'not_sent') {
            filtered = filtered.filter(u => !submissionUserIds.includes(u.id));
        }

        // Filter by turma status
        if (userFilterTurmaStatus !== 'all') {
            if (userFilterTurmaStatus === 'no_turma') {
                // Show users without turma (consultants or trainees without class)
                filtered = filtered.filter(u => !u.turma_status);
            } else {
                // Show users with specific turma status
                filtered = filtered.filter(u => u.turma_status === userFilterTurmaStatus);
            }
        }

        return filtered;
    }, [users, userFilterType, userFilterStatus, userFilterTurmaStatus, submissionUserIds]);

    const handleUserToggle = (userId) => {
        setSelectedUsers((prev) => {
            if (prev.includes(userId)) {
                return prev.filter((id) => id !== userId);
            } else {
                return [...prev, userId];
            }
        });
    };

    const handleSelectAll = () => {
        const filteredUserIds = filteredUsers.map(u => u.id);
        const allFilteredSelected = filteredUserIds.every(id => selectedUsers.includes(id));
        
        if (allFilteredSelected) {
            // Deselect all filtered users, but keep any selected users that are not in filtered list
            setSelectedUsers(selectedUsers.filter(id => !filteredUserIds.includes(id)));
        } else {
            // Select all filtered users, add to existing selections
            const newSelections = [...new Set([...selectedUsers, ...filteredUserIds])];
            setSelectedUsers(newSelections);
        }
    };

    // Handle flash messages
    useEffect(() => {
        if (flash?.success) {
            handleToast({
                type: 'success',
                message: flash.success,
            });
        }
        if (flash?.error) {
            handleToast({
                type: 'error',
                message: flash.error,
            });
        }
    }, [flash]);

    const handleSendForm = (e) => {
        e.preventDefault();
        if (selectedUsers.length === 0) {
            handleToast({
                type: 'error',
                message: 'Por favor, selecione pelo menos um utilizador.',
            });
            return;
        }
        if (!questionSet?.active_version?.id) {
            handleToast({
                type: 'error',
                message: 'Não existe um conjunto de perguntas ativo. Por favor, crie um primeiro.',
            });
            return;
        }

        setProcessing(true);
        router.post(route('post-training-followup.send'), {
            user_ids: selectedUsers,
            question_set_version_id: questionSet.active_version.id,
        }, {
            preserveScroll: true,
            onFinish: () => setProcessing(false),
            onSuccess: () => {
                setSelectedUsers([]);
            },
            onError: (errors) => {
                const errorMessage = errors.message || errors.user_ids?.[0] || 'Erro ao enviar formulários. Por favor, tente novamente.';
                handleToast({
                    type: 'error',
                    message: errorMessage,
                });
            },
        });
    };

    const getStatusBadge = (status) => {
        const colors = {
            sent: 'bg-yellow-100 text-yellow-800',
            in_progress: 'bg-blue-100 text-blue-800',
            submitted: 'bg-green-100 text-green-800',
            reviewed: 'bg-purple-100 text-purple-800',
        };
        const labels = {
            sent: 'Enviado',
            in_progress: 'Em Progresso',
            submitted: 'Submetido',
            reviewed: 'Revisado',
        };
        return (
            <span className={`px-2 py-1 rounded-full text-xs font-semibold ${colors[status] || 'bg-gray-100 text-gray-800'}`}>
                {labels[status] || status}
            </span>
        );
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`Acompanhamento Pós-Formação - ${typeLabel}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="flex justify-between items-center mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">
                            Acompanhamento Pós-Formação - {typeLabel}
                        </h2>
                        <Link href={route('post-training-followup.create')}>
                            <SecondaryButton>
                                {questionSet ? 'Editar Perguntas' : 'Criar Perguntas'}
                            </SecondaryButton>
                        </Link>
                    </div>

                    {/* Question Set Info */}
                    {questionSet && (
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                            <div className="flex justify-between items-start">
                                <div className="flex-1">
                                    <h3 className="font-semibold text-lg mb-2">{questionSet.name}</h3>
                                    {questionSet.description && (
                                        <p className="text-gray-600 mb-4">{questionSet.description}</p>
                                    )}
                                    {questionSet.active_version && (
                                        <div className="text-sm text-gray-500">
                                            Versão {questionSet.active_version.version_number} - {questionSet.active_version.questions?.length || 0} perguntas
                                        </div>
                                    )}
                                </div>
                            </div>
                        </div>
                    )}

                    {/* Tabs */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg mb-6">
                        <div className="border-b border-gray-200">
                            <nav className="flex -mb-px">
                                <button
                                    onClick={() => setActiveTab('users')}
                                    className={`px-6 py-4 text-sm font-medium border-b-2 ${
                                        activeTab === 'users'
                                            ? 'border-primary text-primary'
                                            : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300'
                                    }`}
                                >
                                    Utilizadores
                                </button>
                                <button
                                    onClick={() => setActiveTab('submissions')}
                                    className={`px-6 py-4 text-sm font-medium border-b-2 ${
                                        activeTab === 'submissions'
                                            ? 'border-primary text-primary'
                                            : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300'
                                    }`}
                                >
                                    Submissões
                                </button>
                            </nav>
                        </div>

                        {/* Users Tab */}
                        {activeTab === 'users' && questionSet?.active_version && (
                            <div className="p-6">
                                <form onSubmit={handleSendForm}>
                                    {/* Filters */}
                                    <div className="mb-6 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                                        <div>
                                            <label className="block text-sm font-medium text-gray-700 mb-2">
                                                Tipo de Utilizador
                                            </label>
                                            <select
                                                value={userFilterType}
                                                onChange={(e) => setUserFilterType(e.target.value)}
                                                className="w-full border-gray-300 focus:border-primary focus:ring-primary rounded-md shadow-sm"
                                            >
                                                <option value="all">Todos</option>
                                                <option value="Consultant">Consultor</option>
                                                <option value="Trainee">Formando</option>
                                                <option value="TeamDirector">Diretor de Equipa</option>
                                                <option value="JuniorDistrictDirector">Diretor de Distrito Júnior</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label className="block text-sm font-medium text-gray-700 mb-2">
                                                Estado
                                            </label>
                                            <select
                                                value={userFilterStatus}
                                                onChange={(e) => setUserFilterStatus(e.target.value)}
                                                className="w-full border-gray-300 focus:border-primary focus:ring-primary rounded-md shadow-sm"
                                            >
                                                <option value="all">Todos</option>
                                                <option value="not_sent">Não Enviado</option>
                                                <option value="sent">Já Enviado</option>
                                            </select>
                                        </div>
                                        <div>
                                            <label className="block text-sm font-medium text-gray-700 mb-2">
                                                Estado da Turma
                                            </label>
                                            <select
                                                value={userFilterTurmaStatus}
                                                onChange={(e) => setUserFilterTurmaStatus(e.target.value)}
                                                className="w-full border-gray-300 focus:border-primary focus:ring-primary rounded-md shadow-sm"
                                            >
                                                <option value="all">Todas</option>
                                                <option value="scheduled">Agendada</option>
                                                <option value="in_progress">Em Curso</option>
                                                <option value="completed">Concluída</option>
                                                <option value="cancelled">Cancelada</option>
                                                <option value="no_turma">Sem Turma</option>
                                            </select>
                                        </div>
                                        <div className="flex items-end">
                                            <button
                                                type="button"
                                                onClick={handleSelectAll}
                                                className="text-sm text-primary hover:text-accent font-medium"
                                            >
                                                {filteredUsers.length > 0 && filteredUsers.every(u => selectedUsers.includes(u.id))
                                                    ? 'Desselecionar Todos'
                                                    : 'Selecionar Todos'}
                                            </button>
                                        </div>
                                    </div>

                                    {/* Users List */}
                                    <div className="mb-4">
                                        <div className="flex justify-between items-center mb-3">
                                            <label className="block text-sm font-medium text-gray-700">
                                                Utilizadores ({selectedUsers.length} selecionados de {filteredUsers.length})
                                            </label>
                                        </div>
                                        <div className="border border-gray-300 rounded-lg overflow-hidden max-h-96 overflow-y-auto">
                                            {filteredUsers.length > 0 ? (
                                                <table className="min-w-full divide-y divide-gray-200">
                                                    <thead className="bg-gray-50">
                                                        <tr>
                                                            <th className="px-4 py-3 text-left w-12">
                                                                <input
                                                                    type="checkbox"
                                                                    checked={filteredUsers.length > 0 && filteredUsers.every(u => selectedUsers.includes(u.id))}
                                                                    onChange={handleSelectAll}
                                                                    className="rounded border-gray-300 text-primary focus:ring-primary"
                                                                />
                                                            </th>
                                                            <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                                Utilizador
                                                            </th>
                                                            <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                                Tipo
                                                            </th>
                                                            <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                                Estado
                                                            </th>
                                                            <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                                Estado da Turma
                                                            </th>
                                                        </tr>
                                                    </thead>
                                                    <tbody className="bg-white divide-y divide-gray-200">
                                                        {filteredUsers.map((user) => {
                                                            const hasReceived = submissionUserIds.includes(user.id);
                                                            const submissionStatus = userSubmissionStatus[user.id];
                                                            const hasSubmitted = submissionStatus === 'submitted' || submissionStatus === 'reviewed';
                                                            return (
                                                                <tr
                                                                    key={user.id}
                                                                    className="hover:bg-gray-50 cursor-pointer"
                                                                    onClick={() => handleUserToggle(user.id)}
                                                                >
                                                                    <td className="px-4 py-3 whitespace-nowrap" onClick={(e) => e.stopPropagation()}>
                                                                        <input
                                                                            type="checkbox"
                                                                            checked={selectedUsers.includes(user.id)}
                                                                            onChange={() => handleUserToggle(user.id)}
                                                                            className="rounded border-gray-300 text-primary focus:ring-primary"
                                                                        />
                                                                    </td>
                                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                                        <div className="text-sm font-medium text-gray-900">{user.name}</div>
                                                                        <div className="text-sm text-gray-500">{user.email}</div>
                                                                    </td>
                                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                                        <span className="text-xs px-2 py-1 rounded bg-gray-100 text-gray-700">
                                                                            {user.role}
                                                                        </span>
                                                                    </td>
                                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                                        {hasReceived ? (
                                                                            hasSubmitted ? (
                                                                                <span className="text-xs px-2 py-1 rounded-full bg-blue-100 text-blue-800 font-semibold">
                                                                                    Respondido
                                                                                </span>
                                                                            ) : (
                                                                                <span className="text-xs px-2 py-1 rounded-full bg-green-100 text-green-800 font-semibold">
                                                                                    Já recebeu
                                                                                </span>
                                                                            )
                                                                        ) : (
                                                                            <span className="text-xs px-2 py-1 rounded-full bg-gray-100 text-gray-800 font-semibold">
                                                                                Não recebeu
                                                                            </span>
                                                                        )}
                                                                    </td>
                                                                    <td className="px-4 py-3 whitespace-nowrap">
                                                                        {user.turma_status ? (
                                                                            <span className={`text-xs px-2 py-1 rounded-full font-semibold ${
                                                                                user.turma_status === 'completed' ? 'bg-green-100 text-green-800' :
                                                                                user.turma_status === 'in_progress' ? 'bg-blue-100 text-blue-800' :
                                                                                user.turma_status === 'cancelled' ? 'bg-red-100 text-red-800' :
                                                                                'bg-yellow-100 text-yellow-800'
                                                                            }`}>
                                                                                {getTurmaStatusLabel(user.turma_status)}
                                                                            </span>
                                                                        ) : (
                                                                            <span className="text-xs text-gray-500">-</span>
                                                                        )}
                                                                    </td>
                                                                </tr>
                                                            );
                                                        })}
                                                    </tbody>
                                                </table>
                                            ) : (
                                                <div className="p-4">
                                                    <p className="text-sm text-gray-500 text-center py-4">
                                                        Nenhum utilizador encontrado com os filtros selecionados.
                                                    </p>
                                                </div>
                                            )}
                                        </div>
                                    </div>

                                    {/* Send Button */}
                                    <div className="flex gap-3 justify-end">
                                        <PrimaryButton type="submit" disabled={processing || selectedUsers.length === 0}>
                                            {processing
                                                ? 'A enviar...'
                                                : `Enviar Formulário para ${selectedUsers.length} utilizador(es)`}
                                        </PrimaryButton>
                                    </div>
                                </form>
                            </div>
                        )}

                        {activeTab === 'users' && !questionSet?.active_version && (
                            <div className="p-6 text-center text-gray-500">
                                Por favor, crie um conjunto de perguntas primeiro para poder enviar formulários.
                            </div>
                        )}

                        {/* Submissions Tab */}
                        {activeTab === 'submissions' && (
                            <div className="p-6">
                                <h3 className="font-semibold text-lg mb-4">Submissões</h3>
                                {submissions.data?.length === 0 ? (
                                    <div className="text-center text-gray-500 py-8">
                                        Nenhuma submissão encontrada.
                                    </div>
                                ) : (
                                    <div className="overflow-x-auto">
                                        <table className="min-w-full divide-y divide-gray-200">
                                            <thead className="bg-gray-50">
                                                <tr>
                                                    <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                        Utilizador
                                                    </th>
                                                    <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                        Data Envio
                                                    </th>
                                                    <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                        Estado
                                                    </th>
                                                    <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                        Ações
                                                    </th>
                                                </tr>
                                            </thead>
                                            <tbody className="bg-white divide-y divide-gray-200">
                                                {submissions.data?.map((submission) => (
                                                    <tr key={submission.id}>
                                                        <td className="px-4 py-3 whitespace-nowrap">
                                                            <div className="text-sm font-medium text-gray-900">
                                                                {submission.user?.name}
                                                            </div>
                                                            <div className="text-sm text-gray-500">{submission.user?.email}</div>
                                                        </td>
                                                        <td className="px-4 py-3 whitespace-nowrap text-sm text-gray-500">
                                                            {new Date(submission.sent_at).toLocaleDateString('pt-PT')}
                                                        </td>
                                                        <td className="px-4 py-3 whitespace-nowrap">{getStatusBadge(submission.status)}</td>
                                                        <td className="px-4 py-3 whitespace-nowrap text-sm">
                                                            <Link href={route('post-training-followup.submission.show', submission.id)}>
                                                                <SecondaryButton className="text-xs">Ver Respostas</SecondaryButton>
                                                            </Link>
                                                        </td>
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

