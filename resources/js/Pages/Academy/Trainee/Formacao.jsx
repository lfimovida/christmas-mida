import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';
import { handleToast } from '@/Components/toast';
import MidaInlinePanel from '@/Components/Mida/MidaInlinePanel';
import {
    FaArrowLeft,
    FaBackward,
    FaCheck,
    FaCheckCircle,
    FaChevronDown,
    FaChevronUp,
    FaForward,
    FaLock,
    FaPlay,
    FaRegStar,
    FaRobot,
    FaStar,
} from 'react-icons/fa';

/**
 * Área do Formando — "A Minha Formação" (XD "Formando - Detalhe do Vídeo").
 *
 * Layout do XD (LF-100057): player à esquerda; sidebar à direita com
 * separadores "Conteúdo da Formação" (accordion de seções com vídeos
 * numerados e visto ✓) e "Mida" (chat embutido); por baixo, separadores
 * Vista Geral / Perguntas e Respostas / Observações / Feedbacks.
 *
 * Mecânica do player (LF-271, validada no SERVIDOR — o cliente nunca é a
 * fonte de verdade): o seek está limitado ao ponto máximo já visto
 * (furthest_position, vindo do servidor); o player envia heartbeats de
 * progresso que o servidor revalida (tempo real decorrido + duração
 * autoritativa) e é o servidor que decide reached_end; ao chegar ao fim o
 * vídeo é concluído automaticamente (o servidor volta a validar).
 */

// Enviar heartbeat de progresso no máximo a cada X segundos (para não inundar).
const HEARTBEAT_INTERVAL = 4;
// Tolerância de avanço "natural" entre eventos (buffering/lag). Um salto maior
// é revertido no cliente (e rejeitado no servidor).
const FWD_TOLERANCE = 4;

