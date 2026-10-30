import { useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { DndContext, KeyboardSensor, PointerSensor, closestCenter, useSensor, useSensors } from "@dnd-kit/core";
import { SortableContext, arrayMove, sortableKeyboardCoordinates, useSortable, verticalListSortingStrategy } from "@dnd-kit/sortable";
import { CSS } from "@dnd-kit/utilities";
import { FaArrowLeft, FaArrowRight, FaEye, FaEyeSlash, FaGripVertical, FaPen, FaPlus, FaSpinner, FaTrash, FaVrCardboard } from "react-icons/fa";
import { handleToast, toastFlash } from "@/Components/toast";
import { Button } from "@/Components/ui/button";
import PanoramaViewer from "@/Components/VirtualTours/PanoramaViewer";
import { moveItem } from "@/lib/virtualTours";

const toastErrors = (errors, fallback) =>
    handleToast({ message: Object.values(errors || {})[0] || fallback, type: "error" });

const inputClass = "w-full px-4 py-2 bg-neutral-50 rounded-2xl text-sm text-neutral-800 placeholder-neutral-400 border-0 focus:ring-2 focus:ring-accent";

const opts = (fallback, extra = {}) => ({
    preserveScroll: true,
    onSuccess: (page) => toastFlash(page, fallback),
    onError: (e) => toastErrors(e, "Não foi possível guardar."),
    ...extra,
});

/**
 * «Visitas Virtuais» no cartão de Marketing do Imóvel (LF-1554).
 *
 * Várias visitas por casa, com nome e ordem (arrastar), tipo (panorama 360°
 * carregado ou link Kuula/Matterport/CloudPano; o 3D da LF-1555 aparece como
 * «Brevemente»), capa e publicada/oculta. Uma visita nasce oculta. As
 * permissões e o portão são os das fotografias deste cartão: `canWrite`
 * escreve, `canManage` também tira do ar (ocultar, remover) com o portão
 * fechado.
 */
export default function VirtualToursSection({ process, tours = [], hosts = [], canManage, canWrite, ask }) {
    const [creating, setCreating] = useState(false);
    const [order, setOrder] = useState(tours.map((t) => t.id));
    const [openId, setOpenId] = useState(null);

    useEffect(() => setOrder(tours.map((t) => t.id)), [tours.map((t) => t.id).join(",")]);

    const sensors = useSensors(
        useSensor(PointerSensor, { activationConstraint: { distance: 6 } }),
        useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates })
    );

    const byId = Object.fromEntries(tours.map((t) => [t.id, t]));
    const ordered = order.map((id) => byId[id]).filter(Boolean);

    const onDragEnd = ({ active, over }) => {
        if (!over || active.id === over.id) return;
        const next = arrayMove(order, order.indexOf(active.id), order.indexOf(over.id));
        setOrder(next);
        router.patch(route("real-estate.process.reorder-virtual-tours", { id: process.id }), { ids: next }, opts("Ordem das visitas guardada.", {
            onError: (e) => { setOrder(tours.map((t) => t.id)); toastErrors(e, "Não foi possível guardar a ordem."); },
        }));
    };

    return (
        <section>
            <div className="flex flex-wrap items-center justify-between gap-2 mb-3">
                <div className="min-w-0">
                    <h4 className="font-bold text-black text-sm">Visitas Virtuais <span className="text-neutral-600 font-normal">({tours.length})</span></h4>
                    <p className="text-xs text-neutral-600 mt-1">
                        Panoramas 360° (uma imagem por divisão) ou links de {hosts.join(", ")}. Só as visitas publicadas aparecem na página pública, e só enquanto o imóvel estiver anunciado.
                    </p>
                </div>
                {canWrite && !creating && (
                    <button type="button" onClick={() => setCreating(true)} className="text-xs font-bold text-accent-foreground px-4 py-1.5 rounded-full bg-accent hover:bg-accent-hover inline-flex items-center gap-2">
                        <FaPlus className="w-3 h-3" /> Nova visita
                    </button>
                )}
            </div>

            {creating && <NewTourForm process={process} hosts={hosts} onDone={() => setCreating(false)} />}

            {ordered.length === 0 ? (
                !creating && <p className="text-sm text-neutral-600">Ainda não há visitas virtuais deste imóvel.</p>
            ) : (
                <DndContext sensors={sensors} collisionDetection={closestCenter} onDragEnd={onDragEnd}>
                    <SortableContext items={order} strategy={verticalListSortingStrategy}>
                        <ul className="space-y-2">
                            {ordered.map((tour) => (
                                <TourRow
                                    key={tour.id}
                                    process={process}
                                    tour={tour}
                                    canManage={canManage}
                                    canWrite={canWrite}
                                    ask={ask}
                                    open={openId === tour.id}
                                    onToggle={() => setOpenId((v) => (v === tour.id ? null : tour.id))}
                                />
                            ))}
                        </ul>
                    </SortableContext>
                </DndContext>
            )}
        </section>
    );
}

