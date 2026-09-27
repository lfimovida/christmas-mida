import React, { useState, useRef, useEffect } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import DangerButton from '@/Components/DangerButton';
import Modal from '@/Components/Modal';

export default function Show({ auth, quiz, isAcademyDirector = false, isTrainer = false }) {
    const [showActionsMenu, setShowActionsMenu] = useState(false);
    // Confirmation modal state (replaces native confirm()): { title, message, confirmText, danger, onConfirm }
    const [confirmState, setConfirmState] = useState(null);
    const menuRef = useRef(null);

    // Detect if we're in the trainer context based on URL
    const isTrainerContext = typeof window !== 'undefined' && window.location.pathname.includes('/academia/formador/');
    const routePrefix = isTrainerContext ? 'academy.trainer.quizzes' : 'academy.quizzes';

    // Check if current user can edit this quiz
    const canEdit = quiz.is_created_by_current_user || (isTrainer && quiz.formador_id);

    // Close menu when clicking outside
    useEffect(() => {
        const handleClickOutside = (event) => {
            if (menuRef.current && !menuRef.current.contains(event.target)) {
                setShowActionsMenu(false);
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    const handleToggleArchive = () => {
        setShowActionsMenu(false);
        const action = quiz.is_active ? 'arquivar' : 'ativar';
        setConfirmState({
            title: quiz.is_active ? 'Arquivar teste' : 'Ativar teste',
            message: `Tem a certeza que deseja ${action} este teste de avaliação?`,
            confirmText: quiz.is_active ? 'Arquivar' : 'Ativar',
            danger: false,
            onConfirm: () => router.patch(route(`${routePrefix}.toggle-archive`, quiz.id)),
        });
    };

    const handleDelete = () => {
        setShowActionsMenu(false);
        setConfirmState({
            title: 'Eliminar teste',
            message: 'Tem a certeza que deseja eliminar permanentemente este teste de avaliação? Esta ação é irreversível.',
            confirmText: 'Eliminar',
            danger: true,
            onConfirm: () => router.delete(route(`${routePrefix}.destroy`, quiz.id)),
        });
    };
    
    // Determine creator display text
    const getCreatorDisplay = () => {
        if (quiz.is_created_by_current_user) {
            return <span className="text-gray-700 font-medium">Eu</span>;
        }
        if (quiz.is_academy_director_quiz) {
            return <span className="text-accent-ink font-semibold">Diretor da Academia</span>;
        }
        return quiz.trainer?.user?.name || '-';
    };

    const getQuestionTypeLabel = (tipo) => {
        const labels = {
            multiple_choice: 'Escolha Múltipla',
            true_false: 'Verdadeiro/Falso',
            text: 'Texto',
        };
        return labels[tipo] || tipo;
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={`Teste de Avaliação: ${quiz.titulo}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <div>
                            <h2 className="font-semibold text-2xl text-gray-800 leading-tight">
                                {quiz.titulo}
                                {!quiz.is_active && (
                                    <span className="ml-3 px-3 py-1 rounded-full text-sm bg-amber-100 text-amber-800">
                                        Arquivado
                                    </span>
                                )}
                            </h2>
                        </div>
                        <div className="flex flex-wrap gap-2">
                            {(isAcademyDirector || (isTrainer && canEdit)) && (
                                <>
                                    {quiz.is_active && (
                                        <Link href={route(`${routePrefix}.assign-form`, quiz.id)}>
                                            <PrimaryButton>Atribuir</PrimaryButton>
                                        </Link>
                                    )}
                                    <Link href={route(`${routePrefix}.edit`, quiz.id)}>
                                        <SecondaryButton>Editar</SecondaryButton>
                                    </Link>
                                    {/* Actions Dropdown */}
                                    <div className="relative" ref={menuRef}>
                                        <SecondaryButton
                                            onClick={() => setShowActionsMenu(!showActionsMenu)}
                                            className="flex items-center gap-1"
                                        >
                                            <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 5v.01M12 12v.01M12 19v.01M12 6a1 1 0 110-2 1 1 0 010 2zm0 7a1 1 0 110-2 1 1 0 010 2zm0 7a1 1 0 110-2 1 1 0 010 2z" />
                                            </svg>
                                        </SecondaryButton>

                                        {showActionsMenu && (
                                            <div className="absolute right-0 mt-2 w-48 bg-white rounded-md shadow-lg z-10 border border-gray-200">
                                                <div className="py-1">
                                                    <button
                                                        onClick={handleToggleArchive}
                                                        className="w-full text-left px-4 py-2 text-sm text-gray-700 hover:bg-gray-100 flex items-center gap-2"
                                                    >
                                                        {quiz.is_active ? (
                                                            <>
                                                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M5 8h14M5 8a2 2 0 110-4h14a2 2 0 110 4M5 8v10a2 2 0 002 2h10a2 2 0 002-2V8m-9 4h4" />
                                                                </svg>
                                                                Arquivar
                                                            </>
                                                        ) : (
                                                            <>
                                                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M5 13l4 4L19 7" />
                                                                </svg>
                                                                Ativar
                                                            </>
                                                        )}
                                                    </button>
                                                    <hr className="my-1" />
                                                    <button
                                                        onClick={handleDelete}
                                                        className="w-full text-left px-4 py-2 text-sm text-red-600 hover:bg-red-50 flex items-center gap-2"
                                                    >
                                                        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                        </svg>
                                                        Eliminar
                                                    </button>
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                </>
                            )}
                            <Link href={route(`${routePrefix}.index`)}>
                                <SecondaryButton>Voltar</SecondaryButton>
                            </Link>
                        </div>
                    </div>

                    {/* Quiz Info */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                        <h3 className="text-lg font-semibold mb-4">Informações do Teste de Avaliação</h3>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <span className="text-sm text-gray-500">Módulo</span>
                                <p className="font-medium">{quiz.module?.nome || '-'}</p>
                            </div>
                            <div>
                                <span className="text-sm text-gray-500">Formador</span>
                                <p className="font-medium">
                                    {getCreatorDisplay()}
                                </p>
                            </div>
                            <div>
                                <span className="text-sm text-gray-500">Pontuação Máxima</span>
                                <p className="font-medium">{quiz.pontuacao_maxima}</p>
                            </div>
                            <div>
                                <span className="text-sm text-gray-500">Tempo Limite</span>
                                <p className="font-medium">{quiz.tempo_limite ? `${quiz.tempo_limite} minutos` : 'Sem limite'}</p>
                            </div>
                            {quiz.descricao && (
                                <div className="sm:col-span-2">
                                    <span className="text-sm text-gray-500">Descrição</span>
                                    <p className="font-medium">{quiz.descricao}</p>
                                </div>
                            )}
                        </div>
                    </div>

                    {/* Sections and Questions */}
                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        <h3 className="text-lg font-semibold mb-4">
                            Estrutura do Teste de Avaliação
                            {quiz.sections && quiz.sections.length > 0 && (
                                <span className="ml-2 px-2 py-1 rounded text-sm bg-blue-100 text-blue-800">
                                    {quiz.sections.length} {quiz.sections.length === 1 ? 'secção' : 'secções'}
                                </span>
                            )}
                        </h3>

                        {(!quiz.sections || quiz.sections.length === 0) && (!quiz.questions || quiz.questions.length === 0) ? (
                            <p className="text-gray-500 text-center py-8">Nenhuma secção ou pergunta adicionada a este teste de avaliação.</p>
                        ) : (
                            <div className="space-y-6">
                                {quiz.sections && quiz.sections.length > 0 ? (
                                    // Group questions by section
                                    quiz.sections
                                        .sort((a, b) => a.ordem - b.ordem)
                                        .map((section) => {
                                            const sectionQuestions = (section.questions || [])
                                                .sort((a, b) => a.ordem - b.ordem);

                                            return (
                                                <div key={section.id} className="border-2 border-blue-300 rounded-lg p-5 bg-blue-50">
                                                    <div className="mb-4">
                                                        <h4 className="text-lg font-semibold text-blue-900 mb-1">
                                                            {section.titulo || `Secção ${section.ordem + 1}`}
                                                        </h4>
                                                        {section.descricao && (
                                                            <p className="text-sm text-blue-700 mb-2">{section.descricao}</p>
                                                        )}
                                                        <span className="text-xs text-blue-600">
                                                            {sectionQuestions.length} {sectionQuestions.length === 1 ? 'pergunta' : 'perguntas'}
                                                        </span>
                                                    </div>

                                                    {sectionQuestions.length > 0 ? (
                                                        <div className="space-y-4 mt-4">
                                                            {sectionQuestions.map((question, qIndex) => (
                                                                <div key={question.id} className="border border-gray-200 rounded-lg p-4 bg-white">
                                                                    <div className="flex justify-between items-start mb-2">
                                                                        <span className="text-sm text-gray-500">Pergunta {qIndex + 1}</span>
                                                                        <div className="flex gap-2">
                                                                            <span className="text-xs bg-blue-100 text-blue-800 px-2 py-1 rounded">
                                                                                {getQuestionTypeLabel(question.tipo)}
                                                                            </span>
                                                                            <span className="text-xs bg-gray-100 text-gray-800 px-2 py-1 rounded">
                                                                                {question.pontuacao} pts
                                                                            </span>
                                                                        </div>
                                                                    </div>
                                                                    <p className="font-medium mb-3">{question.pergunta}</p>

                                                                    {question.options && question.options.length > 0 && (
                                                                        <div className="space-y-2 ml-4">
                                                                            {question.options.map((option) => (
                                                                                <div
                                                                                    key={option.id}
                                                                                    className={`flex items-center gap-2 p-2 rounded ${
                                                                                        option.is_other_option
                                                                                            ? 'bg-amber-50 border border-amber-300'
                                                                                            : option.is_correct
                                                                                                ? 'bg-green-50 border border-green-200'
                                                                                                : 'bg-gray-50'
                                                                                    }`}
                                                                                >
                                                                                    {option.is_other_option ? (
                                                                                        <>
                                                                                            <svg className="w-4 h-4 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                                                                            </svg>
                                                                                            <span className="text-amber-800 font-medium">{option.opcao}</span>
                                                                                            <span className="text-xs text-amber-700 ml-auto">Avaliação manual</span>
                                                                                        </>
                                                                                    ) : (
                                                                                        <>
                                                                                            <span className={`w-2 h-2 rounded-full ${option.is_correct ? 'bg-green-500' : 'bg-gray-300'}`}></span>
                                                                                            <span className={option.is_correct ? 'text-green-800 font-medium' : ''}>{option.opcao}</span>
                                                                                            {option.is_correct && (
                                                                                                <span className="text-xs text-green-600 ml-auto">Correta</span>
                                                                                            )}
                                                                                        </>
                                                                                    )}
                                                                                </div>
                                                                            ))}
                                                                        </div>
                                                                    )}
                                                                </div>
                                                            ))}
                                                        </div>
                                                    ) : (
                                                        <p className="text-sm text-blue-600 italic mt-2">Esta secção ainda não tem perguntas.</p>
                                                    )}
                                                </div>
                                            );
                                        })
                                ) : (
                                    // Fallback: show questions without sections (shouldn't happen with new logic, but keeping for safety)
                                    <div className="space-y-4">
                                        {quiz.questions && quiz.questions.map((question, index) => (
                                            <div key={question.id} className="border border-gray-200 rounded-lg p-4">
                                                <div className="flex justify-between items-start mb-2">
                                                    <span className="text-sm text-gray-500">Pergunta {index + 1}</span>
                                                    <div className="flex gap-2">
                                                        <span className="text-xs bg-blue-100 text-blue-800 px-2 py-1 rounded">
                                                            {getQuestionTypeLabel(question.tipo)}
                                                        </span>
                                                        <span className="text-xs bg-gray-100 text-gray-800 px-2 py-1 rounded">
                                                            {question.pontuacao} pts
                                                        </span>
                                                    </div>
                                                </div>
                                                <p className="font-medium mb-3">{question.pergunta}</p>

                                                {question.options && question.options.length > 0 && (
                                                    <div className="space-y-2 ml-4">
                                                        {question.options.map((option) => (
                                                            <div
                                                                key={option.id}
                                                                className={`flex items-center gap-2 p-2 rounded ${
                                                                    option.is_other_option
                                                                        ? 'bg-amber-50 border border-amber-300'
                                                                        : option.is_correct
                                                                            ? 'bg-green-50 border border-green-200'
                                                                            : 'bg-gray-50'
                                                                }`}
                                                            >
                                                                {option.is_other_option ? (
                                                                    <>
                                                                        <svg className="w-4 h-4 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                                                        </svg>
                                                                        <span className="text-amber-800 font-medium">{option.opcao}</span>
                                                                        <span className="text-xs text-amber-700 ml-auto">Avaliação manual</span>
                                                                    </>
                                                                ) : (
                                                                    <>
                                                                        <span className={`w-2 h-2 rounded-full ${option.is_correct ? 'bg-green-500' : 'bg-gray-300'}`}></span>
                                                                        <span className={option.is_correct ? 'text-green-800 font-medium' : ''}>{option.opcao}</span>
                                                                        {option.is_correct && (
                                                                            <span className="text-xs text-green-600 ml-auto">Correta</span>
                                                                        )}
                                                                    </>
                                                                )}
                                                            </div>
                                                        ))}
                                                    </div>
                                                )}
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                </div>
            </div>

            {/* Confirmation modal (replaces native confirm()) */}
            <Modal show={!!confirmState} onClose={() => setConfirmState(null)} maxWidth="md">
                {confirmState && (
                    <div className="p-6">
                        <h3 className="text-lg font-semibold text-gray-900 mb-4">{confirmState.title}</h3>
                        <p className="text-gray-600 mb-6">{confirmState.message}</p>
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

