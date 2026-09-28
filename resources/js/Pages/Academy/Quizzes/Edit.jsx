import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm, router } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import DangerButton from '@/Components/DangerButton';
import TextInput from '@/Components/TextInput';
import InputError from '@/Components/InputError';
import Modal from '@/Components/Modal';
import { handleToast } from '@/Components/toast';

// Stable client-side id for questions. New questions have no DB id, so matching
// the edited question by `id` made `undefined === undefined` true for every
// unsaved question, rendering the edit form on all of them. We match by `_key`.
let academyQuestionKeySeq = 0;
const nextQuestionKey = () => `q_${++academyQuestionKeySeq}`;
// Question Component
function QuestionItem({
    question,
    index,
    globalIndex,
    onRemove,
    onMoveUp,
    onMoveDown,
    canMoveUp,
    canMoveDown,
    getQuestionTypeLabel,
    onEdit,
    onUpdate,
    isEditing,
    editingQuestion,
    onCancelEdit,
    sections,
    handleTypeChange,
    updateOption,
    addOption,
    removeOption
}) {
    const [localQuestion, setLocalQuestion] = useState(question);

    React.useEffect(() => {
        if (isEditing && editingQuestion && editingQuestion._key === question._key) {
            setLocalQuestion(editingQuestion);
        } else {
            setLocalQuestion(question);
        }
    }, [isEditing, editingQuestion, question]);

    if (isEditing && editingQuestion && editingQuestion._key === question._key) {
    return (
            <div className="border-2 border-blue-400 rounded-lg p-4 bg-blue-50">
                <div className="space-y-4">
                    <div className="flex items-center justify-between">
                        <h5 className="font-semibold text-blue-900">Editar Pergunta</h5>
                    <button
                            type="button"
                            onClick={onCancelEdit}
                            className="text-neutral-600 hover:text-neutral-800"
                    >
                        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M6 18L18 6M6 6l12 12" />
                        </svg>
                    </button>
                    </div>

                    {/* Question Text */}
                    <div>
                        <label className="block text-sm font-medium text-neutral-800 mb-1">Pergunta *</label>
                        <textarea
                            value={localQuestion.pergunta || ''}
                            onChange={(e) => setLocalQuestion({ ...localQuestion, pergunta: e.target.value })}
                            className="w-full rounded-lg border-neutral-200 shadow-sm"
                            rows={2}
                            required
                        />
                    </div>

                    {/* Question Type */}
                    <div>
                        <label className="block text-sm font-medium text-neutral-800 mb-1">Tipo de Pergunta *</label>
                        <select
                            value={localQuestion.tipo || 'multiple_choice'}
                            onChange={(e) => handleTypeChange(e.target.value, localQuestion, setLocalQuestion)}
                            className="w-full rounded-full border-neutral-200 shadow-sm"
                        >
                            <option value="multiple_choice">Escolha Múltipla</option>
                            <option value="true_false">Verdadeiro/Falso</option>
                            <option value="text">Texto</option>
                        </select>
                    </div>

                    {/* Points */}
                    <div>
                        <label className="block text-sm font-medium text-neutral-800 mb-1">Pontuação *</label>
                        <input
                            type="number"
                            value={localQuestion.pontuacao || 10}
                            onChange={(e) => setLocalQuestion({ ...localQuestion, pontuacao: parseFloat(e.target.value) || 10 })}
                            className="w-full rounded-full border-neutral-200 shadow-sm"
                            min="1"
                            step="0.5"
                            required
                        />
                    </div>

                    {/* "Other" Option Toggle - Only for multiple choice */}
                    {localQuestion.tipo === 'multiple_choice' && (
                        <div className="border border-amber-200 bg-amber-50 rounded-lg p-3">
                            <label className="flex items-start gap-2 cursor-pointer">
                                <input
                                    type="checkbox"
                                    checked={localQuestion.options?.some(opt => opt.is_other_option) || false}
                                    onChange={(e) => {
                                        const hasOther = localQuestion.options?.some(opt => opt.is_other_option);
                                        if (e.target.checked && !hasOther) {
                                            // Add "Other" option
                                            const newOptions = [...(localQuestion.options || []), {
                                                opcao: 'Outro (especifique)',
                                                is_correct: false,
                                                is_other_option: true,
                                                ordem: localQuestion.options?.length || 0
                                            }];
                                            setLocalQuestion({ ...localQuestion, options: newOptions });
                                        } else if (!e.target.checked && hasOther) {
                                            // Remove "Other" option
                                            const newOptions = localQuestion.options.filter(opt => !opt.is_other_option);
                                            setLocalQuestion({ ...localQuestion, options: newOptions });
                                        }
                                    }}
                                    className="rounded-none border-neutral-200 mt-0.5"
                                />
                                <div>
                                    <span className="text-sm font-medium text-neutral-800">Incluir opção "Outro" (resposta aberta)</span>
                                    <p className="text-xs text-amber-700 mt-1">
                                        Permite que os formandos escrevam uma resposta personalizada. Sempre requer avaliação manual.
                                    </p>
                                </div>
                            </label>
                        </div>
                    )}

                    {/* Section Selector */}
                    {sections && sections.length > 0 && (
                        <div>
                            <label className="block text-sm font-medium text-neutral-800 mb-1">Secção/Página *</label>
                            <select
                                value={localQuestion.section_id || ''}
                                onChange={(e) => setLocalQuestion({ ...localQuestion, section_id: parseInt(e.target.value) })}
                                className="w-full rounded-full border-neutral-200 shadow-sm"
                                required
                            >
                                <option value="">Selecione uma secção</option>
                                {sections.map((section) => (
                                    <option key={section.id} value={section.id}>
                                        {section.titulo || `Secção ${section.ordem + 1}`}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}

                    {/* Options (for multiple choice and true/false) */}
                    {localQuestion.tipo !== 'text' && (
                        <div>
                            <label className="block text-sm font-medium text-neutral-800 mb-2">Opções *</label>
                            <div className="space-y-2">
                                {localQuestion.options && localQuestion.options.map((opt, i) => (
                                    <div key={i} className={opt.is_other_option ? 'bg-amber-50 border border-amber-200 rounded-lg p-3' : 'flex items-center gap-2'}>
                                        {opt.is_other_option ? (
                                            // Special layout for "Other" option
                                            <div className="space-y-2">
                                                <div className="flex items-center gap-2">
                                                    <span className="text-xs text-amber-700 font-medium whitespace-nowrap">Opção "Outro":</span>
                                                    <input
                                                        type="text"
                                                        value={opt.opcao || ''}
                                                        onChange={(e) => updateOption(i, 'opcao', e.target.value, localQuestion, setLocalQuestion)}
                                                        className="flex-1 rounded-full border-neutral-200 shadow-sm bg-white"
                                                        placeholder="Outro (especifique)"
                                                    />
                                                </div>
                                                <div className="flex items-center gap-1 text-xs text-amber-700">
                                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                                    </svg>
                                                    <span className="font-medium">Sempre requer avaliação manual do formador</span>
                                                </div>
                                            </div>
                                        ) : (
                                            // Regular option layout
                                            <>
                                                <input
                                                    type="text"
                                                    value={opt.opcao || ''}
                                                    onChange={(e) => updateOption(i, 'opcao', e.target.value, localQuestion, setLocalQuestion)}
                                                    className="flex-1 rounded-full border-neutral-200 shadow-sm"
                                                    placeholder={`Opção ${i + 1}`}
                                                />
                                                <label className="flex items-center gap-1 cursor-pointer">
                                                    <input
                                                        type="checkbox"
                                                        checked={opt.is_correct || false}
                                                        onChange={(e) => updateOption(i, 'is_correct', e.target.checked, localQuestion, setLocalQuestion)}
                                                        className="rounded-none border-neutral-200"
                                                    />
                                                    <span className="text-sm text-neutral-800">Correta</span>
                                                </label>
                                                {localQuestion.options.length > 2 && (
                                                    <button
                                                        type="button"
                                                        onClick={() => removeOption(i, localQuestion, setLocalQuestion)}
                                                        className="text-red-600 hover:text-red-800"
                                                    >
                                                        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                        </svg>
                                                    </button>
                                                )}
                                            </>
                                        )}
                                    </div>
                                ))}
                                {localQuestion.tipo === 'multiple_choice' && (
                                    <button
                                        type="button"
                                        onClick={() => addOption(localQuestion, setLocalQuestion)}
                                        className="text-sm text-blue-600 hover:text-blue-800 flex items-center gap-1"
                                    >
                                        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 4v16m8-8H4" />
                                        </svg>
                                        Adicionar Opção
                                    </button>
                                )}
                            </div>
                        </div>
                    )}

                    {/* Action Buttons */}
                    <div className="flex gap-2 pt-2">
                        <PrimaryButton type="button" onClick={() => onUpdate(localQuestion)}>
                            Guardar Alterações
                        </PrimaryButton>
                        <SecondaryButton type="button" onClick={onCancelEdit}>
                            Cancelar
                        </SecondaryButton>
                    </div>
                </div>
            </div>
        );
    }

    return (
        <div className="border border-neutral-100 rounded-lg p-3 sm:p-4 bg-neutral-50">
            <div className="flex flex-col sm:flex-row sm:justify-between sm:items-start gap-2 sm:gap-0 mb-2">
                <div className="flex items-center gap-2 flex-wrap">
                    <div className="flex flex-col gap-1">
                        <button
                            type="button"
                            onClick={onMoveUp}
                            disabled={!canMoveUp}
                            className={`text-neutral-600 hover:text-neutral-700 disabled:opacity-30 disabled:cursor-not-allowed`}
                            title="Mover para cima"
                        >
                            <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M5 15l7-7 7 7" />
                            </svg>
                        </button>
                        <button
                            type="button"
                            onClick={onMoveDown}
                            disabled={!canMoveDown}
                            className={`text-neutral-600 hover:text-neutral-700 disabled:opacity-30 disabled:cursor-not-allowed`}
                            title="Mover para baixo"
                        >
                            <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>
                    </div>
                    <div className="flex flex-wrap gap-1 sm:gap-2">
                        <span className="text-xs bg-blue-100 text-blue-800 px-2 py-1 rounded-lg">
                            {getQuestionTypeLabel(question.tipo)}
                        </span>
                        <span className="text-xs bg-neutral-50 text-neutral-900 px-2 py-1 rounded-lg">
                            {question.pontuacao} pts
                        </span>
                    </div>
                </div>
                <div className="flex flex-wrap gap-2">
                    <SecondaryButton
                        type="button"
                        onClick={() => onEdit(question)}
                        className="text-xs sm:text-sm py-1 px-2 sm:px-3"
                    >
                        Editar
                    </SecondaryButton>
                    <DangerButton type="button" onClick={() => onRemove(globalIndex)} className="text-xs sm:text-sm py-1 px-2 sm:px-3">
                    Remover
                </DangerButton>
                </div>
            </div>
            <p className="font-medium">{question.pergunta}</p>
            {question.options && question.options.length > 0 && (
                <ul className="mt-2 ml-4 text-sm text-neutral-700">
                    {question.options.map((opt, i) => (
                        <li key={i} className={opt.is_other_option ? 'text-amber-600 font-medium' : opt.is_correct ? 'text-green-600 font-medium' : ''}>
                            • {opt.opcao} {opt.is_correct && '✓'}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

// Section Component
function SectionItem({
    section,
    index,
    questions,
    onRemove,
    onMoveUp,
    onMoveDown,
    canMoveUp,
    canMoveDown,
    onQuestionRemove,
    onQuestionMoveUp,
    onQuestionMoveDown,
    getQuestionTypeLabel,
    onEdit,
    onUpdate,
    isEditing,
    editingSection,
    onCancelEdit,
    onQuestionEdit,
    onQuestionUpdate,
    editingQuestion,
    onQuestionCancelEdit,
    sections,
    handleTypeChange,
    updateOption,
    addOption,
    removeOption
}) {
    const sectionQuestions = questions.filter(q => q.section_id === section.id).sort((a, b) => a.ordem - b.ordem);
    const [localSection, setLocalSection] = useState(section);

    React.useEffect(() => {
        if (isEditing && editingSection && (editingSection.id === section.id || editingSection === section)) {
            setLocalSection(editingSection);
        } else {
            setLocalSection(section);
        }
    }, [isEditing, editingSection, section]);

    const isCurrentlyEditing = isEditing && editingSection && (editingSection.id === section.id || editingSection === section);

    return (
        <div className="border-2 border-blue-300 rounded-lg p-3 sm:p-4 bg-blue-50 mb-4">
            <div className="flex flex-col sm:flex-row sm:justify-between sm:items-start gap-3 mb-3">
                <div className="flex items-start gap-2 flex-1 min-w-0">
                    <div className="flex flex-col gap-1 flex-shrink-0">
                        <button
                            type="button"
                            onClick={onMoveUp}
                            disabled={!canMoveUp || isCurrentlyEditing}
                            className={`text-neutral-600 hover:text-neutral-700 disabled:opacity-30 disabled:cursor-not-allowed`}
                            title="Mover secção para cima"
                        >
                            <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M5 15l7-7 7 7" />
                            </svg>
                        </button>
                        <button
                            type="button"
                            onClick={onMoveDown}
                            disabled={!canMoveDown || isCurrentlyEditing}
                            className={`text-neutral-600 hover:text-neutral-700 disabled:opacity-30 disabled:cursor-not-allowed`}
                            title="Mover secção para baixo"
                        >
                            <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19 9l-7 7-7-7" />
                            </svg>
                        </button>
                    </div>
                    <div className="flex-1 min-w-0">
                        {isCurrentlyEditing ? (
                            <div className="space-y-2">
                                <div>
                                    <label className="block text-xs font-medium text-neutral-800 mb-1">Título da Secção *</label>
                                    <input
                                        type="text"
                                        value={localSection.titulo || ''}
                                        onChange={(e) => setLocalSection({ ...localSection, titulo: e.target.value })}
                                        className="w-full rounded-full border-neutral-200 shadow-sm text-base sm:text-lg font-semibold"
                                        placeholder="Ex: Parte 1 - Conceitos Básicos"
                                    />
                                </div>
                                <div>
                                    <label className="block text-xs font-medium text-neutral-800 mb-1">Descrição (opcional)</label>
                                    <textarea
                                        value={localSection.descricao || ''}
                                        onChange={(e) => setLocalSection({ ...localSection, descricao: e.target.value })}
                                        className="w-full rounded-lg border-neutral-200 shadow-sm"
                                        rows={2}
                                        placeholder="Descrição da secção..."
                                    />
                                </div>
                                <div className="flex flex-wrap gap-2 mt-2">
                                    <PrimaryButton
                                        type="button"
                                        onClick={() => onUpdate(localSection)}
                                        className="text-xs sm:text-sm py-1 px-2 sm:px-3"
                                    >
                                        Guardar
                                    </PrimaryButton>
                                    <SecondaryButton
                                        type="button"
                                        onClick={onCancelEdit}
                                        className="text-xs sm:text-sm py-1 px-2 sm:px-3"
                                    >
                                        Cancelar
                                    </SecondaryButton>
                                </div>
                            </div>
                        ) : (
                            <>
                                <h4 className="font-semibold text-base sm:text-lg text-blue-900 break-words">
                                    {section.titulo || `Secção ${index + 1}`}
                                </h4>
                                {section.descricao && (
                                    <p className="text-sm text-blue-700 mt-1 break-words">{section.descricao}</p>
                                )}
                                <span className="text-xs text-blue-600 mt-1 inline-block">
                                    {sectionQuestions.length} {sectionQuestions.length === 1 ? 'pergunta' : 'perguntas'}
                                </span>
                            </>
                        )}
                    </div>
                </div>
                {!isCurrentlyEditing && (
                    <div className="flex flex-wrap gap-2 flex-shrink-0">
                        <SecondaryButton
                            type="button"
                            onClick={() => onEdit(section)}
                            className="text-xs sm:text-sm py-1 px-2 sm:px-3"
                        >
                            Editar
                        </SecondaryButton>
                        <DangerButton type="button" onClick={() => onRemove(index)} className="text-xs sm:text-sm py-1 px-2 sm:px-3">
                            Remover Secção
                        </DangerButton>
                    </div>
                )}
            </div>

                    <div className="space-y-2 mt-3">
                        {sectionQuestions.map((question, qIndex) => {
                    const canQuestionMoveUp = qIndex > 0;
                    const canQuestionMoveDown = qIndex < sectionQuestions.length - 1;
                    const questionGlobalIndex = questions.findIndex(q =>
                        (q.id && question.id ? q.id === question.id : q === question)
                    );
                            return (
                        <QuestionItem
                            key={question._key || question.id || `temp-${section.id}-${qIndex}`}
                                    question={question}
                            index={qIndex}
                            globalIndex={questionGlobalIndex}
                                    onRemove={onQuestionRemove}
                            onMoveUp={() => onQuestionMoveUp(qIndex, section.id)}
                            onMoveDown={() => onQuestionMoveDown(qIndex, section.id)}
                            canMoveUp={canQuestionMoveUp}
                            canMoveDown={canQuestionMoveDown}
                                    getQuestionTypeLabel={getQuestionTypeLabel}
                            onEdit={onQuestionEdit}
                            onUpdate={onQuestionUpdate}
                            isEditing={editingQuestion !== null}
                            editingQuestion={editingQuestion}
                            onCancelEdit={onQuestionCancelEdit}
                            sections={sections}
                            handleTypeChange={handleTypeChange}
                            updateOption={updateOption}
                            addOption={addOption}
                            removeOption={removeOption}
                                />
                            );
                        })}
                    </div>
        </div>
    );
}

export default function Edit({ auth, modules, trainer, quiz, isDraft = false }) {
    // Detect if we're in the trainer context based on URL
    const isTrainerContext = typeof window !== 'undefined' && window.location.pathname.includes('/academia/formador/');

    // Determine route prefix based on context and whether it's a draft
    let routePrefix;
    if (isDraft) {
        routePrefix = isTrainerContext ? 'academy.trainer.drafts' : 'academy.drafts';
    } else {
        routePrefix = isTrainerContext ? 'academy.trainer.quizzes' : 'academy.quizzes';
    }

    // Transform quiz data for form
    const transformQuestions = (questions) => {
        return questions.map(q => ({
            _key: nextQuestionKey(),
            id: q.id,
            pergunta: q.pergunta,
            tipo: q.tipo,
            pontuacao: parseFloat(q.pontuacao),
            ordem: q.ordem,
            section_id: Number(q.section_id),
            options: q.options ? q.options.map(opt => ({
                id: opt.id,
                opcao: opt.opcao,
                is_correct: opt.is_correct,
                is_other_option: opt.is_other_option,
                ordem: opt.ordem,
            })) : [],
        }));
    };

    const transformSections = (sections) => {
        return sections.map(s => ({
            id: s.id,
            titulo: s.titulo,
            descricao: s.descricao,
            ordem: s.ordem,
        }));
    };

    const { data, setData, patch, processing, errors } = useForm({
        module_id: quiz.module_id || '',
        titulo: quiz.titulo || '',
        descricao: quiz.descricao || '',
        pontuacao_maxima: quiz.pontuacao_maxima || 100,
        questions: transformQuestions(quiz.questions || []),
        sections: transformSections(quiz.sections || []),
    });

    const [currentQuestion, setCurrentQuestion] = useState({
        pergunta: '',
        tipo: 'multiple_choice',
        pontuacao: 10,
        section_id: '', // Must be set to a section
        options: [
            { opcao: '', is_correct: false, is_other_option: false, ordem: 0 },
            { opcao: '', is_correct: false, is_other_option: false, ordem: 1 },
        ],
    });

    const [currentSection, setCurrentSection] = useState({
        titulo: '',
        descricao: '',
    });

    const [showNoQuestionsWarning, setShowNoQuestionsWarning] = useState(false);
    const [questionJustAdded, setQuestionJustAdded] = useState(false);
    const [showAddSectionForm, setShowAddSectionForm] = useState(false);
    const [editingSection, setEditingSection] = useState(null);
    const [editingQuestion, setEditingQuestion] = useState(null);
    // Confirmation modal state (replaces native confirm()): { title, message, confirmText, danger, onConfirm }
    const [confirmState, setConfirmState] = useState(null);

    // Check if current question form has content
    const hasUnsubmittedQuestion = currentQuestion.pergunta.trim().length > 0;

    // Generate unique IDs for sections (for new sections)
    const getNextSectionId = () => {
        if (data.sections.length === 0) return -1; // Use negative IDs for new sections
        const existingIds = data.sections.map(s => s.id || 0).filter(id => id > 0);
        const newIds = data.sections.map(s => s.id || 0).filter(id => id < 0);
        if (newIds.length === 0) return -1;
        return Math.min(...newIds) - 1; // Decrement for new sections
    };

    const addSection = () => {
        if (!currentSection.titulo.trim()) {
            handleToast({ message: 'Por favor, insira um título para a secção.', type: 'warning' });
            return;
        }

        const newSection = {
            id: getNextSectionId(),
            titulo: currentSection.titulo,
            descricao: currentSection.descricao || null,
            ordem: data.sections.length,
        };

        // If this is the first section and there are orphan (sectionless) questions,
        // move them into the new section so they stay visible and saveable.
        // Apply both updates in a single setData call so neither gets overwritten.
        const isFirstSection = data.sections.length === 0;
        const hasOrphanQuestions = data.questions.some(q => !q.section_id);
        setData({
            ...data,
            sections: [...data.sections, newSection],
            questions: (isFirstSection && hasOrphanQuestions)
                ? data.questions.map(q => q.section_id ? q : { ...q, section_id: newSection.id })
                : data.questions,
        });
        setCurrentSection({ titulo: '', descricao: '' });
        setShowAddSectionForm(false);
    };

    const performRemoveSection = (index) => {
        const section = data.sections[index];
        // Remove the section and any questions that belonged to it, in a single update.
        const updatedQuestions = data.questions.filter(q => q.section_id !== section.id);
        const updatedSections = data.sections.filter((_, i) => i !== index);
        setData({
            ...data,
            questions: updatedQuestions,
            sections: updatedSections.map((s, i) => ({ ...s, ordem: i })),
        });
    };

    const removeSection = (index) => {
        const section = data.sections[index];
        const sectionQuestions = data.questions.filter(q => q.section_id === section.id);

        if (sectionQuestions.length > 0) {
            setConfirmState({
                title: 'Remover Secção',
                message: `Esta secção tem ${sectionQuestions.length} pergunta(s). Ao remover a secção, as perguntas também serão removidas. Deseja continuar?`,
                confirmText: 'Remover Secção',
                danger: true,
                onConfirm: () => performRemoveSection(index),
            });
            return;
        }

        performRemoveSection(index);
    };

    const addQuestion = () => {
        if (!currentQuestion.pergunta.trim()) {
            handleToast({ message: 'Por favor, insira a pergunta.', type: 'warning' });
            return;
        }

        if (data.sections.length > 0 && !currentQuestion.section_id) {
            handleToast({ message: 'Por favor, selecione uma secção para a pergunta.', type: 'warning' });
            return;
        }

        // Validate options for multiple choice and true/false
        if (currentQuestion.tipo !== 'text') {
            const hasCorrect = currentQuestion.options.some(o => o.is_correct);
            const hasOptions = currentQuestion.options.some(o => o.opcao.trim());
            if (!hasCorrect) {
                handleToast({ message: 'Por favor, selecione pelo menos uma opção correta.', type: 'warning' });
                return;
            }
            if (!hasOptions) {
                handleToast({ message: 'Por favor, preencha as opções.', type: 'warning' });
                return;
            }
        }

        const sectionId = currentQuestion.section_id ? parseInt(currentQuestion.section_id) : null;
        // Get questions in the same section (or orphan siblings when no section)
        const sectionQuestions = data.questions.filter(q => (q.section_id ?? null) === sectionId);

        const newQuestion = {
            ...currentQuestion,
            _key: nextQuestionKey(),
            section_id: sectionId,
            ordem: sectionQuestions.length,
            options: currentQuestion.options.map((opt, i) => ({ ...opt, ordem: i })),
        };

        setData('questions', [...data.questions, newQuestion]);
        setCurrentQuestion({
            pergunta: '',
            tipo: 'multiple_choice',
            pontuacao: 10,
            section_id: currentQuestion.section_id, // Keep the same section
            options: [
                { opcao: '', is_correct: false, ordem: 0 },
                { opcao: '', is_correct: false, ordem: 1 },
            ],
        });
        setShowNoQuestionsWarning(false);
        setQuestionJustAdded(true);
        setTimeout(() => setQuestionJustAdded(false), 3000);
    };

    const removeQuestion = (index) => {
        const updated = data.questions.filter((_, i) => i !== index);
        // Reorder questions in the same section
        const question = data.questions[index];
        const sectionQuestions = updated.filter(q =>
            q.section_id === question.section_id
        );
        const reordered = updated.map(q => {
            if (q.section_id === question.section_id) {
                const newIndex = sectionQuestions.findIndex(sq => sq === q);
                return { ...q, ordem: newIndex };
            }
            return q;
        });
        setData('questions', reordered);
    };

    const moveSectionUp = (index) => {
        if (index === 0) return;
        const newSections = [...data.sections];
        [newSections[index - 1], newSections[index]] = [newSections[index], newSections[index - 1]];
        setData('sections', newSections.map((s, i) => ({ ...s, ordem: i })));
    };

    const moveSectionDown = (index) => {
        if (index === data.sections.length - 1) return;
        const newSections = [...data.sections];
        [newSections[index], newSections[index + 1]] = [newSections[index + 1], newSections[index]];
        setData('sections', newSections.map((s, i) => ({ ...s, ordem: i })));
    };

    const moveQuestionUp = (sortedIndex, sectionId) => {
        const sectionQuestions = data.questions
            .filter(q => q.section_id === sectionId)
            .sort((a, b) => a.ordem - b.ordem);

        if (sortedIndex <= 0 || sortedIndex >= sectionQuestions.length) return;

        const reordered = [...sectionQuestions];
        [reordered[sortedIndex - 1], reordered[sortedIndex]] = [reordered[sortedIndex], reordered[sortedIndex - 1]];

        const updatedQuestions = data.questions.map(q => {
            if (q.section_id !== sectionId) return q;
            const newIndex = reordered.findIndex(rq => (q.id && rq.id ? q.id === rq.id : q === rq));
            return newIndex !== -1 ? { ...q, ordem: newIndex } : q;
        });

        setData('questions', updatedQuestions);
    };

    const moveQuestionDown = (sortedIndex, sectionId) => {
        const sectionQuestions = data.questions
            .filter(q => q.section_id === sectionId)
            .sort((a, b) => a.ordem - b.ordem);

        if (sortedIndex < 0 || sortedIndex >= sectionQuestions.length - 1) return;

        const reordered = [...sectionQuestions];
        [reordered[sortedIndex], reordered[sortedIndex + 1]] = [reordered[sortedIndex + 1], reordered[sortedIndex]];

            const updatedQuestions = data.questions.map(q => {
            if (q.section_id !== sectionId) return q;
            const newIndex = reordered.findIndex(rq => (q.id && rq.id ? q.id === rq.id : q === rq));
            return newIndex !== -1 ? { ...q, ordem: newIndex } : q;
        });

            setData('questions', updatedQuestions);
    };

    const addOption = () => {
        setCurrentQuestion({
            ...currentQuestion,
            options: [...currentQuestion.options, { opcao: '', is_correct: false, is_other_option: false, ordem: currentQuestion.options.length }],
        });
    };

    const updateOption = (index, field, value) => {
        const newOptions = [...currentQuestion.options];

        // Handle "Other" option mutual exclusion
        if (field === 'is_other_option' && value === true) {
            // Uncheck all other "Other" options and set their text back if it was auto-filled
            newOptions.forEach((opt, i) => {
                if (i !== index && opt.is_other_option) {
                    opt.is_other_option = false;
                    if (opt.opcao === 'Outro (especifique)') {
                        opt.opcao = '';
                    }
                }
            });
            // Auto-fill the option text
            newOptions[index] = { ...newOptions[index], [field]: value, opcao: 'Outro (especifique)' };
        } else if (field === 'is_other_option' && value === false) {
            // When unchecking "Other", clear the text if it's the default
            newOptions[index] = { ...newOptions[index], [field]: value };
            if (newOptions[index].opcao === 'Outro (especifique)') {
                newOptions[index].opcao = '';
            }
        } else {
            newOptions[index] = { ...newOptions[index], [field]: value };
        }

        setCurrentQuestion({ ...currentQuestion, options: newOptions });
    };

    const removeOption = (index) => {
        if (currentQuestion.options.length <= 2) return;
        const newOptions = currentQuestion.options.filter((_, i) => i !== index);
        setCurrentQuestion({ ...currentQuestion, options: newOptions });
    };

    const handleTypeChange = (tipo, question = null, setQuestion = null) => {
        const targetQuestion = question || currentQuestion;
        const setTargetQuestion = setQuestion || setCurrentQuestion;

        if (tipo === 'true_false') {
            setTargetQuestion({
                ...targetQuestion,
                tipo,
                options: [
                    { opcao: 'Verdadeiro', is_correct: false, is_other_option: false, ordem: 0 },
                    { opcao: 'Falso', is_correct: false, is_other_option: false, ordem: 1 },
                ],
            });
        } else if (tipo === 'text') {
            setTargetQuestion({
                ...targetQuestion,
                tipo,
                options: [],
            });
        } else {
            setTargetQuestion({
                ...targetQuestion,
                tipo,
                options: targetQuestion.options && targetQuestion.options.length > 0 ? targetQuestion.options : [
                    { opcao: '', is_correct: false, is_other_option: false, ordem: 0 },
                    { opcao: '', is_correct: false, is_other_option: false, ordem: 1 },
                ],
            });
        }
    };

    // Section editing functions
    const startEditingSection = (section) => {
        setEditingSection({ ...section });
        setEditingQuestion(null); // Cancel any question editing
    };

    const updateSection = (updatedSection) => {
        if (!updatedSection.titulo || !updatedSection.titulo.trim()) {
            handleToast({ message: 'Por favor, insira um título para a secção.', type: 'warning' });
            return;
        }

        const updatedSections = data.sections.map(s =>
            (s.id === updatedSection.id || s === updatedSection) ? updatedSection : s
        );
        setData('sections', updatedSections);
        setEditingSection(null);
    };

    const cancelEditingSection = () => {
        setEditingSection(null);
    };

    // Question editing functions
    const startEditingQuestion = (question) => {
        setEditingQuestion({ ...question });
        setEditingSection(null); // Cancel any section editing
    };

    const updateQuestion = (updatedQuestion) => {
        if (!updatedQuestion.pergunta || !updatedQuestion.pergunta.trim()) {
            handleToast({ message: 'Por favor, insira a pergunta.', type: 'warning' });
            return;
        }

        if (data.sections.length > 0 && !updatedQuestion.section_id) {
            handleToast({ message: 'Por favor, selecione uma secção para a pergunta.', type: 'warning' });
            return;
        }

        // Validate options for multiple choice and true/false
        if (updatedQuestion.tipo !== 'text') {
            const hasCorrect = updatedQuestion.options.some(o => o.is_correct);
            const hasOptions = updatedQuestion.options.some(o => o.opcao && o.opcao.trim());
            if (!hasCorrect) {
                handleToast({ message: 'Por favor, selecione pelo menos uma opção correta.', type: 'warning' });
                return;
            }
            if (!hasOptions) {
                handleToast({ message: 'Por favor, preencha as opções.', type: 'warning' });
                return;
            }
        }

        // Ensure options have ordem
        const questionWithOrderedOptions = {
            ...updatedQuestion,
            options: updatedQuestion.options ? updatedQuestion.options.map((opt, i) => ({ ...opt, ordem: i })) : [],
        };

        // Match the edited question by its stable client key.
        const updatedQuestions = data.questions.map(q =>
            q._key === questionWithOrderedOptions._key ? questionWithOrderedOptions : q
        );

        setData('questions', updatedQuestions);
        setEditingQuestion(null);
    };

    const cancelEditingQuestion = () => {
        setEditingQuestion(null);
    };

    // Helper functions for question options
    const updateQuestionOption = (index, field, value, question, setQuestion) => {
        const newOptions = [...question.options];

        // Handle "Other" option mutual exclusion
        if (field === 'is_other_option' && value === true) {
            // Uncheck all other "Other" options and set their text back if it was auto-filled
            newOptions.forEach((opt, i) => {
                if (i !== index && opt.is_other_option) {
                    opt.is_other_option = false;
                    if (opt.opcao === 'Outro (especifique)') {
                        opt.opcao = '';
                    }
                }
            });
            // Auto-fill the option text
            newOptions[index] = { ...newOptions[index], [field]: value, opcao: 'Outro (especifique)' };
        } else if (field === 'is_other_option' && value === false) {
            // When unchecking "Other", clear the text if it's the default
            newOptions[index] = { ...newOptions[index], [field]: value };
            if (newOptions[index].opcao === 'Outro (especifique)') {
                newOptions[index].opcao = '';
            }
        } else {
            newOptions[index] = { ...newOptions[index], [field]: value };
        }

        setQuestion({ ...question, options: newOptions });
    };

    const addQuestionOption = (question, setQuestion) => {
        setQuestion({
            ...question,
            options: [...question.options, { opcao: '', is_correct: false, is_other_option: false, ordem: question.options.length }],
        });
    };

    const removeQuestionOption = (index, question, setQuestion) => {
        if (question.options.length <= 2) return;
        const newOptions = question.options.filter((_, i) => i !== index);
        setQuestion({ ...question, options: newOptions.map((opt, i) => ({ ...opt, ordem: i })) });
    };

    // Calculate total points from all questions
    const calculateTotalPoints = () => {
        return data.questions.reduce((total, question) => {
            return total + (parseFloat(question.pontuacao) || 0);
        }, 0);
    };

    const totalPoints = calculateTotalPoints();
    const maxPoints = parseFloat(data.pontuacao_maxima) || 0;
    const pointsMatch = totalPoints === maxPoints;

    // Performs the actual save (extracted so the "unsubmitted question" confirmation can resume it).
    const submitForm = () => {
        if (isDraft) {
            // No validation for points matching when saving draft - allow incomplete drafts
            router.patch(route(`${routePrefix}.update`, quiz.id), data);
        } else {
            const currentTotal = calculateTotalPoints();
            if (currentTotal !== maxPoints) {
                handleToast({ message: `A soma das pontuações das perguntas (${currentTotal}) não corresponde à pontuação máxima definida (${maxPoints}). Por favor, ajuste as pontuações.`, type: 'warning' });
                return;
            }
            router.patch(route(`${routePrefix}.update`, quiz.id), data);
        }
    };

    const handleSubmit = (e) => {
        e.preventDefault();

        if (isDraft) {
            // For drafts: minimal validation - only title required
            if (!data.titulo.trim()) {
                handleToast({ message: 'Por favor, insira pelo menos um título para guardar o rascunho.', type: 'warning' });
                return;
            }
        } else {
            // For final quizzes: at least one question required
            if (data.questions.length === 0) {
                setShowNoQuestionsWarning(true);
                document.getElementById('add-question-section')?.scrollIntoView({ behavior: 'smooth' });
                return;
            }
        }

        if (hasUnsubmittedQuestion) {
            setConfirmState({
                title: 'Pergunta por adicionar',
                message: 'Tem uma pergunta por adicionar. Deseja continuar sem ela?',
                confirmText: 'Continuar',
                danger: false,
                onConfirm: submitForm,
            });
            return;
        }

        submitForm();
    };

    // Performs the actual draft completion (extracted so the confirmation can resume it).
    const completeDraft = () => {
        // Validate points match
        const currentTotal = calculateTotalPoints();
        if (currentTotal !== maxPoints) {
            handleToast({ message: `A soma das pontuações das perguntas (${currentTotal}) não corresponde à pontuação máxima definida (${maxPoints}). Por favor, ajuste as pontuações.`, type: 'warning' });
            return;
        }

        // Complete draft by calling the complete route.
        // Backend will handle the redirect to the final quiz show page.
        try {
            const completeRoute = route(`${routePrefix}.complete`, quiz.id);
            router.post(completeRoute, data, {
                onError: (errors) => {
                    console.error('Erro ao finalizar:', Object.keys(errors ?? {}).join(', '));
                    handleToast({ message: errors.error || 'Erro ao finalizar o rascunho. Por favor, tente novamente.', type: 'error' });
                },
            });
        } catch (error) {
            console.error('Erro ao gerar rota:', error?.message);
            handleToast({ message: 'Erro ao gerar a rota de finalização: ' + error.message, type: 'error' });
        }
    };

    const handleCompleteDraft = (e) => {
        e.preventDefault();
        // Validate before completing
        if (!data.module_id) {
            handleToast({ message: 'Por favor, selecione um módulo para finalizar o teste de avaliação.', type: 'warning' });
            return;
        }
        if (data.questions.length === 0) {
            handleToast({ message: 'Por favor, adicione pelo menos uma pergunta para finalizar o teste de avaliação.', type: 'warning' });
            return;
        }
        if (hasUnsubmittedQuestion) {
            setConfirmState({
                title: 'Pergunta por adicionar',
                message: 'Tem uma pergunta por adicionar. Deseja continuar sem ela?',
                confirmText: 'Continuar',
                danger: false,
                onConfirm: completeDraft,
            });
            return;
        }
        completeDraft();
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
            <Head title={isDraft ? `Editar Rascunho: ${quiz.titulo}` : `Editar Teste de Avaliação: ${quiz.titulo}`} />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <div>
                            <h2 className="font-semibold text-2xl text-neutral-900 leading-tight">
                                {isDraft ? 'Editar Rascunho' : 'Editar Teste de Avaliação'}
                            </h2>
                            {isDraft && (
                                <div className="mt-2 flex items-center gap-2">
                                    <span className="px-3 py-1 rounded-full text-sm font-semibold bg-amber-100 text-amber-800">
                                        Rascunho
                                    </span>
                                </div>
                            )}
                        </div>
                        <SecondaryButton href={route(`${routePrefix}.index`)}>Voltar</SecondaryButton>
                    </div>

                    <form onSubmit={handleSubmit}>
                        {/* Quiz Info */}
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                            <h3 className="text-lg font-semibold mb-4">Informações do Teste de Avaliação</h3>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div className="sm:col-span-2">
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">Título *</label>
                                    <TextInput
                                        value={data.titulo}
                                        onChange={(e) => setData('titulo', e.target.value)}
                                        placeholder="Ex: Teste de Avaliação Módulo 1 - Introdução"
                                        required
                                    />
                                    <InputError message={errors.titulo} />
                                </div>
                                <div>
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">
                                        Módulo *
                                        {isDraft && <span className="text-xs text-neutral-600 font-normal ml-1">(opcional, pode definir mais tarde)</span>}
                                    </label>
                                    <select
                                        value={data.module_id}
                                        onChange={(e) => setData('module_id', e.target.value)}
                                        className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                    >
                                        <option value="">Selecione um módulo</option>
                                        {modules?.map((module) => (
                                            <option key={module.id} value={module.id}>{module.nome}</option>
                                        ))}
                                    </select>
                                    <InputError message={errors.module_id} />
                                    {!data.module_id && (
                                        <p className="text-xs text-amber-600 mt-1">
                                            ⚠️ Necessário para finalizar o teste de avaliação. Pode guardar como rascunho sem módulo.
                                        </p>
                                    )}
                                </div>
                                <div>
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">Pontuação Máxima *</label>
                                    <TextInput
                                        type="number"
                                        value={data.pontuacao_maxima}
                                        onChange={(e) => setData('pontuacao_maxima', e.target.value)}
                                        min="1"
                                        required
                                    />
                                    <InputError message={errors.pontuacao_maxima} />
                                    {data.questions.length > 0 && (
                                        <div className={`mt-2 text-sm ${pointsMatch ? 'text-green-600' : 'text-red-600'}`}>
                                            <span className="font-medium">
                                                Soma das pontuações: {totalPoints} / {maxPoints}
                                            </span>
                                            {!pointsMatch && (
                                                <span className="ml-2">⚠️ As pontuações não correspondem!</span>
                                            )}
                                            {pointsMatch && (
                                                <span className="ml-2">✓</span>
                                            )}
                                        </div>
                                    )}
                                </div>
                                <div className="sm:col-span-2">
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">Descrição</label>
                                    <textarea
                                        value={data.descricao}
                                        onChange={(e) => setData('descricao', e.target.value)}
                                        className="w-full rounded-lg border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                        rows={3}
                                        placeholder="Descrição opcional do teste de avaliação..."
                                    />
                                    <InputError message={errors.descricao} />
                                </div>
                            </div>
                        </div>

                        {/* Sections and Questions */}
                        <div className={`overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6 ${data.questions.length > 0 ? 'bg-white' : 'bg-amber-50 border-2 border-dashed border-amber-300'}`}>
                            <div className="flex items-center justify-between mb-4">
                                <h3 className="text-lg font-semibold">
                                    Estrutura do Teste de Avaliação
                                    {data.sections.length > 0 && (
                                        <span className="ml-2 px-2 py-1 rounded-lg text-sm bg-blue-100 text-blue-800">
                                            {data.sections.length} {data.sections.length === 1 ? 'secção' : 'secções'}
                                        </span>
                                    )}
                                </h3>
                                <div className="flex flex-col items-end gap-1">
                                    <PrimaryButton
                                        type="button"
                                        onClick={() => setShowAddSectionForm(!showAddSectionForm)}
                                        className="text-xs sm:text-sm py-1 px-2 sm:px-3"
                                    >
                                        {showAddSectionForm ? 'Cancelar' : '+ Adicionar Secção'}
                                    </PrimaryButton>
                                    <span className="text-xs text-neutral-600">(opcional)</span>
                                </div>
                            </div>
                            <p className="text-sm text-neutral-700 mb-4">
                                As secções são opcionais — pode adicionar perguntas diretamente. Crie secções apenas se quiser dividir o teste por páginas/temas.
                            </p>

                            {showNoQuestionsWarning && data.questions.length === 0 && (
                                <div className="bg-red-50 border border-red-200 rounded-lg p-4 mb-4">
                                    <p className="text-red-700 font-medium">
                                        ⚠️ É necessário adicionar pelo menos uma pergunta antes de finalizar o teste de avaliação.
                                    </p>
                                </div>
                            )}

                            {/* Add Section Form */}
                            {showAddSectionForm && (
                                <div className="bg-blue-50 border-2 border-blue-300 rounded-lg p-4 mb-4">
                                    <h4 className="font-semibold mb-3">Nova Secção/Página</h4>
                                    <div className="space-y-3">
                                        <div>
                                            <label className="block text-sm font-medium text-neutral-800 mb-1">Título da Secção</label>
                                            <TextInput
                                                value={currentSection.titulo}
                                                onChange={(e) => setCurrentSection({ ...currentSection, titulo: e.target.value })}
                                                placeholder="Ex: Parte 1 - Conceitos Básicos"
                                            />
                                        </div>
                                        <div>
                                            <label className="block text-sm font-medium text-neutral-800 mb-1">Descrição (opcional)</label>
                                            <textarea
                                                value={currentSection.descricao}
                                                onChange={(e) => setCurrentSection({ ...currentSection, descricao: e.target.value })}
                                                className="w-full rounded-lg border-neutral-200 shadow-sm"
                                                rows={2}
                                                placeholder="Descrição da secção..."
                                            />
                                        </div>
                                        <div className="flex gap-2">
                                            <PrimaryButton type="button" onClick={addSection}>
                                                Adicionar Secção
                                            </PrimaryButton>
                                            <SecondaryButton type="button" onClick={() => setShowAddSectionForm(false)}>
                                                Cancelar
                                            </SecondaryButton>
                                        </div>
                                    </div>
                                </div>
                            )}

                            {data.sections.length > 0 ? (
                                        <div className="space-y-4">
                                            {/* Sections with questions */}
                                    {data.sections
                                        .sort((a, b) => a.ordem - b.ordem)
                                        .map((section, index) => (
                                            <SectionItem
                                                    key={section.id}
                                                    section={section}
                                                    index={index}
                                                    questions={data.questions}
                                                    onRemove={removeSection}
                                                onMoveUp={() => moveSectionUp(index)}
                                                onMoveDown={() => moveSectionDown(index)}
                                                canMoveUp={index > 0}
                                                canMoveDown={index < data.sections.length - 1}
                                                    onQuestionRemove={removeQuestion}
                                                onQuestionMoveUp={moveQuestionUp}
                                                onQuestionMoveDown={moveQuestionDown}
                                                    getQuestionTypeLabel={getQuestionTypeLabel}
                                                onEdit={startEditingSection}
                                                onUpdate={updateSection}
                                                isEditing={editingSection !== null}
                                                editingSection={editingSection}
                                                onCancelEdit={cancelEditingSection}
                                                onQuestionEdit={startEditingQuestion}
                                                onQuestionUpdate={updateQuestion}
                                                editingQuestion={editingQuestion}
                                                onQuestionCancelEdit={cancelEditingQuestion}
                                                sections={data.sections}
                                                handleTypeChange={handleTypeChange}
                                                updateOption={updateQuestionOption}
                                                addOption={addQuestionOption}
                                                removeOption={removeQuestionOption}
                                                />
                                            ))}
                                        </div>
                            ) : data.questions.length > 0 ? (
                                <div className="space-y-2">
                                    {data.questions
                                        .slice()
                                        .sort((a, b) => a.ordem - b.ordem)
                                        .map((question, qIndex) => {
                                            const globalIndex = data.questions.findIndex(q =>
                                                (q.id && question.id ? q.id === question.id : q === question)
                                            );
                                            return (
                                                <QuestionItem
                                                    key={question._key || question.id || `temp-no-section-${qIndex}`}
                                                    question={question}
                                                    index={qIndex}
                                                    globalIndex={globalIndex}
                                                    onRemove={removeQuestion}
                                                    onMoveUp={() => moveQuestionUp(qIndex, null)}
                                                    onMoveDown={() => moveQuestionDown(qIndex, null)}
                                                    canMoveUp={qIndex > 0}
                                                    canMoveDown={qIndex < data.questions.length - 1}
                                                    getQuestionTypeLabel={getQuestionTypeLabel}
                                                    onEdit={startEditingQuestion}
                                                    onUpdate={updateQuestion}
                                                    isEditing={editingQuestion !== null}
                                                    editingQuestion={editingQuestion}
                                                    onCancelEdit={cancelEditingQuestion}
                                                    sections={data.sections}
                                                    handleTypeChange={handleTypeChange}
                                                    updateOption={updateQuestionOption}
                                                    addOption={addQuestionOption}
                                                    removeOption={removeQuestionOption}
                                                />
                                            );
                                        })}
                                </div>
                            ) : null}
                        </div>

                        {/* Add Question Form */}
                        <div id="add-question-section" className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6 border-2 border-blue-200">
                            <div className="flex items-center gap-2 mb-4">
                                <h3 className="text-lg font-semibold">Adicionar Nova Pergunta</h3>
                            </div>
                            <div className="space-y-4">
                                {/* Section selector (only when sections exist) */}
                                {data.sections.length > 0 && (
                                    <div>
                                        <label className="block text-sm font-medium text-neutral-800 mb-2">Secção/Página</label>
                                        <select
                                            value={currentQuestion.section_id || ''}
                                            onChange={(e) => setCurrentQuestion({ ...currentQuestion, section_id: e.target.value })}
                                            className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                        >
                                            <option value="">Selecione uma secção</option>
                                            {data.sections.map((section) => (
                                                <option key={section.id} value={section.id}>
                                                    {section.titulo || `Secção ${section.ordem + 1}`}
                                                </option>
                                            ))}
                                        </select>
                                        <p className="text-xs text-neutral-600 mt-1">
                                            Selecione uma secção para adicionar a pergunta.
                                        </p>
                                    </div>
                                )}

                                <div>
                                    <label className="block text-sm font-medium text-neutral-800 mb-2">Pergunta</label>
                                    <textarea
                                        value={currentQuestion.pergunta}
                                        onChange={(e) => setCurrentQuestion({ ...currentQuestion, pergunta: e.target.value })}
                                        className="w-full rounded-lg border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                        rows={2}
                                        placeholder="Escreva a pergunta..."
                                    />
                                </div>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                    <div>
                                        <label className="block text-sm font-medium text-neutral-800 mb-2">Tipo</label>
                                        <select
                                            value={currentQuestion.tipo}
                                            onChange={(e) => handleTypeChange(e.target.value)}
                                            className="w-full rounded-full border-neutral-200 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                        >
                                            <option value="multiple_choice">Escolha Múltipla</option>
                                            <option value="true_false">Verdadeiro/Falso</option>
                                            <option value="text">Texto (resposta aberta)</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label className="block text-sm font-medium text-neutral-800 mb-2">Pontuação</label>
                                        <TextInput
                                            type="number"
                                            value={currentQuestion.pontuacao}
                                            onChange={(e) => setCurrentQuestion({ ...currentQuestion, pontuacao: parseFloat(e.target.value) || 0 })}
                                            min="0"
                                        />
                                    </div>
                                </div>

                                {/* "Other" Option Toggle - Only for multiple choice */}
                                {currentQuestion.tipo === 'multiple_choice' && (
                                    <div className="border border-amber-200 bg-amber-50 rounded-lg p-3">
                                        <label className="flex items-start gap-2 cursor-pointer">
                                            <input
                                                type="checkbox"
                                                checked={currentQuestion.options?.some(opt => opt.is_other_option) || false}
                                                onChange={(e) => {
                                                    const hasOther = currentQuestion.options?.some(opt => opt.is_other_option);
                                                    if (e.target.checked && !hasOther) {
                                                        // Add "Other" option
                                                        const newOptions = [...(currentQuestion.options || []), {
                                                            opcao: 'Outro (especifique)',
                                                            is_correct: false,
                                                            is_other_option: true,
                                                            ordem: currentQuestion.options?.length || 0
                                                        }];
                                                        setCurrentQuestion({ ...currentQuestion, options: newOptions });
                                                    } else if (!e.target.checked && hasOther) {
                                                        // Remove "Other" option
                                                        const newOptions = currentQuestion.options.filter(opt => !opt.is_other_option);
                                                        setCurrentQuestion({ ...currentQuestion, options: newOptions });
                                                    }
                                                }}
                                                className="rounded-none border-neutral-200 mt-0.5"
                                            />
                                            <div>
                                                <span className="text-sm font-medium text-neutral-800">Incluir opção "Outro" (resposta aberta)</span>
                                                <p className="text-xs text-amber-700 mt-1">
                                                    Permite que os formandos escrevam uma resposta personalizada. Sempre requer avaliação manual.
                                                </p>
                                            </div>
                                        </label>
                                    </div>
                                )}

                                {/* Options (for multiple choice and true/false) */}
                                {currentQuestion.tipo !== 'text' && (
                                    <div>
                                        <label className="block text-sm font-medium text-neutral-800 mb-2">Opções</label>
                                        <div className="space-y-2">
                                            {currentQuestion.options.map((option, index) => (
                                                <div key={index} className={option.is_other_option ? 'bg-amber-50 border border-amber-200 rounded-lg p-3' : 'flex items-center gap-2'}>
                                                    {option.is_other_option ? (
                                                        // Special layout for "Other" option
                                                        <div className="space-y-2">
                                                            <div className="flex items-center gap-2">
                                                                <span className="text-xs text-amber-700 font-medium whitespace-nowrap">Opção "Outro":</span>
                                                                <TextInput
                                                                    value={option.opcao}
                                                                    onChange={(e) => updateOption(index, 'opcao', e.target.value)}
                                                                    className="flex-1 bg-white"
                                                                    placeholder="Outro (especifique)"
                                                                />
                                                            </div>
                                                            <div className="flex items-center gap-1 text-xs text-amber-700">
                                                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                                                </svg>
                                                                <span className="font-medium">Sempre requer avaliação manual do formador</span>
                                                            </div>
                                                        </div>
                                                    ) : (
                                                        // Regular option layout
                                                        <>
                                                            <input
                                                                type="checkbox"
                                                                checked={option.is_correct}
                                                                onChange={(e) => updateOption(index, 'is_correct', e.target.checked)}
                                                                className="rounded-none border-neutral-200 text-blue-600 focus:ring-blue-500"
                                                                title="Marcar como correta"
                                                            />
                                                            <TextInput
                                                                value={option.opcao}
                                                                onChange={(e) => updateOption(index, 'opcao', e.target.value)}
                                                                placeholder={`Opção ${index + 1}`}
                                                                className="flex-1"
                                                                disabled={currentQuestion.tipo === 'true_false'}
                                                            />
                                                            {currentQuestion.tipo !== 'true_false' && currentQuestion.options.length > 2 && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() => removeOption(index)}
                                                                    className="text-red-500 hover:text-red-700 px-2"
                                                                >
                                                                    ×
                                                                </button>
                                                            )}
                                                        </>
                                                    )}
                                                </div>
                                            ))}
                                        </div>
                                        {currentQuestion.tipo === 'multiple_choice' && (
                                            <button
                                                type="button"
                                                onClick={addOption}
                                                className="mt-2 text-sm text-blue-600 hover:text-blue-800"
                                            >
                                                + Adicionar opção
                                            </button>
                                        )}
                                        <p className="text-xs text-neutral-600 mt-1">Marque a checkbox para indicar a(s) resposta(s) correta(s)</p>
                                    </div>
                                )}

                                <div className="pt-4 border-t border-neutral-100">
                                    <PrimaryButton type="button" onClick={addQuestion} className="w-full sm:w-auto justify-center">
                                        <svg className="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 6v6m0 0v6m0-6h6m-6 0H6" />
                                        </svg>
                                        Adicionar Esta Pergunta ao Teste de Avaliação
                                    </PrimaryButton>
                                </div>
                            </div>
                        </div>

                        {/* Submit */}
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                            {data.questions.length === 0 && (
                                <div className="bg-amber-50 border border-amber-200 rounded-lg p-4 mb-4">
                                    <p className="text-amber-700 text-sm">
                                        <strong>Atenção:</strong> Adicione pelo menos uma pergunta antes de finalizar o teste de avaliação.
                                    </p>
                                    <p className="text-amber-600 text-xs mt-1">
                                        💡 As secções são opcionais. Pode guardar um rascunho mesmo sem perguntas ou módulo selecionado.
                                    </p>
                                </div>
                            )}
                            {hasUnsubmittedQuestion && (
                                <div className="bg-blue-50 border border-blue-200 rounded-lg p-4 mb-4">
                                    <p className="text-blue-700 text-sm">
                                        <strong>Nota:</strong> Tem uma pergunta por adicionar. Clique em "Adicionar Esta Pergunta ao Teste de Avaliação" acima se pretender incluí-la.
                                    </p>
                                </div>
                            )}
                            <div className="flex flex-col sm:flex-row justify-between gap-4">
                                <div className="flex gap-4">
                                    <SecondaryButton href={route(`${routePrefix}.index`)}>Cancelar</SecondaryButton>
                                    {isDraft ? (
                                        <>
                                            <PrimaryButton
                                                type="submit"
                                                disabled={processing || !data.titulo.trim()}
                                                className={!data.titulo.trim() ? 'opacity-50 cursor-not-allowed' : ''}
                                            >
                                                {processing ? 'A guardar...' : 'Guardar Rascunho'}
                                            </PrimaryButton>
                                            <PrimaryButton
                                                type="button"
                                                onClick={handleCompleteDraft}
                                                disabled={processing || !data.module_id || data.questions.length === 0}
                                                className={(!data.module_id || data.questions.length === 0) ? 'opacity-50 cursor-not-allowed' : 'bg-green-600 hover:bg-green-700'}
                                            >
                                                {processing ? 'A finalizar...' : 'Finalizar Teste de Avaliação'}
                                            </PrimaryButton>
                                        </>
                                    ) : (
                                        <PrimaryButton
                                            type="submit"
                                            disabled={processing || data.questions.length === 0}
                                            className={data.questions.length === 0 ? 'opacity-50 cursor-not-allowed' : ''}
                                        >
                                            {processing ? 'A guardar...' : 'Guardar Alterações'}
                                        </PrimaryButton>
                                    )}
                                </div>
                            </div>
                        </div>
                    </form>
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
