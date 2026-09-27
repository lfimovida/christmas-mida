import React, { useState, useMemo, useEffect } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import { handleToast } from '@/Components/toast';

export default function Index({ auth, questionSet, submissions, users, allQuestionSets, selectedQuestionSetId, activeSetUserStatuses, initialTab, isViewer }) {
    const { flash } = usePage().props;
    const [activeTab, setActiveTab] = useState(isViewer ? 'submissions' : (initialTab || 'users'));
    const [selectedUsers, setSelectedUsers] = useState([]);
    const [userFilterType, setUserFilterType] = useState('all'); // 'all', 'Consultant', 'TeamDirector', 'JuniorDistrictDirector'
    const [userFilterStatus, setUserFilterStatus] = useState('all'); // 'all', 'sent', 'not_sent'
    const [userSearchQuery, setUserSearchQuery] = useState('');
    const [processing, setProcessing] = useState(false);
    const [expandedSubmissions, setExpandedSubmissions] = useState(new Set());

    // Derived from the active set only — used exclusively by the Users tab
    const submissionUserIds = useMemo(() => {
        return Object.keys(activeSetUserStatuses || {}).map(Number);
    }, [activeSetUserStatuses]);

    const userSubmissionStatus = useMemo(() => {
        const statusMap = {};
        Object.entries(activeSetUserStatuses || {}).forEach(([userId, status]) => {
            statusMap[Number(userId)] = status;
        });
        return statusMap;
    }, [activeSetUserStatuses]);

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

        // Free-text search by name or email
        const q = userSearchQuery.trim().toLowerCase();
        if (q) {
            filtered = filtered.filter(u =>
                (u.name || '').toLowerCase().includes(q) ||
                (u.email || '').toLowerCase().includes(q)
            );
        }

        return filtered;
    }, [users, userFilterType, userFilterStatus, userSearchQuery, submissionUserIds]);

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
        const selectableUserIds = filteredUsers.filter(u => !submissionUserIds.includes(u.id)).map(u => u.id);
        const allSelectableSelected = selectableUserIds.length > 0 && selectableUserIds.every(id => selectedUsers.includes(id));

        if (allSelectableSelected) {
            setSelectedUsers(selectedUsers.filter(id => !selectableUserIds.includes(id)));
        } else {
            const newSelections = [...new Set([...selectedUsers, ...selectableUserIds])];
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

    const handleCloseQuestionSet = () => {
        if (!window.confirm('Tem a certeza que quer fechar este conjunto de perguntas? Não poderá enviar mais formulários com ele, mas as submissões existentes serão mantidas.')) return;
        router.post(route('post-training-followup.close', questionSet.id), {}, { preserveScroll: true });
    };

    const toggleSubmission = (id) => {
        setExpandedSubmissions(prev => {
            const next = new Set(prev);
            next.has(id) ? next.delete(id) : next.add(id);
            return next;
        });
    };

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
            <Head title="Acompanhamento Pós-Formação" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="flex justify-between items-center mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">
                            Acompanhamento Pós-Formação
                        </h2>
                        {!isViewer && (
                            <div className="flex gap-2">
                                {questionSet && (
                                    <SecondaryButton onClick={handleCloseQuestionSet} className="text-red-600 border-red-300 hover:bg-red-50">
                                        Fechar Conjunto
                                    </SecondaryButton>
                                )}
                                <Link href={route('post-training-followup.create')}>
                                    <SecondaryButton>
                                        {questionSet ? 'Editar Perguntas' : 'Criar Perguntas'}
                                    </SecondaryButton>
                                </Link>
                                {questionSet && (
                                    <Link href={route('post-training-followup.record.create')}>
                                        <PrimaryButton>Registar Acompanhamento</PrimaryButton>
                                    </Link>
                                )}
                            </div>
                        )}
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
                                {!isViewer && (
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
                                )}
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
                                <div className="mb-4 rounded-md border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800">
                                    Esta lista mostra apenas formandos que terminaram a formação nos últimos 30 dias. Passada essa janela, o acompanhamento pós-formação deixa de estar disponível e o utilizador não aparece aqui.
                                </div>
                                <form onSubmit={handleSendForm}>
                                    {/* Filters */}
                                    <div className="mb-6 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                                        <div>
                                            <label className="block text-sm font-medium text-gray-700 mb-2">
                                                Pesquisar
                                            </label>
                                            <input
                                                type="search"
                                                value={userSearchQuery}
                                                onChange={(e) => setUserSearchQuery(e.target.value)}
                                                placeholder="Nome ou email"
                                                className="w-full border-gray-300 focus:border-primary focus:ring-primary rounded-md shadow-sm"
                                            />
                                        </div>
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
                                        <div className="flex items-end">
                                            <button
                                                type="button"
                                                onClick={handleSelectAll}
                                                className="text-sm text-primary hover:text-accent-ink font-medium"
                                            >
                                                {filteredUsers.filter(u => !submissionUserIds.includes(u.id)).length > 0 &&
                                                    filteredUsers.filter(u => !submissionUserIds.includes(u.id)).every(u => selectedUsers.includes(u.id))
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
                                                                    checked={filteredUsers.filter(u => !submissionUserIds.includes(u.id)).length > 0 && filteredUsers.filter(u => !submissionUserIds.includes(u.id)).every(u => selectedUsers.includes(u.id))}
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
                                                                    className={hasReceived ? 'bg-gray-50 opacity-60' : 'hover:bg-gray-50 cursor-pointer'}
                                                                    onClick={() => !hasReceived && handleUserToggle(user.id)}
                                                                >
                                                                    <td className="px-4 py-3 whitespace-nowrap" onClick={(e) => e.stopPropagation()}>
                                                                        <input
                                                                            type="checkbox"
                                                                            checked={selectedUsers.includes(user.id)}
                                                                            onChange={() => handleUserToggle(user.id)}
                                                                            disabled={hasReceived}
                                                                            className="rounded border-gray-300 text-primary focus:ring-primary disabled:opacity-40 disabled:cursor-not-allowed"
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
                                <div className="flex justify-between items-center mb-4">
                                    <h3 className="font-semibold text-lg">Submissões</h3>
                                    {allQuestionSets?.length > 0 && (
                                        <select
                                            value={selectedQuestionSetId || ''}
                                            onChange={(e) => router.get(
                                                route('post-training-followup.index'),
                                                { question_set_id: e.target.value || undefined, tab: 'submissions' },
                                                { preserveState: false }
                                            )}
                                            className="border-gray-300 focus:border-primary focus:ring-primary rounded-md shadow-sm text-sm"
                                        >
                                            <option value="">Todos os conjuntos</option>
                                            {allQuestionSets.map(qs => (
                                                <option key={qs.id} value={qs.id}>
                                                    {qs.name}{!qs.is_active ? ' (fechado)' : ''}
                                                </option>
                                            ))}
                                        </select>
                                    )}
                                </div>
                                {submissions.data?.length === 0 ? (
                                    <div className="text-center text-gray-500 py-8">
                                        Nenhuma submissão encontrada.
                                    </div>
                                ) : (
                                    <div className="overflow-x-auto">
                                        <table className="min-w-full divide-y divide-gray-200">
                                            <thead className="bg-gray-50">
                                                <tr>
                                                    <th className="px-4 py-3 w-8"></th>
                                                    <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                        Utilizador
                                                    </th>
                                                    <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">
                                                        Conjunto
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
                                                {submissions.data?.map((submission) => {
                                                    const isExpanded = expandedSubmissions.has(submission.id);
                                                    const answers = submission.answers || [];
                                                    const sortedAnswers = [...answers].sort((a, b) => (a.question?.order ?? 0) - (b.question?.order ?? 0));
                                                    return (
                                                        <React.Fragment key={submission.id}>
                                                            <tr className="hover:bg-gray-50">
                                                                <td className="px-4 py-3 w-8">
                                                                    {sortedAnswers.length > 0 && (
                                                                        <button
                                                                            onClick={() => toggleSubmission(submission.id)}
                                                                            className="text-neutral-600 hover:text-gray-600 transition-transform duration-150"
                                                                            style={{ transform: isExpanded ? 'rotate(90deg)' : 'none' }}
                                                                        >
                                                                            ▶
                                                                        </button>
                                                                    )}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap">
                                                                    <div className="text-sm font-medium text-gray-900">{submission.user?.name}</div>
                                                                    <div className="text-sm text-gray-500">{submission.user?.email}</div>
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-gray-500">
                                                                    <div>{submission.version?.question_set?.name}</div>
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm text-gray-500">
                                                                    {new Date(submission.sent_at).toLocaleDateString('pt-PT')}
                                                                </td>
                                                                <td className="px-4 py-3 whitespace-nowrap">{getStatusBadge(submission.status)}</td>
                                                                <td className="px-4 py-3 whitespace-nowrap text-sm">
                                                                    <Link href={route('post-training-followup.submission.show', submission.id)}>
                                                                        <SecondaryButton className="text-xs">Ver Detalhes</SecondaryButton>
                                                                    </Link>
                                                                </td>
                                                            </tr>
                                                            {isExpanded && (
                                                                <tr className="bg-gray-50">
                                                                    <td></td>
                                                                    <td colSpan={5} className="px-4 py-4">
                                                                        <div className="space-y-4">
                                                                            {sortedAnswers.map((answer, idx) => (
                                                                                <div key={answer.id} className="border-l-4 border-primary pl-4">
                                                                                    <p className="text-xs font-semibold text-gray-500 uppercase mb-1">
                                                                                        Pergunta {idx + 1}
                                                                                    </p>
                                                                                    <p className="text-sm font-medium text-gray-800 mb-1">
                                                                                        {answer.question?.question_text}
                                                                                    </p>
                                                                                    <p className="text-sm text-gray-600 whitespace-pre-wrap">
                                                                                        {answer.answer_text || <span className="italic text-neutral-600">Sem resposta</span>}
                                                                                    </p>
                                                                                </div>
                                                                            ))}
                                                                        </div>
                                                                    </td>
                                                                </tr>
                                                            )}
                                                        </React.Fragment>
                                                    );
                                                })}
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