function NewTourForm({ process, hosts, onDone }) {
    const [name, setName] = useState("");
    const [type, setType] = useState("panorama");
    const [url, setUrl] = useState("");
    const [cover, setCover] = useState(null);
    const [saving, setSaving] = useState(false);

    const submit = (e) => {
        e.preventDefault();
        setSaving(true);
        router.post(
            route("real-estate.process.store-virtual-tour", { id: process.id }),
            { name, type, external_url: type === "external" ? url : "", ...(cover ? { cover } : {}) },
            opts("Visita virtual criada.", { forceFormData: true, onSuccess: (page) => { toastFlash(page, "Visita virtual criada."); onDone(); }, onFinish: () => setSaving(false) })
        );
    };

    return (
        <form onSubmit={submit} className="border border-neutral-100 rounded-2xl p-4 mb-3 space-y-3">
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <label className="text-xs font-bold text-neutral-700 space-y-1">
                    <span>Nome da visita</span>
                    <input value={name} onChange={(e) => setName(e.target.value)} maxLength={120} required placeholder="Ex.: Interior, Jardim, Vista de drone" className={inputClass} />
                </label>
                <label className="text-xs font-bold text-neutral-700 space-y-1">
                    <span>Tipo</span>
                    <select value={type} onChange={(e) => setType(e.target.value)} className={inputClass}>
                        <option value="panorama">Panorama 360° (carregar imagens)</option>
                        <option value="external">Link externo ({hosts.join(", ")})</option>
                        <option value="model_3d" disabled>Modelo 3D (brevemente)</option>
                    </select>
                </label>
            </div>
            {type === "external" && (
                <label className="block text-xs font-bold text-neutral-700 space-y-1">
                    <span>Link da visita</span>
                    <input type="url" value={url} onChange={(e) => setUrl(e.target.value)} required placeholder="https://kuula.co/share/…" className={inputClass} />
                </label>
            )}
            <label className="block text-xs font-bold text-neutral-700 space-y-1">
                <span>Imagem de capa (opcional)</span>
                <input type="file" accept=".jpg,.jpeg,.png,.webp" onChange={(e) => setCover(e.target.files?.[0] || null)} className="block text-xs" />
            </label>
            <div className="flex gap-3 justify-end">
                <Button variant="dark" type="button" onClick={onDone}>Cancelar</Button>
                <Button variant="primary" type="submit" disabled={saving || !name.trim()}>{saving ? "A criar…" : "Criar visita"}</Button>
            </div>
        </form>
    );
}

