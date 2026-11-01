import { useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import { FaChevronDown, FaCopy, FaDownload, FaExclamationTriangle, FaImage, FaPlus, FaTrash } from "react-icons/fa";
import { handleToast, toastFlash } from "@/Components/toast";
import { useAskDialog } from "@/Components/AskDialog";
import { hasReachedStage } from "@/lib/realEstateProcess";
import { captionLeft, drawSocialPost, fileName } from "@/lib/socialPost";
import { Button } from "@/Components/ui/button";

const toastErrors = (errors, fallback) =>
    handleToast({ message: Object.values(errors || {})[0] || fallback, type: "error" });

const TEXT_ORDER = ["kicker", "headline", "price_label", "location_label", "cta"];
const DEFAULT_FORMATS = { square: [1080, 1080], portrait: [1080, 1350], story: [1080, 1920], landscape: [1200, 630] };

/**
 * A imagem da publicação, desenhada num <canvas> do tamanho exato da rede e
 * mostrada reduzida. É o MESMO canvas que «Descarregar imagem» exporta
 * (lib/socialPost.js): o que se vê é o que se publica.
 */
export function SocialPostCanvas({ post, canvasRef = null, className = "" }) {
    const ref = useRef(null);
    const fieldsKey = JSON.stringify(post?.fields || {});

    useEffect(() => {
        const canvas = ref.current;
        const ctx = canvas?.getContext?.("2d");
        if (!ctx) return undefined;
        let cancelled = false;
        const fonts = (typeof document !== "undefined" && document.fonts?.ready) || Promise.resolve();
        const paint = (img) => fonts.then(() => { if (!cancelled) drawSocialPost(ctx, post, img); });
        if (post?.hero_src) {
            const img = new Image();
            img.onload = () => paint(img);
            img.onerror = () => paint(null);
            img.src = post.hero_src;
        } else {
            paint(null);
        }
        return () => { cancelled = true; };
    }, [post?.width, post?.height, post?.hero_src, fieldsKey]);

    const setRef = (node) => {
        ref.current = node;
        if (canvasRef) canvasRef.current = node;
    };

    return (
        <canvas
            ref={setRef}
            width={post?.width || 1080}
            height={post?.height || 1080}
            role="img"
            aria-label={`Imagem da publicação, ${post?.width || 1080}×${post?.height || 1080} píxeis`}
            className={`block w-full h-auto bg-neutral-800 ${className}`}
            style={{ aspectRatio: `${post?.width || 1080} / ${post?.height || 1080}` }}
        />
    );
}

/**
 * Publicações para redes sociais — LF-100460 (parte 1).
 *
 * O módulo só fazia flyers (para imprimir). Uma publicação é uma IMAGEM no
 * tamanho da rede (quadrado, 4:5, story, horizontal) e a LEGENDA que vai com
 * ela, as duas a nascer dos dados do imóvel e a ficar do consultor. A
 * plataforma não publica: o consultor descarrega a imagem, copia a legenda e
 * publica na rede.
 */
export default function SocialPostsCard({ process, constants = {}, canManage }) {
    const [ask, askDialog] = useAskDialog();
    const posts = process.social_posts || [];
    const photos = process.marketing?.images || [];
    const formats = constants.socialPostFormats || DEFAULT_FORMATS;
    const formatLabels = constants.socialPostFormatLabels || {};
    const textFields = constants.socialPostTextFields || {};
    const fieldMax = constants.socialPostFieldMax || {};
    const captionMax = constants.socialPostCaptionMax || 2200;
    const lockedReason = process.social_posts_locked_reason;
    const locked = !!lockedReason;
    const canWrite = canManage && !locked;

    // Recolhido até «Anúncio do Imóvel», como os flyers.
    const reached = hasReachedStage(process.stage, constants.advertisingStage, constants.stages || []);
    const [collapsed, setCollapsed] = useState(!reached);
    useEffect(() => { if (reached) setCollapsed(false); }, [reached]);
    const [editingId, setEditingId] = useState(null);
    const [draft, setDraft] = useState(null);
    const [busy, setBusy] = useState(false);
    const canvases = useRef({});

    const editing = posts.find((p) => p.id === editingId) || null;

    useEffect(() => {
        if (!editing) {
            setDraft(null);
            return;
        }
        setDraft({
            format: editing.format,
            hero_house_image_id: editing.hero_house_image_id,
            caption: editing.caption || "",
            ...TEXT_ORDER.reduce((acc, k) => ({ ...acc, [k]: editing.fields?.[k] || "" }), {}),
        });
    }, [editingId, editing?.updated_at_formatted]);

    const create = (format) => {
        setBusy(true);
        router.post(route("real-estate.process.store-social-post", { id: process.id }), { format }, {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Publicação criada."),
            onError: (e) => toastErrors(e, "Não foi possível criar a publicação."),
            onFinish: () => setBusy(false),
        });
    };

    const save = () => {
        if (!draft || !editing) return;
        setBusy(true);
        router.patch(route("real-estate.process.update-social-post", { id: process.id, postId: editing.id }), draft, {
            preserveScroll: true,
            onSuccess: (page) => {
                toastFlash(page, "Publicação guardada.");
                setEditingId(null);
            },
            onError: (e) => toastErrors(e, "Não foi possível guardar a publicação."),
            onFinish: () => setBusy(false),
        });
    };

    const remove = async (p) => {
        if (!(await ask({ title: `Remover a publicação «${p.format_label}»?`, confirmLabel: "Remover", tone: "danger" }))) return;
        router.delete(route("real-estate.process.delete-social-post", { id: process.id, postId: p.id }), {
            preserveScroll: true,
            onSuccess: (page) => toastFlash(page, "Publicação removida."),
            onError: (e) => toastErrors(e, "Não foi possível remover a publicação."),
        });
    };

    const copyCaption = async (p) => {
        try {
            await navigator.clipboard.writeText(p.caption || "");
            handleToast({ message: "Legenda copiada.", type: "success" });
        } catch {
            handleToast({ message: "Não foi possível copiar. Seleciona o texto e copia à mão.", type: "error" });
        }
    };

    const download = (p) => {
        const canvas = canvases.current[p.id]?.current;
        try {
            canvas.toBlob((blob) => {
                if (!blob) {
                    handleToast({ message: "Não foi possível gerar a imagem.", type: "error" });
                    return;
                }
                const url = URL.createObjectURL(blob);
                const a = document.createElement("a");
                a.href = url;
                a.download = fileName(process.number, p);
                a.click();
                setTimeout(() => URL.revokeObjectURL(url), 1000);
            }, "image/png");
        } catch {
            // Uma fotografia antiga noutro domínio «suja» o canvas: o browser não deixa exportá-lo.
            handleToast({ message: "Esta fotografia não pode ser exportada daqui. Escolhe outra fotografia do imóvel em «Editar».", type: "error" });
        }
    };

    const setField = (k, v) => setDraft((d) => ({ ...d, [k]: v }));
    const canvasRefFor = (id) => (canvases.current[id] ||= { current: null });

    const livePreview = draft
        ? {
              format: draft.format,
              width: (formats[draft.format] || formats.square)[0],
              height: (formats[draft.format] || formats.square)[1],
              fields: TEXT_ORDER.reduce((a, k) => ({ ...a, [k]: draft[k] }), {}),
              hero_src: photos.find((p) => p.id === draft.hero_house_image_id)?.src || null,
          }
        : null;
    const left = draft ? captionLeft(draft.caption, captionMax) : 0;

    return (
        <div className="bg-white rounded-2xl p-4 sm:p-6 shadow-sm" data-testid="social-posts-card">
            {askDialog}
            <div className="flex items-center justify-between gap-3 mb-4">
                <h3 className="text-primary font-extrabold text-lg sm:text-xl">
                    Publicações para redes sociais <span className="text-neutral-600 font-normal text-base">({posts.length})</span>
                </h3>
                <button type="button" onClick={() => setCollapsed((v) => !v)} className="text-accent-ink p-1" title={collapsed ? "Expandir" : "Recolher"}>
                    <FaChevronDown className={`transition-transform ${collapsed ? "-rotate-90" : ""}`} />
                </button>
            </div>

            {!collapsed && (
                <div className="space-y-5">
                    <p className="text-xs text-neutral-600">
                        Escolhe o formato da rede: a publicação nasce com a fotografia, o preço, a localização e o texto
                        do anúncio deste imóvel, e a partir daí editas a imagem e a legenda. Depois descarregas a imagem
                        (PNG no tamanho da rede), copias a legenda e publicas na rede.
                    </p>

                    {locked && (
                        <p className="text-sm text-amber-800 bg-amber-50 border-l-8 border-accent rounded-2xl px-4 py-3 flex items-start gap-2">
                            <FaExclamationTriangle className="w-4 h-4 mt-0.5 flex-shrink-0" />
                            <span>{lockedReason}</span>
                        </p>
                    )}

                    {canWrite && (
                        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3" data-testid="social-post-formats">
                            {Object.keys(formats).map((key) => (
                                <button
                                    key={key}
                                    type="button"
                                    disabled={busy}
                                    onClick={() => create(key)}
                                    className="text-left rounded-2xl border border-neutral-100 hover:border-accent hover:bg-accent/5 p-4 transition disabled:opacity-50"
                                >
                                    <span className="font-bold text-sm text-primary inline-flex items-center gap-2">
                                        <FaPlus className="w-3 h-3" />
                                        {formatLabels[key] || key}
                                    </span>
                                    <span className="block text-xs text-neutral-600 mt-1">{formats[key][0]} × {formats[key][1]} px</span>
                                </button>
                            ))}
                        </div>
                    )}

                    {posts.length === 0 ? (
                        <p className="text-sm text-neutral-600">Ainda não há publicações neste processo.</p>
                    ) : (
                        <ul className="space-y-4">
                            {posts.map((p) => (
                                <li key={p.id} className="rounded-2xl border border-neutral-50 p-4" data-testid="social-post">
                                    <div className="flex flex-col sm:flex-row gap-4">
                                        <div className="w-full sm:w-44 flex-shrink-0">
                                            <SocialPostCanvas post={p} canvasRef={canvasRefFor(p.id)} className="rounded-lg border border-neutral-100" />
                                        </div>
                                        <div className="flex-1 min-w-0 space-y-3">
                                            <div className="flex flex-wrap items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <p className="font-bold text-black">{p.format_label}</p>
                                                    <p className="text-xs text-neutral-600">
                                                        {p.width} × {p.height} px · {p.updated_by ? `Editado por ${p.updated_by}` : `Criado por ${p.created_by || "—"}`}
                                                        {p.updated_at_formatted ? ` · ${p.updated_at_formatted}` : ""}
                                                    </p>
                                                </div>
                                                {canManage && (
                                                    <button type="button" onClick={() => remove(p)} className="text-neutral-600 hover:text-red-600 p-1" title="Remover publicação" aria-label={`Remover a publicação ${p.format_label}`}>
                                                        <FaTrash className="w-3.5 h-3.5" />
                                                    </button>
                                                )}
                                            </div>

                                            {p.hero_status !== "ok" && (
                                                <p className="text-sm text-amber-800 bg-amber-50 rounded-2xl px-3 py-2 flex items-start gap-2">
                                                    <FaImage className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                                                    {p.hero_status === "none_chosen"
                                                        ? "Esta publicação sai sem fotografia. Escolhe uma das fotografias do imóvel em «Editar»."
                                                        : "O imóvel ainda não tem fotografias, por isso a publicação sai sem imagem do imóvel. Carrega-as no cartão «Marketing do Imóvel»."}
                                                </p>
                                            )}

                                            {p.property_missing && (
                                                <p className="text-sm text-amber-900 bg-amber-50 border-l-8 border-accent rounded-2xl px-3 py-2.5 flex items-start gap-2">
                                                    <FaExclamationTriangle className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                                                    <span>O imóvel deste processo foi apagado na Gestão de Imóveis, por isso não há com que comparar esta publicação.</span>
                                                </p>
                                            )}

                                            {!p.property_missing && p.changes?.length > 0 && (
                                                <div className="text-sm text-amber-900 bg-amber-50 border-l-8 border-accent rounded-2xl px-3 py-2.5" data-testid="social-post-changes">
                                                    <p className="font-bold flex items-start gap-2">
                                                        <FaExclamationTriangle className="w-3.5 h-3.5 mt-0.5 flex-shrink-0" />
                                                        Os dados do imóvel mudaram depois de esta publicação ter sido gravada.
                                                    </p>
                                                    <ul className="mt-1.5 ml-5 list-disc space-y-0.5">
                                                        {p.changes.map((c) => (
                                                            <li key={c.field} className="break-words">
                                                                <strong>{c.label}:</strong> {c.before || "—"} → {c.after || "—"}
                                                            </li>
                                                        ))}
                                                    </ul>
                                                </div>
                                            )}

                                            <div>
                                                <p className="text-xs font-bold text-neutral-700">Legenda</p>
                                                <p className="mt-1 whitespace-pre-wrap break-words text-sm text-neutral-800 max-h-40 overflow-y-auto rounded-lg bg-neutral-50 px-3 py-2" data-testid="social-post-caption">
                                                    {p.caption || "Sem legenda."}
                                                </p>
                                            </div>

                                            <div className="flex flex-col sm:flex-row sm:flex-wrap gap-2">
                                                <Button variant="secondary" size="sm" type="button" onClick={() => download(p)}>
                                                    <FaDownload className="w-3 h-3" /> Descarregar imagem
                                                </Button>
                                                <Button variant="secondary" size="sm" type="button" onClick={() => copyCaption(p)} disabled={!p.caption}>
                                                    <FaCopy className="w-3 h-3" /> Copiar legenda
                                                </Button>
                                                {canWrite && (
                                                    <Button variant="primary" size="sm" type="button" onClick={() => setEditingId(editingId === p.id ? null : p.id)}>
                                                        {editingId === p.id ? "Fechar edição" : "Editar"}
                                                    </Button>
                                                )}
                                            </div>
                                        </div>
                                    </div>

                                    {editingId === p.id && draft && (
                                        <div className="mt-4 pt-4 border-t border-neutral-50 grid grid-cols-1 lg:grid-cols-2 gap-5" data-testid="social-post-editor">
                                            <div className="space-y-3 order-2 lg:order-1">
                                                <label className="block">
                                                    <span className="text-xs font-bold text-neutral-700">Formato</span>
                                                    <select
                                                        value={draft.format}
                                                        onChange={(e) => setField("format", e.target.value)}
                                                        className="mt-1 w-full rounded-full bg-neutral-50 border-none text-sm focus:ring-2 focus:ring-accent"
                                                    >
                                                        {Object.keys(formats).map((key) => (
                                                            <option key={key} value={key}>{formatLabels[key] || key}</option>
                                                        ))}
                                                    </select>
                                                </label>

                                                <div>
                                                    <span className="text-xs font-bold text-neutral-700">Fotografia</span>
                                                    {photos.length === 0 ? (
                                                        <p className="text-sm text-neutral-600 mt-1">Este imóvel ainda não tem fotografias. Carrega-as no cartão «Marketing do Imóvel».</p>
                                                    ) : (
                                                        <div className="mt-1 flex gap-2 overflow-x-auto pb-1">
                                                            {photos.map((ph) => (
                                                                <button
                                                                    key={ph.id}
                                                                    type="button"
                                                                    onClick={() => setField("hero_house_image_id", ph.id)}
                                                                    className={`flex-shrink-0 rounded-lg overflow-hidden border-4 ${draft.hero_house_image_id === ph.id ? "border-accent" : "border-transparent"}`}
                                                                    aria-label="Usar esta fotografia na publicação"
                                                                    aria-pressed={draft.hero_house_image_id === ph.id}
                                                                >
                                                                    <img src={ph.src} alt="" className="h-16 w-24 object-cover" />
                                                                </button>
                                                            ))}
                                                        </div>
                                                    )}
                                                </div>

                                                {TEXT_ORDER.map((k) => (
                                                    <label key={k} className="block">
                                                        <span className="text-xs font-bold text-neutral-700">{textFields[k] || k}</span>
                                                        <input
                                                            maxLength={fieldMax[k]}
                                                            value={draft[k] || ""}
                                                            onChange={(e) => setField(k, e.target.value)}
                                                            className="mt-1 w-full rounded-full bg-neutral-50 border-none text-sm focus:ring-2 focus:ring-accent"
                                                        />
                                                    </label>
                                                ))}

                                                <label className="block">
                                                    <span className="text-xs font-bold text-neutral-700">Legenda</span>
                                                    <textarea
                                                        rows={8}
                                                        value={draft.caption}
                                                        onChange={(e) => setField("caption", e.target.value)}
                                                        className="mt-1 w-full rounded-2xl bg-neutral-50 border-none text-sm resize-y focus:ring-2 focus:ring-accent"
                                                    />
                                                    <span className={`block text-right text-[11px] ${left < 0 ? "font-bold text-red-700" : "text-neutral-500"}`} data-testid="caption-left">
                                                        {left < 0 ? `${-left} caracteres a mais (o Instagram aceita ${captionMax})` : `${left} caracteres disponíveis`}
                                                    </span>
                                                </label>

                                                <div className="flex flex-col sm:flex-row gap-2 sm:justify-end pt-1">
                                                    <Button variant="dark" type="button" onClick={() => setEditingId(null)}>Anular</Button>
                                                    <Button variant="primary" type="button" onClick={save} disabled={busy || left < 0}>
                                                        {busy ? "A guardar…" : "Guardar"}
                                                    </Button>
                                                </div>
                                            </div>

                                            <div className="order-1 lg:order-2">
                                                <p className="text-xs font-bold text-neutral-700 mb-2">Pré-visualização</p>
                                                <SocialPostCanvas post={livePreview} className="rounded-lg border border-neutral-100 max-w-[22rem] mx-auto lg:mx-0" />
                                            </div>
                                        </div>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}
