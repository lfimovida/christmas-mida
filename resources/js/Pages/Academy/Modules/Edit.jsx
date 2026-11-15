import React from 'react';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, useForm, router } from '@inertiajs/react';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import { fieldClass } from "@/lib/fieldStyles";
import { cn } from "@/lib/utils";
import MidaVideoGenerator from '@/Components/Academy/MidaVideoGenerator';

// Débito aproximado do ficheiro (Mbit/s) a partir do tamanho e da duração. Um
// vídeo de formação a 10 Mbit/s (o "Tomar 2_1.mp4" de teste: 101 MB para 82 s)
// enche o buffer devagar em ligações normais e o formando vê a roda a rodar
// (08/09). Acima de BITRATE_WARN_MBPS avisa-se o staff — não se bloqueia.
const BITRATE_WARN_MBPS = 5;
const bitrateMbps = (bytes, seconds) => {
    const b = Number(bytes);
    const s = Number(seconds);
    if (!b || !s || s <= 0) return null;
    return (b * 8) / s / 1e6;
};
const bitrateWarning = (bytes, seconds) => {
    const mbps = bitrateMbps(bytes, seconds);
    if (mbps == null || mbps <= BITRATE_WARN_MBPS) return null;
    return `Este vídeo tem cerca de ${mbps.toFixed(0)} Mbit/s (${(Number(bytes) / 1024 / 1024).toFixed(0)} MB para ${Math.round(Number(seconds))} s). `
        + 'Vai carregar devagar em ligações normais e o formando vê o vídeo a parar. '
        + 'Recomenda-se exportar em H.264 (MP4) a 1080p com 3–4 Mbit/s antes de carregar.';
};

