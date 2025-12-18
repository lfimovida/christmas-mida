import React, { useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm, router } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import DangerButton from '@/Components/DangerButton';
import TextInput from '@/Components/TextInput';
import InputError from '@/Components/InputError';

export default function Create({ auth, modules, trainer }) {
    const { data, setData, post, processing, errors } = useForm({
        module_id: '',
        titulo: '',
        descricao: '',
        pontuacao_maxima: 100,
        questions: [],
    });

    const [currentQuestion, setCurrentQuestion] = useState({
        pergunta: '',
        tipo: 'multiple_choice',
        pontuacao: 10,
        options: [
            { opcao: '', is_correct: false, ordem: 0 },
            { opcao: '', is_correct: false, ordem: 1 },
        ],
    });

    const [showNoQuestionsWarning, setShowNoQuestionsWarning] = useState(false);
    const [questionJustAdded, setQuestionJustAdded] = useState(false);

    // Check if current question form has content
    const hasUnsubmittedQuestion = currentQuestion.pergunta.trim().length > 0;

    const addQuestion = () => {
        if (!currentQuestion.pergunta.trim()) {
            alert('Por favor, insira a pergunta.');
            return;
        }

        // Validate options for multiple choice and true/false
        if (currentQuestion.tipo !== 'text') {
            const hasCorrect = currentQuestion.options.some(o => o.is_correct);
            const hasOptions = currentQuestion.options.some(o => o.opcao.trim());
            if (!hasCorrect) {
                alert('Por favor, selecione pelo menos uma opção correta.');
                return;
            }
            if (!hasOptions) {
                alert('Por favor, preencha as opções.');
                return;
            }
        }

        const newQuestion = {
            ...currentQuestion,
            ordem: data.questions.length,
            options: currentQuestion.options.map((opt, i) => ({ ...opt, ordem: i })),
        };

        setData('questions', [...data.questions, newQuestion]);
        setCurrentQuestion({
            pergunta: '',
            tipo: 'multiple_choice',
            pontuacao: 10,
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
        setData('questions', updated.map((q, i) => ({ ...q, ordem: i })));
    };

    const addOption = () => {
        setCurrentQuestion({
            ...currentQuestion,
            options: [...currentQuestion.options, { opcao: '', is_correct: false, ordem: currentQuestion.options.length }],
        });
    };

    const updateOption = (index, field, value) => {
        const newOptions = [...currentQuestion.options];
        newOptions[index] = { ...newOptions[index], [field]: value };
        setCurrentQuestion({ ...currentQuestion, options: newOptions });
    };

    const removeOption = (index) => {
        if (currentQuestion.options.length <= 2) return;
        const newOptions = currentQuestion.options.filter((_, i) => i !== index);
        setCurrentQuestion({ ...currentQuestion, options: newOptions });
    };

    const handleTypeChange = (tipo) => {
        if (tipo === 'true_false') {
            setCurrentQuestion({
                ...currentQuestion,
                tipo,
                options: [
                    { opcao: 'Verdadeiro', is_correct: false, ordem: 0 },
                    { opcao: 'Falso', is_correct: false, ordem: 1 },
                ],
            });
        } else if (tipo === 'text') {
            setCurrentQuestion({
                ...currentQuestion,
                tipo,
                options: [],
            });
        } else {
            setCurrentQuestion({
                ...currentQuestion,
                tipo,
                options: currentQuestion.options.length > 0 ? currentQuestion.options : [
                    { opcao: '', is_correct: false, ordem: 0 },
                    { opcao: '', is_correct: false, ordem: 1 },
                ],
            });
        }
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        if (data.questions.length === 0) {
            setShowNoQuestionsWarning(true);
            // Scroll to the questions section
            document.getElementById('add-question-section')?.scrollIntoView({ behavior: 'smooth' });
            return;
        }
        // Warn if there's an unsubmitted question
        if (hasUnsubmittedQuestion) {
            if (!confirm('Tem uma pergunta por adicionar. Deseja continuar sem ela?')) {
                return;
            }
        }
        post(route('academy.quizzes.store'));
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
            <Head title="Criar Quiz" />

            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <h2 className="font-semibold text-2xl text-gray-800 leading-tight">Criar Quiz</h2>
                        <Link href={route('academy.quizzes.index')}>
                            <SecondaryButton>Voltar</SecondaryButton>
                        </Link>
                    </div>

                    <form onSubmit={handleSubmit}>
                        {/* Quiz Info */}
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6">
                            <h3 className="text-lg font-semibold mb-4">Informações do Quiz</h3>
                            <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                <div className="sm:col-span-2">
                                    <label className="block text-sm font-medium text-gray-700 mb-2">Título *</label>
                                    <TextInput
                                        value={data.titulo}
                                        onChange={(e) => setData('titulo', e.target.value)}
                                        placeholder="Ex: Quiz Módulo 1 - Introdução"
                                        required
                                    />
                                    <InputError message={errors.titulo} />
                                </div>
                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-2">Módulo *</label>
                                    <select
                                        value={data.module_id}
                                        onChange={(e) => setData('module_id', e.target.value)}
                                        className="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                        required
                                    >
                                        <option value="">Selecione um módulo</option>
                                        {modules?.map((module) => (
                                            <option key={module.id} value={module.id}>{module.nome}</option>
                                        ))}
                                    </select>
                                    <InputError message={errors.module_id} />
                                </div>
                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-2">Pontuação Máxima *</label>
                                    <TextInput
                                        type="number"
                                        value={data.pontuacao_maxima}
                                        onChange={(e) => setData('pontuacao_maxima', e.target.value)}
                                        min="1"
                                        required
                                    />
                                    <InputError message={errors.pontuacao_maxima} />
                                </div>
                                <div className="sm:col-span-2">
                                    <label className="block text-sm font-medium text-gray-700 mb-2">Descrição</label>
                                    <textarea
                                        value={data.descricao}
                                        onChange={(e) => setData('descricao', e.target.value)}
                                        className="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                        rows={3}
                                        placeholder="Descrição opcional do quiz..."
                                    />
                                    <InputError message={errors.descricao} />
                                </div>
                            </div>
                        </div>

                        {/* Questions Summary */}
                        <div className={`overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6 ${data.questions.length > 0 ? 'bg-white' : 'bg-amber-50 border-2 border-dashed border-amber-300'}`}>
                            <div className="flex items-center justify-between mb-4">
                                <h3 className="text-lg font-semibold">
                                    Perguntas do Quiz 
                                    <span className={`ml-2 px-2 py-1 rounded text-sm ${data.questions.length > 0 ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-800'}`}>
                                        {data.questions.length} {data.questions.length === 1 ? 'pergunta' : 'perguntas'}
                                    </span>
                                </h3>
                                {questionJustAdded && (
                                    <span className="text-green-600 text-sm font-medium animate-pulse">
                                        ✓ Pergunta adicionada!
                                    </span>
                                )}
                            </div>

                            {showNoQuestionsWarning && data.questions.length === 0 && (
                                <div className="bg-red-50 border border-red-200 rounded-lg p-4 mb-4">
                                    <p className="text-red-700 font-medium">
                                        ⚠️ É necessário adicionar pelo menos uma pergunta antes de criar o quiz.
                                    </p>
                                    <p className="text-red-600 text-sm mt-1">
                                        Preencha o formulário abaixo e clique em "Adicionar Pergunta ao Quiz".
                                    </p>
                                </div>
                            )}

                            {data.questions.length === 0 ? (
                                <div className="text-center py-6">
                                    <svg className="mx-auto h-12 w-12 text-amber-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    <p className="text-amber-700 mt-2 font-medium">Nenhuma pergunta adicionada</p>
                                    <p className="text-amber-600 text-sm">Use o formulário abaixo para adicionar perguntas ao quiz</p>
                                </div>
                            ) : (
                                <div className="space-y-4">
                                    {data.questions.map((question, index) => (
                                        <div key={index} className="border border-gray-200 rounded-lg p-4 bg-gray-50">
                                            <div className="flex justify-between items-start mb-2">
                                                <div>
                                                    <span className="text-sm text-gray-500">Pergunta {index + 1}</span>
                                                    <span className="text-xs bg-blue-100 text-blue-800 px-2 py-1 rounded ml-2">
                                                        {getQuestionTypeLabel(question.tipo)}
                                                    </span>
                                                    <span className="text-xs bg-gray-100 text-gray-800 px-2 py-1 rounded ml-1">
                                                        {question.pontuacao} pts
                                                    </span>
                                                </div>
                                                <DangerButton type="button" onClick={() => removeQuestion(index)} className="text-sm py-1 px-2">
                                                    Remover
                                                </DangerButton>
                                            </div>
                                            <p className="font-medium">{question.pergunta}</p>
                                            {question.options && question.options.length > 0 && (
                                                <ul className="mt-2 ml-4 text-sm text-gray-600">
                                                    {question.options.map((opt, i) => (
                                                        <li key={i} className={opt.is_correct ? 'text-green-600 font-medium' : ''}>
                                                            • {opt.opcao} {opt.is_correct && '✓'}
                                                        </li>
                                                    ))}
                                                </ul>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>

                        {/* Add Question Form */}
                        <div id="add-question-section" className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mb-6 border-2 border-blue-200">
                            <div className="flex items-center gap-2 mb-4">
                                <div className="bg-blue-500 text-white rounded-full w-8 h-8 flex items-center justify-center font-bold">
                                    {data.questions.length + 1}
                                </div>
                                <h3 className="text-lg font-semibold">Adicionar Nova Pergunta</h3>
                            </div>
                            <div className="space-y-4">
                                <div>
                                    <label className="block text-sm font-medium text-gray-700 mb-2">Pergunta</label>
                                    <textarea
                                        value={currentQuestion.pergunta}
                                        onChange={(e) => setCurrentQuestion({ ...currentQuestion, pergunta: e.target.value })}
                                        className="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                        rows={2}
                                        placeholder="Escreva a pergunta..."
                                    />
                                </div>
                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                    <div>
                                        <label className="block text-sm font-medium text-gray-700 mb-2">Tipo</label>
                                        <select
                                            value={currentQuestion.tipo}
                                            onChange={(e) => handleTypeChange(e.target.value)}
                                            className="w-full rounded-md border-gray-300 shadow-sm focus:border-blue-500 focus:ring-blue-500"
                                        >
                                            <option value="multiple_choice">Escolha Múltipla</option>
                                            <option value="true_false">Verdadeiro/Falso</option>
                                            <option value="text">Texto (resposta aberta)</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label className="block text-sm font-medium text-gray-700 mb-2">Pontuação</label>
                                        <TextInput
                                            type="number"
                                            value={currentQuestion.pontuacao}
                                            onChange={(e) => setCurrentQuestion({ ...currentQuestion, pontuacao: parseFloat(e.target.value) || 0 })}
                                            min="0"
                                        />
                                    </div>
                                </div>

                                {/* Options (for multiple choice and true/false) */}
                                {currentQuestion.tipo !== 'text' && (
                                    <div>
                                        <label className="block text-sm font-medium text-gray-700 mb-2">Opções</label>
                                        <div className="space-y-2">
                                            {currentQuestion.options.map((option, index) => (
                                                <div key={index} className="flex items-center gap-2">
                                                    <input
                                                        type="checkbox"
                                                        checked={option.is_correct}
                                                        onChange={(e) => updateOption(index, 'is_correct', e.target.checked)}
                                                        className="rounded border-gray-300 text-blue-600 focus:ring-blue-500"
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
                                        <p className="text-xs text-gray-500 mt-1">Marque a checkbox para indicar a(s) resposta(s) correta(s)</p>
                                    </div>
                                )}

                                <div className="pt-4 border-t border-gray-200">
                                    <PrimaryButton type="button" onClick={addQuestion} className="w-full sm:w-auto justify-center bg-blue-600 hover:bg-blue-700">
                                        <svg className="w-5 h-5 mr-2" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 6v6m0 0v6m0-6h6m-6 0H6" />
                                        </svg>
                                        Adicionar Esta Pergunta ao Quiz
                                    </PrimaryButton>
                                    <p className="text-sm text-gray-500 mt-2">
                                        Após adicionar, a pergunta aparecerá na lista acima. Pode adicionar mais perguntas ou clicar em "Criar Quiz" para finalizar.
                                    </p>
                                </div>
                            </div>
                        </div>

                        {/* Submit */}
                        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                            {data.questions.length === 0 && (
                                <div className="bg-amber-50 border border-amber-200 rounded-lg p-4 mb-4">
                                    <p className="text-amber-700 text-sm">
                                        <strong>Atenção:</strong> Adicione pelo menos uma pergunta antes de criar o quiz.
                                    </p>
                                </div>
                            )}
                            {hasUnsubmittedQuestion && (
                                <div className="bg-blue-50 border border-blue-200 rounded-lg p-4 mb-4">
                                    <p className="text-blue-700 text-sm">
                                        <strong>Nota:</strong> Tem uma pergunta por adicionar. Clique em "Adicionar Esta Pergunta ao Quiz" acima se pretender incluí-la.
                                    </p>
                                </div>
                            )}
                            <div className="flex justify-end gap-4">
                                <Link href={route('academy.quizzes.index')}>
                                    <SecondaryButton>Cancelar</SecondaryButton>
                                </Link>
                                <PrimaryButton 
                                    type="submit" 
                                    disabled={processing || data.questions.length === 0}
                                    className={data.questions.length === 0 ? 'opacity-50 cursor-not-allowed' : ''}
                                >
                                    {processing ? 'A criar...' : `Criar Quiz (${data.questions.length} ${data.questions.length === 1 ? 'pergunta' : 'perguntas'})`}
                                </PrimaryButton>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}

