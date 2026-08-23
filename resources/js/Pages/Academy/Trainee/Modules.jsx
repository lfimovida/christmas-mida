import React, { useEffect, useMemo, useRef, useState, useCallback } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router } from '@inertiajs/react';
import { handleToast } from '@/Components/toast';
import { FaCheckCircle, FaLock, FaPlayCircle, FaChevronDown, FaChevronUp } from 'react-icons/fa';

/**
 * Área do Formando — "Os Meus Módulos" (LF-271, rework video-first).
 *
 * Layout do XD "Detalhe do Vídeo": player à esquerda, barra lateral "Conteúdo
 * da Formação" à direita com as SECÇÕES (colapsáveis) e os seus vídeos.
 *
 * NO-SKIP: o player limita o seek ao ponto máximo já visto (furthest_position,
 * vindo do servidor) e envia heartbeats de progresso; o SERVIDOR revalida e
 * decide reached_end — o cliente nunca é a fonte de verdade do bloqueio.
 */

// Enviar heartbeat de progresso no máximo a cada X segundos (para não inundar).
const HEARTBEAT_INTERVAL = 4;
// Tolerância de avanço "natural" entre eventos (buffering/lag). Um salto maior
// é revertido no cliente (e rejeitado no servidor).
const FWD_TOLERANCE = 4;