export default function Edit({ auth, module, maxUploadMb = 2048, uploadTooLarge = false, videoGenerationEnabled = false, videoGenerations = [], videoGeneratorConfigured = false, scriptMaxChars = 30000 }) {
    // Secções (LF-271): cada uma tem uma `key` estável usada pelos vídeos para
    // se lhe referirem antes de existir no servidor. Existentes: `s-<id>`.
    const initialSections = (module.sections || [])
        .slice()
        .sort((a, b) => (a.ordem ?? 0) - (b.ordem ?? 0))
        .map((s) => ({ id: s.id, key: `s-${s.id}`, titulo: s.titulo || '' }));

    const sectionKeyForVideo = (video) => {
        if (!video.section_id) return '';
        const match = initialSections.find((s) => s.id === video.section_id);
        return match ? match.key : '';
    };

    const { data, setData, processing, errors, progress } = useForm({
        nome: module.nome || '',
        tipo: module.tipo || 'consultor',
        descricao: module.descricao || '',
        ordem: module.ordem || 0,
        is_active: module.is_active ?? true,
        sections: initialSections,
        // Existing videos carry an id + current file metadata; new ones carry a file.
        videos: (module.videos || []).map((video) => ({
            id: video.id,
            titulo: video.titulo || '',
            section_key: sectionKeyForVideo(video),
            file: null,
            // Duração autoritativa (segundos) — decide o "visto até ao fim" do
            // no-skip no servidor (LF-271). Confirmada/editada pelo staff.
            duration: video.duration != null ? String(video.duration) : '',
            existingName: video.original_name || video.titulo || 'Vídeo',
            existingSize: video.size || null,
            url: video.url || null,
        })),
    });

    const newSectionKey = () => `new-s-${Date.now()}-${Math.floor(Math.random() * 1000)}`;
    const addSection = () => setData('sections', [...data.sections, { id: null, key: newSectionKey(), titulo: '' }]);
    const updateSection = (index, value) =>
        setData('sections', data.sections.map((s, i) => (i === index ? { ...s, titulo: value } : s)));
    const removeSection = (index) => {
        const removed = data.sections[index];
        setData('sections', data.sections.filter((_, i) => i !== index));
        // Vídeos que apontavam para a secção removida ficam sem secção.
        setData('videos', data.videos.map((v) => (v.section_key === removed.key ? { ...v, section_key: '' } : v)));
    };

    // Effective per-video limit (config bounded by PHP) shared by the
    // controller — reject oversized files locally instead of uploading them
    // just to be refused by the server (LF-100061).
    const maxUploadBytes = maxUploadMb * 1024 * 1024;

    const addVideo = () => setData('videos', [...data.videos, { id: null, titulo: '', section_key: '', file: null, duration: '' }]);

    const updateVideo = (index, field, value) => {
        const videos = data.videos.map((video, i) =>
            i === index ? { ...video, [field]: value } : video
        );
        setData('videos', videos);
    };

    // Lê a duração (segundos) dos metadados do ficheiro escolhido para PRÉ-PREENCHER
    // o campo (o staff confirma). É esta duração, no servidor, que decide o
    // "visto até ao fim" do no-skip (LF-271).
    const probeDuration = (index, file) => {
        try {
            const url = URL.createObjectURL(file);
            const probe = document.createElement('video');
            probe.preload = 'metadata';
            probe.onloadedmetadata = () => {
                const secs = isFinite(probe.duration) ? Math.round(probe.duration) : null;
                URL.revokeObjectURL(url);
                if (secs && secs > 0) {
                    setData((prev) => ({
                        ...prev,
                        videos: prev.videos.map((v, i) => (i === index ? { ...v, duration: String(secs) } : v)),
                    }));
                }
            };
            probe.onerror = () => URL.revokeObjectURL(url);
            probe.src = url;
        } catch (_) {
            // Sem metadados → o staff introduz a duração manualmente.
        }
    };

    const handleFileChange = (index, e) => {
        const file = e.target.files[0] || null;

        if (file && file.size > maxUploadBytes) {
            e.target.value = '';
            const videos = data.videos.map((video, i) =>
                i === index
                    ? {
                          ...video,
                          file: null,
                          fileError: `O ficheiro "${file.name}" tem ${(file.size / 1024 / 1024).toFixed(0)} MB e excede o limite de ${maxUploadMb} MB.`,
                      }
                    : video
            );
            setData('videos', videos);
            return;
        }

        const videos = data.videos.map((video, i) =>
            i === index ? { ...video, file, fileError: null } : video
        );
        setData('videos', videos);
        if (file) {
            probeDuration(index, file);
        }
    };

    const removeVideo = (index) => {
        setData('videos', data.videos.filter((_, i) => i !== index));
    };

    const handleSubmit = (e) => {
        e.preventDefault();

        // Defensive: never ship a file we already know is over the limit.
        if (data.videos.some((video) => video.file && video.file.size > maxUploadBytes)) {
            return;
        }

        const formData = new FormData();
        formData.append('_method', 'patch');
        formData.append('nome', data.nome || '');
        formData.append('tipo', data.tipo || '');
        formData.append('descricao', data.descricao || '');
        formData.append('ordem', data.ordem ?? 0);
        formData.append('is_active', data.is_active ? '1' : '0');
        // LF-100445 — os vídeos que esta página conhecia ao abrir: o servidor só
        // apaga destes. Um vídeo que a Mida gerou entretanto não se perde.
        formData.append('loaded_video_ids', (module.videos || []).map((v) => v.id).join(','));

        data.sections.forEach((section, index) => {
            if (section.id) {
                formData.append(`sections[${index}][id]`, section.id);
            }
            formData.append(`sections[${index}][key]`, section.key);
            formData.append(`sections[${index}][titulo]`, section.titulo || '');
        });

        data.videos.forEach((video, index) => {
            if (video.id) {
                formData.append(`videos[${index}][id]`, video.id);
            }
            formData.append(`videos[${index}][titulo]`, video.titulo || '');
            if (video.section_key) {
                formData.append(`videos[${index}][section_key]`, video.section_key);
            }
            if (video.duration !== undefined && video.duration !== null && video.duration !== '') {
                formData.append(`videos[${index}][duration]`, video.duration);
            }
            if (video.file) {
                formData.append(`videos[${index}][file]`, video.file);
            }
        });

        router.post(route('academy.modules.update', module.id), formData, {
            forceFormData: true,
        });
    };

    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Editar Módulo" />

            <div className="py-6 sm:py-12">
                <div className="max-w-2xl mx-auto px-4 sm:px-6 lg:px-8">
                    {/* Page Header */}
                    <div className="flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 mb-6">
                        <h2 className="font-semibold text-2xl text-neutral-900 leading-tight">Editar Módulo</h2>
                        <SecondaryButton href={route('academy.modules.index')}>Voltar</SecondaryButton>
                    </div>

                    {uploadTooLarge && (
                        <div className="mb-4 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700">
                            O ficheiro é demasiado grande para este ambiente (limite atual: {maxUploadMb} MB).
                            Reduza o tamanho do vídeo e tente novamente.
                        </div>
                    )}

                    <div className="bg-white overflow-hidden shadow-sm sm:rounded-lg p-6">
                        <form onSubmit={handleSubmit} className="space-y-6">
                            <div>
                                <InputLabel htmlFor="nome" value="Nome *" />
                                <TextInput
                                    id="nome"
                                    value={data.nome}
                                    onChange={(e) => setData('nome', e.target.value)}
                                    className="mt-1 block w-full"
                                    required
                                />
                                <InputError message={errors.nome} className="mt-2" />
                            </div>

                            <div>
                                <InputLabel htmlFor="tipo" value="Tipo *" />
                                <select
                                    id="tipo"
                                    value={data.tipo}
                                    onChange={(e) => setData('tipo', e.target.value)}
                                    className={cn(fieldClass(), "pr-10 mt-1 w-full")}
                                    required
                                >
                                    <option value="consultor">Consultor</option>
                                    <option value="diretor_equipa">Diretor de Equipa</option>
                                    <option value="diretor_distrito">Diretor Distrito</option>
                                </select>
                                <InputError message={errors.tipo} className="mt-2" />
                            </div>

                            <div>
                                <InputLabel htmlFor="descricao" value="Descrição" />
                                <textarea
                                    id="descricao"
                                    value={data.descricao}
                                    onChange={(e) => setData('descricao', e.target.value)}
                                    className={cn(fieldClass({ multiline: true }), "mt-1 w-full")}
                                    rows={3}
                                />
                                <InputError message={errors.descricao} className="mt-2" />
                            </div>

                            <div>
                                <InputLabel htmlFor="ordem" value="Ordem *" />
                                <TextInput
                                    id="ordem"
                                    type="number"
                                    value={data.ordem}
                                    onChange={(e) => setData('ordem', parseInt(e.target.value) || 0)}
                                    className="mt-1 block w-full"
                                    min="0"
                                    required
                                />
                                <InputError message={errors.ordem} className="mt-2" />
                            </div>

                            <div className="flex items-center">
                                <input
                                    type="checkbox"
                                    id="is_active"
                                    checked={data.is_active}
                                    onChange={(e) => setData('is_active', e.target.checked)}
                                    className="rounded-none border-neutral-200 text-primary focus:ring-primary"
                                />
                                <label htmlFor="is_active" className="ml-2 text-sm text-neutral-800">
                                    Ativo (desmarcado = arquivado)
                                </label>
                            </div>

                            {/* Secções (LF-271) */}
                            <div className="border-t border-neutral-100 pt-6">
                                <div className="flex items-center justify-between mb-3">
                                    <InputLabel value="Secções" />
                                    <button
                                        type="button"
                                        onClick={addSection}
                                        className="text-sm font-medium text-primary hover:underline"
                                    >
                                        + Adicionar secção
                                    </button>
                                </div>
                                <p className="text-xs text-neutral-600 mb-3">
                                    Organiza os vídeos em secções ordenadas. A ordem das secções (e dos vídeos dentro
                                    de cada uma) define a sequência que o formando tem de seguir.
                                </p>
                                {data.sections.length === 0 ? (
                                    <p className="text-sm text-neutral-600">Nenhuma secção. Os vídeos aparecem numa secção "Geral".</p>
                                ) : (
                                    <div className="space-y-2">
                                        {data.sections.map((section, index) => (
                                            <div key={section.key} className="flex items-center gap-2">
                                                <span className="text-sm text-neutral-600 w-6 shrink-0">{index + 1}.</span>
                                                <TextInput
                                                    value={section.titulo}
                                                    onChange={(e) => updateSection(index, e.target.value)}
                                                    className="flex-1"
                                                    placeholder="Nome da secção"
                                                />
                                                <button
                                                    type="button"
                                                    onClick={() => removeSection(index)}
                                                    className="text-sm font-medium text-red-600 hover:underline shrink-0"
                                                >
                                                    Remover
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>

                            {/* Vídeos */}
                            <div className="border-t border-neutral-100 pt-6">
                                <div className="flex items-center justify-between mb-3">
                                    <InputLabel value="Vídeos" />
                                    <button
                                        type="button"
                                        onClick={addVideo}
                                        className="text-sm font-medium text-primary hover:underline"
                                    >
                                        + Adicionar vídeo
                                    </button>
                                </div>

                                {data.videos.length === 0 ? (
                                    <p className="text-sm text-neutral-600">Nenhum vídeo adicionado.</p>
                                ) : (
                                    <div className="space-y-4">
                                        {data.videos.map((video, index) => (
                                            <div key={video.id ?? `new-${index}`} className="rounded-lg border border-neutral-100 p-4">
                                                <div className="flex items-center justify-between mb-2">
                                                    <span className="text-sm font-medium text-neutral-800">Vídeo {index + 1}</span>
                                                    <button
                                                        type="button"
                                                        onClick={() => removeVideo(index)}
                                                        className="text-sm font-medium text-red-600 hover:underline"
                                                    >
                                                        Remover
                                                    </button>
                                                </div>
                                                <div className="space-y-3">
                                                    <div>
                                                        <InputLabel htmlFor={`video_titulo_${index}`} value="Título" />
                                                        <TextInput
                                                            id={`video_titulo_${index}`}
                                                            value={video.titulo}
                                                            onChange={(e) => updateVideo(index, 'titulo', e.target.value)}
                                                            className="mt-1 block w-full"
                                                            placeholder="Ex: Introdução ao módulo"
                                                        />
                                                        <InputError message={errors[`videos.${index}.titulo`]} className="mt-2" />
                                                    </div>

                                                    <div>
                                                        <InputLabel htmlFor={`video_section_${index}`} value="Secção" />
                                                        <select
                                                            id={`video_section_${index}`}
                                                            value={video.section_key || ''}
                                                            onChange={(e) => updateVideo(index, 'section_key', e.target.value)}
                                                            className={cn(fieldClass(), "pr-10 mt-1 w-full")}
                                                        >
                                                            <option value="">— Sem secção (Geral) —</option>
                                                            {data.sections.map((s, si) => (
                                                                <option key={s.key} value={s.key}>
                                                                    {s.titulo || `Secção ${si + 1}`}
                                                                </option>
                                                            ))}
                                                        </select>
                                                    </div>

                                                    <div>
                                                        <InputLabel htmlFor={`video_duration_${index}`} value="Duração (segundos) *" />
                                                        <TextInput
                                                            id={`video_duration_${index}`}
                                                            type="number"
                                                            min="1"
                                                            value={video.duration ?? ''}
                                                            onChange={(e) => updateVideo(index, 'duration', e.target.value)}
                                                            className="mt-1 block w-full"
                                                            placeholder="Ex: 320"
                                                        />
                                                        <p className="mt-1 text-xs text-neutral-600">
                                                            É esta duração que impede o formando de saltar o vídeo. Confirma o valor.
                                                        </p>
                                                        <InputError message={errors[`videos.${index}.duration`]} className="mt-2" />
                                                    </div>

                                                    {video.id ? (
                                                        <div>
                                                            <div className="text-sm text-neutral-700 mb-2">
                                                                <span className="font-medium">Ficheiro atual: </span>
                                                                {video.existingName}
                                                                {video.existingSize ? ` — ${(video.existingSize / 1024 / 1024).toFixed(0)} MB` : ''}
                                                            </div>
                                                            {bitrateWarning(video.existingSize, video.duration) && (
                                                                <p className="mb-2 text-xs text-amber-700 bg-amber-50 rounded-lg px-2 py-1">
                                                                    {bitrateWarning(video.existingSize, video.duration)}
                                                                </p>
                                                            )}
                                                            {video.url && (
                                                                <video
                                                                    controls
                                                                    preload="metadata"
                                                                    src={video.url}
                                                                    className="w-full max-h-72 rounded-lg border border-neutral-100 bg-black"
                                                                >
                                                                    O seu navegador não suporta a reprodução de vídeo.{' '}
                                                                    <a href={video.url} target="_blank" rel="noreferrer" className="text-primary underline">
                                                                        Abrir vídeo
                                                                    </a>
                                                                </video>
                                                            )}
                                                        </div>
                                                    ) : (
                                                        <div>
                                                            <InputLabel htmlFor={`video_file_${index}`} value="Ficheiro de vídeo *" />
                                                            <input
                                                                id={`video_file_${index}`}
                                                                type="file"
                                                                accept="video/*"
                                                                onChange={(e) => handleFileChange(index, e)}
                                                                className="mt-1 block w-full text-sm text-neutral-700 file:mr-4 file:py-2 file:px-4 file:rounded-full file:border-0 file:text-sm file:font-medium file:bg-neutral-50 file:text-neutral-800 hover:file:bg-neutral-100"
                                                            />
                                                            <p className="mt-1 text-xs text-neutral-600">
                                                                Tamanho máximo por vídeo: {maxUploadMb} MB
                                                            </p>
                                                            {video.file && (
                                                                <p className="mt-1 text-xs text-neutral-600">
                                                                    {video.file.name} — {(video.file.size / 1024 / 1024).toFixed(1)} MB
                                                                </p>
                                                            )}
                                                            {video.file && bitrateWarning(video.file.size, video.duration) && (
                                                                <p className="mt-1 text-xs text-amber-700 bg-amber-50 rounded-lg px-2 py-1">
                                                                    {bitrateWarning(video.file.size, video.duration)}
                                                                </p>
                                                            )}
                                                            <InputError message={video.fileError || errors[`videos.${index}.file`]} className="mt-2" />
                                                        </div>
                                                    )}
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                )}

                                {progress && (
                                    <div className="mt-4 bg-neutral-100 rounded-full h-2">
                                        <div
                                            className="bg-primary h-2 rounded-full transition-all"
                                            style={{ width: `${progress.percentage}%` }}
                                        />
                                    </div>
                                )}
                            </div>

                            <div className="flex flex-col sm:flex-row justify-end gap-2 sm:gap-4 pt-4">
                                <Link href={route('academy.modules.index')}>
                                    <SecondaryButton type="button" className="w-full sm:w-auto">Cancelar</SecondaryButton>
                                </Link>
                                <PrimaryButton type="submit" disabled={processing} className="w-full sm:w-auto">
                                    {processing ? 'A atualizar...' : 'Atualizar Módulo'}
                                </PrimaryButton>
                            </div>
                        </form>
                    </div>

                    {videoGenerationEnabled && (
                        <MidaVideoGenerator
                            module={module}
                            sections={initialSections}
                            generations={videoGenerations}
                            configured={videoGeneratorConfigured}
                            scriptMaxChars={scriptMaxChars}
                        />
                    )}
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