function TourRow({ process, tour, canManage, canWrite, ask, open, onToggle }) {
    const { attributes, listeners, setNodeRef, transform, transition, isDragging } = useSortable({ id: tour.id, disabled: !canWrite });
    const style = { transform: CSS.Transform.toString(transform), transition, zIndex: isDragging ? 10 : undefined };

    const togglePublished = () => {
        router.patch(
            route("real-estate.process.publish-virtual-tour", { id: process.id, tourId: tour.id }),
            { is_published: !tour.is_published },
            opts(tour.is_published ? "Visita ocultada." : "Visita publicada.")
        );
    };

    const remove = async () => {
        if (!(await ask({ title: `Remover a visita «${tour.name}»?`, message: "As imagens 360° desta visita são apagadas.", confirmLabel: "Remover", tone: "danger" }))) return;
        router.delete(route("real-estate.process.delete-virtual-tour", { id: process.id, tourId: tour.id }), opts("Visita virtual removida."));
    };

    const sceneCount = tour.scenes?.length || 0;

    return (
        <li ref={setNodeRef} style={style} className={`border border-neutral-100 rounded-2xl bg-white ${isDragging ? "shadow-lg" : ""}`}>
            <div className="flex flex-wrap items-center gap-3 px-3 py-2.5">
                {canWrite && (
                    <button type="button" {...attributes} {...listeners} className="text-neutral-400 hover:text-neutral-700 cursor-grab touch-none p-1" title="Arrastar para mudar a ordem" aria-label={`Mudar a ordem de ${tour.name}`}>
                        <FaGripVertical className="w-3.5 h-3.5" />
                    </button>
                )}
                {tour.cover_url ? (
                    <img src={tour.cover_url} alt="" className="h-10 w-20 object-cover rounded-xl flex-shrink-0" />
                ) : (
                    <span className="h-10 w-20 rounded-xl bg-neutral-50 flex items-center justify-center flex-shrink-0 text-neutral-400"><FaVrCardboard /></span>
                )}
                <div className="min-w-0 flex-1">
                    <p className="text-sm font-bold text-black break-words">{tour.name}</p>
                    <p className="text-xs text-neutral-600">
                        {tour.type_label}
                        {tour.type === "panorama" && ` · ${sceneCount} ${sceneCount === 1 ? "divisão" : "divisões"}`}
                        {" · "}
                        {tour.is_published
                            ? <span className="font-bold text-amber-700">Publicada</span>
                            : <span className="font-bold text-neutral-700">Oculta</span>}
                        {!tour.has_content && <span className="text-amber-800"> · sem conteúdo para mostrar</span>}
                    </p>
                </div>
                <div className="flex items-center gap-2 flex-shrink-0">
                    {canManage && (tour.is_published || canWrite) && (
                        <button type="button" onClick={togglePublished} className="text-xs font-bold text-primary border border-primary px-3 py-1 rounded-full hover:bg-primary hover:text-white inline-flex items-center gap-1.5">
                            {tour.is_published ? <><FaEyeSlash className="w-3 h-3" />Ocultar</> : <><FaEye className="w-3 h-3" />Publicar</>}
                        </button>
                    )}
                    <button type="button" onClick={onToggle} className="text-neutral-600 hover:text-primary p-1" title={open ? "Fechar" : "Abrir"} aria-expanded={open}>
                        <FaPen className="w-3.5 h-3.5" />
                    </button>
                    {canManage && (
                        <button type="button" onClick={remove} className="text-neutral-600 hover:text-red-600 p-1" title="Remover visita">
                            <FaTrash className="w-3.5 h-3.5" />
                        </button>
                    )}
                </div>
            </div>
            {open && <TourEditor process={process} tour={tour} canManage={canManage} canWrite={canWrite} ask={ask} />}
        </li>
    );
}

