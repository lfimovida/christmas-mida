import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';

export default function Show({ auth, trainee }) {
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
            return ['AcademyDirector', 'CEO', 'SuperAdmin', 'OperationsDirector', 'NationalCoordinator', 'AdministrativeCoordinator'].includes(roleName);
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
            in_training: 'bg-yellow-100 text-yellow-800',
            completed: 'bg-green-100 text-green-800',
            failed: 'bg-red-100 text-red-800',
            enrolled: 'bg-blue-100 text-blue-800',
            dropped: 'bg-gray-100 text-gray-800',
        };
        const labels = {
            registered: 'Registado',
            in_training: 'Em Formação',
            completed: 'Completo',
            failed: 'Reprovado',
            enrolled: 'Inscrito',
            dropped: 'Desistiu',
        };
        return (
            <span className={`px-2 py-1 rounded-full text-xs font-semibold whitespace-nowrap ${colors[status] || 'bg-gray-100 text-gray-800'}`}>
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
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">Detalhes do Formando</h2>
                        <div className="flex gap-2">
                            {trainee.candidate?.id && !isTrainer && canViewCandidate() && (
                                <Link href={route('academy.candidates.show', trainee.candidate.id)}>
                                    <PrimaryButton>Ver Candidatura</PrimaryButton>
                                </Link>
                            )}
                            <Link href={getTraineesIndexRoute()}>
                                <SecondaryButton>Voltar</SecondaryButton>
                            </Link>
                        </div>
                    </div>

                    {/* Basic Info */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-4 sm:p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Informações</h3>
                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                            <div>
                                <p className="text-sm text-gray-500">Nome</p>
                                <p className="font-medium">{trainee.candidate?.nome_completo || trainee.user?.name}</p>
                            </div>
                            <div>
                                <p className="text-sm text-gray-500">Email</p>
                                <p className="font-medium">{trainee.candidate?.email || trainee.user?.email}</p>
                            </div>
                            <div>
                                <p className="text-sm text-gray-500">Data de Registo</p>
                                <p className="font-medium">
                                    {trainee.registration_date ? new Date(trainee.registration_date).toLocaleDateString('pt-PT') : '-'}
                                </p>
                            </div>
                            <div>
                                <p className="text-sm text-gray-500">Estado</p>
                                {getStatusBadge(trainee.status)}
                            </div>
                        </div>
                    </div>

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
                                            <div className="text-sm text-gray-600 space-y-1">
                                                <p><span className="font-medium">Presenças:</span> {enrollment.attendance_count}</p>
                                                <p><span className="font-medium">Faltas:</span> {enrollment.absences_count}</p>
                                            </div>
                                        </div>
                                    ))}
                                </div>

                                {/* Desktop Table */}
                                <div className="hidden sm:block overflow-x-auto">
                                    <table className="min-w-full divide-y divide-gray-200">
                                        <thead>
                                            <tr>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Turma</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Módulo</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Presenças</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Faltas</th>
                                                <th className="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase">Estado</th>
                                            </tr>
                                        </thead>
                                        <tbody className="bg-white divide-y divide-gray-200">
                                            {trainee.enrollments.map((enrollment) => (
                                                <tr key={enrollment.id} className="hover:bg-gray-50">
                                                    <td className="px-4 py-4 whitespace-nowrap">{enrollment.academy_class?.nome || enrollment.academyClass?.nome || '-'}</td>
                                                    <td className="px-4 py-4 whitespace-nowrap">-</td>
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
                            <p className="text-gray-500">Nenhuma turma inscrita</p>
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
                                                        <p className="text-sm text-gray-600">Módulo: {quiz.module.nome}</p>
                                                    )}
                                                </div>
                                                {statusBadge && (
                                                    <span className={`px-3 py-1 rounded-full text-xs font-semibold ${statusBadge.color}`}>
                                                        {statusBadge.label}
                                                    </span>
                                                )}
                                            </div>

                                            {quiz && (
                                                <div className="mt-3 text-sm text-gray-600">
                                                    {quiz.sections && quiz.sections.length > 0 ? (
                                                        <div className="flex items-center gap-2 flex-wrap">
                                                            <span>{quiz.sections.length} {quiz.sections.length === 1 ? 'secção' : 'secções'}</span>
                                                            <span>•</span>
                                                            <span>{quiz.questions?.length || 0} {quiz.questions?.length === 1 ? 'pergunta' : 'perguntas'}</span>
                                                        </div>
                                                    ) : (
                                                        <div>
                                                            {quiz.questions?.length || 0} {quiz.questions?.length === 1 ? 'questão' : 'questões'}
                                                        </div>
                                                    )}
                                                </div>
                                            )}

                                            {attempt.completed_at && (
                                                <p className="text-xs text-gray-500 mt-2">
                                                    Concluído em: {new Date(attempt.completed_at).toLocaleDateString('pt-PT')}
                                                </p>
                                            )}

                                            {attempt.status === 'graded' && (
                                                <div className="mt-3">
                                                    <Link href={getQuizAttemptRoute(attempt.id)}>
                                                        <PrimaryButton className="text-sm py-1 px-3">
                                                            Ver Resultado
                                                        </PrimaryButton>
                                                    </Link>
                                                </div>
                                            )}
                                            {attempt.status === 'completed' && hasRole('Trainer') && (
                                                <div className="mt-3">
                                                    <Link href={getQuizAttemptRoute(attempt.id)}>
                                                        <PrimaryButton className="text-sm py-1 px-3">
                                                            Avaliar Teste de Avaliação
                                                        </PrimaryButton>
                                                    </Link>
                                                </div>
                                            )}
                                            {attempt.status === 'completed' && !hasRole('Trainer') && (
                                                <div className="mt-3">
                                                    <p className="text-sm text-gray-500 italic">
                                                        Aguardando avaliação do formador
                                                    </p>
                                                </div>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        ) : (
                            <p className="text-gray-500">Nenhum teste de avaliação realizado ainda.</p>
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
                                                    <div key={attempt.id} className="text-sm text-gray-600 flex flex-col sm:flex-row sm:gap-4">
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
                                <p className="text-gray-500">Nenhuma avaliação disponível</p>
                            );
                        })()}
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
