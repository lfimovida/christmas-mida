import React, { useMemo, useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, usePage } from '@inertiajs/react';
import { FaArrowLeft, FaChevronDown, FaChevronUp, FaLayerGroup, FaSearch } from 'react-icons/fa';

/**
 * Área do Formando — "Os meus testes de Avaliação" (XD "Formando - Os Meus
 * Testes"): filtros (estado / formação / ordenação), lista agrupada por
 * formação ("Grupo de N Testes" + estado + Ver Detalhes) e, dentro de cada
 * grupo, os cartões de teste com estrutura e ação (Iniciar / Continuar /
 * Visitar Respostas), usando o fluxo de tentativas existente.
 */

const scoreColor = (score) => {
    if (score >= 80) return 'bg-green-100 text-green-800';
    if (score >= 50) return 'bg-yellow-100 text-yellow-800';
    return 'bg-red-100 text-red-800';
};

function attemptState(attempt) {
    if (!attempt) return { key: 'por_realizar', label: 'Por Realizar', color: 'bg-neutral-100 text-neutral-700' };
    switch (attempt.status) {
        case 'graded':
            return {
                key: 'concluido',
                label: `Avaliado: ${Math.round(attempt.score ?? 0)}%`,
                color: scoreColor(attempt.score ?? 0),
            };
        case 'completed':
            return { key: 'submetido', label: 'Submetido', color: 'bg-yellow-100 text-yellow-800' };
        case 'in_progress':
        default:
            return { key: 'em_progresso', label: 'Em Progresso', color: 'bg-blue-100 text-blue-800' };
    }
}