function TourEditor({ process, tour, canManage, canWrite, ask }) {
    const [name, setName] = useState(tour.name);
    const [url, setUrl] = useState(tour.external_url || "");
    const [cover, setCover] = useState(null);
    const [saving, setSaving] = useState(false);
    const [uploading, setUploading] = useState(false);
    const [preview, setPreview] = useState(false);
    const filesRef = useRef(null);
    const scenes = tour.scenes || [];

    useEffect(() => { setName(tour.name); setUrl(tour.external_url || ""); }, [tour.name, tour.external_url]);

    const save = (extra = {}) => {
        setSaving(true);
        router.post(
            route("real-estate.process.update-virtual-tour", { id: process.id, tourId: tour.id }),
            { name, external_url: tour.type === "external" ? url : "", ...(cover ? { cover } : {}), ...extra },
            opts("Visita virtual guardada.", { forceFormData: true, onFinish: () => { setSaving(false); setCover(null); } })
        );
    };

    const upload = (files) => {
        if (!files || files.length === 0) return;
        setUploading(true);
        router.post(
            route("real-estate.process.upload-virtual-tour-scenes", { id: process.id, tourId: tour.id }),
            { panoramas: Array.from(files) },
            opts("Imagens 360° adicionadas.", {
                forceFormData: true,
                onError: (e) => toastErrors(e, "Não foi possível carregar as imagens 360°."),
                onFinish: () => { setUploading(false); if (filesRef.current) filesRef.current.value = ""; },
            })
        );
    };

    const renameScene = (scene, value) => {
        const next = value.trim();
        if (!next || next === scene.name) return;
        router.patch(route("real-estate.process.rename-virtual-tour-scene", { id: process.id, tourId: tour.id, sceneId: scene.id }), { name: next }, opts("Divisão guardada."));
    };

    const moveScene = (index, delta) => {
        const ids = moveItem(scenes.map((s) => s.id), index, index + delta);
        router.patch(route("real-estate.process.reorder-virtual-tour-scenes", { id: process.id, tourId: tour.id }), { ids }, opts("Ordem das divisões guardada."));
    };

    const removeScene = async (scene) => {
        if (!(await ask({ title: `Remover a divisão «${scene.name}»?`, confirmLabel: "Remover", tone: "danger" }))) return;
        router.delete(route("real-estate.process.delete-virtual-tour-scene", { id: process.id, tourId: tour.id, sceneId: scene.id }), opts("Divisão removida."));
    };

    const dirty = name.trim() !== tour.name || (tour.type === "external" && url !== (tour.external_url || "")) || !!cover;

    return (
        <div className="border-t border-neutral-100 px-4 py-4 space-y-4">
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <label className="text-xs font-bold text-neutral-700 space-y-1">
                    <span>Nome da visita</span>
                    <input value={name} onChange={(e) => setName(e.target.value)} maxLength={120} disabled={!canWrite} className={inputClass} />
                </label>
                {tour.type === "external" && (
                    <label className="text-xs font-bold text-neutral-700 space-y-1">
                        <span>Link da visita</span>
                        <input type="url" value={url} onChange={(e) => setUrl(e.target.value)} disabled={!canWrite} className={inputClass} />
                    </label>
                )}
            </div>
            <div className="flex flex-wrap items-center gap-3">
                {canWrite && (
                    <label className="text-xs font-bold text-neutral-700">
                        <span className="mr-2">{tour.has_cover ? "Substituir a capa" : "Imagem de capa"}</span>
                        <input type="file" accept=".jpg,.jpeg,.png,.webp" onChange={(e) => setCover(e.target.files?.[0] || null)} className="text-xs" />
                    </label>
                )}
                {canManage && tour.has_cover && (
                    <button type="button" onClick={() => save({ remove_cover: 1 })} className="text-xs font-bold text-neutral-600 hover:text-red-600">Remover a capa</button>
                )}
                {canWrite && (
                    <Button variant="primary" type="button" className="ml-auto" onClick={() => save()} disabled={saving || !dirty || !name.trim()}>{saving ? "A guardar…" : "Guardar"}</Button>
                )}
            </div>

            {tour.type === "panorama" && (
                <div>
                    <div className="flex flex-wrap items-center justify-between gap-2 mb-2">
                        <p className="text-xs font-bold text-neutral-700">Divisões ({scenes.length})</p>
                        <div className="flex gap-2">
                            {scenes.length > 0 && (
                                <button type="button" onClick={() => setPreview((v) => !v)} className="text-xs font-bold text-primary border border-primary px-3 py-1 rounded-full hover:bg-primary hover:text-white">
                                    {preview ? "Fechar pré-visualização" : "Pré-visualizar"}
                                </button>
                            )}
                            {canWrite && (
                                <>
                                    <input ref={filesRef} id={`visita-${tour.id}-imagens`} type="file" accept=".jpg,.jpeg" multiple className="hidden" onChange={(e) => upload(e.target.files)} />
                                    <label htmlFor={`visita-${tour.id}-imagens`} className="cursor-pointer text-xs font-bold text-accent-foreground px-3 py-1 rounded-full bg-accent hover:bg-accent-hover inline-flex items-center gap-1.5">
                                        {uploading ? <FaSpinner className="animate-spin w-3 h-3" /> : <FaPlus className="w-3 h-3" />}
                                        Adicionar imagens 360°
                                    </label>
                                </>
                            )}
                        </div>
                    </div>
                    {canWrite && (
                        <p className="text-xs text-neutral-600 mb-2">
                            Imagens equirretangulares em JPG, com o dobro da largura em relação à altura (rácio 2:1), até 40MB cada — as de uma câmara 360° ou de um drone em modo panorama. Uma imagem por divisão; a primeira é a de entrada.
                        </p>
                    )}
                    {scenes.length === 0 ? (
                        <p className="text-sm text-neutral-600">Ainda não há imagens 360° nesta visita.</p>
                    ) : (
                        <ul className="flex gap-3 overflow-x-auto pb-1">
                            {scenes.map((scene, index) => (
                                <li key={scene.id} className="flex-shrink-0 w-44 space-y-1.5">
                                    <img src={scene.thumb_url} alt={`Divisão ${scene.name}`} className="h-20 w-44 object-cover rounded-xl" />
                                    <input
                                        key={`${scene.id}-${scene.name}`}
                                        defaultValue={scene.name}
                                        maxLength={120}
                                        disabled={!canWrite}
                                        onBlur={(e) => renameScene(scene, e.target.value)}
                                        onKeyDown={(e) => e.key === "Enter" && e.currentTarget.blur()}
                                        aria-label="Nome da divisão"
                                        className="w-full px-2 py-1 bg-neutral-50 rounded-lg text-xs border-0 focus:ring-2 focus:ring-accent"
                                    />
                                    <div className="flex items-center justify-between">
                                        {canWrite ? (
                                            <span className="flex gap-1">
                                                <button type="button" disabled={index === 0} onClick={() => moveScene(index, -1)} className="p-1 text-neutral-600 hover:text-primary disabled:opacity-30" title="Mover para a esquerda"><FaArrowLeft className="w-3 h-3" /></button>
                                                <button type="button" disabled={index === scenes.length - 1} onClick={() => moveScene(index, 1)} className="p-1 text-neutral-600 hover:text-primary disabled:opacity-30" title="Mover para a direita"><FaArrowRight className="w-3 h-3" /></button>
                                            </span>
                                        ) : <span />}
                                        {canManage && (
                                            <button type="button" onClick={() => removeScene(scene)} className="p-1 text-neutral-600 hover:text-red-600" title="Remover divisão"><FaTrash className="w-3 h-3" /></button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                    {preview && scenes.length > 0 && (
                        <PanoramaViewer
                            className="mt-3"
                            autoLoad
                            scenes={scenes.map((s) => ({ id: s.id, name: s.name, url: s.viewer_url, thumb_url: s.thumb_url }))}
                        />
                    )}
                </div>
            )}
        </div>
    );
}