function NoSkipPlayer({ video, completed, onCompleted }) {
    const videoRef = useRef(null);
    const maxWatchedRef = useRef(video.furthest_position || 0);
    const lastBeatRef = useRef(0);
    const alreadyDoneRef = useRef(!!video.reached_end || !!video.completed);
    const completeSentRef = useRef(!!video.completed);
    const [reachedEnd, setReachedEnd] = useState(!!video.reached_end || !!video.completed);

    // Reinicia o estado sempre que o vídeo selecionado muda.
    useEffect(() => {
        maxWatchedRef.current = video.furthest_position || 0;
        lastBeatRef.current = 0;
        alreadyDoneRef.current = !!video.reached_end || !!video.completed;
        completeSentRef.current = !!video.completed;
        setReachedEnd(!!video.reached_end || !!video.completed);
    }, [video.id]);

    // Conclusão automática (regra do XD — não há botão): quando o SERVIDOR
    // confirma reached_end, marca o vídeo como concluído. O endpoint de
    // conclusão revalida tudo do lado do servidor.
    const autoComplete = useCallback(() => {
        if (completeSentRef.current) return;
        completeSentRef.current = true;
        router.post(route('academy.trainee.modules.video-complete', video.id), {}, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                handleToast({ message: 'Vídeo concluído', type: 'success' });
                onCompleted?.(video.id);
            },
            onError: () => {
                // O servidor recusou (ex.: ainda não chegou mesmo ao fim) —
                // permite nova tentativa no próximo reached_end confirmado.
                completeSentRef.current = false;
            },
        });
    }, [video.id, onCompleted]);

    useEffect(() => {
        if (reachedEnd && !completed) {
            autoComplete();
        }
    }, [reachedEnd, completed, autoComplete]);

    const sendBeat = useCallback((position, force = false) => {
        const el = videoRef.current;
        const duration = el?.duration && isFinite(el.duration) ? el.duration : null;
        const now = Date.now() / 1000;
        if (!force && now - lastBeatRef.current < HEARTBEAT_INTERVAL) return;
        lastBeatRef.current = now;

        window.axios
            .post(route('academy.trainee.modules.video-progress', video.id), { position, duration })
            .then((res) => {
                if (res.data?.reached_end && !alreadyDoneRef.current) {
                    alreadyDoneRef.current = true;
                    setReachedEnd(true);
                }
            })
            .catch((err) => {
                // Salto rejeitado pelo servidor → ressincroniza para o ponto válido.
                const furthest = err?.response?.data?.furthest_position;
                if (typeof furthest === 'number' && el) {
                    maxWatchedRef.current = furthest;
                    el.currentTime = furthest;
                }
            });
    }, [video.id]);

    // Fonte de verdade do bloqueio no cliente, em DOIS caminhos:
    //
    //  - `clampPlayback` corre a cada timeupdate DURANTE A REPRODUÇÃO: um avanço
    //    pequeno (buffering/lag) sobe o "high-water mark" e manda o heartbeat.
    //  - `clampSeek` corre em seeking/seeked: um seek para lá do ponto máximo
    //    visto volta para trás SEM tolerância. A tolerância só faz sentido em
    //    tempo de reprodução; aplicada ao seek, arrastar a barra em passos de
    //    < 4 s ia subindo o máximo e chegava ao fim sem ver nada (Ivo, 08/09:
    //    "clicar para a frente não deixa, arrastar deixa").
    //
    // Retroceder é sempre livre.
    const clampPlayback = useCallback(() => {
        const el = videoRef.current;
        if (!el) return;
        if (alreadyDoneRef.current) return; // já visto até ao fim → navegação livre
        if (el.seeking) return; // o seek tem o seu próprio caminho

        if (el.currentTime <= maxWatchedRef.current + FWD_TOLERANCE) {
            if (el.currentTime > maxWatchedRef.current) {
                maxWatchedRef.current = el.currentTime;
                sendBeat(maxWatchedRef.current);
            }
        } else {
            el.currentTime = maxWatchedRef.current;
        }
    }, [sendBeat]);

    const clampSeek = useCallback(() => {
        const el = videoRef.current;
        if (!el) return;
        if (alreadyDoneRef.current) return;
        // Meio segundo de folga para o próprio seek de retoma (loadedmetadata
        // põe o cursor no máximo visto) não contar como avanço.
        if (el.currentTime > maxWatchedRef.current + 0.5) {
            el.currentTime = maxWatchedRef.current;
        }
    }, []);

    // Botões de recuar/avançar 10 s (08/09: "não temos botão de andar para
    // trás"). Recuar é sempre livre; avançar só até ao ponto máximo já visto —
    // a mesma regra da barra, mas com um botão que se percebe.
    const skip = useCallback((delta) => {
        const el = videoRef.current;
        if (!el) return;
        const duration = el.duration && isFinite(el.duration) ? el.duration : Infinity;
        let target = Math.max(0, el.currentTime + delta);
        if (delta > 0 && !alreadyDoneRef.current) {
            target = Math.min(target, maxWatchedRef.current);
        }
        el.currentTime = Math.min(target, duration);
    }, []);

    const handleEnded = useCallback(() => {
        const el = videoRef.current;
        // No fim real da reprodução, reporta a posição final verdadeira quando
        // o elemento expõe uma duração finita; caso contrário reporta apenas o
        // ponto máximo já visto. NUNCA fabrica uma duração — o servidor usa a
        // sua duração autoritativa.
        const endPosition = el?.duration && isFinite(el.duration) ? el.duration : maxWatchedRef.current;
        if (endPosition > maxWatchedRef.current) {
            maxWatchedRef.current = endPosition;
        }
        sendBeat(maxWatchedRef.current, true);
    }, [sendBeat]);

    if (!video.url) {
        return (
            <div className="w-full aspect-video rounded-2xl bg-neutral-900 flex items-center justify-center text-neutral-400 text-sm">
                Vídeo indisponível.
            </div>
        );
    }

    return (
        <div className="space-y-2">
        <video
            key={video.id}
            ref={videoRef}
            controls
            controlsList="nodownload noplaybackrate"
            onContextMenu={(e) => e.preventDefault()}
            // "auto": o browser começa a encher o buffer antes do play — com
            // vídeos pesados (o "Tomar 2_1.mp4" de teste tem ~10 Mbps) cada
            // segundo de avanço conta.
            preload="auto"
            src={video.url}
            onLoadedMetadata={(e) => {
                // Coloca o cursor no ponto máximo já visto (retomar).
                if (maxWatchedRef.current > 0 && !alreadyDoneRef.current) {
                    e.currentTarget.currentTime = maxWatchedRef.current;
                }
            }}
            onTimeUpdate={clampPlayback}
            onSeeking={clampSeek}
            onSeeked={clampSeek}
            onPause={() => sendBeat(maxWatchedRef.current, true)}
            onEnded={handleEnded}
            className="w-full max-h-[62vh] rounded-2xl border border-neutral-200 bg-black"
        >
            O seu navegador não suporta a reprodução de vídeo.
        </video>
        <div className="flex items-center gap-2">
            <button
                type="button"
                onClick={() => skip(-10)}
                className="inline-flex items-center gap-1.5 rounded-full border border-neutral-200 bg-white px-3 py-1.5 text-xs font-semibold text-neutral-800 hover:bg-neutral-50"
                title="Recuar 10 segundos"
            >
                <FaBackward className="text-xs" /> 10 s
            </button>
            <button
                type="button"
                onClick={() => skip(10)}
                className="inline-flex items-center gap-1.5 rounded-full border border-neutral-200 bg-white px-3 py-1.5 text-xs font-semibold text-neutral-800 hover:bg-neutral-50"
                title={alreadyDoneRef.current || completed ? 'Avançar 10 segundos' : 'Avançar 10 segundos (só até ao ponto que já viste)'}
            >
                10 s <FaForward className="text-xs" />
            </button>
        </div>
        </div>
    );
}

