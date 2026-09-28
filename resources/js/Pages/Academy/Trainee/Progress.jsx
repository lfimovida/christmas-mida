import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link } from '@inertiajs/react';
import { FaArrowLeft, FaCheckCircle, FaPlayCircle } from 'react-icons/fa';

/**
 * Área do Formando — "O Meu Progresso" (XD "Formando - O Meu Progresso").
 *
 * Progresso por formação: vídeos vistos + resultados dos testes, com % global
 * e detalhe por módulo (seção), seguido dos testes de avaliação realizados.
 */

function Bar({ pct, className = '' }) {
    const value = Math.max(0, Math.min(100, pct ?? 0));
    return (
        <div className={`w-full h-2.5 rounded-full bg-neutral-100 overflow-hidden ${className}`}>
            <div
                className={`h-full rounded-full transition-all ${value >= 100 ? 'bg-green-500' : 'bg-accent'}`}
                style={{ width: `${value}%` }}
            />
        </div>
    );
}

const scoreColor = (score) => {
    if (score >= 80) return 'bg-green-100 text-green-800';
    if (score >= 50) return 'bg-yellow-100 text-yellow-800';
    return 'bg-red-100 text-red-800';
};

const statusBadge = (attempt) => {
    switch (attempt.status) {
        case 'graded':
            return { label: `Avaliado: ${Math.round(attempt.score ?? 0)}%`, color: scoreColor(attempt.score ?? 0) };
        case 'completed':
            return { label: 'Submetido', color: 'bg-yellow-100 text-yellow-800' };
        case 'in_progress':
            return { label: 'Em Progresso', color: 'bg-blue-100 text-blue-800' };
        default:
            return null;
    }
};

