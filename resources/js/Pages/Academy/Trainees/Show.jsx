import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import Modal from '@/Components/Modal';
import { fieldClass } from '@/lib/fieldStyles';
import { cn } from '@/lib/utils';
import { Button } from "@/Components/ui/button";
import ConsultantContractReview from '@/Components/Academy/ConsultantContractReview';

const cargoToRole = {
    'Consultor': 'Consultant',
    'Diretor de Equipa': 'TeamDirector',
    'Diretor Distrito Júnior': 'JuniorDistrictDirector',
};

const roleLabels = {
    'Consultant': 'Consultor(a)',
    'TeamDirector': 'Diretor(a) de Equipa',
    'JuniorDistrictDirector': 'Diretor(a) de Distrito Júnior',
};

export default function Show({ auth, trainee, canComplete, nextAgentCode, videoProgress = [], contract = null, canReviewContract = false, acompanhamentos = [], canManageAcompanhamentos = false }) {
    const { errors } = usePage().props;
    const [showCompleteModal, setShowCompleteModal] = useState(false);
    const [targetRole, setTargetRole] = useState('');
    const [agentCode, setAgentCode] = useState(trainee.user?.agent_code || nextAgentCode || '');
    const [completing, setCompleting] = useState(false);

    const openCompleteModal = () => {
        const prefilledRole = cargoToRole[trainee.candidate?.cargo_pretendido] || '';
        setTargetRole(prefilledRole);
        setShowCompleteModal(true);
    };

    const handleComplete = () => {
        if (!targetRole || !agentCode) return;
        setCompleting(true);
        router.post(route('academy.trainees.complete', trainee.id), { target_role: targetRole, agent_code: agentCode }, {
            onSuccess: () => {
                setShowCompleteModal(false);
            },
            onFinish: () => {
                setCompleting(false);
            },
            preserveScroll: true,
        });
    };
    // Helper function to check if user has a specific role
    const hasRole = (roleName) => {
        const user = auth.user;
        if (!user || !user.roles) return false;
        return user.roles.some((role) => {
            const r = typeof role === 'string' ? role : role?.name;
            return r === roleName;
        });
    };

    // Check if user can view candidate details
    const canViewCandidate = () => {
        const allowedRoles = [
            'CEO',
            'SuperAdmin',
            'OperationsDirector',
            'NationalCoordinator',
            'Coordinator',
            'AdministrativeCoordinator'
        ];
        return allowedRoles.some(role => hasRole(role));
    };

    // Helper function to check if user is AcademyDirector or other allowed roles
    const isAcademyDirector = () => {
        const user = auth.user;
        if (!user || !user.roles) return false;
        return user.roles.some((role) => {
            const roleName = typeof role === 'string' ? role : role?.name;
            return ['AcademyDirector', 'CEO', 'SuperAdmin'].includes(roleName);
        });
    };

    const isTrainer = hasRole('Trainer');

    // Helper function to get the correct route based on user role
    const getQuizAttemptRoute = (attemptId) => {
        // Both Trainers and AcademyDirector use the Trainer route to view quiz attempts
        // The route middleware allows both roles, and grading is restricted in the controller
        if (hasRole('Trainer') || isAcademyDirector()) {
            return route('academy.trainer.quiz-attempts.show', attemptId);
        }

        // Fallback (shouldn't happen due to route middleware, but use Trainer route)
        return route('academy.trainer.quiz-attempts.show', attemptId);
    };

    // Helper function to get the correct trainees index route based on user role
    const getTraineesIndexRoute = () => {
        if (hasRole('Trainer')) {
            return route('academy.trainer.trainees.index');
        } else if (isAcademyDirector()) {
            return route('academy.trainees.index');
        }
        // Default to AcademyDirector route
        return route('academy.trainees.index');
    };

    const getStatusBadge = (status) => {
        const colors = {
            registered: 'bg-blue-100 text-blue-800',
            in_training: 'bg-purple-100 text-purple-800',
            completed: 'bg-green-100 text-green-800',
            failed: 'bg-red-100 text-red-800',
            enrolled: 'bg-blue-100 text-blue-800',
            dropped: 'bg-neutral-50 text-neutral-900',
        };
        const labels = {
            registered: 'Inscrito',
            in_training: 'Formando',
            completed: 'Fim da formação',
            failed: 'Reprovado',
            enrolled: 'Inscrito',
            dropped: 'Desistiu',
        };
        return (
            <span className={`px-2 py-1 rounded-full text-xs font-semibold whitespace-nowrap ${colors[status] || 'bg-neutral-50 text-neutral-900'}`}>
                {labels[status] || status}
            </span>
        );
    };

    const getEvaluationTypeLabel = (type) => {
        const labels = {
            quiz: 'Teste de avaliação',
            direct_grade: 'Nota Direta',
        };
        return labels[type] || type;
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Detalhes do Formando" />

            <div className="py-6 sm:py-12">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-2 mb-6">
                        <h2 className="font-semibold text-2xl text-neutral-900 leading-tight">Detalhes do Formando</h2>
                        <div className="flex gap-2">
                            {canComplete && !contract && (
                                <Button variant="primary"
                                    onClick={openCompleteModal}
                                >
                                    Concluir Formação
                                </Button>
                            )}
                            {trainee.candidate?.id && isAcademyDirector() && (
                                <PrimaryButton href={route('academy.candidates.show', trainee.candidate.id) + '?from=trainee&trainee_id=' + trainee.id}>Ver Candidatura</PrimaryButton>
                            )}
                            <SecondaryButton href={getTraineesIndexRoute()}>Voltar</SecondaryButton>
                        </div>
                    </div>

                    {/* Basic Info */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Informações</h3>
                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                            <div>
                                <p className="text-sm text-neutral-600">Nome</p>
                                <p className="font-medium">{trainee.candidate?.nome_completo || trainee.user?.name}</p>
                            </div>
                            <div className="min-w-0">
                                <p className="text-sm text-neutral-600">Email</p>
                                <p className="font-medium truncate">{trainee.candidate?.email || trainee.user?.email}</p>
                            </div>
                            <div>
                                <p className="text-sm text-neutral-600">Data de Registo</p>
                                <p className="font-medium">
                                    {trainee.registration_date ? new Date(trainee.registration_date).toLocaleDateString('pt-PT') : '-'}
                                </p>
                            </div>
                            <div>
                                <p className="text-sm text-neutral-600">Estado</p>
                                {getStatusBadge(trainee.status)}
                            </div>
                        </div>
                    </div>

                    {/* Completion tip */}
                    {canComplete && !contract && (
                        <div className="bg-green-50 border border-green-200 rounded-lg p-4 mb-6">
                            <p className="text-sm font-semibold text-green-800 mb-1">ℹ️ Concluir Formação</p>
                            <p className="text-xs text-green-700">
                                Ao clicar em <strong>Concluir Formação</strong>, o formando transitará para o cargo para o qual se candidatou. O estado passará a <strong>Fim da formação</strong>, o acesso como formando será removido e será atribuído o novo cargo no sistema. Esta ação ficará registada no histórico de cargos do colaborador.
                            </p>
                        </div>
                    )}

                    {/* LF-100170 — Contrato de consultor: minuta → entrega → validação (= conversão) */}
                    {canReviewContract && (
                        <ConsultantContractReview trainee={trainee} contract={contract} nextAgentCode={nextAgentCode} />
                    )}

                    {/* Enrollments */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Turmas Inscritas</h3>
                        {trainee.enrollments && trainee.enrollments.length > 0 ? (
                            <>
                                {/* Mobile Cards */}
                                <div className="block sm:hidden space-y-4">
                                    {trainee.enrollments.map((enrollment) => (
                                        <div key={enrollment.id} className="border rounded-lg p-4">
                                            <div className="flex justify-between items-start mb-2">
                                                <h4 className="font-medium">{enrollment.academy_class?.nome || enrollment.academyClass?.nome || '-'}</h4>
                                                {getStatusBadge(enrollment.status)}
                                            </div>
                                            <div className="text-sm text-neutral-700 space-y-1">
                                                <p><span className="font-medium">Presenças:</span> {enrollment.attendance_count}</p>
                                                <p><span className="font-medium">Faltas:</span> {enrollment.absences_count}</p>
                                            </div>
                                        </div>
                                    ))}
                                </div>

                                {/* Desktop Table */}
                                <div className="hidden sm:block overflow-x-auto">
                                    <table className="min-w-full divide-y divide-neutral-100">
                                        <thead>
                                            <tr>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Turma</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Presenças</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Faltas</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-neutral-600 uppercase">Estado</th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-neutral-100">
                                            {trainee.enrollments.map((enrollment) => (
                                                <tr key={enrollment.id} className="hover:bg-neutral-50">
                                                    <td className="px-4 py-4 whitespace-nowrap">{enrollment.academy_class?.nome || enrollment.academyClass?.nome || '-'}</td>
                                                    <td className="px-4 py-4 whitespace-nowrap">{enrollment.attendance_count}</td>
                                                    <td className="px-4 py-4 whitespace-nowrap">{enrollment.absences_count}</td>
                                                    <td className="px-4 py-4 whitespace-nowrap">{getStatusBadge(enrollment.status)}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </>
                        ) : (
                            <p className="text-neutral-600">Nenhuma turma inscrita</p>
                        )}
                    </div>

                    {/* Quiz Attempts */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Testes de Avaliação Realizados</h3>
                        {trainee.quiz_attempts && trainee.quiz_attempts.length > 0 ? (
                            <div className="space-y-4">
                                {trainee.quiz_attempts.map((attempt) => {
                                    const quiz = attempt.quiz;

                                    // Helper function to get score badge color based on percentage
                                    const getScoreBadgeColor = (percentage) => {
                                        if (percentage >= 80) {
                                            return 'bg-green-100 text-green-800'; // 80-100% = Verde (boa nota)
                                        } else if (percentage >= 50) {
                                            return 'bg-yellow-100 text-yellow-800'; // 50-79% = Amarelo (nota média)
                                        } else {
                                            return 'bg-red-100 text-red-800'; // 0-49% = Vermelho (nota baixa)
                                        }
                                    };

                                    const getStatusBadge = () => {
                                        switch (attempt.status) {
                                            case 'completed':
                                                return { label: 'Submetido', color: 'bg-yellow-100 text-yellow-800' };
                                            case 'graded':
                                                const score = attempt.score || 0;
                                                return {
                                                    label: `Avaliado: ${score}%`,
                                                    color: getScoreBadgeColor(score)
                                                };
                                            case 'in_progress':
                                                return { label: 'Em progresso', color: 'bg-blue-100 text-blue-800' };
                                            default:
                                                return null;
                                        }
                                    };
                                    const statusBadge = getStatusBadge();

                                    return (
                                        <div key={attempt.id} className="border rounded-lg p-4">
                                            <div className="flex items-start justify-between mb-2">
                                                <div className="flex-1">
                                                    <h4 className="font-medium">{quiz?.titulo || 'Teste de avaliação'}</h4>
                                                    {quiz?.module && (
                                                        <p className="text-sm text-neutral-700">Módulo: {quiz.module.nome}</p>
                                                    )}
                                                </div>
                                                {statusBadge && (
                                                    <span className={`px-3 py-1 rounded-full text-xs font-semibold ${statusBadge.color}`}>
                                                        {statusBadge.label}
                                                    </span>
                                                )}
                                            </div>

                                            {quiz && (
                                                <div className="mt-3 text-sm text-neutral-700">
                                                    {quiz.sections && quiz.sections.length > 0 ? (
                                                        <div className="flex items-center gap-2 flex-wrap">
                                                            <span>{quiz.sections.length} {quiz.sections.length === 1 ? 'secção' : 'secções'}</span>
                                                            <span>•</span>
                                                            <span>{quiz.questions?.length || 0} {quiz.questions?.length === 1 ? 'pergunta' : 'perguntas'}</span>
                                                        </div>
                                                    ) : (
                                                        <div>
                                                            {quiz.questions?.length || 0} {quiz.questions?.length === 1 ? 'pergunta' : 'perguntas'}
                                                        </div>
                                                    )}
                                                </div>
                                            )}

                                            {attempt.completed_at && (
                                                <p className="text-xs text-neutral-600 mt-2">
                                                    Concluído em: {new Date(attempt.completed_at).toLocaleDateString('pt-PT')}
                                                </p>
                                            )}

                                            {attempt.status === 'graded' && isAcademyDirector() && (
                                                <div className="mt-3">
                                                    <PrimaryButton href={getQuizAttemptRoute(attempt.id)} className="text-sm py-1 px-3">
                                                        Ver Resultado
                                                    </PrimaryButton>
                                                </div>
                                            )}
                                            {attempt.status === 'completed' && (hasRole('Trainer') || isAcademyDirector()) && (
                                                <div className="mt-3">
                                                    <PrimaryButton href={getQuizAttemptRoute(attempt.id)} className="text-sm py-1 px-3">
                                                        Avaliar Teste de Avaliação
                                                    </PrimaryButton>
                                                </div>
                                            )}
                                            {attempt.status === 'completed' && !hasRole('Trainer') && !isAcademyDirector() && (
                                                <div className="mt-3">
                                                    <p className="text-sm text-neutral-600 italic">
                                                        Aguardando avaliação do formador
                                                    </p>
                                                </div>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        ) : (
                            <p className="text-neutral-600">Nenhum teste de avaliação realizado ainda.</p>
                        )}
                    </div>

                    {/* Evaluations */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6">
                        <h3 className="text-lg font-semibold mb-4">Avaliações por Módulo</h3>
                        {(() => {
                            // Group quiz attempts by module
                            const attemptsByModule = {};
                            
                            if (trainee.quiz_attempts && trainee.quiz_attempts.length > 0) {
                                trainee.quiz_attempts.forEach((attempt) => {
                                    // Only show graded attempts
                                    if (attempt.status === 'graded' && attempt.quiz?.module) {
                                        const moduleId = attempt.quiz.module.id;
                                        const moduleName = attempt.quiz.module.nome;
                                        
                                        if (!attemptsByModule[moduleId]) {
                                            attemptsByModule[moduleId] = {
                                                module: attempt.quiz.module,
                                                moduleName: moduleName,
                                                attempts: []
                                            };
                                        }
                                        attemptsByModule[moduleId].attempts.push(attempt);
                                    }
                                });
                            }
                            
                            const modules = Object.values(attemptsByModule);
                            
                            return modules.length > 0 ? (
                                <div className="space-y-4">
                                    {modules.map((moduleData) => (
                                        <div key={moduleData.module.id} className="border-b pb-4 last:border-b-0">
                                            <h4 className="font-medium mb-2">{moduleData.moduleName}</h4>
                                            <div className="ml-4 space-y-2">
                                                {moduleData.attempts.map((attempt) => (
                                                    <div key={attempt.id} className="text-sm text-neutral-700 flex flex-col sm:flex-row sm:gap-4">
                                                        <span><strong>Tipo:</strong> {getEvaluationTypeLabel('quiz')}</span>
                                                        <span><strong>Nota:</strong> {attempt.score ?? 'N/A'}</span>
                                                        {attempt.completed_at && (
                                                            <span><strong>Data:</strong> {new Date(attempt.completed_at).toLocaleDateString('pt-PT')}</span>
                                                        )}
                                                    </div>
                                                ))}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-neutral-600">Nenhuma avaliação disponível</p>
                            );
                        })()}
                    </div>

                    {/* Progresso de Vídeos (por módulo) */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mt-6">
                        <h3 className="text-lg font-semibold mb-4">Progresso de Vídeos</h3>
                        {videoProgress.length === 0 ? (
                            <p className="text-neutral-600">Não há módulos com vídeos para o perfil deste formando.</p>
                        ) : (
                            <div className="space-y-4">
                                {videoProgress.map((mod) => {
                                    const pct = mod.total_videos > 0 ? Math.round((mod.completed_videos / mod.total_videos) * 100) : 0;
                                    return (
                                        <div key={mod.id} className="border border-neutral-50 rounded-lg p-4">
                                            <div className="flex items-center justify-between gap-3 mb-2">
                                                <span className="font-medium text-neutral-900">{mod.nome}</span>
                                                {mod.is_completed ? (
                                                    <span className="px-2.5 py-1 rounded-full text-xs font-semibold bg-green-100 text-green-800">Concluído</span>
                                                ) : (
                                                    <span className="px-2.5 py-1 rounded-full text-xs font-semibold bg-amber-100 text-amber-800">Em curso</span>
                                                )}
                                            </div>
                                            <div className="flex justify-between text-xs font-medium text-neutral-600 mb-1">
                                                <span>{mod.completed_videos}/{mod.total_videos} vídeos concluídos</span>
                                                <span>{pct}%</span>
                                            </div>
                                            <div className="w-full h-2 rounded-full bg-neutral-50 overflow-hidden mb-3">
                                                <div className={`h-full rounded-full ${mod.is_completed ? 'bg-green-500' : 'bg-amber-400'}`} style={{ width: `${pct}%` }} />
                                            </div>
                                            <ul className="space-y-1">
                                                {mod.videos.map((v) => (
                                                    <li key={v.id} className="flex items-center gap-2 text-sm text-neutral-700">
                                                        <span className={`w-2 h-2 rounded-full ${v.completed ? 'bg-green-500' : 'bg-neutral-200'}`} />
                                                        <span className="flex-1">{v.titulo}</span>
                                                        <span className={v.completed ? 'text-green-600 text-xs font-semibold' : 'text-neutral-600 text-xs'}>
                                                            {v.completed ? 'Concluído' : 'Pendente'}
                                                        </span>
                                                    </li>
                                                ))}
                                            </ul>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </div>

                    {/* Formulário de Acompanhamento (LF-262) — DA-facing call records */}
                    {canManageAcompanhamentos && (
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mt-6">
                            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 mb-4">
                                <h3 className="text-lg font-semibold">Acompanhamentos de 30 dias</h3>
                                {trainee.user_id && (
                                    <PrimaryButton href={route('post-training-followup.record.create', { user_id: trainee.user_id })} className="text-sm py-1 px-3">Registar Acompanhamento</PrimaryButton>
                                )}
                            </div>
                            {acompanhamentos.length > 0 ? (
                                <div className="space-y-3">
                                    {acompanhamentos.map((a) => (
                                        <Link
                                            key={a.id}
                                            href={route('post-training-followup.submission.show', a.id)}
                                            className="block border rounded-lg p-4 hover:bg-neutral-50 transition"
                                        >
                                            <div className="flex items-start justify-between gap-3">
                                                <div>
                                                    <span className={`px-2 py-1 rounded-full text-xs font-semibold ${a.atendeu === true ? 'bg-green-100 text-green-800' : a.atendeu === false ? 'bg-red-100 text-red-800' : 'bg-neutral-50 text-neutral-800'}`}>
                                                        {a.atendeu === true ? 'Atendeu' : a.atendeu === false ? 'Não atendeu' : 'N/D'}
                                                    </span>
                                                    {a.filled_by && (
                                                        <span className="ml-2 text-xs text-neutral-600">por {a.filled_by}</span>
                                                    )}
                                                    {a.observacoes && (
                                                        <p className="mt-2 text-sm text-neutral-800 line-clamp-2">{a.observacoes}</p>
                                                    )}
                                                </div>
                                                <span className="text-xs text-neutral-600 whitespace-nowrap">
                                                    {a.created_at ? new Date(a.created_at).toLocaleDateString('pt-PT') : ''}
                                                </span>
                                            </div>
                                        </Link>
                                    ))}
                                </div>
                            ) : (
                                <p className="text-neutral-600">
                                    {trainee.user_id
                                        ? 'Nenhum acompanhamento registado ainda.'
                                        : 'Este formando ainda não está associado a um utilizador.'}
                                </p>
                            )}
                        </div>
                    )}
                </div>
            </div>
            {/* Complete Training Modal — Modal partilhado (LF-100369 B4); não fecha a meio do pedido */}
            <Modal
                show={showCompleteModal}
                onClose={() => setShowCompleteModal(false)}
                closeable={!completing}
                maxWidth="md"
                labelledBy="complete-training-title"
                panelClassName="mb-0 p-6"
            >
                        <h3 id="complete-training-title" className="text-lg font-semibold text-neutral-800 mb-2">Concluir Formação</h3>
                        <p className="text-sm text-neutral-600 mb-4">
                            O formando <strong>{trainee.candidate?.nome_completo || trainee.user?.name}</strong> será transferido para o cargo selecionado a partir de hoje. Esta ação não pode ser desfeita.
                        </p>

                        <label htmlFor="complete-target-role" className="block text-sm font-medium text-neutral-700 mb-1">
                            Cargo de destino <span className="text-danger">*</span>
                        </label>
                        <select
                            id="complete-target-role"
                            value={targetRole}
                            onChange={(e) => setTargetRole(e.target.value)}
                            className={cn(fieldClass(), "w-full mb-4")}
                        >
                            <option value="">Selecionar cargo...</option>
                            <option value="Consultant">Consultor(a)</option>
                            <option value="TeamDirector">Diretor(a) de Equipa</option>
                            <option value="JuniorDistrictDirector">Diretor(a) de Distrito Júnior</option>
                        </select>

                        <label htmlFor="complete-agent-code" className="block text-sm font-medium text-neutral-700 mb-1">
                            Código de Agente <span className="text-danger">*</span>
                        </label>
                        <input
                            id="complete-agent-code"
                            type="text"
                            value={agentCode}
                            onChange={(e) => setAgentCode(e.target.value)}
                            placeholder="Ex: 12345"
                            aria-invalid={errors?.agent_code ? true : undefined}
                            className={cn(fieldClass({ invalid: !!errors?.agent_code }), "w-full mb-1")}
                        />
                        {errors?.agent_code && (
                            <p className="text-sm text-danger mb-4">{errors.agent_code}</p>
                        )}
                        {!errors?.agent_code && (
                            <div className="mb-4" />
                        )}

                        <div className="flex justify-end gap-3">
                            <SecondaryButton onClick={() => setShowCompleteModal(false)} disabled={completing}>
                                Cancelar
                            </SecondaryButton>
                            <PrimaryButton
                                type="button"
                                onClick={handleComplete}
                                disabled={!targetRole || !agentCode || completing}
                            >
                                {completing ? 'A processar...' : 'Confirmar'}
                            </PrimaryButton>
                        </div>
            </Modal>
        </AuthenticatedLayout>
    );
}