function TestCard({ item }) {
    const { quiz, attempt, available } = item;
    const state = attemptState(attempt);
    const sections = quiz.sections || [];
    const questionCount = quiz.questions?.length || 0;

    const barPct = state.key === 'concluido' ? 100 : state.key === 'submetido' ? 100 : state.key === 'em_progresso' ? 50 : 0;
    const barColor = state.key === 'concluido' ? 'bg-green-500' : 'bg-accent';

    return (
        <div className="bg-white rounded-2xl border border-neutral-100 shadow-sm p-4 flex flex-col">
            <div className="flex items-start justify-between gap-2 mb-1">
                <h4 className="font-extrabold text-neutral-900 truncate">{quiz.titulo}</h4>
                <span className={`px-2.5 py-0.5 rounded-full text-xs font-semibold shrink-0 ${state.color}`}>
                    {state.label}
                </span>
            </div>
            {quiz.module && <p className="text-xs text-neutral-600 mb-2">{quiz.module.nome}</p>}

            <div className="w-full h-1.5 rounded-full bg-neutral-100 overflow-hidden mb-3">
                <div className={`h-full rounded-full ${barColor}`} style={{ width: `${barPct}%` }} />
            </div>

            {sections.length > 0 && (
                <div className="mb-3 rounded-2xl bg-secondary-light p-3">
                    <p className="text-xs font-bold text-neutral-800 mb-1">Estrutura:</p>
                    <ul className="space-y-0.5">
                        {sections.map((s, idx) => (
                            <li key={s.id} className="text-xs text-neutral-700">
                                {s.titulo || `Secção ${idx + 1}`} ({(s.questions || []).length}{' '}
                                {(s.questions || []).length === 1 ? 'pergunta' : 'perguntas'})
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            <p className="text-xs text-neutral-600 mb-3 mt-auto">
                {questionCount} {questionCount === 1 ? 'Pergunta' : 'Perguntas'}
                {quiz.pontuacao_maxima ? ` · ${Math.round(quiz.pontuacao_maxima)} Pontos` : ''}
            </p>

            {state.key === 'concluido' || state.key === 'submetido' ? (
                <Link
                    href={route('academy.trainee.quiz-attempts.show', attempt.id)}
                    className={`inline-flex items-center justify-center w-full px-4 py-2 rounded-full font-bold text-sm text-white transition-colors ${
                        state.key === 'concluido' ? 'bg-green-500 hover:bg-green-600' : 'bg-yellow-500 hover:bg-yellow-600'
                    }`}
                >
                    Visitar Respostas
                </Link>
            ) : state.key === 'em_progresso' ? (
                <Link
                    href={route('academy.trainee.quizzes.start', quiz.id)}
                    method="post"
                    as="button"
                    className="inline-flex items-center justify-center w-full px-4 py-2 rounded-full font-bold text-sm text-accent-foreground bg-accent hover:bg-accent-hover transition-colors"
                >
                    Continuar Teste
                </Link>
            ) : available ? (
                <Link
                    href={route('academy.trainee.quizzes.start', quiz.id)}
                    method="post"
                    as="button"
                    className="inline-flex items-center justify-center w-full px-4 py-2 rounded-full font-bold text-sm text-accent-foreground bg-accent hover:bg-accent-hover transition-colors"
                >
                    Iniciar Teste
                </Link>
            ) : (
                <span className="inline-flex items-center justify-center w-full px-4 py-2 rounded-full font-bold text-sm text-neutral-600 bg-neutral-100 cursor-not-allowed">
                    Indisponível
                </span>
            )}
        </div>
    );
}

export default function Quizzes({ auth, quizzes = [], attempts = {} }) {
    const { flash } = usePage().props;
    const [estadoFilter, setEstadoFilter] = useState('');
    const [formacaoFilter, setFormacaoFilter] = useState('');
    const [sortDesc, setSortDesc] = useState(true);
    const [search, setSearch] = useState('');
    const [openGroups, setOpenGroups] = useState(() => new Set());

    // Junta testes atribuídos (disponíveis) com testes já realizados cuja
    // atribuição possa ter expirado — um item por quiz.
    const items = useMemo(() => {
        const byQuiz = new Map();
        (quizzes || []).forEach((it) => {
            byQuiz.set(it.quiz.id, { quiz: it.quiz, attempt: attempts?.[it.quiz.id] || null, available: true });
        });
        Object.values(attempts || {}).forEach((attempt) => {
            if (attempt.quiz && !byQuiz.has(attempt.quiz.id)) {
                byQuiz.set(attempt.quiz.id, { quiz: attempt.quiz, attempt, available: false });
            }
        });
        return Array.from(byQuiz.values());
    }, [quizzes, attempts]);

    const formacoes = useMemo(
        () => [...new Set(items.map((i) => i.quiz.module?.nome).filter(Boolean))],
        [items]
    );

    const filtered = useMemo(() => {
        return items.filter((i) => {
            const state = attemptState(i.attempt);
            if (estadoFilter && state.key !== estadoFilter) return false;
            if (formacaoFilter && i.quiz.module?.nome !== formacaoFilter) return false;
            if (search && !`${i.quiz.titulo} ${i.quiz.module?.nome || ''}`.toLowerCase().includes(search.toLowerCase())) return false;
            return true;
        });
    }, [items, estadoFilter, formacaoFilter, search]);

    // Agrupa por formação (módulo), ordenado pela atividade mais recente.
    const groups = useMemo(() => {
        const map = new Map();
        filtered.forEach((i) => {
            const key = i.quiz.module?.nome || 'Sem formação';
            if (!map.has(key)) map.set(key, []);
            map.get(key).push(i);
        });
        const arr = Array.from(map.entries()).map(([nome, list]) => {
            const allGraded = list.every((i) => i.attempt?.status === 'graded');
            const latest = Math.max(
                ...list.map((i) => new Date(i.attempt?.completed_at || i.attempt?.started_at || i.quiz.created_at || 0).getTime())
            );
            return { nome, tests: list, estado: allGraded ? 'Concluído' : 'Em Progresso', latest };
        });
        arr.sort((a, b) => (sortDesc ? b.latest - a.latest : a.latest - b.latest));
        return arr;
    }, [filtered, sortDesc]);

    const toggleGroup = (nome) => {
        setOpenGroups((prev) => {
            const next = new Set(prev);
            next.has(nome) ? next.delete(nome) : next.add(nome);
            return next;
        });
    };

    const selectClass =
        'rounded-full border border-neutral-200 bg-white px-3 py-1.5 text-xs font-semibold text-neutral-700 focus:outline-none focus:ring-2 focus:ring-accent';

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Os Meus Testes de Avaliação" />

            <div className="py-6 sm:py-10">
                <div className="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* LF-11 — navegação de regresso ao início do formando. */}
                    <Link
                        href={route('homepage')}
                        className="inline-flex items-center gap-2 mb-4 text-sm font-semibold text-neutral-600 hover:text-primary transition-colors"
                    >
                        <FaArrowLeft /> Voltar ao Início
                    </Link>
                    <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-2">
                        <h1 className="font-black text-2xl sm:text-3xl lg:text-4xl text-primary">
                            Os meus testes de Avaliação
                        </h1>
                        <div className="relative">
                            <input
                                type="text"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Procura um teste…"
                                className="rounded-full border border-neutral-200 bg-white pl-4 pr-9 py-2 text-sm w-full sm:w-64 focus:outline-none focus:ring-2 focus:ring-accent"
                            />
                            <FaSearch className="absolute right-3 top-1/2 -translate-y-1/2 text-accent-ink" />
                        </div>
                    </div>

                    {/* Filtros */}
                    <div className="flex flex-wrap items-center gap-2 mb-6">
                        <select value={estadoFilter} onChange={(e) => setEstadoFilter(e.target.value)} className={selectClass}>
                            <option value="">Todos os Testes</option>
                            <option value="por_realizar">Por Realizar</option>
                            <option value="em_progresso">Em Progresso</option>
                            <option value="submetido">Submetidos</option>
                            <option value="concluido">Avaliados</option>
                        </select>
                        <select value={formacaoFilter} onChange={(e) => setFormacaoFilter(e.target.value)} className={selectClass}>
                            <option value="">Todas as formações</option>
                            {formacoes.map((f) => (
                                <option key={f} value={f}>{f}</option>
                            ))}
                        </select>
                        <button type="button" onClick={() => setSortDesc((v) => !v)} className={selectClass}>
                            {sortDesc ? 'Ordenar por mais recente' : 'Ordenar por mais antigo'}
                        </button>
                    </div>

                    {flash?.error && (
                        <div className="mb-4 p-4 bg-red-50 border border-red-200 rounded-2xl text-red-700 text-sm">
                            {flash.error}
                        </div>
                    )}
                    {flash?.success && (
                        <div className="mb-4 p-4 bg-green-50 border border-green-200 rounded-2xl text-green-700 text-sm">
                            {flash.success}
                        </div>
                    )}

                    {/* Lista agrupada por formação */}
                    <div className="bg-white rounded-2xl shadow-sm p-5 sm:p-6">
                        <div className="flex items-center justify-between gap-3 mb-4">
                            <h2 className="font-extrabold text-lg text-primary">Testes de Avaliação Realizados</h2>
                            <button
                                type="button"
                                onClick={() =>
                                    setOpenGroups(openGroups.size === groups.length ? new Set() : new Set(groups.map((g) => g.nome)))
                                }
                                className="rounded-full bg-accent hover:bg-accent-hover text-accent-foreground px-4 py-1.5 text-xs font-bold transition-colors"
                            >
                                {openGroups.size === groups.length && groups.length > 0 ? 'Fechar Todos' : 'Ver Todos'}
                            </button>
                        </div>

                        {groups.length === 0 ? (
                            <div className="text-center py-10">
                                <p className="text-sm text-neutral-600 font-semibold mb-1">Nenhum teste de avaliação encontrado</p>
                                <p className="text-xs text-neutral-600">
                                    Quando um formador te atribuir um teste de avaliação, ele aparece aqui.
                                </p>
                            </div>
                        ) : (
                            <div className="space-y-3">
                                {groups.map((g) => {
                                    const open = openGroups.has(g.nome);
                                    return (
                                        <div key={g.nome} className="rounded-2xl bg-secondary-light">
                                            <div className="flex items-center gap-4 p-4">
                                                <div className="hidden sm:flex flex-col items-center justify-center h-14 w-14 rounded-2xl bg-accent text-accent-foreground shrink-0">
                                                    <FaLayerGroup className="h-4 w-4 mb-0.5" />
                                                    <span className="text-xs font-bold leading-tight text-center">
                                                        Grupo de {g.tests.length} {g.tests.length === 1 ? 'Teste' : 'Testes'}
                                                    </span>
                                                </div>
                                                <div className="min-w-0 flex-1">
                                                    <p className="font-extrabold text-neutral-900 truncate">{g.nome}</p>
                                                    <p className="text-xs text-neutral-600">
                                                        {g.tests.length} {g.tests.length === 1 ? 'Teste' : 'Testes'}
                                                    </p>
                                                </div>
                                                <div className="flex flex-col items-end gap-2 shrink-0">
                                                    <span
                                                        className={`px-3 py-0.5 rounded-full text-xs font-semibold ${
                                                            g.estado === 'Concluído'
                                                                ? 'bg-green-100 text-green-800'
                                                                : 'bg-accent-light text-yellow-800'
                                                        }`}
                                                    >
                                                        {g.estado}
                                                    </span>
                                                    <button
                                                        type="button"
                                                        onClick={() => toggleGroup(g.nome)}
                                                        className="inline-flex items-center gap-1.5 rounded-full bg-accent hover:bg-accent-hover text-accent-foreground px-4 py-1.5 text-xs font-bold transition-colors"
                                                    >
                                                        Ver Detalhes {open ? <FaChevronUp className="h-3 w-3" /> : <FaChevronDown className="h-3 w-3" />}
                                                    </button>
                                                </div>
                                            </div>

                                            {open && (
                                                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 p-4 pt-0">
                                                    {g.tests.map((item) => (
                                                        <TestCard key={item.quiz.id} item={item} />
                                                    ))}
                                                </div>
                                            )}
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
