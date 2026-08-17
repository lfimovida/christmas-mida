import React, { useRef, useState, useCallback } from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router, usePage } from '@inertiajs/react';
import { handleToast } from '@/Components/toast';
import { FaCheckCircle, FaLock, FaPlayCircle } from 'react-icons/fa';

/**
 * Player de vídeo do formando com:
 *  - bloqueio de avanço: não deixa arrastar para além do ponto máximo já visto
 *    (só recuar); tem mesmo de ver o vídeo até ao fim;
 *  - deteção de fim (evento "ended") → marca "visto até ao fim" e desbloqueia
 *    o botão de conclusão;
 *  - botão "Marcar como concluído" só ativo quando visto até ao fim.
 */
function TraineeVideo({ video, onReachedEnd, onComplete }) {
    const videoRef = useRef(null);
    const maxWatchedRef = useRef(0);
    const alreadyDoneRef = useRef(!!video.reached_end || !!video.completed);
    const [reachedEnd, setReachedEnd] = useState(!!video.reached_end || !!video.completed);
    const [completed, setCompleted] = useState(!!video.completed);
    const [saving, setSaving] = useState(false);

    // Tolerância de avanço "natural" entre eventos (buffering/lag). Um salto para
    // a frente maior do que isto é considerado skip e é revertido.
    const FWD_TOLERANCE = 1.0;

    const markReached = useCallback(() => {
        if (alreadyDoneRef.current) return;
        alreadyDoneRef.current = true;
        setReachedEnd(true);
        onReachedEnd?.(video.id);
    }, [onReachedEnd, video.id]);

    // Fonte de verdade do bloqueio: corre a cada timeupdate (contínuo) e também
    // após um seek. Avanço pequeno → sobe o "high-water mark"; salto para a
    // frente → puxa de volta ao ponto máximo já visto. Retroceder é livre.
    const clamp = useCallback(() => {
        const el = videoRef.current;
        if (!el) return;
        // Já viu tudo (ou já concluiu) → navegação livre.
        if (alreadyDoneRef.current) return;

        if (el.currentTime <= maxWatchedRef.current + FWD_TOLERANCE) {
            if (el.currentTime > maxWatchedRef.current) {
                maxWatchedRef.current = el.currentTime;
            }
        } else {
            // Saltou para a frente além do permitido → reverter.
            el.currentTime = maxWatchedRef.current;
        }

        // Chegou (a ver de forma natural) ao fim do vídeo → desbloqueia.
        if (el.duration && maxWatchedRef.current >= el.duration - 1.0) {
            markReached();
        }
    }, [markReached]);

    const handleEnded = useCallback(() => {
        markReached();
    }, [markReached]);

    const handleComplete = () => {
        if (!reachedEnd || completed || saving) return;
        setSaving(true);
        router.post(route('academy.trainee.modules.video-complete', video.id), {}, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                setCompleted(true);
                onComplete?.(video.id);
                handleToast({ message: 'Vídeo marcado como concluído', type: 'success' });
            },
            onError: (e) => handleToast({ message: 'Não foi possível concluir', description: Object.values(e)[0], type: 'error' }),
            onFinish: () => setSaving(false),
        });
    };

    return (
        <div className="rounded-xl border border-gray-100 p-4">
            <div className="flex items-center justify-between gap-3 mb-2">
                <p className="text-sm font-semibold text-gray-800 flex items-center gap-2">
                    <FaPlayCircle className="text-accent" /> {video.titulo}
                </p>
                {completed ? (
                    <span className="inline-flex items-center gap-1.5 rounded-full bg-green-100 text-green-700 px-3 py-1 text-xs font-semibold">
                        <FaCheckCircle /> Concluído
                    </span>
                ) : (
                    <span className="inline-flex items-center gap-1.5 rounded-full bg-amber-100 text-amber-700 px-3 py-1 text-xs font-semibold">
                        Por concluir
                    </span>
                )}
            </div>

            {video.url ? (
                <video
                    ref={videoRef}
                    controls
                    controlsList="nodownload"
                    onContextMenu={(e) => e.preventDefault()}
                    preload="metadata"
                    src={video.url}
                    onTimeUpdate={clamp}
                    onSeeking={clamp}
                    onSeeked={clamp}
                    onEnded={handleEnded}
                    className="w-full max-h-[60vh] rounded-md border border-gray-200 bg-black"
                >
                    O seu navegador não suporta a reprodução de vídeo.
                </video>
            ) : (
                <p className="text-sm text-gray-400 italic">Vídeo indisponível.</p>
            )}

            <div className="mt-3 flex items-center justify-between gap-3">
                {!reachedEnd && !completed && (
                    <p className="text-xs text-gray-400 flex items-center gap-1.5">
                        <FaLock className="text-gray-300" /> Vê o vídeo até ao fim para poderes concluir (não é possível avançar).
                    </p>
                )}
                <button
                    type="button"
                    onClick={handleComplete}
                    disabled={!reachedEnd || completed || saving}
                    className={`ml-auto inline-flex items-center gap-2 rounded-full px-5 py-2 text-sm font-bold transition-colors ${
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

export default function Modules({ auth, modules = [], profile = null }) {
    // Estado local do progresso por módulo, para a barra atualizar sem reload.
    const [state, setState] = useState(() => {
        const m = {};
        modules.forEach((mod) => {
            m[mod.id] = {
                done: mod.completed_videos,
                total: mod.total_videos,
                completedIds: new Set(mod.videos.filter((v) => v.completed).map((v) => v.id)),
            };
        });
        return m;
    });

    const markCompleted = (moduleId, videoId) => {
        setState((prev) => {
            const cur = prev[moduleId];
            if (!cur || cur.completedIds.has(videoId)) return prev;
            const completedIds = new Set(cur.completedIds);
            completedIds.add(videoId);
            return { ...prev, [moduleId]: { ...cur, completedIds, done: completedIds.size } };
        });
    };

    const markReachedEnd = (videoId) => {
        router.post(route('academy.trainee.modules.video-watched', videoId), {}, {
            preserveScroll: true,
            preserveState: true,
            onError: () => {},
        });
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Os Meus Módulos" />
            <div className="py-6 sm:py-12">
                <div className="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
                    <div className="mb-6">
                        <h2 className="font-extrabold text-2xl text-gray-800">Os Meus Módulos</h2>
                        {profile && (
                            <p className="text-sm text-gray-500 mt-1">Formação para <span className="font-semibold">{profile}</span></p>
                        )}
                    </div>

                    {modules.length === 0 ? (
                        <div className="bg-white rounded-2xl shadow-sm p-10 text-center text-gray-500">
                            Ainda não há módulos disponíveis para o teu perfil.
                        </div>
                    ) : (
                        <div className="space-y-6">
                            {modules.map((mod) => {
                                const st = state[mod.id] || { done: mod.completed_videos, total: mod.total_videos };
                                const pct = st.total > 0 ? Math.round((st.done / st.total) * 100) : 0;
                                const allDone = st.total > 0 && st.done === st.total;
                                return (
                                    <div key={mod.id} className="bg-white rounded-2xl shadow-below p-5 sm:p-6">
                                        <div className="flex items-start justify-between gap-3 mb-1">
                                            <h3 className="font-extrabold text-lg text-primary">{mod.nome}</h3>
                                            {allDone && (
                                                <span className="inline-flex items-center gap-1.5 rounded-full bg-green-100 text-green-700 px-3 py-1 text-xs font-bold shrink-0">
                                                    <FaCheckCircle /> Módulo concluído
                                                </span>
                                            )}
                                        </div>
                                        {mod.descricao && <p className="text-sm text-gray-500 mb-3">{mod.descricao}</p>}

                                        {/* Barra de progresso do módulo */}
                                        <div className="mb-4">
                                            <div className="flex justify-between text-xs font-semibold text-gray-500 mb-1">
                                                <span>{st.done}/{st.total} vídeos concluídos</span>
                                                <span>{pct}%</span>
                                            </div>
                                            <div className="w-full h-2.5 rounded-full bg-gray-100 overflow-hidden">
                                                <div className={`h-full rounded-full transition-all ${allDone ? 'bg-green-500' : 'bg-accent'}`} style={{ width: `${pct}%` }} />
                                            </div>
                                        </div>

                                        <div className="space-y-4">
                                            {mod.videos.length === 0 ? (
                                                <p className="text-sm text-gray-400 italic">Este módulo ainda não tem vídeos.</p>
                                            ) : (
                                                mod.videos.map((v) => (
                                                    <TraineeVideo
                                                        key={v.id}
                                                        video={v}
                                                        onReachedEnd={markReachedEnd}
                                                        onComplete={(vid) => markCompleted(mod.id, vid)}
                                                    />
                                                ))
                                            )}
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
