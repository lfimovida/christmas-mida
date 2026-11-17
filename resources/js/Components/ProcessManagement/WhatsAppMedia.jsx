// WhatsAppMedia.jsx — o ficheiro de uma mensagem da «Conversa WhatsApp»
// (LF-100371): a fotografia, o PDF ou a mensagem de voz que o cliente mandou,
// ou o que a gestora lhe enviou.
//
// O servidor decide o que cada pessoa pode ver (whatsappMediaPayload, com a regra
// dos documentos do processo) e este componente só desenha o que recebeu: com
// `hidden` não há nome nem endereço, só a indicação de que houve um ficheiro.
// O endereço é o da rota autenticada process.whatsapp.media, que volta a
// verificar tudo — esconder um link nunca substitui recusar a rota.
import React, { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import axios from 'axios';
import { FaPaperclip, FaSpinner } from 'react-icons/fa';
import { handleToast } from '@/Components/toast';
import { useHolderNouns } from "@/lib/holderNouns";

export const WHATSAPP_MEDIA_KIND_LABELS = {
    image: 'Imagem',
    document: 'Documento',
    audio: 'Mensagem de voz',
    video: 'Vídeo',
};

// Limites da Meta para o que a gestora envia: uma imagem até 5 MB, um PDF até
// 100 MB. O servidor volta a verificar (tipo pelos bytes, extensão, assinatura).
const MB = 1024 * 1024;
export const WHATSAPP_ATTACHMENT_RULES = {
    'application/pdf': { max: 100 * MB, label: 'PDF', maxLabel: '100 MB' },
    'image/jpeg': { max: 5 * MB, label: 'imagem', maxLabel: '5 MB' },
    'image/png': { max: 5 * MB, label: 'imagem', maxLabel: '5 MB' },
};
export const WHATSAPP_ATTACHMENT_ACCEPT = 'application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png';

/**
 * Porque é que este ficheiro não pode ser anexado, ou null. Só um aviso antes de
 * enviar — o servidor é o portão.
 */
export function whatsappAttachmentProblem(file) {
    if (!file) return null;
    const rule = WHATSAPP_ATTACHMENT_RULES[(file.type || '').toLowerCase()];
    if (!rule) return 'Só se pode anexar um PDF ou uma imagem (JPG ou PNG).';
    if (file.size > rule.max) {
        return rule.label === 'PDF'
            ? `O PDF excede ${rule.maxLabel}, o máximo que o WhatsApp aceita.`
            : `A imagem excede ${rule.maxLabel}, o máximo que o WhatsApp aceita.`;
    }
    return null;
}

/**
 * As categorias para onde um ficheiro da conversa pode ir. O Cartão de Cidadão
 * fica de fora: guarda-se por lados (frente/verso) e substitui o anterior, um
 * caminho que um ficheiro sem lado não pode seguir — o servidor recusa-o também.
 */
export function whatsappSaveCategoryOptions(categoryOptions = [], identityCategoryId = null) {
    return (categoryOptions || []).filter((c) => c && c.id !== identityCategoryId);
}

/**
 * A frase para mostrar quando o pedido de transcrição falha: a do servidor
 * (sempre em pt-PT) ou, sem resposta dele, uma genérica. Nunca um erro técnico.
 */
export function transcriptionErrorMessage(error) {
    const message = error?.response?.data?.message;
    return typeof message === 'string' && message !== ''
        ? message
        : 'Não foi possível transcrever agora. Tenta novamente.';
}

/**
 * LF-1465 — «Transcrever» numa nota de voz. A pedido: nada é transcrito até
 * alguém clicar, e o texto fica guardado (o servidor devolve-o ao 2.º clique
 * sem voltar a chamar o serviço). O botão só existe se o servidor mandou o
 * endereço; o texto guardado aparece sempre.
 */
export function VoiceTranscription({ transcribeUrl = null, transcriptionStatusUrl = null, transcriptionStatus = 'idle', transcriptionAttempt = null, transcriptionError = null, transcription = null, transcribedAt = null, noSpeech = false }) {
    const [text, setText] = useState(transcription);
    const [at, setAt] = useState(transcribedAt);
    const [empty, setEmpty] = useState(noSpeech);
    const [loading, setLoading] = useState(transcriptionStatus === 'pending');
    const [error, setError] = useState(transcriptionError);
    const [status, setStatus] = useState(transcriptionStatus);
    const requestRef = useRef({ version: 0, running: false, timer: null });

    const apply = (data, version) => {
        if (version !== requestRef.current.version) return;
        requestRef.current.running = data.status === 'pending';
        setLoading(data.status === 'pending');
        setStatus(data.status);
        setText(data.status === 'completed' ? data.transcription || null : null);
        setAt(data.status === 'completed' ? data.transcribed_at || null : null);
        setEmpty(data.status === 'completed' && !!data.no_speech);
        setError(data.status === 'failed' ? data.message || 'Não foi possível transcrever agora. Tenta novamente.' : null);
    };
    const fail = (e, version) => {
        if (version !== requestRef.current.version) return;
        requestRef.current.running = false;
        setLoading(false);
        setStatus('failed');
        setError(transcriptionErrorMessage(e));
    };
    const poll = async (version) => {
        if (!transcriptionStatusUrl || version !== requestRef.current.version) return;
        try {
            const { data } = await axios.get(transcriptionStatusUrl);
            if (version !== requestRef.current.version) return;
            apply(data, version);
            if (data.status === 'pending') {
                requestRef.current.timer = setTimeout(() => poll(version), 700);
            }
        } catch (e) {
            fail(e, version);
        }
    };

    useEffect(() => {
        const version = ++requestRef.current.version;
        requestRef.current.running = transcriptionStatus === 'pending';
        setText(transcription);
        setAt(transcribedAt);
        setEmpty(noSpeech);
        setError(transcriptionError);
        setStatus(transcriptionStatus);
        setLoading(transcriptionStatus === 'pending');
        if (transcriptionStatus === 'pending') poll(version); // Reload só consulta; nunca relança.
        return () => {
            requestRef.current.version++;
            requestRef.current.running = false;
            clearTimeout(requestRef.current.timer);
        };
    }, [transcribeUrl, transcriptionStatusUrl, transcription, transcribedAt, noSpeech, transcriptionStatus, transcriptionAttempt, transcriptionError]);

    const run = async () => {
        if (requestRef.current.running || !transcribeUrl) return;
        requestRef.current.running = true; // Antes do próximo render: double-click.
        const version = ++requestRef.current.version;
        clearTimeout(requestRef.current.timer);
        setLoading(true);
        setError(null);
        try {
            const { data } = await axios.post(transcribeUrl, empty || status === 'failed' ? { retry: true } : {});
            if (version !== requestRef.current.version) return;
            apply(data, version);
            if (data.status === 'pending') poll(version);
        } catch (e) {
            fail(e, version);
        }
    };

    if (text) {
        return (
            <div className="rounded-lg border border-neutral-200 bg-white px-2 py-1.5 text-xs" data-testid="whatsapp-transcription">
                <p className="mb-0.5 text-[11px] font-bold text-neutral-500">
                    Transcrição{at ? ` · ${at}` : ''}
                </p>
                <p className="whitespace-pre-wrap break-words text-neutral-800">{text}</p>
            </div>
        );
    }

    if (!transcribeUrl && status !== 'pending') return null;

    return (
        <div className="space-y-1">
            {empty && <p className="text-[11px] text-neutral-500" data-testid="whatsapp-no-speech">Sem fala detetada</p>}
            <button
                type="button"
                onClick={run}
                disabled={loading}
                className="text-[11px] font-bold text-primary underline underline-offset-2 hover:text-accent disabled:opacity-60 inline-flex items-center gap-1"
            >
                {loading ? (<><FaSpinner className="animate-spin" /> A transcrever…</>) : (empty || status === 'failed' ? 'Tentar de novo' : 'Transcrever')}
            </button>
            {error && <p role="alert" className="text-[11px] text-red-600">{error}</p>}
        </div>
    );
}

function SaveAsDocument({ proposalId, messageId, categoryOptions, holderOptions }) {
    const holderNouns = useHolderNouns();
    const [open, setOpen] = useState(false);
    const [categoryId, setCategoryId] = useState('');
    const [holderId, setHolderId] = useState(holderOptions[0]?.id ?? '');
    const [saving, setSaving] = useState(false);

    const category = categoryOptions.find((c) => String(c.id) === String(categoryId));
    const needsHolder = !!category?.is_per_holder;

    const save = () => {
        if (!category || saving) return;
        setSaving(true);
        router.post(
            route('process.whatsapp.media.save-document', { proposalId, messageId }),
            {
                funding_required_document_id: category.id,
                holder_id: needsHolder ? holderId : null,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setOpen(false);
                    // Same wording as the bubble: the category, plus the holder
                    // only when the process has two of them.
                    const holder = needsHolder && holderOptions.length > 1
                        ? holderOptions.find((h) => String(h.id) === String(holderId))
                        : null;
                    const where = [category.title, holder?.label].filter(Boolean).join(' · ');
                    handleToast({ message: `Guardado em «${where}»`, description: 'Fica como um documento carregado pela equipa, já validado.', type: 'success', overridesFlash: true });
                },
                onError: (errors) => handleToast({
                    message: 'Não foi possível guardar o documento',
                    description: Object.values(errors || {})[0] || 'Tenta novamente.',
                    type: 'error',
                }),
                onFinish: () => setSaving(false),
            }
        );
    };

    if (!open) {
        return (
            <button
                type="button"
                onClick={() => setOpen(true)}
                className="text-xs font-bold text-primary underline underline-offset-2 hover:text-accent"
            >
                Guardar como documento
            </button>
        );
    }

    return (
        <div className="mt-1 space-y-2 rounded-lg border border-neutral-100 bg-white p-2 text-xs">
            <label className="block font-bold text-neutral-700">
                Categoria
                <select
                    value={categoryId}
                    onChange={(e) => setCategoryId(e.target.value)}
                    className="mt-1 block w-full max-w-full rounded-lg border-neutral-200 text-xs"
                >
                    <option value="">Escolhe a categoria…</option>
                    {categoryOptions.map((c) => (
                        <option key={c.id} value={c.id}>{c.title}</option>
                    ))}
                </select>
            </label>
            {needsHolder && holderOptions.length > 0 && (
                <label className="block font-bold text-neutral-700">
                    {holderNouns.One}
                    <select
                        value={holderId}
                        onChange={(e) => setHolderId(e.target.value)}
                        className="mt-1 block w-full max-w-full rounded-lg border-neutral-200 text-xs"
                    >
                        {holderOptions.map((h) => (
                            <option key={h.id} value={h.id}>{h.label}</option>
                        ))}
                    </select>
                </label>
            )}
            <p className="text-xs text-neutral-600">
                Entra nos documentos do processo como carregado pela equipa, já validado. O Cartão de Cidadão não está na lista:
                descarrega o ficheiro e carrega-o em «Outros Documentos», indicando a frente ou o verso.
            </p>
            <div className="flex justify-end gap-2">
                <button type="button" onClick={() => setOpen(false)} disabled={saving} className="px-3 py-1 rounded-full bg-neutral-50 font-bold text-neutral-700">
                    Cancelar
                </button>
                <button
                    type="button"
                    onClick={save}
                    disabled={!category || saving || (needsHolder && !holderId)}
                    className="px-3 py-1 rounded-full bg-accent font-bold text-accent-foreground disabled:opacity-50 inline-flex items-center gap-1"
                >
                    {saving ? (<><FaSpinner className="animate-spin" /> A guardar…</>) : 'Guardar'}
                </button>
            </div>
        </div>
    );
}