function Stars({ value, onChange }) {
    return (
        <div className="flex gap-1">
            {[1, 2, 3, 4, 5].map((n) => (
                <button
                    key={n}
                    type="button"
                    onClick={() => onChange(n)}
                    aria-label={`${n} estrela${n > 1 ? 's' : ''}`}
                    className="text-2xl text-accent-ink hover:scale-110 transition-transform"
                >
                    {n <= value ? <FaStar /> : <FaRegStar />}
                </button>
            ))}
        </div>
    );
}

export default function Formacao({ auth, formacao, modules = [], current = null, qa = [], note = null, feedback = null }) {
    // Seções do XD: as secções dos módulos da formação, achatadas por ordem
    // (módulo → secção). Um módulo sem secções declaradas aparece como uma
    // única seção com o nome do módulo.
    const sectionItems = useMemo(() => {
        const items = [];
        modules.forEach((mod) => {
            (mod.sections || []).forEach((sec) => {
                items.push({
                    key: `${mod.id}-${sec.id ?? 'geral'}`,
                    titulo: sec.id === null && (mod.sections || []).length === 1 ? mod.nome : sec.titulo,
                    done: sec.done,
                    total: sec.total,
                    videos: sec.videos,
                });
            });
        });
        return items;
    }, [modules]);

    // Sidebar: "conteudo" | "mida"; tabs de baixo: geral | qa | notas | feedback
    const [sideTab, setSideTab] = useState('conteudo');
    const [tab, setTab] = useState('geral');
    const [openSections, setOpenSections] = useState(() => {
        const withCurrent = current
            ? sectionItems.filter((s) => s.videos.some((v) => v.id === current.id))
            : sectionItems.slice(0, 1);
        return new Set(withCurrent.map((s) => s.key));
    });
    const [completed, setCompleted] = useState(!!current?.completed);

    const [question, setQuestion] = useState('');
    const [noteBody, setNoteBody] = useState(note || '');
    const [rating, setRating] = useState(feedback?.rating || 0);
    const [comment, setComment] = useState(feedback?.comment || '');
    const [busy, setBusy] = useState(false);

    const toggleSection = (key) => {
        setOpenSections((prev) => {
            const next = new Set(prev);
            next.has(key) ? next.delete(key) : next.add(key);
            return next;
        });
    };

    // A resposta ao POST de conclusão já traz os props atualizados (gating
    // recalculado no servidor — desbloqueia o próximo vídeo / o teste).
    const handleCompleted = useCallback(() => {
        setCompleted(true);
    }, []);

    const goToVideo = (video) => {
        if (!video.unlocked) return;
        router.visit(route('academy.trainee.formacao', video.id), { preserveScroll: true });
    };

    const submitQuestion = (e) => {
        e.preventDefault();
        if (!question.trim() || busy || !current) return;
        setBusy(true);
        router.post(route('academy.trainee.formacao.question', current.id), { body: question }, {
            preserveScroll: true,
            onSuccess: () => {
                setQuestion('');
                handleToast({ message: 'Pergunta enviada', type: 'success' });
            },
            onError: (errs) => handleToast({ message: 'Não foi possível enviar', description: Object.values(errs)[0], type: 'error' }),
            onFinish: () => setBusy(false),
        });
    };

    const saveNote = (e) => {
        e.preventDefault();
        if (busy || !current) return;
        setBusy(true);
        router.post(route('academy.trainee.formacao.note', current.id), { body: noteBody }, {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'Observação guardada', type: 'success' }),
            onError: (errs) => handleToast({ message: 'Não foi possível guardar', description: Object.values(errs)[0], type: 'error' }),
            onFinish: () => setBusy(false),
        });
    };

    const sendFeedback = (e) => {
        e.preventDefault();
        if (!rating || busy || !current) return;
        setBusy(true);
        router.post(route('academy.trainee.formacao.feedback', current.id), { rating, comment }, {
            preserveScroll: true,
            onSuccess: () => handleToast({ message: 'Feedback enviado. Obrigado!', type: 'success' }),
            onError: (errs) => handleToast({ message: 'Não foi possível enviar', description: Object.values(errs)[0], type: 'error' }),
            onFinish: () => setBusy(false),
        });
    };

    // Contexto que a Mida recebe com a primeira mensagem (MidaInlinePanel):
    // formação, módulo e a sua descrição — o único "conteúdo" que a plataforma
    // tem sobre os vídeos —, secção e vídeo atual. 08/09: à pergunta «do que
    // fala este vídeo» a Mida só tinha o título, ia ao manual e não encontrava
    // nada. Com a descrição do módulo responde ao que sabe; sem ela, diz que
    // ainda não tem o conteúdo (bloco ACADEMIA do MidaSystemPrompt).
    const midaContext = useMemo(() => {
        const formacaoTitulo = formacao?.titulo || 'Formação';
        if (!current) return `formação "${formacaoTitulo}"`;
        const desc = (current.module_descricao || '').trim();
        return [
            `formação "${formacaoTitulo}"`,
            `módulo "${current.module_nome || ''}"`,
            desc ? `descrição do módulo: «${desc}»` : 'o módulo não tem descrição registada',
            `secção "${current.section_titulo || 'Geral'}"`,
            `vídeo ${current.numero ? `${current.numero}. ` : ''}"${current.titulo}" (${current.completed ? 'já concluído' : 'por concluir'})`,
        ].join('; ');
    }, [formacao, current]);

    const tabs = [
        { key: 'geral', label: 'Vista Geral' },
        { key: 'qa', label: 'Perguntas e Respostas' },
        { key: 'notas', label: 'Observações' },
        { key: 'feedback', label: 'Feedbacks' },
    ];

    const formatDate = (iso) => (iso ? new Date(iso).toLocaleDateString('pt-PT', { day: '2-digit', month: '2-digit', year: 'numeric' }) : '');

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title={formacao?.titulo || 'A Minha Formação'} />

            <div className="py-6 sm:py-10">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* LF-11 — navegação de regresso: dentro de um módulo/vídeo o
                        formando tem sempre como sair e voltar ao seu início. */}
                    <Link
                        href={route('homepage')}
                        className="inline-flex items-center gap-2 mb-4 text-sm font-semibold text-neutral-600 hover:text-primary transition-colors"
                    >
                        <FaArrowLeft /> Voltar ao Início
                    </Link>
                    <h1 className="font-black text-2xl sm:text-3xl lg:text-4xl text-primary mb-6">
                        {formacao?.titulo || 'A Minha Formação'}
                    </h1>

                    {sectionItems.length === 0 || !current ? (
                        <div className="bg-white rounded-2xl shadow-sm p-10 text-center text-neutral-600">
                            Ainda não há vídeos disponíveis para o teu perfil.
                        </div>
                    ) : (
                        <div className="grid grid-cols-1 lg:grid-cols-3 gap-6 items-start">
                            {/* Player + separadores */}
                            <div className="lg:col-span-2 space-y-6">
                                <NoSkipPlayer video={current} completed={completed} onCompleted={handleCompleted} />

                                {!completed && !current.reached_end && (
                                    <p className="text-xs text-neutral-600 flex items-center gap-1.5 -mt-3">
                                        <FaLock className="text-neutral-600" />
                                        Vê o vídeo até ao fim — não é possível avançar para lá do que já viste (recuar é livre); ao terminar fica concluído automaticamente.
                                    </p>
                                )}

                                {/* Separadores Vista Geral / Q&A / Observações / Feedbacks */}
                                <div className="bg-white rounded-2xl shadow-sm">
                                    <div className="flex overflow-x-auto border-b border-neutral-100">
                                        {tabs.map((t) => (
                                            <button
                                                key={t.key}
                                                type="button"
                                                onClick={() => setTab(t.key)}
                                                className={`px-4 sm:px-5 py-3 text-sm font-bold whitespace-nowrap border-b-2 transition-colors ${
                                                    tab === t.key
                                                        ? 'border-accent text-primary'
                                                        : 'border-transparent text-neutral-600 hover:text-neutral-700'
                                                }`}
                                            >
                                                {t.label}
                                            </button>
                                        ))}
                                    </div>

                                    <div className="p-5 sm:p-6">
                                        {tab === 'geral' && (
                                            <div className="space-y-3">
                                                <div className="flex items-start justify-between gap-3">
                                                    <h2 className="font-extrabold text-lg text-primary">
                                                        {current.numero}. {current.titulo}
                                                    </h2>
                                                    {completed ? (
                                                        <span className="inline-flex items-center gap-1.5 rounded-full bg-green-100 text-green-700 px-3 py-1 text-xs font-semibold shrink-0">
                                                            <FaCheckCircle /> Concluído
                                                        </span>
                                                    ) : (
                                                        <span className="inline-flex items-center gap-1.5 rounded-full bg-amber-100 text-amber-700 px-3 py-1 text-xs font-semibold shrink-0">
                                                            Por concluir
                                                        </span>
                                                    )}
                                                </div>
                                                <p className="text-sm text-neutral-600">
                                                    Seção: <span className="font-semibold text-neutral-800">{current.section_titulo || current.module_nome}</span>
                                                </p>
                                                {current.module_descricao && (
                                                    <p className="text-sm text-neutral-700">{current.module_descricao}</p>
                                                )}

                                                {/* Estado do teste do módulo (gate LF-271, validado no servidor) */}
                                                <p className="text-xs text-neutral-600 flex items-center gap-1.5 pt-1">
                                                    {current.test_unlocked ? (
                                                        <><FaCheckCircle className="text-green-500" /> Teste do módulo desbloqueado — já o podes realizar em "Os Meus Testes".</>
                                                    ) : (
                                                        <><FaLock className="text-neutral-600" /> Conclui todos os vídeos de "{current.module_nome}" para desbloquear o teste do módulo.</>
                                                    )}
                                                </p>
                                            </div>
                                        )}

                                        {tab === 'qa' && (
                                            <div className="space-y-5">
                                                <form onSubmit={submitQuestion} className="space-y-2">
                                                    <label className="text-sm font-bold text-neutral-800">
                                                        Tens alguma dúvida sobre este vídeo?
                                                    </label>
                                                    <textarea
                                                        value={question}
                                                        onChange={(e) => setQuestion(e.target.value)}
                                                        rows={3}
                                                        maxLength={2000}
                                                        placeholder="Escreve aqui a tua pergunta…"
                                                        className="w-full rounded-2xl border border-neutral-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-accent"
                                                    />
                                                    <button
                                                        type="submit"
                                                        disabled={!question.trim() || busy}
                                                        className="inline-flex items-center gap-2 rounded-full bg-accent hover:bg-accent-hover text-accent-foreground px-5 py-2 text-sm font-bold disabled:opacity-40 transition-colors"
                                                    >
                                                        Enviar pergunta
                                                    </button>
                                                </form>

                                                <div className="space-y-4">
                                                    {qa.length === 0 ? (
                                                        <p className="text-sm text-neutral-600 italic">
                                                            Ainda não há perguntas sobre este vídeo. Sê o primeiro!
                                                        </p>
                                                    ) : (
                                                        qa.map((q) => (
                                                            <div key={q.id} className="rounded-2xl border border-neutral-100 p-4">
                                                                <div className="flex items-center justify-between gap-2 mb-1">
                                                                    <p className="text-sm font-bold text-neutral-900">
                                                                        {q.author}{q.is_mine ? ' (eu)' : ''}
                                                                    </p>
                                                                    <span className="text-xs text-neutral-600">{formatDate(q.created_at)}</span>
                                                                </div>
                                                                <p className="text-sm text-neutral-800 whitespace-pre-wrap">{q.body}</p>

                                                                {q.replies.length > 0 && (
                                                                    <div className="mt-3 space-y-2 border-l-2 border-accent pl-3">
                                                                        {q.replies.map((r) => (
                                                                            <div key={r.id}>
                                                                                <div className="flex items-center justify-between gap-2">
                                                                                    <p className="text-xs font-bold text-primary">{r.author}{r.author_role ? ` · ${r.author_role}` : ''}</p>
                                                                                    <span className="text-xs text-neutral-600">{formatDate(r.created_at)}</span>
                                                                                </div>
                                                                                <p className="text-sm text-neutral-800 whitespace-pre-wrap">{r.body}</p>
                                                                            </div>
                                                                        ))}
                                                                    </div>
                                                                )}
                                                                {q.replies.length === 0 && (
                                                                    <p className="mt-2 text-xs text-neutral-600 italic">Aguarda resposta do formador.</p>
                                                                )}
                                                            </div>
                                                        ))
                                                    )}
                                                </div>
                                            </div>
                                        )}

                                        {tab === 'notas' && (
                                            <form onSubmit={saveNote} className="space-y-3">
                                                <div>
                                                    <label className="text-sm font-bold text-neutral-800">As minhas observações</label>
                                                    <p className="text-xs text-neutral-600">
                                                        Notas privadas sobre este vídeo — só tu as consegues ver.
                                                    </p>
                                                </div>
                                                <textarea
                                                    value={noteBody}
                                                    onChange={(e) => setNoteBody(e.target.value)}
                                                    rows={6}
                                                    maxLength={5000}
                                                    placeholder="Escreve aqui as tuas notas…"
                                                    className="w-full rounded-2xl border border-neutral-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-accent"
                                                />
                                                <button
                                                    type="submit"
                                                    disabled={busy}
                                                    className="inline-flex items-center gap-2 rounded-full bg-primary hover:bg-primary-hover text-white px-5 py-2 text-sm font-bold disabled:opacity-40 transition-colors"
                                                >
                                                    Guardar observações
                                                </button>
                                            </form>
                                        )}

                                        {tab === 'feedback' && (
                                            <form onSubmit={sendFeedback} className="space-y-3">
                                                <div>
                                                    <label className="text-sm font-bold text-neutral-800">O que achaste deste vídeo?</label>
                                                    <p className="text-xs text-neutral-600">
                                                        A tua opinião ajuda a melhorar a formação.
                                                    </p>
                                                </div>
                                                <Stars value={rating} onChange={setRating} />
                                                <textarea
                                                    value={comment}
                                                    onChange={(e) => setComment(e.target.value)}
                                                    rows={4}
                                                    maxLength={2000}
                                                    placeholder="Comentário (opcional)…"
                                                    className="w-full rounded-2xl border border-neutral-200 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-accent"
                                                />
                                                <button
                                                    type="submit"
                                                    disabled={!rating || busy}
                                                    className="inline-flex items-center gap-2 rounded-full bg-accent hover:bg-accent-hover text-accent-foreground px-5 py-2 text-sm font-bold disabled:opacity-40 transition-colors"
                                                >
                                                    {feedback ? 'Atualizar feedback' : 'Enviar feedback'}
                                                </button>
                                            </form>
                                        )}
                                    </div>
                                </div>
                            </div>

                            {/* Sidebar: Conteúdo da Formação | Mida */}
                            <div className="bg-white rounded-2xl shadow-sm overflow-hidden">
                                <div className="flex border-b border-neutral-100">
                                    <button
                                        type="button"
                                        onClick={() => setSideTab('conteudo')}
                                        className={`flex-1 px-4 py-3 text-sm font-bold border-b-2 transition-colors ${
                                            sideTab === 'conteudo'
                                                ? 'border-accent text-primary'
                                                : 'border-transparent text-neutral-600 hover:text-neutral-700'
                                        }`}
                                    >
                                        Conteúdo da Formação
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => setSideTab('mida')}
                                        className={`flex-1 px-4 py-3 text-sm font-bold border-b-2 transition-colors inline-flex items-center justify-center gap-1.5 ${
                                            sideTab === 'mida'
                                                ? 'border-accent text-primary'
                                                : 'border-transparent text-neutral-600 hover:text-neutral-700'
                                        }`}
                                    >
                                        <FaRobot className="h-4 w-4" /> Mida
                                    </button>
                                </div>

                                {sideTab === 'conteudo' ? (
                                    <div className="max-h-[70vh] overflow-y-auto divide-y divide-neutral-100">
                                        {sectionItems.map((sec, idx) => {
                                            const open = openSections.has(sec.key);
                                            return (
                                                <div key={sec.key}>
                                                    <button
                                                        type="button"
                                                        onClick={() => toggleSection(sec.key)}
                                                        className={`w-full flex items-center justify-between gap-2 px-4 py-3 text-left transition-colors ${
                                                            open ? 'bg-accent-light' : 'bg-accent text-accent-foreground hover:bg-accent-hover'
                                                        }`}
                                                    >
                                                        <div>
                                                            <p className={`text-sm font-extrabold ${open ? 'text-primary' : 'text-white'}`}>
                                                                Seção {idx + 1}: {sec.titulo}
                                                            </p>
                                                            <p className={`text-xs ${open ? 'text-neutral-600' : 'text-white/80'}`}>
                                                                {sec.done}/{sec.total} Vídeos Vistos
                                                            </p>
                                                        </div>
                                                        {open ? (
                                                            <FaChevronUp className="shrink-0 text-primary" />
                                                        ) : (
                                                            <FaChevronDown className="shrink-0 text-white" />
                                                        )}
                                                    </button>

                                                    {open && (
                                                        <ul>
                                                            {sec.videos.length === 0 && (
                                                                <li className="px-4 py-3 text-xs text-neutral-600 italic">
                                                                    Esta seção ainda não tem vídeos.
                                                                </li>
                                                            )}
                                                            {sec.videos.map((v) => {
                                                                const isCurrent = v.id === current.id;
                                                                const done = v.completed || (isCurrent && completed);
                                                                const locked = !v.unlocked;
                                                                return (
                                                                    <li key={v.id}>
                                                                        <button
                                                                            type="button"
                                                                            disabled={locked}
                                                                            onClick={() => goToVideo(v)}
                                                                            className={`w-full flex items-center gap-3 px-4 py-3 text-left border-t border-neutral-100 transition-colors ${
                                                                                isCurrent ? 'bg-secondary-light' : 'hover:bg-neutral-50'
                                                                            } ${locked ? 'opacity-60 cursor-not-allowed' : ''}`}
                                                                        >
                                                                            <span
                                                                                className={`flex items-center justify-center h-5 w-5 rounded-lg shrink-0 ${
                                                                                    done
                                                                                        ? 'bg-accent text-accent-foreground'
                                                                                        : 'border border-neutral-300 ' + (locked ? 'text-neutral-600' : 'text-transparent')
                                                                                }`}
                                                                            >
                                                                                {locked && !done ? <FaLock className="h-2.5 w-2.5" /> : <FaCheck className="h-3 w-3" />}
                                                                            </span>
                                                                            <span className="min-w-0">
                                                                                <span className={`block text-sm truncate ${isCurrent ? 'font-extrabold text-primary' : 'font-semibold text-neutral-800'}`}>
                                                                                    {v.numero}. {v.titulo}
                                                                                </span>
                                                                                {isCurrent && (
                                                                                    <span className="text-xs text-accent-ink font-bold inline-flex items-center gap-1">
                                                                                        <FaPlay className="h-2.5 w-2.5" /> A ver agora
                                                                                    </span>
                                                                                )}
                                                                            </span>
                                                                        </button>
                                                                    </li>
                                                                );
                                                            })}
                                                        </ul>
                                                    )}
                                                </div>
                                            );
                                        })}
                                    </div>
                                ) : (
                                    <MidaInlinePanel context={midaContext} />
                                )}
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
