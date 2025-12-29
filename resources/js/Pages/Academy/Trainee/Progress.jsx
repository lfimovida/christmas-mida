import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';

export default function Progress({ auth, trainee }) {
    return (
        <AuthenticatedLayout
            user={auth.user}
            header={<h2 className="font-semibold text-xl text-gray-800 leading-tight">Meu Progresso</h2>}
        >
            <Head title="Meu Progresso" />

            <div className="py-12">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8">
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Informações</h3>
                        <div className="grid grid-cols-2 gap-4">
                            <div>
                                <p className="text-sm text-gray-500">Nome</p>
                                <p className="font-medium">{trainee.candidate?.nome_completo}</p>
                            </div>
                            <div>
                                <p className="text-sm text-gray-500">Data de Registo</p>
                                <p className="font-medium">
                                    {trainee.registration_date ? new Date(trainee.registration_date).toLocaleDateString('pt-PT') : '-'}
                                </p>
                            </div>
                        </div>
                    </div>

                    {/* Enrollments */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Minhas Turmas</h3>
                        {trainee.enrollments && trainee.enrollments.length > 0 ? (
                            <div className="space-y-4">
                                {trainee.enrollments.map((enrollment) => (
                                    <div key={enrollment.id} className="border rounded-lg p-4">
                                        <h4 className="font-medium mb-2">{enrollment.academy_class?.nome || enrollment.academyClass?.nome || '-'}</h4>
                                        <div className="flex gap-4 text-sm">
                                            <span>Presenças: {enrollment.attendance_count}</span>
                                            <span>Faltas: {enrollment.absences_count}</span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        ) : (
                            <p className="text-gray-500">Nenhuma turma inscrita</p>
                        )}
                    </div>

                    {/* Quiz Attempts */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Testes de Avaliação Realizados</h3>
                        {(trainee.quiz_attempts || trainee.quizAttempts) && (trainee.quiz_attempts || trainee.quizAttempts).length > 0 ? (
                            <div className="space-y-4">
                                {(trainee.quiz_attempts || trainee.quizAttempts).map((attempt) => {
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
                                                            {quiz.pontuacao_maxima && (
                                                                <>
                                                                    <span>•</span>
                                                                    <span>{quiz.pontuacao_maxima} pontos máx.</span>
                                                                </>
                                                            )}
                                                        </div>
                                                    ) : (
                                                        <div>
                                                            {quiz.questions?.length || 0} {quiz.questions?.length === 1 ? 'questão' : 'questões'}
                                                            {quiz.pontuacao_maxima && ` • ${quiz.pontuacao_maxima} pontos máx.`}
                                                        </div>
                                                    )}
                                                </div>
                                            )}

                                            {attempt.completed_at && (
                                                <p className="text-xs text-gray-500 mt-2">
                                                    Concluído em: {new Date(attempt.completed_at).toLocaleDateString('pt-PT')}
                                                </p>
                                            )}

                                            {(attempt.status === 'graded' || attempt.status === 'completed') && (
                                                <div className="mt-3">
                                                    <Link href={route('academy.trainee.quiz-attempts.show', attempt.id)}>
                                                        <PrimaryButton className="text-sm py-1 px-3">
                                                            {attempt.status === 'graded' ? 'Ver Resultado' : 'Ver Detalhes'}
                                                        </PrimaryButton>
                                                    </Link>
                                                </div>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        ) : (
                            <p className="text-gray-500">Nenhum teste de avaliação realizado</p>
                        )}
                    </div>

                    {/* Evaluations */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        <h3 className="text-lg font-semibold mb-4">Avaliações por Módulo</h3>
                        {(() => {
                            // Group quiz attempts by module
                            const attemptsByModule = {};
                            
                            const quizAttempts = trainee.quiz_attempts || trainee.quizAttempts || [];
                            
                            if (quizAttempts.length > 0) {
                                quizAttempts.forEach((attempt) => {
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
                                                        <span><strong>Tipo:</strong> Teste de avaliação</span>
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