export default function Progress({ auth, formacao, modules = [], attempts = [], enrollments = [], traineeInfo = null }) {
    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="O Meu Progresso" />

            <div className="py-6 sm:py-10">
                <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* LF-11 — navegação de regresso ao início do formando. */}
                    <Link
                        href={route('homepage')}
                        className="inline-flex items-center gap-2 mb-4 text-sm font-semibold text-neutral-600 hover:text-primary transition-colors"
                    >
                        <FaArrowLeft /> Voltar ao Início
                    </Link>
                    <h1 className="font-black text-2xl sm:text-3xl lg:text-4xl text-primary mb-6">
                        O meu Progresso
                    </h1>

                    {/* Formações */}
                    <div className="bg-white rounded-2xl shadow-sm p-5 sm:p-6 mb-6">
                        <div className="flex items-center justify-between gap-3 mb-4">
                            <h2 className="font-extrabold text-lg text-primary">Formações</h2>
                            <Link
                                href={route('academy.trainee.formacao')}
                                className="inline-flex items-center gap-2 rounded-full bg-accent hover:bg-accent-hover text-accent-foreground px-4 py-1.5 text-xs font-bold transition-colors"
                            >
                                <FaPlayCircle /> Continuar a formação
                            </Link>
                        </div>

                        {modules.length === 0 ? (
                            <p className="text-sm text-neutral-600 italic">
                                Ainda não há módulos disponíveis para o teu perfil.
                            </p>
                        ) : (
                            <>
                                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mb-6">
                                    {modules.map((mod) => (
                                        <div key={mod.id} className="rounded-2xl border border-neutral-100 p-4">
                                            <div className="flex items-start justify-between gap-2 mb-2">
                                                <p className="font-bold text-sm text-neutral-900">{mod.nome}</p>
                                                {mod.is_completed && <FaCheckCircle className="text-green-500 shrink-0 mt-0.5" />}
                                            </div>
                                            <Bar pct={mod.pct ?? 0} className="mb-1.5" />
                                            <p className="text-xs text-neutral-600">
                                                {mod.pct === null ? 'Sem conteúdo' : `${mod.pct}% concluído`}
                                            </p>
                                            <div className="mt-2 space-y-0.5 text-xs text-neutral-600">
                                                {mod.total_videos > 0 && (
                                                    <p>{mod.completed_videos}/{mod.total_videos} vídeos vistos</p>
                                                )}
                                                {mod.quiz_pct !== null && (
                                                    <p>Testes: média de {mod.quiz_pct}% ({mod.quizzes_avaliados} avaliado{mod.quizzes_avaliados === 1 ? '' : 's'})</p>
                                                )}
                                            </div>
                                        </div>
                                    ))}
                                </div>

                                {/* Barra global da formação */}
                                <div>
                                    <div className="flex justify-between text-xs font-bold text-neutral-600 mb-1">
                                        <span>{formacao?.titulo}</span>
                                        <span>{formacao?.overall_pct ?? 0}%</span>
                                    </div>
                                    <Bar pct={formacao?.overall_pct ?? 0} />
                                </div>
                            </>
                        )}
                    </div>

                    {/* Testes de Avaliação Realizados */}
                    <div className="bg-white rounded-2xl shadow-sm p-5 sm:p-6 mb-6">
                        <div className="flex items-center justify-between gap-3 mb-4">
                            <h2 className="font-extrabold text-lg text-primary">Testes de Avaliação Realizados</h2>
                            <Link
                                href={route('academy.trainee.quizzes')}
                                className="text-xs font-bold text-accent-ink hover:text-accent-hover"
                            >
                                Ver Todos
                            </Link>
                        </div>

                        {attempts.length === 0 ? (
                            <p className="text-sm text-neutral-600 italic">Ainda não realizaste testes de avaliação.</p>
                        ) : (
                            <div className="space-y-3">
                                {attempts.map((attempt) => {
                                    const badge = statusBadge(attempt);
                                    return (
                                        <div key={attempt.id} className="flex flex-col sm:flex-row sm:items-center justify-between gap-2 rounded-2xl border border-neutral-100 p-4">
                                            <div className="min-w-0">
                                                <p className="font-bold text-sm text-neutral-900 truncate">
                                                    {attempt.quiz_titulo || 'Teste de avaliação'}
                                                </p>
                                                <p className="text-xs text-neutral-600">
                                                    {attempt.module_nome ? `${attempt.module_nome} · ` : ''}
                                                    {attempt.completed_at
                                                        ? `Concluído a ${new Date(attempt.completed_at).toLocaleDateString('pt-PT')}`
                                                        : 'Por concluir'}
                                                </p>
                                            </div>
                                            <div className="flex items-center gap-3 shrink-0">
                                                {badge && (
                                                    <span className={`px-3 py-1 rounded-full text-xs font-semibold ${badge.color}`}>
                                                        {badge.label}
                                                    </span>
                                                )}
                                                {(attempt.status === 'graded' || attempt.status === 'completed') && (
                                                    <Link
                                                        href={route('academy.trainee.quiz-attempts.show', attempt.id)}
                                                        className="text-xs font-bold text-primary underline hover:text-accent-ink"
                                                    >
                                                        Ver Detalhes
                                                    </Link>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </div>

                    {/* Turmas + dados do formando */}
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-6">
                        <div className="bg-white rounded-2xl shadow-sm p-5 sm:p-6">
                            <h2 className="font-extrabold text-lg text-primary mb-3">As Minhas Turmas</h2>
                            {enrollments.length === 0 ? (
                                <p className="text-sm text-neutral-600 italic">Nenhuma turma inscrita.</p>
                            ) : (
                                <div className="space-y-3">
                                    {enrollments.map((e) => (
                                        <div key={e.id} className="rounded-2xl border border-neutral-100 p-3">
                                            <p className="font-bold text-sm text-neutral-900">{e.turma || '-'}</p>
                                            <p className="text-xs text-neutral-600">
                                                Presenças: {e.attendance_count ?? 0} · Faltas: {e.absences_count ?? 0}
                                            </p>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>

                        <div className="bg-white rounded-2xl shadow-sm p-5 sm:p-6">
                            <h2 className="font-extrabold text-lg text-primary mb-3">Informações</h2>
                            <div className="space-y-2 text-sm">
                                <div>
                                    <p className="text-xs text-neutral-600">Nome</p>
                                    <p className="font-semibold text-neutral-900">{traineeInfo?.nome || '-'}</p>
                                </div>
                                <div>
                                    <p className="text-xs text-neutral-600">Perfil</p>
                                    <p className="font-semibold text-neutral-900">{formacao?.perfil || '-'}</p>
                                </div>
                                <div>
                                    <p className="text-xs text-neutral-600">Data de Registo</p>
                                    <p className="font-semibold text-neutral-900">
                                        {traineeInfo?.registration_date
                                            ? new Date(traineeInfo.registration_date).toLocaleDateString('pt-PT')
                                            : '-'}
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
