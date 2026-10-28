import React, { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";

// LF-100445 — a Mida gera o vídeo de um módulo a partir de um guião. O pedido
// corre fora da página (worker externo): enquanto houver um vídeo «a gerar» a
// lista recarrega-se sozinha, e quem pediu recebe o aviso «Vídeo pronto».
export const POLL_MS = 10000;

export const STATUS = {
    queued: { label: 'Em espera', className: 'bg-neutral-100 text-neutral-800' },
    generating: { label: 'A gerar…', className: 'bg-amber-100 text-amber-900' },
    ready: { label: 'Pronto', className: 'bg-green-100 text-green-800' },
    failed: { label: 'Falhou', className: 'bg-red-100 text-red-800' },
    superseded: { label: 'Substituído por versão mais recente', className: 'bg-neutral-100 text-neutral-800' },
};

export const isPending = (g) => g.status === 'queued' || g.status === 'generating';

const formatDuration = (seconds) => {
    const s = Math.round(Number(seconds) || 0);
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
};

export default function MidaVideoGenerator({ module, sections = [], generations = [], configured = false, scriptMaxChars = 30000 }) {
    const [titulo, setTitulo] = useState('');
    const [script, setScript] = useState('');
    const [sectionId, setSectionId] = useState('');
    const [errors, setErrors] = useState({});
    const [processing, setProcessing] = useState(false);
    // Vídeos que ficaram prontos DEPOIS de a página abrir: a lista de vídeos do
    // formulário acima não os mostra até recarregar (e gravar o formulário não
    // os apaga — ver loaded_video_ids no AcademyModulesController::update).
    const seenReady = useRef(new Set(generations.filter((g) => g.status === 'ready').map((g) => g.id)));
    const [newlyReady, setNewlyReady] = useState([]);

    const pending = generations.some(isPending);

    useEffect(() => {
        if (!pending) return undefined;
        const timer = setInterval(() => {
            router.reload({ only: ['videoGenerations'], preserveScroll: true, preserveState: true });
        }, POLL_MS);
        return () => clearInterval(timer);
    }, [pending]);

    useEffect(() => {
        const fresh = generations.filter((g) => g.status === 'ready' && !seenReady.current.has(g.id));
        if (fresh.length) {
            fresh.forEach((g) => seenReady.current.add(g.id));
            setNewlyReady((prev) => [...prev, ...fresh]);
        }
    }, [generations]);

    const submit = (e) => {
        e.preventDefault();
        setProcessing(true);
        router.post(
            route('academy.modules.video-generations.store', module.id),
            { titulo, script, section_id: sectionId || null },
            {
                preserveScroll: true,
                onSuccess: () => { setTitulo(''); setScript(''); setSectionId(''); setErrors({}); },
                onError: (errs) => setErrors(errs),
                onFinish: () => setProcessing(false),
            }
        );
    };

    const retry = (g) => {
        router.post(route('academy.modules.video-generations.retry', [module.id, g.id]), {}, { preserveScroll: true });
    };

    // Uma versão nova parte do guião da anterior: corrige-se e pede-se outra vez.
    const reuse = (g) => {
        setTitulo(g.titulo);
        setScript(g.script || '');
        setSectionId(g.section_id ? String(g.section_id) : '');
    };

    const savedSections = sections.filter((s) => s.id);
    const tooLong = script.length > scriptMaxChars;

    return (
        <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6 mt-6" data-testid="mida-video-generator">
            <h3 className="font-semibold text-lg text-neutral-900">Gerar vídeo com a Mida</h3>
            <p className="text-sm text-neutral-600 mt-1 mb-4">
                Cole o guião de um vídeo (um capítulo). A Mida lê-o com a sua voz, com o texto no ecrã, e o vídeo entra
                neste módulo quando estiver pronto. Os vídeos saem com o selo «Rascunho» até a L&amp;F validar os guiões.
                Linhas começadas por <code>**Termo.**</code> mostram o termo em destaque; <code>{'{ECRÃ: pausa}'}</code> faz uma pausa de 5 segundos.
            </p>

            {!configured && (
                <div className="mb-4 rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                    O gerador de vídeos ainda não está ligado neste ambiente. Pode guardar o pedido: fica em espera e é
                    gerado quando o gerador for ligado.
                </div>
            )}

            {newlyReady.length > 0 && (
                <div className="mb-4 rounded-lg border border-green-200 bg-green-50 p-4 text-sm text-green-800" role="status">
                    {newlyReady.map((g) => <div key={g.id}>«{g.titulo}» (versão {g.version}) já está no módulo.</div>)}
                    <button type="button" className="mt-2 font-medium underline" onClick={() => router.reload({ preserveScroll: true })}>
                        Recarregar a página para o ver na lista de vídeos
                    </button>
                </div>
            )}

            <form onSubmit={submit} className="space-y-4">
                <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div className="sm:col-span-2">
                        <InputLabel htmlFor="mida_video_titulo" value="Título do vídeo *" />
                        <TextInput
                            id="mida_video_titulo"
                            value={titulo}
                            onChange={(e) => setTitulo(e.target.value)}
                            className="mt-1 block w-full"
                            placeholder="Ex.: ITA e ITP: exercícios e como vender"
                        />
                        <InputError message={errors.titulo} className="mt-2" />
                    </div>
                    <div>
                        <InputLabel htmlFor="mida_video_section" value="Secção" />
                        <select
                            id="mida_video_section"
                            value={sectionId}
                            onChange={(e) => setSectionId(e.target.value)}
                            className={cn(fieldClass(), "mt-1 w-full pr-10")}
                        >
                            <option value="">Sem secção</option>
                            {savedSections.map((s) => <option key={s.id} value={s.id}>{s.titulo || `Secção ${s.id}`}</option>)}
                        </select>
                        <InputError message={errors.section_id} className="mt-2" />
                    </div>
                </div>
                <div>
                    <InputLabel htmlFor="mida_video_script" value="Guião *" />
                    <textarea
                        id="mida_video_script"
                        value={script}
                        onChange={(e) => setScript(e.target.value)}
                        rows={12}
                        className={cn(fieldClass(), "mt-1 w-full font-mono text-sm")}
                        placeholder={'Olá! Neste vídeo vamos ver…\n\n**ITA.** A invalidez total e absoluta…'}
                    />
                    <div className={cn("text-xs mt-1", tooLong ? "text-red-600" : "text-neutral-600")}>
                        {script.length.toLocaleString('pt-PT')} / {scriptMaxChars.toLocaleString('pt-PT')} caracteres
                        {script.length > 0 && ` · cerca de ${Math.max(1, Math.round(script.length / 900))} min de vídeo`}
                    </div>
                    <InputError message={errors.script} className="mt-2" />
                </div>
                <div className="flex justify-end">
                    <PrimaryButton type="submit" disabled={processing || tooLong || !titulo.trim() || !script.trim()}>
                        {processing ? 'A pedir…' : 'Gerar vídeo'}
                    </PrimaryButton>
                </div>
            </form>

            {generations.length > 0 && (
                <div className="border-t border-neutral-100 mt-6 pt-4">
                    <h4 className="text-sm font-semibold text-neutral-900 mb-2">Pedidos</h4>
                    <ul className="divide-y divide-neutral-100">
                        {generations.map((g) => {
                            const st = STATUS[g.status] || STATUS.queued;
                            return (
                                <li key={g.id} className="py-3 flex flex-col sm:flex-row sm:items-start gap-2 sm:gap-4">
                                    <div className="flex-1 min-w-0">
                                        <div className="flex items-center gap-2 flex-wrap">
                                            <span className="font-medium text-neutral-900 break-words">{g.titulo}</span>
                                            <span className="text-xs text-neutral-600">v{g.version}</span>
                                            <span className={cn("text-xs font-medium rounded-full px-2 py-0.5", st.className)}>{st.label}</span>
                                            {g.status === 'ready' && g.duration ? <span className="text-xs text-neutral-600">{formatDuration(g.duration)}</span> : null}
                                        </div>
                                        <p className="text-xs text-neutral-600 mt-1 break-words">{g.script_excerpt}{g.script_excerpt && g.script_excerpt.length >= 160 ? '…' : ''}</p>
                                        {g.error && <p className="text-xs text-red-700 mt-1 break-words">{g.error}</p>}
                                        <p className="text-xs text-neutral-500 mt-1">
                                            {g.requested_by ? `${g.requested_by} · ` : ''}
                                            {g.created_at ? new Date(g.created_at).toLocaleString('pt-PT') : ''}
                                        </p>
                                    </div>
                                    <div className="flex gap-3 shrink-0 text-sm">
                                        {g.status === 'failed' && (
                                            <button type="button" className="font-medium text-primary hover:underline" onClick={() => retry(g)}>Tentar de novo</button>
                                        )}
                                        {!isPending(g) && (
                                            <button type="button" className="font-medium text-primary hover:underline" onClick={() => reuse(g)}>Nova versão</button>
                                        )}
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                </div>
            )}
        </div>
    );
}