function VideoPlayer({ video, onCompleted }) {
    const videoRef = useRef(null);
    const maxWatchedRef = useRef(video.furthest_position || 0);
    const lastBeatRef = useRef(0);
    const alreadyDoneRef = useRef(!!video.reached_end || !!video.completed);
    const [reachedEnd, setReachedEnd] = useState(!!video.reached_end || !!video.completed);
    const [completed, setCompleted] = useState(!!video.completed);
    const [saving, setSaving] = useState(false);

    // Reinicia o estado sempre que o vídeo selecionado muda.
    useEffect(() => {
        maxWatchedRef.current = video.furthest_position || 0;
        lastBeatRef.current = 0;
        alreadyDoneRef.current = !!video.reached_end || !!video.completed;
        setReachedEnd(!!video.reached_end || !!video.completed);
        setCompleted(!!video.completed);
    }, [video.id]);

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

    // Fonte de verdade do bloqueio no cliente: corre a cada timeupdate e após
    // seek. Avanço pequeno sobe o "high-water mark"; salto para a frente puxa de
    // volta. Retroceder é livre. Envia heartbeat (throttled) para o servidor.
    const clamp = useCallback(() => {
        const el = videoRef.current;
        if (!el) return;
        if (alreadyDoneRef.current) return; // já visto até ao fim → navegação livre

        if (el.currentTime <= maxWatchedRef.current + FWD_TOLERANCE) {
            if (el.currentTime > maxWatchedRef.current) {
                maxWatchedRef.current = el.currentTime;
                sendBeat(maxWatchedRef.current);
            }
        } else {
            el.currentTime = maxWatchedRef.current;
        }
    }, [sendBeat]);

    const handleEnded = useCallback(() => {
        const el = videoRef.current;
        // MED-6: no fim real da reprodução, reporta a posição final verdadeira
        // quando o elemento expõe uma duração finita; caso contrário reporta
        // apenas o ponto máximo já visto. NUNCA fabrica uma duração — o servidor
        // usa a sua duração autoritativa (o campo `duration` que sendBeat envia
        // é só a duração real do elemento, ou null quando não é finita).
        const endPosition = el?.duration && isFinite(el.duration) ? el.duration : maxWatchedRef.current;
        if (endPosition > maxWatchedRef.current) {
            maxWatchedRef.current = endPosition;
        }
        sendBeat(maxWatchedRef.current, true);
    }, [sendBeat]);

    const handleComplete = () => {
        if (!reachedEnd || completed || saving) return;
        setSaving(true);
        router.post(route('academy.trainee.modules.video-complete', video.id), {}, {
            preserveScroll: true,
            onSuccess: () => {
                setCompleted(true);
                handleToast({ message: 'Vídeo marcado como concluído', type: 'success' });
                onCompleted?.(video.id);
            },
            onError: (e) => handleToast({ message: 'Não foi possível concluir', description: Object.values(e)[0], type: 'error' }),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <div>
            <div className="rounded-xl overflow-hidden bg-black">
                {video.url ? (
                    <video
                        key={video.id}
                        ref={videoRef}
                        controls
                        controlsList="nodownload noplaybackrate"
                        onContextMenu={(e) => e.preventDefault()}
                        preload="metadata"
                        src={video.url}
                        onLoadedMetadata={(e) => {
                            // Coloca o cursor no ponto máximo já visto (retomar).
                            if (maxWatchedRef.current > 0 && !alreadyDoneRef.current) {
                                e.currentTarget.currentTime = maxWatchedRef.current;
                            }
                        }}
                        onTimeUpdate={clamp}
                        onSeeking={clamp}
                        onSeeked={clamp}
                        onPause={() => sendBeat(maxWatchedRef.current, true)}
                        onEnded={handleEnded}
                        className="w-full max-h-[62vh] bg-black"
                    >
                        O seu navegador não suporta a reprodução de vídeo.
                    </video>
                ) : (
                    <div className="aspect-video flex items-center justify-center text-gray-400 italic">Vídeo indisponível.</div>
                )}
            </div>

            <div className="mt-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div>
                    <h3 className="font-extrabold text-lg text-primary flex items-center gap-2">
                        <FaPlayCircle className="text-accent" /> {video.titulo}
                    </h3>
                    {!reachedEnd && !completed && (
                        <p className="text-xs text-gray-400 flex items-center gap-1.5 mt-1">
                            <FaLock className="text-gray-300" /> Vê o vídeo até ao fim para poderes concluir (não é possível avançar).
                        </p>
                    )}
                </div>
                <button
                    type="button"
                    onClick={handleComplete}
                    disabled={!reachedEnd || completed || saving}
                    className={`shrink-0 inline-flex items-center gap-2 rounded-full px-5 py-2 text-sm font-bold transition-colors ${
                        completed
                            ? 'bg-green-600 text-white cursor-default'
                            : reachedEnd
                                ? 'bg-accent text-white hover:bg-accent-hover'
                                : 'bg-gray-200 text-gray-400 cursor-not-allowed'
                    }`}
                >
                    {completed ? (<><FaCheckCircle /> Concluído</>) : 'Marcar como concluído'}
                </button>
            </div>
        </div>
    );
}

function SectionRow({ section, currentVideoId, onPick }) {
    const [open, setOpen] = useState(section.videos.some((v) => v.id === currentVideoId) || section.done < section.total);

    return (
        <div className="rounded-lg overflow-hidden border border-amber-200">
            <button
                type="button"
                onClick={() => setOpen((o) => !o)}
                className="w-full flex items-center justify-between gap-2 px-4 py-3 bg-accent text-white text-left"
            >
                <span>
                    <span className="block font-bold text-sm">{section.titulo}</span>
                    <span className="block text-[11px] opacity-90">{section.done}/{section.total} Vídeos Vistos</span>
                </span>
                {open ? <FaChevronUp className="shrink-0" /> : <FaChevronDown className="shrink-0" />}
            </button>

            {open && (
                <ul className="bg-white divide-y divide-gray-100">
                    {section.videos.map((v, i) => {
                        const isCurrent = v.id === currentVideoId;
                        const clickable = v.unlocked;
                        return (
                            <li key={v.id}>
                                <button
                                    type="button"
                                    disabled={!clickable}
                                    onClick={() => clickable && onPick(v)}
                                    className={`w-full flex items-center gap-3 px-4 py-3 text-left text-sm transition-colors ${
                                        isCurrent ? 'bg-amber-50' : 'hover:bg-gray-50'
                                    } ${clickable ? '' : 'opacity-60 cursor-not-allowed'}`}
                                >
                                    <span className="shrink-0">
                                        {v.completed ? (
                                            <FaCheckCircle className="text-green-500" />
                                        ) : v.unlocked ? (
                                            <FaPlayCircle className="text-accent" />
                                        ) : (
                                            <FaLock className="text-gray-300" />
                                        )}
                                    </span>
                                    <span className={`flex-1 ${isCurrent ? 'font-semibold text-primary' : 'text-gray-700'}`}>
                                        {i + 1}. {v.titulo}
                                    </span>
                                </button>
                            </li>
                        );
                    })}
                    {section.videos.length === 0 && (
                        <li className="px-4 py-3 text-sm text-gray-400 italic">Sem vídeos.</li>
                    )}
                </ul>
            )}
        </div>
    );
}

export default function Modules({ auth, modules = [], profile = null }) {
    const [activeModuleId, setActiveModuleId] = useState(modules[0]?.id ?? null);
    const activeModule = useMemo(
        () => modules.find((m) => m.id === activeModuleId) || modules[0] || null,
        [modules, activeModuleId]
    );

    // Lista plana de vídeos (ordem das secções) do módulo ativo.
    const flatVideos = useMemo(() => {
        if (!activeModule) return [];
        return activeModule.sections.flatMap((s) => s.videos);
    }, [activeModule]);

    // Vídeo selecionado: por defeito o primeiro não concluído e desbloqueado.
    const [currentVideoId, setCurrentVideoId] = useState(null);
    useEffect(() => {
        if (!flatVideos.length) {
            setCurrentVideoId(null);
            return;
        }
        const nextToWatch = flatVideos.find((v) => v.unlocked && !v.completed) || flatVideos.find((v) => v.unlocked) || flatVideos[0];
        setCurrentVideoId((prev) => (flatVideos.some((v) => v.id === prev) ? prev : nextToWatch.id));
    }, [activeModule?.id, flatVideos.length]);

    const currentVideo = flatVideos.find((v) => v.id === currentVideoId) || null;

    const handleCompleted = () => {
        // Recarrega apenas os módulos para recalcular o gating (desbloqueia o
        // próximo vídeo / o teste). O servidor é a fonte de verdade.
        router.reload({ only: ['modules'] });
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Os Meus Módulos" />
            <div className="py-6 sm:py-10">
                <div className="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="mb-6">
                        <h2 className="font-extrabold text-2xl sm:text-3xl text-gray-800">
                            {activeModule ? activeModule.nome : 'Os Meus Módulos'}
                        </h2>
                        {profile && (
                            <p className="text-sm text-gray-500 mt-1">Formação para <span className="font-semibold">{profile}</span></p>
                        )}
                    </div>

                    {modules.length === 0 ? (
                        <div className="bg-white rounded-2xl shadow-sm p-10 text-center text-gray-500">
                            Ainda não há módulos disponíveis para o teu perfil.
                        </div>
                    ) : (
                        <>
                            {/* Seletor de módulos (quando há mais do que um) */}
                            {modules.length > 1 && (
                                <div className="flex flex-wrap gap-2 mb-6">
                                    {modules.map((m) => (
                                        <button
                                            key={m.id}
                                            type="button"
                                            onClick={() => setActiveModuleId(m.id)}
                                            className={`rounded-full px-4 py-1.5 text-sm font-semibold transition-colors ${
                                                m.id === activeModule?.id
                                                    ? 'bg-primary text-white'
                                                    : 'bg-white text-gray-600 border border-gray-200 hover:bg-gray-50'
                                            }`}
                                        >
                                            {m.nome}
                                            {m.is_completed && <FaCheckCircle className="inline ml-1.5 text-green-400" />}
                                        </button>
                                    ))}
                                </div>
                            )}

                            <div className="grid grid-cols-1 lg:grid-cols-3 gap-6">
                                {/* Player + detalhe */}
                                <div className="lg:col-span-2 space-y-5">
                                    <div className="bg-white rounded-2xl shadow-below p-4 sm:p-5">
                                        {currentVideo ? (
                                            <VideoPlayer video={currentVideo} onCompleted={handleCompleted} />
                                        ) : (
                                            <p className="text-sm text-gray-400 italic p-6">Este módulo ainda não tem vídeos.</p>
                                        )}
                                    </div>

                                    {activeModule?.descricao && (
                                        <div className="bg-white rounded-2xl shadow-below p-5">
                                            <h4 className="font-bold text-gray-700 mb-1">Detalhes</h4>
                                            <p className="text-sm text-gray-500">{activeModule.descricao}</p>
                                        </div>
                                    )}

                                    {/* Estado do teste do módulo (gate LF-271) */}
                                    <div className={`rounded-2xl p-5 border ${activeModule?.test_unlocked ? 'bg-green-50 border-green-200' : 'bg-gray-50 border-gray-200'}`}>
                                        <p className="text-sm font-semibold flex items-center gap-2">
                                            {activeModule?.test_unlocked ? (
                                                <><FaCheckCircle className="text-green-500" /> Teste do módulo desbloqueado — já podes realizá-lo em "Os Meus Testes".</>
                                            ) : (
                                                <><FaLock className="text-gray-400" /> Conclui todos os vídeos do módulo para desbloquear o teste.</>
                                            )}
                                        </p>
                                    </div>
                                </div>

                                {/* Barra lateral "Conteúdo da Formação" */}
                                <aside className="lg:col-span-1">
                                    <div className="bg-white rounded-2xl shadow-below p-4 sm:p-5">
                                        <div className="flex items-center justify-between mb-3">
                                            <h4 className="font-extrabold text-gray-800">Conteúdo da Formação</h4>
                                            <span className="text-xs font-semibold text-gray-500">
                                                {activeModule?.completed_videos}/{activeModule?.total_videos}
                                            </span>
                                        </div>

                                        {/* Barra de progresso do módulo */}
                                        {activeModule && activeModule.total_videos > 0 && (
                                            <div className="mb-4">
                                                <div className="w-full h-2 rounded-full bg-gray-100 overflow-hidden">
                                                    <div
                                                        className={`h-full rounded-full transition-all ${activeModule.is_completed ? 'bg-green-500' : 'bg-accent'}`}
                                                        style={{ width: `${activeModule.total_videos ? Math.round((activeModule.completed_videos / activeModule.total_videos) * 100) : 0}%` }}
                                                    />
                                                </div>
                                            </div>
                                        )}

                                        <div className="space-y-2">
                                            {activeModule?.sections.map((s, i) => (
                                                <SectionRow
                                                    key={s.id ?? `orphan-${i}`}
                                                    section={s}
                                                    currentVideoId={currentVideoId}
                                                    onPick={(v) => setCurrentVideoId(v.id)}
                                                />
                                            ))}
                                            {(!activeModule || activeModule.sections.length === 0) && (
                                                <p className="text-sm text-gray-400 italic">Este módulo ainda não tem conteúdos.</p>
                                            )}
                                        </div>
                                    </div>
                                </aside>
                            </div>
                        </>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