export default function WhatsAppMedia({ media, messageId, proposalId, categoryOptions = [], holderOptions = [] }) {
    if (!media) return null;
    const kindLabel = WHATSAPP_MEDIA_KIND_LABELS[media.kind] || 'Ficheiro';

    if (media.hidden) {
        return (
            <p className="text-xs text-neutral-600 italic flex items-center gap-1">
                <FaPaperclip /> {kindLabel} · o ficheiro só abre para quem vê os documentos do processo.
            </p>
        );
    }

    if (media.status === 'purged') {
        return (
            <p className="text-xs text-neutral-600 italic flex items-center gap-1">
                <FaPaperclip /> {kindLabel} · ficheiro apagado (RGPD).
            </p>
        );
    }

    // pending / failed / refused: o texto da mensagem já diz o que se passa
    // («a guardar…», o marcador de sempre, ou o motivo da recusa).
    if (media.status !== 'stored' || !media.url) return null;

    const isImage = (media.mime || '').startsWith('image/');
    const isAudio = media.kind === 'audio';
    // A video plays in the bubble too, like the voice note: without a player
    // the only way to watch it was downloading it (validação do #434).
    const isVideo = media.kind === 'video';

    return (
        <div className="mt-1 space-y-1">
            {isImage && (
                <a href={media.url} target="_blank" rel="noopener noreferrer" className="block">
                    <img
                        src={media.url}
                        alt={media.name || kindLabel}
                        loading="lazy"
                        className="max-h-48 max-w-full rounded-lg border border-neutral-100 object-contain bg-white"
                    />
                </a>
            )}
            {isAudio && (
                <audio controls preload="none" src={media.url} className="w-full max-w-xs">
                    O teu browser não reproduz este áudio — usa «Descarregar».
                </audio>
            )}
            {isAudio && (
                <VoiceTranscription
                    transcribeUrl={media.transcribe_url}
                    transcriptionStatusUrl={media.transcription_status_url}
                    transcriptionStatus={media.transcription_status}
                    transcriptionAttempt={media.transcription_attempt}
                    transcriptionError={media.transcription_error}
                    transcription={media.transcription}
                    transcribedAt={media.transcribed_at_formatted}
                    noSpeech={!!media.transcription_no_speech}
                />
            )}
            {isVideo && (
                <video
                    controls
                    preload="metadata"
                    src={media.url}
                    className="max-h-64 max-w-full rounded-lg border border-neutral-100 bg-black"
                >
                    O teu browser não reproduz este vídeo — usa «Descarregar».
                </video>
            )}
            <p className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs text-neutral-800">
                {/* Clip and name travel together, and a long name wraps between
                    words — on a phone the clip sat alone on a line and the name
                    broke mid-word (validação do #434). */}
                <span className="inline-flex min-w-0 max-w-full items-start gap-1">
                    <FaPaperclip className="mt-0.5 shrink-0 text-neutral-600" />
                    <a href={media.url} target="_blank" rel="noopener noreferrer" className="min-w-0 font-semibold underline underline-offset-2 [overflow-wrap:anywhere]">
                        {media.name || kindLabel}
                    </a>
                </span>
                {media.size_label && <span className="text-neutral-600">{media.size_label}</span>}
                {media.download_url && (
                    <a href={media.download_url} className="text-neutral-600 underline underline-offset-2">Descarregar</a>
                )}
            </p>
            {media.saved_document_id ? (
                <p className="text-xs font-semibold text-emerald-700">
                    {media.saved_document_label
                        ? `Guardado em «${media.saved_document_label}» nos documentos do processo.`
                        : 'Guardado nos documentos do processo.'}
                </p>
            ) : media.can_save && categoryOptions.length > 0 ? (
                <SaveAsDocument
                    proposalId={proposalId}
                    messageId={messageId}
                    categoryOptions={categoryOptions}
                    holderOptions={holderOptions}
                />
            ) : null}
        </div>
    );
}
